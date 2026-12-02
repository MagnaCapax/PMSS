<?php
/**
 * Which directories of /home the ownership scan treats as account homes, and who owns each (ADR 0359).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/subordinateIds.php';

/** Directory entries of /home that are not accounts (mirrors userFilesystem::homeFilterList and its backup rules). */
function pmssHomeOwnerScanIsSystemEntry(string $name): bool
{
    return in_array($name, ['aquota.user', 'aquota.group', 'lost+found', 'ftp', 'srvadmin', 'srvapi', 'pmcseed', 'pmcdn', 'srvmgmt', '.pmss'], true)
        || strpos($name, 'backup-') === 0 || strpos($name, 'root-backup-') === 0;
}

/** @return array<string,string> home name => 'd' directory or 'l' symlink; system entries and plain files are left out */
function pmssHomeOwnerScanHomes(string $root): array
{
    $homes = [];
    foreach (@scandir($root) ?: [] as $name) {
        if ($name === '.' || $name === '..' || pmssHomeOwnerScanIsSystemEntry($name)) {
            continue;
        }
        $stat = @lstat($root.'/'.$name);
        $type = is_array($stat) ? $stat['mode'] & 0170000 : 0;
        if ($type === 0040000 || $type === 0120000) {
            $homes[$name] = $type === 0040000 ? 'd' : 'l';
        }
    }
    return $homes;
}

/** Production account lookup: passwd entry plus subordinate id ranges, or null when the name has no account. A uid 0 account is its own owner, so its home shows only what is not root-owned. */
function pmssHomeOwnerScanAccount(string $name): ?array
{
    $entry = function_exists('posix_getpwnam') && preg_match('/^[A-Za-z0-9._+-]+$/', $name) === 1 ? @posix_getpwnam($name) : false;
    if (!is_array($entry)) {
        return null;
    }
    $uid = (int) $entry['uid'];
    return ['name' => $name, 'root' => $uid === 0, 'uid' => $uid, 'gid' => (int) $entry['gid'],
        'uidRanges' => $uid > 0 ? pmssSubordinateIdRanges($name, $uid, 'uid') : [],
        'gidRanges' => $uid > 0 ? pmssSubordinateIdRanges($name, $uid, 'gid') : []];
}
