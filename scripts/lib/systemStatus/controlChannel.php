<?php
/**
 * Report recorded control-channel failures without probing a wedged manager.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__).'/systemdControlChannelRecord.php';

/** Judge only stored evidence, using the status context's filesystem callbacks. */
function pmssSystemStatusControlChannelCheck(callable $isFile, callable $readFile): array
{
    $name = 'systemd control channel';
    $path = pmssSystemdControlChannelRecordPath();
    if (!$isFile($path)) return pmssStatus($name, 'OK', 'no failure record');
    $record = pmssSystemdControlChannelRecordDecode($readFile($path));
    if ($record === null) return pmssStatus($name, 'WARN', 'unreadable or invalid failure record: '.$path);
    return pmssStatus($name, 'ERR', sprintf(
        'consecutive_failures=%d reason=%s first_failed_at=%d last_failed_at=%d; see systemdControlChannelCheck.log',
        $record['consecutive_failures'], $record['reason'], $record['first_failed_at'], $record['last_failed_at']
    ));
}
