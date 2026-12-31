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
require_once __DIR__.'/proxyTargets.php';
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
 * True when $path already is the managed main config: a single regular file of this owner and group, mode 0644, holding
 * exactly $config. Read through the verified reader, so the answer comes from the opened inode: a link, a hard link, a
 * file the account made or a different mode or group never matches. Publishing it again would only move its mtime.
 * The default owner and group are root, which publish the managed config as (ADR-0032).
 */
function pmssLighttpdConfigPublished(string $path, string $config, int $owner = 0, int $group = 0): bool
{
    $inode = null;
    $held = pmssReadRegularFileContentsVerified($path, $owner, strlen($config) + 1, $inode);
    return $held === $config && is_array($inode) && ($inode['gid'] ?? null) === $group && (($inode['mode'] ?? 0) & 07777) === 0644;
}

/**
 * Render and install one account's lighttpd configuration.
 * $keepIdentical leaves ~/.lighttpd.conf alone when it already holds the rendered bytes (ADR 0407): the watchdog's
 * route retry renders again while a route stays unresolved, and an identical publish would restart lighttpd for nothing.
 */
function pmssUserConfigLighttpdConfigureUser(
    string $thisUser,
    string $portsDirectory,
    $template,
    bool $deflateEnabled,
    array $policyDefaults,
    bool $keepIdentical = false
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

    // Every account keeps a port marker and a root reservation for these clients; the routes use them below.
    $proxyPorts = pmssLighttpdProxyPortsEnsure([
        'rclone' => $homeDir.'/.rclonePort',
        'qbittorrent' => $homeDir.'/.qbittorrentPort',
    ]);
    // Settle the Deluge web config first (base path, empty session list): its route reads the port from it.
    if ($directoriesReady) {
        pmssLighttpdDelugeWebPortFromConfig($thisUser, $homeDir.'/.config/deluge/web.conf');
    }
    // A route exists only while the account's own listener holds its port (a running labelled Docker client
    // owns the panel route until it stops); the same decision keeps the watchdog's convergence in step.
    $targets = pmssLighttpdProxyTargets($thisUser, $homeDir);
    $rclonePort = is_int($targets['rclone']) ? $targets['rclone'] : $proxyPorts['rclone'];
    $qbittorrentPort = is_int($targets['qbittorrent']) ? $targets['qbittorrent'] : $proxyPorts['qbittorrent'];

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

        // PMSS-managed proxy fragments under ~/.lighttpd/custom.d/, so nginx stays a lightweight reverse proxy.
        // A route without a target loses its fragment; the legacy private Invidious route needs a pinned port.
        foreach ($targets as $route => $target) {
            pmssLighttpdProxyRouteApply($thisUser, $route, $target, $customDir);
        }
    }

    $props = pmssReadUserSlicePropertiesByUsername(
        $thisUser,
        ['MemoryHigh', 'MemoryMax', 'CPUQuotaPerSecUSec', 'CPUQuotaPeriodUSec', 'CPUQuota']
    );
    $userConfig = pmssLighttpdUserConfigLoad($thisUser);
    $resources = pmssLighttpdResourcePlan($props, $policyDefaults, $userConfig);
    $panelSessionLoginEnabled = pmssUserPanelSessionLoginEnabledFromPayload($userConfig);
    $panelSessionGateReady = true;
    if ($directoriesReady && $panelSessionLoginEnabled && !pmssLighttpdPanelSessionGateDeploy($thisUser, $homeDir)) {
        $panelSessionGateReady = false;
        fwrite(STDERR, "[user:{$thisUser}] panelSessionLogin enabled but Lua gate deployment failed; using Basic-only config\n");
    }
    $panelSessionLogin = pmssLighttpdPanelSessionLoginOptions($thisUser, $homeDir, $panelSessionLoginEnabled);
    $pikkumiesSocket = pmssLighttpdPikkumiesSocketPrepare($thisUser, $homeDir, $directoriesReady);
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
        $targets['transmission'] !== null ? false : null,
        $pikkumiesSocket
    );
    // Managed authoritative config (ADR-0032): root-owned + world-readable (0644) so the
    // per-user lighttpd can read it but the user cannot edit it (edits belong in
    // ~/.lighttpd/custom.d/). Only root-context callers (addUser, checkLighttpdInstances
    // cron, userConfigLighttpd) write this — the user-context port-ensure paths write the
    // client configs (qBittorrent.conf/deluge web.conf), never this file.
    if (!($keepIdentical && pmssLighttpdConfigPublished($homeDir.'/.lighttpd.conf', $thisUserConfig))
        && !pmssWriteUserFile($homeDir.'/.lighttpd.conf', $thisUserConfig, 'root', 0644)) {
        fwrite(STDERR, "[user:{$thisUser}] Failed to write .lighttpd.conf; skipping user\n");
        return false;
    }

    // php.ini needs only a real ~/.lighttpd of the account: a refused unrelated path (www/public)
    // must not skip its managed hardening. The sync writes as the account through its own checks.
    $phpIniFailure = '';
    $phpIniSynced = pmssLighttpdAccountDirReady($homeDir)
        && pmssLighttpdSyncPhpIni($homeDir.'/.lighttpd/php.ini', $thisUser, $resources['memoryLimit'], $phpIniFailure);

    // Leave refused paths untouched and keep this account eligible for retry.
    if (!$directoriesReady || !$panelSessionGateReady) {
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
