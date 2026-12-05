<?php
/** FireQOS policy publication, activation and failed-policy retirement. @license GPL-3.0-only */
require_once dirname(__DIR__).'/lighttpd/userFileWrite.php';

/** Publish before starting FireQOS; a failed activation must not appear converged. */
function networkApplyFireqos(string $config): bool
{
    $configPath = pmssResolvePathFromEnv('PMSS_FIREQOS_CONFIG_PATH', '/etc/seedbox/config/fireqos.conf');
    $logPath = pmssResolvePathFromEnv('PMSS_FIREQOS_LOG_PATH', '/var/log/pmss/fireqos.log');

    // Ensure the rendered policy is on disk before attempting a restart.
    if (!pmssDirEnsureExists(dirname($configPath), 0755) || !pmssDirEnsureExists(dirname($logPath), 0700)
        || !pmssAtomicWriteFile($configPath, $config, 0644)) {
        return false;
    }

    if (pmssCommandPath('fireqos') === '') {
        logMessage('[WARN] fireqos binary not found; shaping policy rendered but NOT applied');
        return false;
    }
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
