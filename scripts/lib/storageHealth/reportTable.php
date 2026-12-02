<?php
/** TTY storage report layout and ordered section rendering. @license GPL-3.0-only */

const PMSS_STORAGE_HEALTH_SEVERITY_DISPLAY = ['ok' => ['color' => '32', 'mark' => 'OK', 'rank' => 2], 'warn' => ['color' => '33', 'mark' => '!!', 'rank' => 1], 'fail' => ['color' => '31', 'mark' => 'XX', 'rank' => 0]];

require_once dirname(__DIR__).'/cli/helpText.php';
require_once __DIR__.'/reportRows.php';

/** Apply severity coloring only for interactive terminals. */
function pmssStorageHealthColor(string $severity, string $text): string
{
    return pmssCliAnsiStyle($text, PMSS_STORAGE_HEALTH_SEVERITY_DISPLAY[$severity]['color'] ?? '0', pmssStreamIsTty(STDOUT));
}

/** @param array<int, array<string, mixed>> $disks @param array<int, array<string, mixed>> $raid @param array<int, array<string, mixed>> $fs */
function pmssStorageHealthPrintTable(array $disks, array $raid, string $timestamp, string $jsonPath, array $fs = []): void
{
    $header = "Storage health (latest snapshot {$timestamp})";
    echo $header.PHP_EOL;
    echo str_repeat('=', strlen($header)).PHP_EOL.PHP_EOL;

    $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0];
    foreach (array_merge($disks, $raid, $fs) as $entry) {
        $severity = (string) ($entry['severity'] ?? 'warn');
        $counts[isset($counts[$severity]) ? $severity : 'warn']++;
    }
    printf("Summary: %s ok, %s warn, %s fail\n\n", (string) $counts['ok'], (string) $counts['warn'], (string) $counts['fail']);

    // Sort supplied disk entries directly; RAID and filesystem encounter order stays intact.
    usort($disks, static function (array $a, array $b): int {
        return ((PMSS_STORAGE_HEALTH_SEVERITY_DISPLAY[(string) ($a['severity'] ?? 'warn')]['rank'] ?? 1)
            - (PMSS_STORAGE_HEALTH_SEVERITY_DISPLAY[(string) ($b['severity'] ?? 'warn')]['rank'] ?? 1))
            ?: strcmp((string) ($a['kname'] ?? ($a['device'] ?? '')), (string) ($b['kname'] ?? ($b['device'] ?? '')));
    });
    $modelWidth = 12;
    foreach ($disks as $entry) $modelWidth = max($modelWidth, min(34, strlen((string) ($entry['model'] ?? ''))));

    // One section traversal owns headings, severity prefixes, separators and trailing blank lines.
    $sections = [
        'smart' => [$disks, 'Disks', "%-4s %-4s %-5s %-5s %-".$modelWidth."s %-10s %-5s %-7s %-6s %-6s %s\n",
            ['MARK', 'SEV', 'DEV', 'SIZE', 'MODEL', 'HEALTH', 'TEMP', 'REALLOC', 'PEND', 'LINK', 'FLAGS'], 0],
        'raid' => [$raid, 'MD RAID', "%-4s %-4s %-6s %-6s %-10s %s\n", ['MARK', 'SEV', 'ARRAY', 'LEVEL', 'STATE', 'DETAIL'], 72],
        'fs' => [$fs, 'Filesystem space', "%-4s %-4s %-7s %-10s %-7s %-7s %s\n", ['MARK', 'SEV', 'MOUNT', 'FREE', 'FREE%', 'INODE%', 'FLAGS'], 60],
    ];
    foreach ($sections as $kind => [$entries, $title, $format, $columns, $ruleWidth]) {
        if (empty($entries)) continue;
        echo $title."\n".str_repeat('-', strlen($title))."\n";
        $columnHeader = sprintf($format, ...$columns);
        echo $columnHeader;
        echo str_repeat('-', $ruleWidth ?: max(20, strlen(rtrim($columnHeader)))).PHP_EOL;
        foreach ($entries as $entry) {
            $severity = (string) ($entry['severity'] ?? 'warn');
            printf($format, ...array_merge([pmssStorageHealthColor($severity, PMSS_STORAGE_HEALTH_SEVERITY_DISPLAY[$severity]['mark'] ?? '?'), strtoupper($severity)],
                pmssStorageHealthReportRow($entry, $kind, $modelWidth)));
            if ($kind === 'raid' && !empty($entry['message'])) echo '     '.$entry['message'].PHP_EOL;
        }
        echo PHP_EOL;
    }
    echo "JSONL: ".$jsonPath.PHP_EOL;
}
