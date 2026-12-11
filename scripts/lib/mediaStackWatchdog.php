<?php
/**
 * Media-stack runtime observation and per-account status publication.
 *
 * The cron consumer runs as root, while the panel only reads the published
 * customer-visible artifact. Observation never restarts a failing app: repeated
 * failures must remain visible instead of becoming a quiet restart loop. The one
 * exception is a single relaunch on the first pass of each boot (ADR 0302, see
 * mediaStackBootRelaunch.php), which a crashing app cannot repeat in the same boot.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/runtime.php';
pmssRequireRelativeFiles(__DIR__, ['lighttpd/userFileWrite.php', 'user/identity.php', 'user/log.php', 'mediaStackBootRelaunch.php']);

pmssConstantDefaultsDefine(['PMSS_MEDIA_STACK_WATCHDOG_FAILURE_CYCLES' => 3]);

/** @return array<string,array{label:string,config:string,binary:string}> */
function pmssMediaStackWatchdogAppDefinitions(): array
{
    return array(
        'sonarr' => array('label' => 'Sonarr', 'config' => '.config/sonarr', 'binary' => '.bin/Sonarr/Sonarr.dll'),
        'radarr' => array('label' => 'Radarr', 'config' => '.config/radarr', 'binary' => '.bin/Radarr/Radarr.dll'),
        'prowlarr' => array('label' => 'Prowlarr', 'config' => '.config/prowlarr', 'binary' => '.bin/Prowlarr/Prowlarr.dll'),
        'sabnzbd' => array('label' => 'SABnzbd', 'config' => '.config/sabnzbd', 'binary' => '.bin/sabnzbd/sabnzbd/SABnzbd.py'),
        'cloudplow' => array('label' => 'Cloudplow', 'config' => '.config/cloudplow', 'binary' => '.bin/cloudplow/cloudplow/cloudplow.py'),
        'jellyfin' => array('label' => 'Jellyfin', 'config' => '.config/jellyfin', 'binary' => '.bin/jellyfin/jellyfin.dll'),
        'autobrr' => array('label' => 'Autobrr', 'config' => '.config/autobrr', 'binary' => '.bin/autobrr/autobrr'),
    );
}

/** Return the managed app sessions present in an account's media-stack files. */
function pmssMediaStackWatchdogExpectedApps(string $home): array
{
    $apps = array();
    foreach (pmssMediaStackWatchdogAppDefinitions() as $app => $definition) {
        if (is_dir($home.'/'.$definition['config']) || is_file($home.'/'.$definition['binary'])) {
            $apps[$app] = $definition;
        }
    }

    return $apps;
}

/** Resolve the published status path without following an unsafe home target. */
function pmssMediaStackWatchdogStatusPath(string $home): string
{
    $path = rtrim($home, '/').'/.media-stack-status.json';
    return is_dir($home) && !is_link($home) && pmssPathTargetIsSafe($path, false, true) ? $path : '';
}

/** Reject same-named customer sessions that were not launched as this app. */
function pmssMediaStackWatchdogPaneOwned(string $app, string $output): bool
{
    $definition = pmssMediaStackWatchdogAppDefinitions()[$app] ?? null;
    if ($definition === null) return false;
    $command = rtrim($output, "\r\n");
    $path = '/'.dirname($definition['binary']);
    return $command !== '' && strpos($command, "\n") === false
        && strpos($command, $path) !== false && strpos($command, basename($definition['binary'])) !== false;
}

/** Probe a user's tmux server without changing its sessions. */
function pmssMediaStackWatchdogSessionRunning(string $username, string $app, ?callable $probe = null): bool
{
    if (!pmssValidateUsername($username) || !isset(pmssMediaStackWatchdogAppDefinitions()[$app])) {
        return false;
    }
    if ($probe !== null) {
        return (bool) $probe($username, $app);
    }

    $query = 'tmux list-panes -s -t '.escapeshellarg('='.$app).' -F '.escapeshellarg('#{pane_start_command}');
    $result = pmssCommandCapture(pmssBuildUserShellCommand($username, $query), 10);
    return $result['rc'] === 0 && pmssMediaStackWatchdogPaneOwned($app, (string) $result['stdout']);
}

/** Build one observation snapshot from the current and previous probes. */
function pmssMediaStackWatchdogSnapshot(string $username, array $apps, array $previous = array(), ?callable $probe = null, string $home = '', bool $suspended = false): array
{
    $states = array();
    $previousApps = is_array($previous['apps'] ?? null) ? $previous['apps'] : array();

    foreach ($apps as $app => $definition) {
        if ($suspended) {
            $states[$app] = array('label' => $definition['label'], 'state' => 'off', 'consecutiveFailures' => 0);
            continue;
        }
        // is_link first: root must not follow a tenant-planted link (as in restart.php).
        $disableMarker = $home.'/.'.$app.'Disable';
        if ($home !== '' && (is_link($disableMarker) || is_file($disableMarker))) {
            $states[$app] = array('label' => $definition['label'], 'state' => 'off', 'consecutiveFailures' => 0);
            continue;
        }
        $running = pmssMediaStackWatchdogSessionRunning($username, $app, $probe);
        $oldFailures = (int) ($previousApps[$app]['consecutiveFailures'] ?? 0);
        $failures = $running ? 0 : max(0, $oldFailures) + 1;
        $state = $running ? 'running' : ($failures >= PMSS_MEDIA_STACK_WATCHDOG_FAILURE_CYCLES ? 'failed' : 'stopped');
        $states[$app] = array(
            'label' => $definition['label'],
            'state' => $state,
            'consecutiveFailures' => $failures,
        );
    }

    // Derive the overall result from the same app states published to the panel.
    $appStates = array_column($states, 'state');
    return array(
        'timestamp' => date('c'),
        'username' => $username,
        'state' => in_array('failed', $appStates, true) ? 'failed' : (in_array('stopped', $appStates, true) ? 'degraded' : 'healthy'),
        'suspended' => $suspended,
        'failureThreshold' => PMSS_MEDIA_STACK_WATCHDOG_FAILURE_CYCLES,
        'restartPolicy' => 'observe-only',
        'apps' => $states,
    );
}

/** Atomically publish a customer-readable status artifact. */
function pmssMediaStackWatchdogStatusWrite(string $home, string $path, array $status): bool
{
    return pmssUserStatusPathIsSafe($home, $path) && pmssAtomicJsonFileWrite($path, $status, 0644);
}

/** Log state transitions to both the host cron stream and the per-user log. */
function pmssMediaStackWatchdogLogTransition(string $username, string $app, string $state, int $failures): void
{
    $message = 'Media stack watchdog: '.$username.' '.$app.' state='.$state.' consecutive_failures='.$failures;
    pmssUserWatchdogLogTransition($username, $message, array('event' => 'media_stack_watchdog', 'user' => $username, 'app' => $app, 'state' => $state, 'consecutive_failures' => $failures));
}

/**
 * Tell whether an account carries a media-stack install marker.
 *
 * Jellyfin's network.xml marks an install that has Jellyfin. An install that skipped Jellyfin
 * (no usable FFmpeg 4.4+) never gets it, yet the installer always writes its alias block into
 * ~/.bashrc.custom, so that block marks those. The alias file is account-editable and read as
 * root: it must be a single regular file (no symlink), is read bounded, and only the block's
 * title is looked for. A forged marker can only make the watchdog observe the account's own apps.
 */
function pmssMediaStackWatchdogAccountInstalled(string $home): bool
{
    if (is_file($home.'/.config/jellyfin/config/network.xml')) {
        return true;
    }
    $aliases = pmssReadRegularFileContentsVerified($home.'/.bashrc.custom', null, 1048576);

    return $aliases !== null && strpos($aliases, 'PMSS Media stack aliases') !== false;
}

/**
 * Observe one installed account and publish its current app states.
 *
 * $boot is the injectable boot context (bootId, uptime, now, launcher); null reads the host's.
 */
function pmssMediaStackWatchdogRunUser(string $username, string $homeRoot = '/home', ?callable $probe = null, ?array $boot = null): ?array
{
    if (!pmssValidateUsername($username)) {
        return null;
    }
    $home = rtrim($homeRoot, '/').'/'.$username;
    if (!is_dir($home) || !pmssMediaStackWatchdogAccountInstalled($home)) {
        return null;
    }
    $apps = pmssMediaStackWatchdogExpectedApps($home);
    $path = pmssMediaStackWatchdogStatusPath($home);
    if ($apps === array() || $path === '') {
        return null;
    }

    $previous = pmssJsonFileReadAssoc($path, true) ?? array();
    // Suspension renames www to www-disabled (scripts/suspend.php, reversed
    // by scripts/unsuspend.php and validated in user/lifecycleWebRoot.php),
    // so the marker is a real directory. It sits in the account's home and
    // this check runs as root: is_link first, so a tenant-planted link is
    // never followed, and only the directory the suspend path leaves counts.
    // A suspended account's su probes are refused, so its apps are observed
    // as off without probing; the relaunch plan below still latches its
    // suspended skip for the boot (#1376). An account locked without the
    // rename carries no marker and is probed as before, the same assumption
    // cron/checkGui.php makes.
    $marker = $home.'/www-disabled';
    $suspended = !is_link($marker) && is_dir($marker);
    $status = pmssMediaStackWatchdogSnapshot($username, $apps, $previous, $probe, $home, $suspended);
    // Latch first: the relaunch record is published with the snapshot, and only a successful write may launch.
    $boot = $boot ?? pmssMediaStackBootRelaunchContext();
    $plan = pmssMediaStackBootRelaunchPlan($username, $homeRoot, $previous, $apps, $boot);
    if ($plan['record'] !== null) {
        $status['relaunch'] = $plan['record'];
    }
    if (!pmssMediaStackWatchdogStatusWrite($home, $path, $status)) {
        echo pmssLogFormatTimestampedLine('Media stack watchdog: unable to publish status for '.$username, 'Y-m-d H:i:s', ' ');
        return $status;
    }

    $previousApps = is_array($previous['apps'] ?? null) ? $previous['apps'] : array();
    foreach ($status['apps'] as $app => $appStatus) {
        $state = (string) $appStatus['state'];
        $oldState = (string) ($previousApps[$app]['state'] ?? '');
        if ($state !== $oldState && $state !== 'off' && ($state !== 'running' || $oldState !== '')) {
            pmssMediaStackWatchdogLogTransition($username, $app, $state, (int) $appStatus['consecutiveFailures']);
        }
    }
    pmssMediaStackBootRelaunchRun($username, $plan, $boot['launcher']);

    return $status;
}
