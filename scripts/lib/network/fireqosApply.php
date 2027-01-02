<?php
/** FireQOS policy publication, activation and failed-policy retirement. @license GPL-3.0-only */
require_once dirname(__DIR__).'/lighttpd/userFileWrite.php';

/**
 * FireQOS keeps its own copy of the applied policy below its install prefix. The policy names accounts
 * (ADR 0118), so the folder is for root. FireQOS creates it with `mkdir -p`, which keeps the mode of an existing one.
 */
function networkFireqosStateDirRestrict(string $binary): void
{
    $known = ['/usr/local/sbin/fireqos' => '/usr/local/var/run/fireqos', '/usr/sbin/fireqos' => '/run/fireqos', '/sbin/fireqos' => '/run/fireqos'];
    $dir = pmssResolvePathFromEnv('PMSS_FIREQOS_STATE_DIR', $known[$binary] ?? '');
    // An unknown install location is reported, never skipped in silence.
    if ($dir === '' || !pmssEnsureSafeDir($dir, 0750)) {
        logMessage('[WARN] Unable to restrict the FireQOS state folder: '.($dir !== '' ? $dir : 'unknown for '.$binary));
    }
}

/** Publish before starting FireQOS; a failed activation must not appear converged. */
function networkApplyFireqos(string $config): bool
{
    $configPath = pmssResolvePathFromEnv('PMSS_FIREQOS_CONFIG_PATH', '/etc/seedbox/config/fireqos.conf');
    $logPath = pmssResolvePathFromEnv('PMSS_FIREQOS_LOG_PATH', '/var/log/pmss/fireqos.log');

    // Ensure the rendered policy is on disk before attempting a restart.
    if (!pmssDirEnsureExists(dirname($configPath), 0755) || !pmssDirEnsureExists(dirname($logPath), 0700)
        // The policy names every account, so only root reads it (ADR 0118).
        || !pmssAtomicWriteFile($configPath, $config, 0640)) {
        return false;
    }

    $binary = pmssCommandPath('fireqos');
    if ($binary === '') {
        logMessage('[WARN] fireqos binary not found; shaping policy rendered but NOT applied');
        return false;
    }
    networkFireqosStateDirRestrict($binary);
    $output = [];
    $rc = 1;
    exec('fireqos start '.escapeshellarg($configPath).' >> '.escapeshellarg($logPath).' 2>&1', $output, $rc);
    if ($rc !== 0) {
        @file_put_contents($logPath, pmssLogFormatTimestampedLine("fireqos start failed (rc={$rc})", 'c', ' '), FILE_APPEND);
        // The hourly converge reads this file as the applied state; keep a failed policy out of that path.
        if (!@rename($configPath, $configPath.'.failed')) {
            @unlink($configPath);
        }
        return false;
    }
    @unlink($configPath.'.failed');
    return true;
}
