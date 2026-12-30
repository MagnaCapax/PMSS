<?php
/**
 * Probe and recover the host systemd/logind control channel from root cron.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/rtorrent/sessionResetLoad.php';
require_once __DIR__.'/systemdControlChannelRecord.php';
require_once __DIR__.'/update/runtime/commands.php';

/** Return an empty reason only when both calls work; expose failing capture and elapsed seconds. */
function pmssSystemdControlChannelFailure(callable $capture, ?array &$evidence = null): string
{
    $evidence = null;
    // Keep both probes below the 25-second bus timeout: beyond it a slow bus returns an error, which repairs.
    $started = microtime(true);
    $version = $capture('systemctl show --property=Version', 15);
    $seconds = microtime(true) - $started;
    // Only native capture evidence may establish health; never invoke lookup or conversion hooks.
    if (!is_array($version) || ($version['rc'] ?? 1) !== 0 || !is_string($version['stdout'] ?? null)
        || strpos($version['stdout'], "\0") !== false || preg_match('/^Version=\S+/m', $version['stdout']) !== 1) {
        $evidence = ['capture' => $version, 'seconds' => $seconds];
        return 'systemctl_version';
    }

    $started = microtime(true);
    $sessions = $capture('loginctl list-sessions', 15);
    $seconds = microtime(true) - $started;
    // Session-list output is advisory; retain the exit-code-only success contract.
    if (is_array($sessions) && ($sessions['rc'] ?? 1) === 0) return '';
    $evidence = ['capture' => $sessions, 'seconds' => $seconds];
    return 'loginctl_sessions';
}

/**
 * Repair in dependency order, then verify through the same functional probes.
 * @param callable $starvation Return a nonempty verdict only when the host lacks CPU.
 */
function pmssSystemdControlChannelCheck(
    callable $capture, callable $step, callable $log, ?callable $record = null,
    $starvation = 'pmssCheckRtorrentSessionResetHostStarvation'
): int {
    $failure = pmssSystemdControlChannelFailure($capture, $evidence);
    if ($failure === '') {
        pmssSystemdControlChannelRecordUpdate($record, '', $log);
        return 0;
    }

    pmssSystemdControlChannelRecordUpdate($record, $failure, $log);
    // Malformed evidence still fails the probe and repairs; never invoke object lookup/conversion hooks.
    $result = $evidence['capture'];
    $rc = is_array($result) && is_int($result['rc'] ?? null) ? $result['rc'] : 'unknown';
    $deferred = in_array($rc, [124, 137], true) ? $starvation() : '';
    $stderr = is_array($result) && is_string($result['stderr'] ?? null) ? $result['stderr'] : '';
    $stderr = pmssLogControlCharactersReplace(explode("\n", str_replace("\r", "\n", substr($stderr, 0, 200)), 2)[0]);
    $log(sprintf('control channel failed: %s; rc=%s seconds=%.3f stderr=%s; %s',
        $failure, $rc, $evidence['seconds'], $stderr,
        $deferred !== '' ? 'repair deferred: '.$deferred : 'starting recovery'));
    if ($deferred !== '') return 1;
    foreach ([
        ['Reexecuting systemd control channel', 'systemctl daemon-reexec'],
        ['Restarting D-Bus control channel', 'systemctl restart dbus'],
        ['Restarting logind control channel', 'systemctl restart systemd-logind'],
    ] as $action) {
        // Keep a wedged manager from holding this root cron process indefinitely.
        if ($step($action[0], 'timeout --kill-after=5s 45s '.$action[1]) !== 0) {
            $log('control channel recovery failed: '.$action[1]);
            return 1;
        }
    }

    $failure = pmssSystemdControlChannelFailure($capture);
    if ($failure === '') pmssSystemdControlChannelRecordUpdate($record, '', $log);
    $log($failure === '' ? 'control channel recovered' : 'control channel still failed: '.$failure);
    return $failure === '' ? 0 : 1;
}
