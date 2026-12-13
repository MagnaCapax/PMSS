<?php
/** Shell invocation and unattended package-command environment. */

/** Run one operation under a temporary deadline, restoring unset and empty overrides too. */
function pmssCommandWithTimeout(int $seconds, callable $callback, array $arguments = [])
{
    $previousTimeout = getenv('PMSS_COMMAND_TIMEOUT');
    // Work requires a restorable snapshot; malformed observations must not reach conversion hooks.
    if ($previousTimeout !== false && !is_string($previousTimeout)) {
        throw new \RuntimeException('Unable to read command timeout override');
    }
    // Never launch work under a deadline that failed to install.
    if (putenv('PMSS_COMMAND_TIMEOUT='.(string) $seconds) !== true) {
        throw new \RuntimeException('Unable to set command timeout override');
    }
    try {
        $result = $callback(...$arguments);
    } finally {
        $restored = putenv($previousTimeout === false ? 'PMSS_COMMAND_TIMEOUT' : 'PMSS_COMMAND_TIMEOUT='.$previousTimeout);
    }
    // Callback faults retain their identity; successful work still requires restoration.
    if ($restored !== true) throw new \RuntimeException('Unable to restore command timeout override');
    return $result;
}

/**
 * Return the environment every apt/dpkg command must inherit.
 *
 * Detached update runs cannot answer debconf, ucf, listchanges, or needrestart
 * prompts. Keep the variables in one place so direct dpkg recovery paths and
 * apt wrappers do not drift apart.
 *
 * @return array<string, string>
 */
function pmssAptDpkgEnvAssignments(array $overrides = []): array
{
    $assignments = [
        'DEBIAN_FRONTEND' => 'noninteractive',
        'APT_LISTCHANGES_FRONTEND' => 'none',
        'UCF_FORCE_CONFDEF' => '1',
        'UCF_FORCE_CONFOLD' => '1',
        'NEEDRESTART_MODE' => 'a',
    ];

    foreach ($overrides as $key => $value) {
        if (!is_string($key) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            continue;
        }
        $value = (string) $value;
        if (pmssAptDpkgEnvAssignmentIsSafe($key, $value)) {
            $assignments[$key] = $value;
        }
    }

    return $assignments;
}

/** Keep generated shell prefixes to simple KEY=value environment assignments. */
function pmssAptDpkgEnvAssignmentIsSafe(string $key, string $value): bool
{
    // Unlike $, \z cannot admit a trailing newline into an unquoted assignment.
    return preg_match('/^[A-Z_][A-Z0-9_]*\z/', $key) === 1
        && preg_match('/^[A-Za-z0-9_@%+=:,.\/-]*\z/', $value) === 1;
}

function pmssAptDpkgEnvPrefix(array $overrides = []): string
{
    $parts = [];
    foreach (pmssAptDpkgEnvAssignments($overrides) as $key => $value) {
        $parts[] = $key.'='.$value;
    }

    return implode(' ', $parts);
}

function pmssCommandBashInvocation(string $cmd): string
{
    $cmdForShell = $cmd;
    $isAptDpkg = preg_match('/\b(apt-get|apt|dpkg)\b/i', $cmd) === 1;
    // Unknown syntax must not authorize an exec rewrite of a possible command list.
    if ($isAptDpkg && preg_match('/[|;]|&&|\|\|/', $cmd) === 0) {
        $assignmentMatch = preg_match('/^(\s*(?:[A-Za-z_][A-Za-z0-9_]*=\S+\s+)+)(.+)$/', $cmd, $match);
        // A successful status alone cannot supply the assignment prefix and command tail.
        if ($assignmentMatch === 1 && is_array($match)
            && is_string($match[1] ?? null) && $match[1] !== ''
            && is_string($match[2] ?? null) && $match[2] !== '') {
            $cmdForShell = rtrim($match[1]).' exec '.ltrim($match[2]);
        }
        // A failed assignment check leaves the original command intact, even with partial captures.
        elseif ($assignmentMatch === 0) $cmdForShell = 'exec '.$cmd;
    }

    $pathOverride = getenv('PATH');
    // Only text PATH observations and a confirmed missing assignment permit an inherited export.
    $pathShouldApply = is_string($pathOverride) && $pathOverride !== '' && preg_match('/(^|\s)PATH=/', $cmdForShell) === 0;
    $exports = $pathShouldApply ? 'PATH='.escapeshellarg($pathOverride) : '';
    if ($isAptDpkg) $exports .= ($exports === '' ? '' : ' ').pmssAptDpkgEnvPrefix();
    // A statement reaches the whole list/pipeline and remains valid before shell conditionals.
    if ($exports !== '') $cmdForShell = 'export '.$exports.'; '.$cmdForShell;

    $cmdForShell = pmssLockChildClosePrefix().$cmdForShell;

    return '/bin/bash -lc '.escapeshellarg($cmdForShell);
}
