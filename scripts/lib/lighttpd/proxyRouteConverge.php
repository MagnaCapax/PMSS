<?php
/** Keep each account's managed proxy routes in step with the listeners it holds now. @license GPL-3.0-only */

require_once __DIR__.'/proxyFragments.php';
require_once __DIR__.'/proxyTargets.php';
require_once __DIR__.'/watchdogConfig.php';

/** One shared listener observer per watchdog process: it re-reads the kernel tables every few seconds. */
function pmssLighttpdProxyHolder(): callable
{
    static $holder = null;
    if ($holder === null) $holder = pmssNetworkPortOwnerObserver();
    return $holder;
}

/**
 * Name the routes whose rendered fragment differs from the decided target.
 *
 * A route with a target is observed from the fragment this code rendered; a route the writer would yield to an
 * account's own fragment with the same URL conditional is not drift (rendering again would change nothing).
 * A route without a target is drift while a file or link sits at its managed name.
 *
 * @param array<string, int|string|null> $targets
 * @return array<int, string>
 */
function pmssLighttpdProxyRouteStale(string $user, string $home, array $targets, array $ops = []): array
{
    $read = $ops['fragment'] ?? 'pmssReadRegularFileContentsVerified';
    $stale = [];
    foreach ($targets as $name => $target) {
        $path = $home.'/.lighttpd/custom.d/pmss-'.$name.'.conf';
        if ($target === null) {
            // The managed name belongs to this renderer: a file or link there is removed, a directory is not.
            if (is_file($path) || is_link($path)) $stale[] = $name;
            continue;
        }
        $fragment = $read($path, null, 65536);
        $observed = is_string($fragment) && strpos($fragment, '# PMSS-managed:') === 0
            ? pmssLighttpdProxyFragmentTargets($fragment) : [];
        if ($observed === [$target]) continue;
        if ($observed === []) {
            $managed = pmssLighttpdManagedProxyFragment($name, $user, $target);
            if (($ops['conflict'] ?? 'pmssLighttpdProxyFragmentSiblingConflict')($path, $managed) !== false) continue;
        }
        $stale[] = $name;
    }
    return $stale;
}

/**
 * Re-render the account's lighttpd configuration when a managed route no longer matches its listener.
 *
 * Runs after the lighttpd backoff gate, through the shared 60 s runner. The renderer writes or removes the
 * fragments and the existing restart check picks the change up. Drift a render could not resolve is retried
 * at most once per 600 s, recorded only then, so a route that really moved is corrected on the next pass.
 * The render keeps an identical main config (ADR 0407), so a retry that changes nothing restarts nothing.
 */
function pmssLighttpdProxyRouteConverge(string $user, string $home, array $ops = []): void
{
    if (!pmssValidateUsername($user) || basename($home) !== $user
        || pmssUserWatchdogBackoffActive($user, 'lighttpd')) return;
    $ops['holder'] = $ops['holder'] ?? pmssLighttpdProxyHolder();
    $decide = static function () use ($user, $home, $ops): array {
        return pmssLighttpdProxyRouteStale($user, $home, ($ops['targets'] ?? 'pmssLighttpdProxyTargets')($user, $home, $ops), $ops);
    };
    if ($decide() === []) return;
    $stamp = pmssUserWatchdogBackoffPath($user, 'proxy-route');
    if ($stamp === null || !pmssPathTargetIsSafe($stamp, false, true)) return;
    $now = $ops['now'] ?? time();
    $last = pmssReadRegularFileContentsVerified($stamp, null, 32);
    if (is_string($last) && ctype_digit($last) && (int) $last > $now - 600) return;
    // Keep an identical main config as it is (ADR 0407): a retry that cannot resolve the drift (a fragment write
    // the account is refused) must not move the config's mtime, or lighttpd restarts every pass for nothing.
    $result = ($ops['refresh'] ?? 'pmssLighttpdWatchdogConfigRefresh')($user, false, true);
    // A timed-out render starts the runner's own backoff for this account.
    if (!empty($result['timed_out']) || (($result['rc'] ?? 1) === 0 && $decide() === [])) return;
    if (pmssFileWriteComplete($stamp, (string) $now, LOCK_EX)) @chmod($stamp, 0600);
}
