<?php
/**
 * PMSS-managed per-user lighttpd reverse proxy fragments.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/userFileWrite.php';
require_once __DIR__.'/proxyPorts.php';
require_once __DIR__.'/proxyRoutes.php';

/** Return the regex strings used by lighttpd URL conditionals. */
function pmssLighttpdProxyFragmentUrlConditionPatterns(string $fragment): array
{
    $matches = [];
    if (preg_match_all('/^[ \t]*\$HTTP\["url"\][ \t]*=~[ \t]*"([^"\r\n]+)"[ \t]*\{/m', $fragment, $matches) < 1) {
        return [];
    }

    return array_values(array_unique($matches[1]));
}

/**
 * Return the distinct backends a rendered fragment proxies to, in order of appearance.
 *
 * A loopback port is an integer and a unix socket is its path, the forms `pmssLighttpdProxyTargets()` returns.
 */
function pmssLighttpdProxyFragmentTargets(string $fragment): array
{
    $matches = [];
    preg_match_all('/^[ \t]*"(?:port"[ \t]*=>[ \t]*([0-9]+)[ \t]*,?|socket"[ \t]*=>[ \t]*"([^"\r\n]+)")[ \t]*\r?$/m',
        $fragment, $matches, PREG_SET_ORDER);
    $targets = [];
    foreach ($matches as $match) {
        $target = isset($match[2]) && $match[2] !== '' ? $match[2] : (int) $match[1];
        if (!in_array($target, $targets, true)) $targets[] = $target;
    }
    return $targets;
}

/**
 * Detect an exact URL-conditional collision in a sibling fragment.
 *
 * A null result means the directory could not be scanned safely and callers
 * must not create or replace the managed fragment.
 */
function pmssLighttpdProxyFragmentSiblingConflict(string $managedPath, string $managedFragment): ?bool
{
    $patterns = pmssLighttpdProxyFragmentUrlConditionPatterns($managedFragment);
    $directory = dirname($managedPath);
    if ($patterns === [] || !pmssPathTargetIsSafe($directory, true)) {
        return $patterns === [] ? false : null;
    }

    $siblings = @glob($directory.'/*.conf');
    if ($siblings === false) {
        return null;
    }
    foreach ($siblings as $siblingPath) {
        if ($siblingPath === $managedPath) {
            continue;
        }
        if (!pmssPathTargetIsSafe($siblingPath, false) || !is_readable($siblingPath)) {
            return null;
        }
        $siblingFragment = @file_get_contents($siblingPath);
        if (!is_string($siblingFragment)) {
            return null;
        }
        if (array_intersect($patterns, pmssLighttpdProxyFragmentUrlConditionPatterns($siblingFragment)) !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Write one managed fragment for a port, or for a unix socket path given as a string.
 *
 * @param int|string $port
 */
function pmssLighttpdWriteManagedProxyFragment(string $proxyName, string $user, $port, string $path): bool
{
    $fragment = pmssLighttpdManagedProxyFragment($proxyName, $user, $port);
    $siblingConflict = pmssLighttpdProxyFragmentSiblingConflict($path, $fragment);
    if ($siblingConflict !== false) {
        if ($siblingConflict === null) {
            fwrite(STDERR, "[user:{$user}] Skipping {$proxyName} lighttpd fragment; sibling fragments could not be scanned safely\n");
            return false;
        }
        if (pmssPathExistsOrLink($path)
            && (!pmssUserFilePathIsSafe($path) || !is_file($path) || !@unlink($path))
        ) {
            fwrite(STDERR, "[user:{$user}] Failed to yield {$proxyName} lighttpd fragment to an existing URL conditional\n");
            return false;
        }
        fwrite(STDERR, "[user:{$user}] Skipping {$proxyName} lighttpd fragment; sibling fragment already defines its URL conditional\n");
        return true;
    }
    // An identical fragment keeps its mtime: an unchanged route never makes the account's lighttpd restart.
    if (pmssReadRegularFileContentsVerified($path, null, 65536) === $fragment
        || pmssWriteUserFile($path, $fragment, $user, 0640)) {
        return true;
    }
    fwrite(STDERR, "[user:{$user}] Failed to write {$proxyName} lighttpd fragment\n");

    return false;
}

/**
 * Apply one decided route: write its fragment, or remove the fragment this code rendered when it has no target.
 *
 * The removal runs as the account, like every other change inside its home, and needs no free quota, so an
 * account over its quota loses a stale route too, which a write could not do. It removes a link itself, never
 * what the link points at.
 *
 * @param int|string|null $target
 */
function pmssLighttpdProxyRouteApply(string $user, string $route, $target, string $customDir, array $ops = []): bool
{
    $path = $customDir.'/pmss-'.$route.'.conf';
    if ($target !== null) return ($ops['write'] ?? 'pmssLighttpdWriteManagedProxyFragment')($route, $user, $target, $path);
    // The managed name belongs to this renderer: a file or link there goes, a directory is left alone.
    if (!is_file($path) && !is_link($path)) return true;
    ($ops['remove'] ?? static function (string $user, string $path): void {
        exec(pmssBuildUserShellCommand($user, 'rm -f -- '.escapeshellarg($path)).' 2>/dev/null');
    })($user, $path);
    clearstatcache(true, $path);
    if (!pmssPathExistsOrLink($path)) return true;
    fwrite(STDERR, "[user:{$user}] Failed to remove {$route} lighttpd fragment\n");

    return false;
}
