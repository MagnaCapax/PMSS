<?php
/**
 * Detect consumer applications running as root and kill only known install paths.
 *
 * The structural defence is scripts/lib/update/arrRootExecutionBlock.php, which makes a root
 * launch abort before it binds. This is the backstop for the cases that defence cannot reach: an
 * instance started before the block existed, or one started with an explicit data directory
 * somewhere else. A root-owned process executing a managed consumer install is never
 * legitimate; scripts/lib/update/apps/arr.php installs the ARR subset and must never run it.
 *
 * Selection is exe-path + (real uid 0 or the app's default listener), deliberately NOT a
 * cmdline/pkill match: customers run their OWN *ARR from /home/<user>/.bin/<App> via dotnet, so a
 * cmdline match would kill paying customers' media stacks. The install path is the first axis;
 * uid or socket ownership is the second. Neither can match this scanner: it runs as PHP and its
 * own command line does not contain an install path.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/runtime.php';

require_once __DIR__.'/arrRootGuard/catalog.php';
require_once __DIR__.'/arrRootGuard/proc.php';

/**
 * List root-owned known consumer processes and unknown non-standard executables.
 *
 * A process that exits mid-scan simply drops out: every read is failure-tolerant.
 */
function pmssRootGuardScan(
    string $procRoot = '/proc',
    string $installRoot = '/opt',
    string $procNetRoot = '/proc/net'
): array
{
    $prefixes = pmssRootGuardInstallPrefixes($installRoot);
    $socketInodes = pmssRootGuardListeningSocketInodes($procNetRoot);
    $found = array();

    foreach ((array) glob($procRoot.'/[0-9]*', GLOB_ONLYDIR) as $procDir) {
        $exe = @readlink($procDir.'/exe');
        if (!is_string($exe) || $exe === '') {
            continue;
        }
        $uid = pmssRootGuardProcessUid($procDir);
        if ($uid === null) {
            continue;
        }

        $app = pmssRootGuardAppForExe($exe, $prefixes);
        $uidMatch = $uid === 0;
        $defaultPort = $app !== null ? (PMSS_ROOT_GUARD_ARR_DEFAULT_PORTS[$app] ?? null) : null;
        $portMatch = $app !== null && $defaultPort !== null
            && pmssRootGuardProcessHasListeningPort($procDir, $defaultPort, $socketInodes);

        if ($app === null && (!$uidMatch || pmssRootGuardExeIsStandardPath($exe))) {
            continue;
        }
        if ($app !== null && !$uidMatch && !$portMatch) {
            continue;
        }

        $found[(int) basename($procDir)] = array(
            'app' => $app,
            'uid' => $uid,
            'exe' => $exe,
            'action' => $app === null ? 'alert' : 'kill',
            'predicate' => implode(',', array_filter([$uidMatch ? 'uid0' : '', $portMatch ? 'default_port' : ''])),
        );
    }

    return $found;
}

/**
 * Signal one process, preferring its process group.
 *
 * Group signalling matters because these applications daemonize: killing only the direct pid can
 * leave helper children behind (ADR 0035). The gate is that the pid actually LEADS its group --
 * otherwise a negative pid would signal a group we do not own.
 */
function pmssRootGuardSignal(int $pid, int $signal): bool
{
    if (function_exists('posix_getpgid') && @posix_getpgid($pid) === $pid) {
        return (bool) @posix_kill(-$pid, $signal);
    }

    return (bool) @posix_kill($pid, $signal);
}

/** Alert on every finding and kill only applications with a known install path. */
function pmssRootGuardAuditAndKill(
    callable $log,
    string $procRoot = '/proc',
    string $installRoot = '/opt',
    ?callable $signal = null,
    string $procNetRoot = '/proc/net'
): int {
    $findings = pmssRootGuardScan($procRoot, $installRoot, $procNetRoot);
    foreach ($findings as $pid => $process) {
        if (($process['action'] ?? '') !== 'kill') {
            $log('###PMSS_ROOT_GUARD_ALERT action=observed_unknown_root_process pid='.$pid.' uid='.$process['uid'].' exe='.$process['exe'].' predicate='.$process['predicate']);
            continue;
        }

        $signalled = (bool) ($signal ?? 'pmssRootGuardSignal')($pid, defined('SIGKILL') ? SIGKILL : 9);
        $action = $signalled ? 'killed' : 'kill_failed';
        $log('###PMSS_ROOT_GUARD_ALERT action='.$action.' pid='.$pid.' uid='.$process['uid'].' app='.$process['app'].' exe='.$process['exe'].' predicate='.$process['predicate']);
    }

    return count($findings);
}
