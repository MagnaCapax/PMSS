<?php
/** Media-stack app discovery, session observation and snapshot projection. @license GPL-3.0-only */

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
    // Missing or corrupt home paths cannot establish an account's installed apps.
    if ($home === '' || strpos($home, "\0") !== false) return array();
    return array_filter(pmssMediaStackWatchdogAppDefinitions(), static function (array $definition) use ($home): bool {
        // Only native success certifies installation; unknown evidence still permits the binary fallback.
        return is_dir($home.'/'.$definition['config']) === true || is_file($home.'/'.$definition['binary']) === true;
    });
}

/** Reject same-named customer sessions that were not launched as this app. */
function pmssMediaStackWatchdogPaneOwned(string $app, string $output): bool
{
    $definition = pmssMediaStackWatchdogAppDefinitions()[$app] ?? null;
    // A matching command fragment cannot certify a corrupt pane observation.
    if ($definition === null || strpos($output, "\0") !== false) return false;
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
    // Require successful capture and text evidence before interpreting a launch command.
    return is_array($result) && ($result['rc'] ?? null) === 0 && is_string($result['stdout'] ?? null)
        && pmssMediaStackWatchdogPaneOwned($app, $result['stdout']);
}

/** Build one observation snapshot from the current and previous probes. */
function pmssMediaStackWatchdogSnapshot(string $username, array $apps, array $previous = array(), ?callable $probe = null, string $home = ''): array
{
    $states = array();
    $previousApps = is_array($previous['apps'] ?? null) ? $previous['apps'] : array();

    foreach ($apps as $app => $definition) {
        $state = 'off';
        $failures = 0;
        if ($home === '' || !is_file($home.'/.'.$app.'Disable')) {
            $running = pmssMediaStackWatchdogSessionRunning($username, $app, $probe);
            $oldFailures = (int) ($previousApps[$app]['consecutiveFailures'] ?? 0);
            // A saved counter at the integer ceiling must not overflow into a float.
            $failures = $running ? 0 : min(PHP_INT_MAX - 1, max(0, $oldFailures)) + 1;
            $state = $running ? 'running' : ($failures >= PMSS_MEDIA_STACK_WATCHDOG_FAILURE_CYCLES ? 'failed' : 'stopped');
        }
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
        'failureThreshold' => PMSS_MEDIA_STACK_WATCHDOG_FAILURE_CYCLES,
        'restartPolicy' => 'observe-only',
        'apps' => $states,
    );
}
