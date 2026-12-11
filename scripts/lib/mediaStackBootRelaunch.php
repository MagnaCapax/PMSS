<?php
/**
 * One relaunch per boot for the media-stack watchdog (ADR 0302).
 *
 * The watchdog stays observe-only for crash loops: this helper only decides, from
 * the previously published snapshot, whether the first pass of a new boot should
 * bring back the apps the restart took down, and builds the detached tenant launch.
 * The decision record rides in the published snapshot (`relaunch`), so it needs no
 * extra state file and a failed snapshot write blocks the launch (latch, then launch).
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/runtime.php';
pmssRequireRelativeFiles(__DIR__, ['user/watchdog.php']);
require_once __DIR__.'/rtorrent/processReadiness.php';

// Same window as the rTorrent post-boot stagger.
pmssConstantDefaultsDefine(['PMSS_MEDIA_STACK_RELAUNCH_MAX_DELAY' => 300]);

/** Read the kernel boot ID; invalid paths or corrupt bytes retain the empty fallback. */
function pmssMediaStackBootIdRead(string $path = '/proc/sys/kernel/random/boot_id'): string
{
    $raw = $path === '' || pmssFilesystemPathHasNulByte($path) ? false : @file_get_contents($path);
    $id = is_string($raw) && strpos($raw, "\0") === false ? trim($raw) : '';
    return preg_match('/^[0-9a-f-]{8,64}$/D', $id) === 1 ? $id : '';
}

/** Read finite seconds since boot; invalid paths or corrupt bytes retain the zero fallback. */
function pmssMediaStackBootUptimeRead(string $path = '/proc/uptime'): float
{
    $raw = $path === '' || pmssFilesystemPathHasNulByte($path) ? false : @file_get_contents($path);
    $first = is_string($raw) && strpos($raw, "\0") === false ? explode(' ', trim($raw))[0] : '';
    return is_numeric($first) && is_finite((float) $first) && (float) $first > 0 ? (float) $first : 0.0;
}

/** Production context: boot ID, uptime, clock and the launcher that runs a root command. */
function pmssMediaStackBootRelaunchContext(): array
{
    return array(
        'bootId' => pmssMediaStackBootIdRead(),
        'uptime' => pmssMediaStackBootUptimeRead(),
        'now' => time(),
        // Output is passed through and never captured, so no pipe can be inherited by a daemon.
        'launcher' => static function (string $command): void {
            passthru($command);
        },
    );
}

require_once __DIR__.'/mediaStackBootPlan.php';

/**
 * The tenant-side command: returns at once, runs only an installer copy that has the start-stopped mode.
 *
 * The redirect sits on the whole backgrounded group, not on the installer alone: the group's
 * subshell would otherwise keep the caller's stdout pipe open and passthru() would wait for it.
 */
function pmssMediaStackBootRelaunchInnerCommand(array $apps): string
{
    $ids = implode(',', array_values(array_intersect(array_keys(pmssMediaStackWatchdogAppDefinitions()), $apps)));
    return 'cd ~; { grep -q -- '.escapeshellarg('--start-stopped)').' install-media-stack.sh && PMSS_MEDIA_STACK_START_APPS='
        .escapeshellarg($ids).' nohup /bin/bash install-media-stack.sh --start-stopped; } >/dev/null 2>&1 </dev/null &';
}

/** Root command: close the cron lock descriptors, then start the tenant command in user-UID.slice (non-login). */
function pmssMediaStackBootRelaunchCommand(string $username, array $apps): string
{
    return pmssLockChildClosePrefix().pmssBuildUserServiceShellCommand($username, pmssMediaStackBootRelaunchInnerCommand($apps));
}

/** Log and perform the relaunch the plan asks for; the caller has already published the latch. */
function pmssMediaStackBootRelaunchRun(string $username, array $plan, callable $launcher): void
{
    if ($plan['action'] === 'none') return;
    $apps = implode(',', $plan['apps']);
    $launch = $plan['action'] === 'launch';
    $message = 'Media stack watchdog: '.$username.' boot relaunch '.($launch ? 'apps=' : 'skipped (suspended or moved) apps=').$apps;
    pmssUserWatchdogLogTransition($username, $message, array('event' => 'media_stack_boot_relaunch', 'user' => $username, 'apps' => $apps, 'launched' => $launch));
    if ($launch) {
        $launcher(pmssMediaStackBootRelaunchCommand($username, $plan['apps']));
    }
}
