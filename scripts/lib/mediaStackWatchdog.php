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

require_once __DIR__.'/mediaStackWatchdogObserve.php';

/** Resolve the published status path without following an unsafe home target. */
function pmssMediaStackWatchdogStatusPath(string $home): string
{
    // Missing or corrupt homes cannot authorize a status destination or filesystem probes.
    if ($home === '' || pmssFilesystemPathHasNulByte($home)) return '';
    $path = rtrim($home, '/').'/.media-stack-status.json';
    return is_dir($home) === true && is_link($home) === false && pmssPathTargetIsSafe($path, false, true) ? $path : '';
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
    // Validate before suffixes can turn an empty home into a root-level marker path.
    if ($home === '' || pmssFilesystemPathHasNulByte($home)) return false;
    if (is_file($home.'/.config/jellyfin/config/network.xml') === true) {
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
    // Keep malformed roots on the existing unavailable-account path before building a home.
    if ($homeRoot === '' || pmssFilesystemPathHasNulByte($homeRoot)) return null;
    $home = rtrim($homeRoot, '/').'/'.$username;
    if (is_dir($home) !== true || !pmssMediaStackWatchdogAccountInstalled($home)) {
        return null;
    }
    $apps = pmssMediaStackWatchdogExpectedApps($home);
    $path = pmssMediaStackWatchdogStatusPath($home);
    if ($apps === array() || $path === '') {
        return null;
    }

    $previous = pmssJsonFileReadAssoc($path, true) ?? array();
    // Parked accounts (suspended, no web root, moved; ADR 0131) are never probed: suspension kills their processes
    // and expires the account, so each su only logged a FAILED SU (#1376). Their apps read as not running, as before.
    if (pmssUserServicesParked($username, $homeRoot)) {
        $probe = static function (): bool {
            return false;
        };
    }
    $status = pmssMediaStackWatchdogSnapshot($username, $apps, $previous, $probe, $home);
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
