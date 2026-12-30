<?php
/**
 * Run an account's permission pass where the account's own mounts are not in the way (ADR 0417).
 *
 * GNU find stats a mount point before it evaluates any test, so neither -xdev nor a -path prune keeps
 * a root walk from failing on a FUSE mount made without allow_other, or from waiting on a dead one.
 * The pass runs in a mount namespace of its own in which those mounts are detached; the account's
 * mounts, and every other process, are untouched.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/log.php';

/** True when a mount sits below the home. The kernel escapes only whitespace and backslashes, which no home path has. */
function pmssUserPermissionsHomeHasMounts(string $home, string $mountinfo = '/proc/self/mountinfo'): bool
{
    foreach ((array) @file($mountinfo) as $row) {
        if (strpos(explode(' ', (string) $row, 6)[4] ?? '', $home.'/') === 0) {
            return true;
        }
    }
    return false;
}

/**
 * The command that runs $script for $user with the mounts below $home detached. Exit 125 means the
 * namespace could not be prepared and the pass did not start; any other status is the pass's own.
 * Slave propagation: an unmount on the host still reaches this namespace, so a long pass never
 * keeps a mount alive that its owner has taken down, and nothing done here reaches the host.
 */
function pmssUserPermissionsDetachedCommand(string $user, string $home, string $script): string
{
    // The account can swap a folder on a mount's path for a link while it is detached, which would detach
    // another mount here (/run holds the lock, /proc the opened-file checks). Any change outside the home stops it.
    $inside = 'outside() { awk -v home="$1/" \'index($5, home) != 1 { print $5 }\' /proc/self/mountinfo; }; '
        .'before=$(outside "$1") && cd -P -- "$1" && bash "$2" "$1" && [ "$(outside "$1")" = "$before" ] && cd /'
        .' || exit 125; PMSS_USER_PERMISSIONS_DETACHED=1 exec "$3" "$4"';
    $unshare = 'unshare --mount --propagation slave -- ';
    return $unshare.'true || exit 125; exec '.$unshare.'bash -c '.implode(' ', array_map('escapeshellarg', [
        $inside, 'bash', $home, dirname(__DIR__).'/pathSafety/mountsDetach.sh', $script, $user,
    ]));
}

/** Run the pass detached when the home holds mounts; null when the caller must run it in place. */
function pmssUserPermissionsDetachedRun(string $user, string $home, string $script, string $mountinfo = '/proc/self/mountinfo'): ?int
{
    if (getenv('PMSS_USER_PERMISSIONS_DETACHED') === '1' || !pmssUserPermissionsHomeHasMounts($home, $mountinfo)) {
        return null;
    }
    passthru(pmssUserPermissionsDetachedCommand($user, $home, $script), $rc);
    if ($rc !== 125) {
        return $rc;
    }
    pmssUserLog($user, 'userPermissions: mounts below the home could not be detached for this pass; running with them in place');
    return null;
}
