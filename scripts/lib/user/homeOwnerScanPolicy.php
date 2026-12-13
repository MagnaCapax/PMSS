<?php
/**
 * Policy for the account-home ownership scan (ADR 0359): the root-owned paths PMSS itself keeps
 * inside a home, and the rule that turns one walked entry into a finding.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/permissionsPolicy.php';
require_once __DIR__.'/rootArtifactPermissions.php';
require_once __DIR__.'/homeMarkerRegistry.php';
require_once __DIR__.'/../traffic/storage.php';

/** Root-owned in-home names no registry lists (relative path => writer). */
function pmssHomeOwnerScanResidualRootPaths(): array
{
    return [
        '.planDisplay' => 'scripts/util/writePlanDisplay.php managed root:account display copy',
        '.resourceData' => 'scripts/lib/user/permissionsOwnership.php owner-walk exclude; lighttpd/userFileSerialized.php',
        '.throttle' => 'scripts/lib/user/permissionsOwnership.php owner-walk exclude; user/trafficLimitMarkers.php',
        '.torrentThrottle' => 'scripts/lib/user/traffic.php root-owned integer setting',
        '.iopsLimit' => 'scripts/lib/user/iopsLimit.php root-owned integer setting',
        '.config/welcome-message.html' => 'scripts/lib/welcomeMessage.php pmssWriteManagedFile root:account',
        '.oomKillStatus' => 'scripts/lib/resources/oomStatus.php pmssManagedSerializedTargetsWrite root:account 0640',
        '.readLimit' => 'scripts/lib/cgroup/readLimitStatus.php pmssRootStageFileWrite root-owned status',
        '.config/pmss-user.json' => 'scripts/lib/user/userConfigStore.php pmssUserConfigJsonWrite root 0640',
        '.systemd-user-status.json' => 'scripts/lib/userSystemdWatchdog.php pmssAtomicJsonFileWrite root cron 0644',
        '.media-stack-status.json' => 'scripts/lib/mediaStackWatchdog.php pmssAtomicJsonFileWrite root cron 0644',
    ];
}

/**
 * Root-owned paths PMSS keeps inside a home, derived from the registries the writers and the
 * permission repair already use, so a new entry there is covered without a second list.
 *
 * @return array<string,string> relative path => source
 */
function pmssHomeOwnerScanRootPaths(): array
{
    $sentinel = 'scanaccount';
    $prefix = '/home/'.$sentinel.'/';
    $traffic = pmssTrafficDataPaths($sentinel, '/home');
    $paths = pmssHomeOwnerScanResidualRootPaths();
    $relative = static function (string $absolute) use ($prefix): ?string {
        return strpos($absolute, $prefix) === 0 ? substr($absolute, strlen($prefix)) : null;
    };
    [, $owners] = pmssUserPermissionsPolicy($sentinel, $traffic);
    foreach ($owners as $item) {
        if (strpos((string) $item[1], 'root:') === 0 && ($rel = $relative((string) $item[0])) !== null) {
            $paths[$rel] = 'permissionsPolicy owner phase';
        }
    }
    foreach (array_keys(pmssUserRootArtifactWriters($sentinel, $traffic)) as $artifact) {
        if (($rel = $relative((string) $artifact)) !== null) {
            $paths[$rel] = 'rootArtifactWriters';
        }
    }
    foreach (array_keys(pmssHomeMarkerRegistry()) as $marker) {
        $paths[(string) $marker] = 'homeMarkerRegistry';
    }
    ksort($paths);
    return $paths;
}

/**
 * The two root-created symlinks PMSS keeps in a home (#1362): relative path => the only target
 * each may carry. Any other target, or any other root-owned symlink, stays a finding.
 */
function pmssHomeOwnerScanRootLinkTargets(): array
{
    return [
        'www/public' => '../.local/share/pmss/public',
        'www/rutorrent/share' => '../../.local/share/pmss/rutorrent/share',
    ];
}

/** True when a root-owned regular file at this home-relative path is one PMSS keeps there. */
function pmssHomeOwnerScanRootPathAllowed(string $relative, array $allowed): bool
{
    return isset($allowed[$relative]);
}

/** Longest home-relative path text kept in a finding; a longer path is cut and carries a short hash of the whole path. */
const PMSS_HOME_OWNER_SCAN_PATH_MAX = 160;

/**
 * Printable, bounded text of a home-relative path. Every byte outside printable ASCII, and the backslash,
 * becomes \xNN, so a file name can neither break the JSON it is stored in, nor carry text into a report,
 * nor flap between scans (a name that is not valid UTF-8 does not survive a JSON round trip unchanged).
 * A name below data/, the customer's own download tree, is the customer's content: it is stored as data/~ and
 * a hash of the path, so the entry stays one stable finding while the name never leaves the account.
 */
function pmssHomeOwnerScanPathText(string $path): string
{
    if (strpos($path, 'data/') === 0) {
        return 'data/~'.hash('crc32b', $path);
    }
    $text = preg_replace_callback('/[^\x20-\x5b\x5d-\x7e]/', static function (array $m): string {
        return sprintf('\\x%02x', ord($m[0]));
    }, $path);
    if (strlen($text) <= PMSS_HOME_OWNER_SCAN_PATH_MAX) {
        return $text;
    }
    return preg_replace('/\\\\(?:x[0-9a-f]?)?$/', '', substr($text, 0, PMSS_HOME_OWNER_SCAN_PATH_MAX - 9)).'~'.hash('crc32b', $path);
}

/**
 * Turn one walked entry into a finding, or null when it is expected.
 *
 * @param array{kind:string,uid:int,gid:int,mode:string,type:string,path:string,caps?:string,target?:string} $entry
 * @return array{class:string,path:string,uid:?int,fingerprint:string}|null
 */
function pmssHomeOwnerScanClassify(array $entry, array $allowed): ?array
{
    $print = $entry['uid'].':'.$entry['gid'].':'.$entry['mode'].':'.$entry['type'];
    $text = pmssHomeOwnerScanPathText($entry['path']);
    if ($entry['kind'] === 'c') {
        return ['class' => 'filecap', 'path' => $text, 'uid' => $entry['uid'], 'fingerprint' => $print.':'.($entry['caps'] ?? '')];
    }
    if ($entry['kind'] === 's') {
        return ['class' => 'setgid', 'path' => $text, 'uid' => $entry['uid'], 'fingerprint' => $print];
    }
    if ($entry['path'] === '') {
        return ['class' => 'home-owner', 'path' => '', 'uid' => $entry['uid'], 'fingerprint' => $print];
    }
    if ($entry['uid'] === 0 && $entry['type'] === 'f' && pmssHomeOwnerScanRootPathAllowed($entry['path'], $allowed)) {
        return null;
    }
    if ($entry['uid'] === 0 && $entry['type'] === 'l') {
        $linkTargets = pmssHomeOwnerScanRootLinkTargets();
        if (isset($linkTargets[$entry['path']]) && ($entry['target'] ?? '') === $linkTargets[$entry['path']]) {
            return null;
        }
    }
    $class = $entry['uid'] === 0 ? 'root-owned' : 'foreign-owned';
    return ['class' => $class, 'path' => $text, 'uid' => $entry['uid'], 'fingerprint' => $print];
}

/** Stable finding key: one per class and home-relative path. */
function pmssHomeOwnerScanFindingKey(array $finding): string
{
    return $finding['class'].'|'.$finding['path'];
}
