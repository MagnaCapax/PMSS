<?php
/**
 * CLI orchestration for the operator-facing storage health report.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../cli/optionParser.php';
require_once __DIR__.'/../lighttpd/userFileWrite.php';
require_once __DIR__.'/../storageHealth.php';
require_once __DIR__.'/reportTable.php';
require_once __DIR__.'/reportModel.php';

/** Keep the customer-readable performance notice synchronized with report state. */
function pmssStorageHealthReportSyncUserNotice(string $noticePath, ?array $perfStatus, string $latestTs): void
{
    $noticePayload = $perfStatus === null ? null : [
        'timestamp' => $latestTs !== '' ? $latestTs : date('c'),
        'status' => $perfStatus['status'],
        'reason' => $perfStatus['reason'],
        'array' => $perfStatus['array'],
    ];
    if (!pmssUserFilePathIsSafe($noticePath)) {
        return;
    }
    if ($noticePayload === null && is_file($noticePath)) {
        if (pmssManagedAccountHomePath($noticePath)) {
            $context = pmssRootStageContext($noticePath);
            if ($context !== null) {
                pmssAccountPathRun($context[2], $context[1], [$context[1].'/.pmss-notice-check'],
                    'test ! -L '.escapeshellarg($noticePath).' && rm -f -- '.escapeshellarg($noticePath));
            }
        } else {
            @unlink($noticePath);
        }
        return;
    }
    $json = $noticePayload === null ? '' : pmssJsonEncodeSafe($noticePayload, JSON_UNESCAPED_SLASHES);
    $noticeDir = dirname($noticePath);
    if (is_string($json) && $json !== '' && ($noticeDir === '' || pmssEnsureSafeDir($noticeDir, 0755))) {
        pmssAtomicWriteFile($noticePath, $json.PHP_EOL, 0644);
    }
}

function pmssStorageHealthReportMain(array $argv): int
{
    $defaultNoticePath = getenv('PMSS_STORAGE_USER_NOTICE') ?: '/etc/seedbox/config/storagePerformanceNotice.json';
    $usage = "\nStorage health report\n".pmssCliHelpUsageOptions('storageHealth.php [--json <path>] [--raw] [--only-problems] [--device <kname|/dev/...>] [--user-notice[=<path>]]', [
        ['--json <path>', 'JSON Lines input (default /var/log/pmss/storage-health.jsonl).'],
        ['--raw', 'Print the latest JSON entries (per device) and exit.'],
        ['--only-problems', 'Show only warn/fail entries.'],
        ['--device <id>', 'Filter to one device (kname like sda, or path like /dev/sda).'],
        ['--user-notice[=<path>]', 'Write/clear a user-facing performance notice when perf is limited.'],
        ['--help', 'Show this help.'],
    ], 28);

    if (($parsed = pmssParseCliTokensOrHelp($argv, $usage)) === null) return 0;

    $jsonPath = pmssCliOptionString($parsed, 'json', null, '/var/log/pmss/storage-health.jsonl');
    // Reject corrupt path bytes before probing, retaining the missing-snapshot result.
    if (pmssFilesystemPathHasNulByte($jsonPath) || !is_file($jsonPath)) {
        return pmssCliReturnWithStderr("No snapshot file found at {$jsonPath}\n");
    }

    $report = pmssStorageHealthReportModelBuild(pmssStorageHealthReadLastEntries($jsonPath),
        pmssCliOptionString($parsed, 'device', null, null), pmssCliOptionPresent($parsed, 'only-problems'));
    ['smart' => $disks, 'raid' => $raid, 'fs' => $fs] = $report['groups'];
    $latestTs = $report['timestamp'];
    $perfStatus = pmssStorageHealthPerformanceStatus($raid);

    if (pmssCliOptionPresent($parsed, 'user-notice')) {
        $noticePath = pmssCliOptionString($parsed, 'user-notice', null, $defaultNoticePath) ?? $defaultNoticePath;
        pmssStorageHealthReportSyncUserNotice($noticePath, $perfStatus, $latestTs);
    }
    if (pmssCliOptionPresent($parsed, 'raw')) {
        foreach (array_merge($disks, $raid, $fs) as $entry) {
            if (pmssJsonEmitPayload($entry, 'Failed to encode storage health JSON line.', JSON_UNESCAPED_SLASHES) !== 0) return 1;
        }
        return 0;
    }
    if (empty($disks) && empty($raid) && empty($fs)) {
        echo "No storage health entries found in {$jsonPath}\n";
        return 1;
    }

    echo $perfStatus !== null
        ? pmssStorageHealthColor('warn', 'Performance Limited').": {$perfStatus['reason']}\n\n"
        : "Performance status: OK\n\n";
    pmssStorageHealthPrintTable($disks, $raid, $latestTs !== '' ? $latestTs : 'unknown', $jsonPath, $fs);
    return 0;
}
