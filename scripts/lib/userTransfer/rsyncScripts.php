<?php
/** Rsync pass selection and account receiver payloads. @license GPL-3.0-only */

function pmssUserTransferBuildRsyncCommand(
    array $cfg,
    array $sources,
    array $excludes = [],
    array $rsyncOptions = []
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
    $rsync = 'rsync -aHA'.($xattrs ? 'X' : '').' --numeric-ids --stats --one-file-system --sparse'
        .(!empty($cfg['namespaceRsync']) ? ' --rsync-path='.escapeshellarg('unshare --map-auto --map-root-user rsync')
            : ' --usermap='.escapeshellarg($cfg['receiver']['sourceUid'].':0')
                .' --groupmap='.escapeshellarg($cfg['receiver']['sourceGid'].':0'))
        .($xattrs ? ' --filter='.escapeshellarg('-x user.rsync.*').' --filter='.escapeshellarg('-x! user.*') : '')
        .($options === '' ? '' : ' '.$options).' -e '
        .escapeshellarg(pmssUserTransferBuildSshCommand($cfg['remoteUser']))
        .' '.implode(' ', $arguments).' '.escapeshellarg($destination);
    return "#!/bin/bash\nset -e\n".pmssUserTransferBuildReceiver($cfg, $rsync);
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
    $bin = ['mediaStackProwlarr.sh', 'mediaStackRadarr.sh', 'docker-install-lsio', 'dockerInstallLsio.php',
        'dockerInstallLsioTorrent.php', 'dockerLsioSeed.php', 'dockerLsioSeedHttp.php', 'docker-install-wireguard.sh',
        'docker-reclaim-ownership', 'pmssOpenClawProvider.php', 'pmssOpenClawKokkoArchive.php', 'pmssOpenClawKokko.php',
        'install-openclaw', 'install-hermes', 'pmssHermesCli.php', 'pmssAccountAgent.php', 'pmssHermesRuntime.php',
        'pmssHermesRelay.php', 'pmssHermesInstall.php', 'pikkumiesHermesUi.php', 'pikkumiesHermesAuth.php',
        'pikkumiesHermesRuntime.php', 'install-pikkumies.sh', 'linuxserverInstall.sh', 'support', 'createWebPublicCerts',
        'userShowLimits'];
    $support = ['localFilesystem', 'localRead', 'localPath', 'localProcess', 'localValue', 'identity', 'collect', 'stream',
        'config', 'envelope', 'sendmail', 'smtp', 'diagnostics', 'mail', 'request', 'supportCommand'];
    return array_merge(['.rtorrentExecute.php', '.rtorrentRestart.php', '.rtorrentThrottleInit.php', '.bashrc',
        'install-media-stack.sh', 'install-ai-tools.sh', '.scriptsInc.php', 'radarr-sonarr.txt'],
        array_map(static function (string $name): string { return 'bin/'.$name; }, $bin),
        array_map(static function (string $name): string { return 'bin/pmssSupport/'.$name.'.php'; }, $support));
}

function pmssUserTransferBuildRsyncMain(array $cfg): string
{
    // Home-level state must not hide customer data with the same names deeper in the tree.
    $targetOwned = array_map(static function (string $path): string { return '/'.$path; }, pmssUserTransferTargetOwnedHomeFiles());
    return pmssUserTransferBuildRsyncCommand($cfg, ['/home/'.$cfg['remoteUser'].'/'], array_merge([
        '/.rtorrent.rc', '/.config/qBittorrent/qBittorrent.conf', '/.qbittorrentPort', '/.config/pmss-user.json', '/.config/deluge/core.conf',
        '/.config/deluge/web.conf', '/.cache', '/www', '/session', '/www/rutorrent/share',
        '/.lighttpd', '/.logs', '/.local', '/.lighttpd.conf', '/.quota', '/.rtorrentExecuteRun', '/.trafficData',
        '/.trafficDataLocal', '/.trafficDataIngress', '/.trafficDataIngressLocal', '/rTorrentLog', '/.bonusQuota',
        '/.bonusTraffic', '/.trafficLimit', '/.resourceData', '*.pmss-tmp-*',
        '/.billingId', '/.billingServiceId', '/.billingClientId',
        '/.mcxPikkumies/pikkumies/local',
        '/.hermes',
    ], $targetOwned));
}

function pmssUserTransferBuildRsyncFinal(array $cfg): string
{
    $remoteHome = '/home/'.$cfg['remoteUser'];
    // qBittorrent keeps its target config and port, so retain its matching proxy too.
    return pmssUserTransferBuildRsyncCommand($cfg, [
        $remoteHome.'/./session', $remoteHome.'/./www/rutorrent/share', $remoteHome.'/./.lighttpd/custom',
        $remoteHome.'/./.lighttpd/custom.d', $remoteHome.'/./.local', $remoteHome.'/./www/public',
        $remoteHome.'/./.mcxPikkumies/pikkumies/local',
        $remoteHome.'/./.hermes',
    ], ['/session/rtorrent.lock', '/.lighttpd/custom.d/pmss-qbittorrent.conf', '/.billingId', '/.billingServiceId', '/.billingClientId', '/.mcxPikkumies/pikkumies/local/eternals.hold'], ['-R', '--ignore-missing-args']);
}
