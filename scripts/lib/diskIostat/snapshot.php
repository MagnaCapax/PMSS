<?php
/** Guarded iostat snapshot and history publication. @license GPL-3.0-only */
require_once dirname(__DIR__).'/runtime.php';

const PMSS_DISK_IOSTAT_HISTORY_LOG = '/var/log/pmss/iostat-history.log';
const PMSS_DISK_IOSTAT_HISTORY_RAW_LOG = '/var/log/pmss/iostat-history-raw.log';

/** Persist the runtime snapshot and append audit files in order.
 * @param array<string, int|string> $iostat
 */
function pmssDiskIostatWriteSnapshotFiles(
    string $iostatLogFile,
    array $iostat,
    string $iostatRaw,
    string $historyLogFile = PMSS_DISK_IOSTAT_HISTORY_LOG,
    string $historyRawLogFile = PMSS_DISK_IOSTAT_HISTORY_RAW_LOG
): bool
{
    $serialized = serialize($iostat);
    $historyPrefix = date('Y-m-d H:i:s').' || ';
    $writes = [
        [$iostatLogFile, $serialized, 0],
        [$historyLogFile, $historyPrefix.$serialized."\n", FILE_APPEND],
        [$historyRawLogFile, $historyPrefix.$iostatRaw."\n---\n", FILE_APPEND],
    ];

    // Reject redirected destinations before publishing any of the three files.
    foreach ($writes as $write) {
        if (!pmssPathTargetIsSafe($write[0], false, true)) {
            fwrite(STDERR, "Unable to write iostat snapshot file: invalid path\n");
            return false;
        }
    }
    foreach ($writes as $write) {
        if (!pmssFileWriteComplete($write[0], $write[1], $write[2])) {
            fwrite(STDERR, 'Unable to write iostat snapshot file: '.$write[0]."\n");
            return false;
        }
    }
    return true;
}
