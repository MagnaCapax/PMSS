#!/usr/bin/env php
<?php
/**
 * Trim oversized or aged per-user lighttpd access logs in place (size cap and 30-day retention cap, ADR 0337).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/cli/optionParser.php';
require_once __DIR__.'/../lib/logger.php';
require_once __DIR__.'/../lib/user/selection.php';
require_once __DIR__.'/../lib/lighttpd/accessLog.php';

/**
 * Trim the access log of each listed account under $homeRoot; every outcome goes to $log as one message.
 *
 * @param string[] $users
 * @return int Number of logs trimmed.
 */
function pmssLighttpdAccessLogTrimRun(array $users, string $homeRoot, int $thresholdBytes, callable $log, bool $debug): int
{
    $trimmed = 0;
    foreach ($users as $thisUser) {
        $logPath = "{$homeRoot}/{$thisUser}/.lighttpd/access.log";
        $result = pmssLighttpdAccessLogTrimFile($logPath, $thresholdBytes);
        if (($result['status'] ?? '') === 'trimmed') {
            $trimmed++;
            $log(($result['reason'] ?? '') === 'age'
                ? "Trimmed aged lighttpd access log for {$thisUser} (oldest entry past the retention cap, {$result['sizeBefore']} bytes)"
                : "Trimmed oversized lighttpd access log for {$thisUser} ({$result['sizeBefore']} bytes)");
            continue;
        }
        if (($result['status'] ?? '') === 'error') {
            $log("WARN: Unable to trim lighttpd access log for {$thisUser}: {$result['reason']}");
            continue;
        }
        if ($debug && ($result['reason'] ?? '') === 'multiple_links') {
            $log("SKIP: refusing to truncate multiply-linked lighttpd access log for {$thisUser}");
        }
    }
    return $trimmed;
}

// Tests define this constant to load the function above without trimming the real homes.
if (!defined('PMSS_LIGHTTPD_ACCESS_LOG_TRIM_AS_LIBRARY')) {
    [$debug] = pmssCliArgvDebugSplit($argv ?? null);
    $logger = new Logger(__FILE__);
    $trimmed = pmssLighttpdAccessLogTrimRun(pmssManagedHomeUsersList(), '/home', PMSS_LIGHTTPD_ACCESS_LOG_THRESHOLD_BYTES, [$logger, 'msg'], $debug);

    if ($trimmed === 0 && $debug) {
        $logger->msg('No oversized per-user lighttpd access logs found.');
    }
}
