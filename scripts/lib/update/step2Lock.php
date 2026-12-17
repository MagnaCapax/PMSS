<?php
/** Define phase-2 lock defaults and bounded acquisition. @license GPL-3.0-only */

pmssConstantDefaultsDefine([
    'PMSS_UPDATE_LOCK_FILE' => '/var/lib/pmss/update.lock',
    'PMSS_UPDATE_LOCK_ENV' => 'PMSS_UPDATE_LOCK_HELD',
    'PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS' => 30,
    'PMSS_UPDATE_LOCK_RETRY_SECONDS' => 2,
]);

/**
 * Acquire the global phase-2 lock without allowing stale inherited FDs to hang.
 */
function pmssUpdateStep2AcquireUpdateLock(): void
{
    if (getenv(PMSS_UPDATE_LOCK_ENV) === '1') {
        return;
    }

    pmssLogJson(['event' => 'update_lock_wait', 'path' => PMSS_UPDATE_LOCK_FILE, 'max_wait_seconds' => PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS]);
    $deadline = microtime(true) + PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS;
    $attempt = 0;

    while (true) {
        $busy = false;
        $fh = pmssLockFileAcquire(PMSS_UPDATE_LOCK_FILE, true, 'c', true, true, $busy);
        if ($fh !== false) {
            $GLOBALS['PMSS_UPDATE_LOCK_HANDLE'] = $fh;
            putenv(PMSS_UPDATE_LOCK_ENV.'=1');
            pmssLockHandleExportChildCloseFds($fh);
            pmssLogJson(['event' => 'update_lock_acquired', 'path' => PMSS_UPDATE_LOCK_FILE]);
            return;
        }

        if (!$busy) {
            logmsg('Unable to open update lock file: '.PMSS_UPDATE_LOCK_FILE);
            exit(1);
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            logmsg('[WARN] update-step2 lock busy after '.PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS.'s; skipping standalone phase-2 run');
            pmssLogJson([
                'event' => 'update_lock_busy_skip',
                'path' => PMSS_UPDATE_LOCK_FILE,
                'wait_seconds' => PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS,
            ]);
            exit(0);
        }

        $attempt++;
        $sleepSeconds = min(PMSS_UPDATE_LOCK_RETRY_SECONDS, max(1, (int) ceil($remaining)));
        pmssLogJson([
            'event' => 'update_lock_busy',
            'path' => PMSS_UPDATE_LOCK_FILE,
            'attempt' => $attempt,
            'retry_seconds' => $sleepSeconds,
        ]);
        sleep($sleepSeconds);
    }
}
