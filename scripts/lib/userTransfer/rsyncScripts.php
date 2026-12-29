<?php
/** Rsync pass selection and account receiver payloads. @license GPL-3.0-only */
require_once __DIR__.'/../user/skeletonHomeFiles.php';

function pmssUserTransferBuildRsyncCommand(
    array $cfg,
    array $sources,
    array $excludes = [],
    array $rsyncOptions = [],
    ?string $filesFrom = null
): string
{
    $destination = '/home/'.$cfg['localUser'].'/';
    if (isset($cfg['bwlimit'])) {
        // rsync forwards the cap to the remote sender; on cgroup v1 nothing else bounds buffered target writes.
        $rsyncOptions[] = '--bwlimit='.(int) $cfg['bwlimit'];
    }
    if (isset($cfg['into'])) {
        $destination .= pmssUserTransferValidateInto($cfg['into']).'/';
        $rsyncOptions[] = '--ignore-existing';
        // Unchanged files the live home already holds are not copied twice. The path is absolute on purpose: with a
        // relative '..' a delta transfer uses the differing live file as its basis and rsync discards the update
        // ("failed verification", rc 23), while a local whole-file copy hides it.
        $rsyncOptions[] = '--compare-dest=/home/'.$cfg['localUser'].'/';
    }
    $options = pmssCommandArgvShellQuote(array_map(static function (string $option): string { return $option; }, $rsyncOptions));
    $arguments = array_map(static function (string $item): string {
        return '--exclude='.escapeshellarg($item);
    }, $excludes);
    $prefix = $cfg['remoteUser'].'@'.$cfg['hostname'].':';
    foreach ($sources as $source) {
        $arguments[] = escapeshellarg($prefix.$source);
    }

    // One boundary flag retains empty mount directories for customer remounts.
    // --sparse: holes stay holes, so a home that fits its quota on the source also fits it on the target (ADR 0283).
    // A sender older than rsync 3.1.3 rejects the xattr filter rules and copies nothing, so it gets no xattrs at all.
    $xattrs = ($cfg['senderFiltersXattrs'] ?? true) !== false;
    $rsync = 'rsync '.implode(' ', pmssUserTransferRsyncBaseOptions($cfg))
        .(!empty($cfg['namespaceRsync']) ? ' --rsync-path='.escapeshellarg('unshare --map-auto --map-root-user rsync')
            : ' --usermap='.escapeshellarg($cfg['receiver']['sourceUid'].':0')
                .' --groupmap='.escapeshellarg($cfg['receiver']['sourceGid'].':0'))
        .($xattrs ? ' --filter='.escapeshellarg('-x user.rsync.*').' --filter='.escapeshellarg('-x! user.*') : '')
        .($options === '' ? '' : ' '.$options).' -e '
        .escapeshellarg(pmssUserTransferBuildSshCommand($cfg['remoteUser']))
        .' '.implode(' ', $arguments).' '.escapeshellarg($destination).($filesFrom === null ? '' : ' <&3');
    // Expect spawns this root launcher with a tty. Open the private list here, after spawn:
    // the account inherits only the read descriptor, and ssh still prompts on its tty.
    return "#!/bin/bash\nset -e\n".($filesFrom === null ? '' : 'exec 3< '.escapeshellarg($filesFrom)."\n")
        .pmssUserTransferBuildReceiver($cfg, $rsync);
}

/**
 * Whether the sending rsync parses the xattr filter rules ('-x' modifier, rsync 3.1.3 and later).
 * Only a parsed version below 3.1.3 answers false; an unknown version keeps the full option set.
 */
function pmssUserTransferSenderFiltersXattrs(?string $version): bool
{
    if ($version === null || !preg_match('/^([0-9]+)\.([0-9]+)(?:\.([0-9]+))?$/D', $version, $part)) {
        return true;
    }
    return version_compare($part[1].'.'.$part[2].'.'.($part[3] ?? '0'), '3.1.3', '>=');
}

/**
 * Home-level files the updater delivers from /etc/skel and overwrites whenever they differ
 * (the non-www entries of pmssUserApplySkeletonFiles()). The target was just provisioned with
 * the current copies, so the source's older ones must not replace them (#1350).
 */
function pmssUserTransferTargetOwnedHomeFiles(): array
{
    // Keep root files, direct bin entries and support modules in the legacy transfer order.
    $groups = [[], [], []];
    foreach (array_merge(pmssUserSkeletonHomeFiles(), pmssUserSkeletonHomeFiles(true)) as $file) {
        $group = strpos($file, 'bin/pmssSupport/') === 0 ? 2 : (strpos($file, 'bin/') === 0 ? 1 : 0);
        $groups[$group][] = $file;
    }
    return array_merge(...$groups);
}

/** Common local/remote copy options, also consumed by outcome fixtures. */
function pmssUserTransferRsyncBaseOptions(array $cfg): array
{
    // Preserve sparse files and only user xattrs understood by the source sender.
    return ['-aHA'.(($cfg['senderFiltersXattrs'] ?? true) !== false ? 'X' : ''),
        '--numeric-ids', '--stats', '--one-file-system', '--sparse'];
}

/** One pass's sources, excludes and options; restore deliberately uses first-run main rules. */
function pmssUserTransferRsyncPass(array $cfg, bool $final = false): array
{
    // Home-level state must not hide customer data with the same names deeper in the tree.
    $targetOwned = array_map(static function (string $path): string { return '/'.$path; }, pmssUserTransferTargetOwnedHomeFiles());
    $excludes = array_merge([
        '/.rtorrent.rc', '/.config/qBittorrent/qBittorrent.conf', '/.qbittorrentPort', '/.config/pmss-user.json', '/.config/deluge/core.conf',
        '/.config/deluge/web.conf', '/.cache', '/www', '/session', '/www/rutorrent/share',
        '/.lighttpd', '/.logs', '/.local', '/.lighttpd.conf', '/.quota', '/.rtorrentExecuteRun', '/.trafficData',
        '/.trafficDataLocal', '/.trafficDataIngress', '/.trafficDataIngressLocal', '/rTorrentLog', '/.bonusQuota',
        '/.bonusTraffic', '/.trafficLimit', '/.resourceData', '*.pmss-tmp-*',
        '/.billingId', '/.billingServiceId', '/.billingClientId',
        '/.mcxPikkumies/pikkumies/local',
        '/.hermes',
    ], $targetOwned);
    $sources = [''];
    // Newer target files are kept on a resume's main pass (ADR 0411) and on every --update pass, whose target is the live
    // account (ADR 0412); --into and --force never take --update.
    $keepNewer = !isset($cfg['into']) && empty($cfg['force']) && (!empty($cfg['update']) || (!$final && isset($cfg['resumeStarted'])));
    $options = $keepNewer ? ['--update'] : [];
    if ($final) {
        $sources = ['session', 'www/rutorrent/share', '.lighttpd/custom', '.lighttpd/custom.d',
            '.local', 'www/public', '.mcxPikkumies/pikkumies/local', '.hermes'];
        // qBittorrent keeps its target config and port, so retain its matching proxy too.
        $excludes = ['/session/rtorrent.lock', '/.lighttpd/custom.d/pmss-qbittorrent.conf', '/.billingId',
            '/.billingServiceId', '/.billingClientId', '/.mcxPikkumies/pikkumies/local/eternals.hold'];
        $options = array_merge(['-R', '--ignore-missing-args'], $options);
    }
    // --bwlimit and the --into recovery options are added by pmssUserTransferBuildRsyncCommand for every caller.
    return ['sources' => $sources, 'excludes' => $excludes, 'options' => $options];
}

/** Build either ordinary pass from the same rules used by the restore filter and fixtures. */
function pmssUserTransferBuildRsyncPass(array $cfg, bool $final): string
{
    $remoteHome = '/home/'.$cfg['remoteUser'];
    $pass = pmssUserTransferRsyncPass($cfg, $final);
    $sources = array_map(static function (string $path) use ($remoteHome, $final): string {
        return $remoteHome.($final ? '/./' : '/').$path;
    }, $pass['sources']);
    return pmssUserTransferBuildRsyncCommand($cfg, $sources, $pass['excludes'], $pass['options']);
}

/** Main copy keeps newer target files during an unfinished-move resume and with --update. */
function pmssUserTransferBuildRsyncMain(array $cfg): string { return pmssUserTransferBuildRsyncPass($cfg, false); }

/** Volatile state is handed over from the source, including on resumes; --update keeps the live account's newer state. */
function pmssUserTransferBuildRsyncFinal(array $cfg): string { return pmssUserTransferBuildRsyncPass($cfg, true); }
