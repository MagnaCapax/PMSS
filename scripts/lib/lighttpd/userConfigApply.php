<?php
/**
 * Per-user lighttpd configuration helpers and application helper.
 *
 * Extracted from scripts/util/userConfigLighttpd.php to keep the entrypoint
 * small while preserving output, ordering, and on-disk effects.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../systemdSliceProperties.php';
require_once __DIR__.'/userFileWrite.php';
require_once __DIR__.'/configRender.php';
require_once __DIR__.'/delugeWebConf.php';
require_once __DIR__.'/dockerClientProxy.php';
require_once __DIR__.'/panelSessionLogin.php';
require_once __DIR__.'/proxyFragments.php';
require_once __DIR__.'/resourcePlan.php';
require_once __DIR__.'/userDirectoriesPrepare.php';
require_once __DIR__.'/../user/userConfigStore.php';
require_once __DIR__.'/../mediaStackPorts.php';
require_once __DIR__.'/../runtime.php';

function pmssLighttpdUserConfigLoad(string $thisUser, ?UserConfigStore $store = null): array
{
    if ($store === null) {
        static $defaultStore = null;
        if ($defaultStore === null) {
            $configDir = function_exists('pmssResolvePathFromEnv')
                ? pmssResolvePathFromEnv('PMSS_CONFIG_DIR', '/etc/seedbox/config')
                : '/etc/seedbox/config';
            $defaultStore = new UserConfigStore($configDir);
        }
        $store = $defaultStore;
    }

    $payload = $store->get($thisUser);
    return is_array($payload) ? $payload : [];
}

/**
 * Retain the legacy private Invidious route only for an explicitly pinned port.
 * Root-relative assets need root-path access; see docs/contracts.md.
 */
function pmssLighttpdInvidiousFragmentSync(string $thisUser, string $homeDir, string $customDir): void
{
    $invidiousPort = pmssReadRegularFileInt($homeDir.'/.invidiousPort');
    $invidiousConfPath = $customDir.'/pmss-invidious.conf';
    if (pmssNetworkPortInRange($invidiousPort, 1024)) {
        pmssLighttpdWriteManagedProxyFragment('invidious', $thisUser, $invidiousPort, $invidiousConfPath);
    } elseif (is_file($invidiousConfPath) || is_link($invidiousConfPath)) {
        exec(pmssBuildUserShellCommand($thisUser, 'rm -f -- '.escapeshellarg($invidiousConfPath)));
    }
}

function pmssUserConfigLighttpdConfigureUser(
    string $thisUser,
    string $portsDirectory,
    $template,
    bool $deflateEnabled,
    array $policyDefaults
): bool
{
    if (!pmssValidateUsername($thisUser)) {
        fwrite(STDERR, "Skipping invalid username: ".substr($thisUser, 0, 20)."\n");
        return false;
    }

    $homeDir = "/home/{$thisUser}";
    if (!pmssShouldConfigureLighttpdForHome($homeDir)) {
        // Nothing to configure (no web stack, disabled or parked): not a failure to retry.
        return true;
    }

    $portFile = "{$portsDirectory}/lighttpd-{$thisUser}";
    $serverPort = file_exists($portFile)
        ? pmssReadRegularFileInt($portFile)
        : (int) trim((string) shell_exec('/scripts/util/portManager.php assign '.escapeshellarg($thisUser).' lighttpd'));

    // Runtime paths are prerequisites for auxiliary writes, not template rendering.
    $preparationReason = null;
    $directoriesReady = pmssPrepareLighttpdUserDirectories($thisUser, $homeDir, $deflateEnabled, $preparationReason);
    if (!$directoriesReady) {
        fwrite(STDERR, "[user:{$thisUser}] lighttpd directory preparation failed: {$preparationReason}; refreshing main config only\n");
    } else {
        pmssEnsureWebdavLockDatabase($thisUser, $homeDir);
    }
    $customDir = $homeDir.'/.lighttpd/custom.d';

    foreach ($directoriesReady ? pmssMediaStackPortsEnsure($thisUser, $homeDir) : [] as $app => $mediaStackPort) {
        if ($mediaStackPort === 0) {
            fwrite(STDERR, "[user:{$thisUser}] Failed to reserve {$app} media-stack port\n");
        }
    }

    $proxyPorts = pmssLighttpdProxyPortsEnsure([
        'rclone' => $homeDir.'/.rclonePort',
        'qbittorrent' => $homeDir.'/.qbittorrentPort',
    ]);
    $rclonePort = $proxyPorts['rclone'];
    // A running labelled Docker client owns the existing panel route until it stops.
    $qbittorrentPort = pmssLighttpdDockerClientPort($thisUser, 'qbittorrent') ?? $proxyPorts['qbittorrent'];
    $dockerTransmissionPort = pmssLighttpdDockerClientPort($thisUser, 'transmission');

    if ($directoriesReady) {
        // Retire only the named interim workaround, as the account (ADR 0121).
        // Numbered backups preserve earlier retirements without loading either fragment.
        $webdavReliefPath = $customDir.'/pmss-webdav-public-relief.conf';
        clearstatcache(true, $webdavReliefPath);
        if (is_file($webdavReliefPath) || is_link($webdavReliefPath)) {
            runStep('Retiring legacy WebDAV public relief fragment', pmssBuildUserShellCommand($thisUser,
                'mv -T --backup=numbered -- '.escapeshellarg($webdavReliefPath).' '
                .escapeshellarg($homeDir.'/.lighttpd/pmss-webdav-public-relief.conf.retired')));
        }

        // PMSS-managed proxy fragments under ~/.lighttpd/custom.d/
        foreach ([
            'rclone' => $rclonePort,
            'qbittorrent' => $qbittorrentPort,
        ] as $proxyName => $proxyPort) {
            if (!pmssNetworkPortInRange($proxyPort, 1024, 65500)) {
                fwrite(STDERR, "[user:{$thisUser}] Skipping {$proxyName} proxy fragment; proxy port file is unsafe\n");
                continue;
            }
            pmssLighttpdWriteManagedProxyFragment($proxyName, $thisUser, $proxyPort, "{$customDir}/pmss-{$proxyName}.conf");
        }

        pmssLighttpdInvidiousFragmentSync($thisUser, $homeDir, $customDir);

        // Deluge: generate a per-user proxy fragment under ~/.lighttpd/custom.d/
        // so nginx stays a lightweight reverse proxy.
        $delugeWebPort = pmssLighttpdDelugeWebPortResolve($thisUser, $homeDir);
        if ($delugeWebPort !== null) {
            pmssLighttpdWriteManagedProxyFragment('deluge', $thisUser, $delugeWebPort, $customDir.'/pmss-deluge.conf');
        }

        $transmissionConfPath = $customDir.'/pmss-transmission.conf';
        if ($dockerTransmissionPort !== null) {
            pmssLighttpdWriteManagedProxyFragment('transmission', $thisUser, $dockerTransmissionPort, $transmissionConfPath);
        } elseif (is_file($transmissionConfPath) || is_link($transmissionConfPath)) {
            exec(pmssBuildUserShellCommand($thisUser, 'rm -f -- '.escapeshellarg($transmissionConfPath)));
        }
    }

    $props = pmssReadUserSlicePropertiesByUsername(
        $thisUser,
        ['MemoryHigh', 'MemoryMax', 'CPUQuotaPerSecUSec', 'CPUQuotaPeriodUSec', 'CPUQuota']
    );
    $userConfig = pmssLighttpdUserConfigLoad($thisUser);
    $resources = pmssLighttpdResourcePlan($props, $policyDefaults, $userConfig);
    $panelSessionLoginEnabled = pmssUserPanelSessionLoginEnabledFromPayload($userConfig);
    if ($directoriesReady && $panelSessionLoginEnabled && !pmssLighttpdPanelSessionGateDeploy($thisUser, $homeDir)) {
        fwrite(STDERR, "[user:{$thisUser}] panelSessionLogin enabled but Lua gate deployment failed; using Basic-only config\n");
    }
    $panelSessionLogin = pmssLighttpdPanelSessionLoginOptions($thisUser, $homeDir, $panelSessionLoginEnabled);
    $panelSessionFallbackReason = pmssLighttpdPanelSessionLoginFallbackReason($panelSessionLogin);
    if ($panelSessionFallbackReason !== '') {
        fwrite(STDERR, "[user:{$thisUser}] panelSessionLogin enabled but {$panelSessionFallbackReason}; using Basic-only config\n");
    }
    $thisUserConfig = pmssLighttpdRenderUserConfig(
        $template,
        $thisUser,
        $serverPort,
        $rclonePort,
        $qbittorrentPort,
        $resources,
        $panelSessionLogin,
        $dockerTransmissionPort !== null ? false : null
    );
    // Managed authoritative config (ADR-0032): root-owned + world-readable (0644) so the
    // per-user lighttpd can read it but the user cannot edit it (edits belong in
    // ~/.lighttpd/custom.d/). Only root-context callers (addUser, checkLighttpdInstances
    // cron, userConfigLighttpd) write this — the user-context port-ensure paths write the
    // client configs (qBittorrent.conf/deluge web.conf), never this file.
    if (!pmssWriteUserFile($homeDir.'/.lighttpd.conf', $thisUserConfig, 'root', 0644)) {
        fwrite(STDERR, "[user:{$thisUser}] Failed to write .lighttpd.conf; skipping user\n");
        return false;
    }

    // php.ini needs only a real ~/.lighttpd of the account: a refused unrelated path (www/public)
    // must not skip its managed hardening. The sync writes as the account through its own checks.
    $phpIniFailure = '';
    $phpIniSynced = pmssLighttpdAccountDirReady($homeDir)
        && pmssLighttpdSyncPhpIni($homeDir.'/.lighttpd/php.ini', $thisUser, $resources['memoryLimit'], $phpIniFailure);

    // Leave refused paths untouched and keep this account eligible for retry.
    if (!$directoriesReady) {
        return false;
    }

    if (!$phpIniSynced) {
        $message = $phpIniFailure === 'unsafe'
            ? 'Refusing to operate on unsafe php.ini path'
            : ($phpIniFailure === 'seed' ? 'Failed to seed php.ini' : 'Failed to update php.ini');
        fwrite(STDERR, "[user:{$thisUser}] {$message}; skipping user\n");
        return false;
    }

    echo sprintf(
        "[user:%s] lighttpd configured (port=%d, php_memory=%dM, max-procs=%d, children=%d, cpu-quota=%d%%)\n",
        $thisUser,
        $serverPort,
        $resources['memoryLimit'],
        $resources['maxProcs'],
        $resources['children'],
        $resources['cpuQuotaPercent']
    );
    return true;
}
