<?php
/** Verify SMART/NVMe history record guards and retained counter-growth findings without device access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

final class StorageHealthDeviceHistorySafetyTest extends TextContainerTestCase
{
    public function testMalformedRecordsAndMetricsUseAbsentHistoryWithoutConversions(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0],
            $this->pmssRunTextContainerFixture($this->fixture(), 'history', <<<'PHP'
    $expected = [\pmssStorageHealthParseSmartctlOutput($GLOBALS['output']."\n", $GLOBALS['disk'], null, 'fixture'),
        \pmssStorageHealthParseNvmeOutput($GLOBALS['output'], $GLOBALS['disk'], null, 'fixture')];
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN, '', 'record'], $containers,
        [new \ArrayObject(['metrics' => ['pending' => 0, 'media_errors' => 0]]),
            (object) ['metrics' => ['pending' => 0, 'media_errors' => 0]]]);
    $failures = [];
    foreach ($values as $index => $value) {
        foreach ([$value, ['metrics' => $value]] as $level => $record) {
            [$entries, $events] = operationObserve(__NAMESPACE__.'\\snapshots', [$record]);
            if ($entries !== $expected || $events !== $GLOBALS['expectedEvents']) $failures[] = [$index, $level];
        }
    }
    if (!is_resource($stream) || ftell($stream) !== 0) $failures[] = 'consumed history stream';
    return $failures;
PHP));
    }

    public function testArrayHistoryKeepsGrowthFindingsAndSmartAliasPrecedence(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    [[], ['pending_sectors'], []],
    [['metrics' => []], ['pending_sectors'], []],
    [['metrics' => ['pending' => 0, 'udma_crc' => 2, 'media_errors' => 1, 'num_err_log_entries' => 2]],
        ['pending_sectors', 'pending_increase', 'link_errors_increase'], ['media_errors_increase', 'err_log_increase']],
    [['metrics' => ['pending' => 1, 'udma_crc' => 4, 'media_errors' => 4, 'num_err_log_entries' => 5]], ['pending_sectors'], []],
    [['metrics' => ['pending' => 2, 'udma_crc' => 6, 'media_errors' => 6, 'num_err_log_entries' => 7]], ['pending_sectors'], []],
    [['metrics' => ['pending' => 0, 'udma_crc' => 2, 'link_errors' => 4]], ['pending_sectors', 'pending_increase'], []],
    [['metrics' => ['udma_crc' => 2, 'link_errors' => null]], ['pending_sectors', 'link_errors_increase'], []],
    [['metrics' => ['pending' => '0', 'udma_crc' => '2', 'media_errors' => 1.0, 'num_err_log_entries' => false]],
        ['pending_sectors'], []],
] as $index => [$history, $smartFlags, $nvmeFlags]) {
    [$entries, $events] = operationObserve(__NAMESPACE__.'\\snapshots', [$history]);
    if ([$entries[0]['flags'], $entries[1]['flags']] !== [$smartFlags, $nvmeFlags]
        || $events !== $GLOBALS['expectedEvents']) $rows[] = $index;
}
PHP)));
    }

    /** Intercept scripts/lib/storageHealth/deviceProbe.php acquisition; keep both real parsers. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('StorageHealthDeviceHistoryFixture', 'scripts/lib/storageHealth/deviceProbe.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$GLOBALS['disk'] = ['path' => '/dev/nvme0n1', 'kname' => 'nvme0n1'];
$GLOBALS['output'] = "SMART Health Status: PASSED\n199 UDMA_CRC_Error_Count 4\n197 Current_Pending_Sector 1\n"
    ."critical_warning : 0\ntemperature : 42 C\nmedia_errors : 4\nnum_err_log_entries : 5\npercentage_used : 1\n";
$smartCommand = "smartctl -n standby -H -A -i '/dev/nvme0n1'";
$nvmeCommand = "nvme smart-log '/dev/nvme0n1' 2>/dev/null";
$GLOBALS['expectedEvents'] = [['readable', '/dev/nvme0n1'], ['lookup', 'smartctl'],
    ['probe', 'smart', 'nvme0n1', $smartCommand], ['capture', $smartCommand, 25], ['lookup', 'nvme'],
    ['probe', 'nvme', 'nvme0n1', $nvmeCommand], ['capture', $nvmeCommand, 20]];
function is_readable($path) { return observe(['readable', $path], true, 'readable'); }
function pmssCommandPath($name) { return observe(['lookup', $name], '/fixture/'.$name, 'lookup'); }
function pmssStorageHealthProbeCommand($kind, $name, $command) {
    return observe(['probe', $kind, $name, $command], ['command' => $command, 'lock_exit_code' => 75], 'probe');
}
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => $GLOBALS['output'], 'stderr' => ''], 'capture');
}
// Match both backend history keys while retaining real acquisition and assessment code.
function snapshots($record) {
    $disk = $GLOBALS['disk'];
    $history = ['smart::'.$disk['path'] => $record, 'nvme::'.$disk['path'] => $record];
    return [pmssStorageHealthSnapshotSmart($disk, $history, 'fixture'),
        pmssStorageHealthSnapshotNvme($disk, $history, 'fixture')];
}
PHP
        );
    }
}
