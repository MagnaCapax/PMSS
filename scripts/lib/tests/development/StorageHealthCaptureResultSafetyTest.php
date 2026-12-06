<?php
/** Verify SMART, NVMe and RAID capture-result guards without device or command access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../storageHealth.php';

class StorageHealthCaptureResultSafetyTest extends TestCase
{
    public function testRaidInventoryRequiresTextBeforeParsingOrProbing(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHealthRaidReadFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['raw'], 'read'); }
function pmssStorageHealthRaidEntriesParse($raw, $timestamp) { return observe(['parse', $raw, $timestamp], [], 'parse'); }
function snapshotObserve($raw) {
    $GLOBALS['raw'] = $raw;
    return operationObserve(__NAMESPACE__.'\\pmssStorageHealthSnapshotRaid', ['fixture', '/fixture/mdstat']);
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        $script .= \pmssTestingFunctionExport('pmssStorageHealthSnapshotRaid', 'StorageHealthRaidReadFixture');
        $script .= <<<'PHP'
$row = "md1 : active raid1 sda1[0] [2/2] [UU]\n";
$malformed = \pmssTestingTextContainerCapture($row, static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers)) as $raw) {
        $rows[] = snapshotObserve($raw);
    }
    return $rows;
});
$texts = [];
foreach ([$row, " \t".$row, str_replace("\n", "\r\n", $row), '', " \t\r\n"] as $raw) {
    $texts[] = snapshotObserve($raw);
}
echo json_encode([$malformed, $texts]);
PHP;
        $read = [['read', '/fixture/mdstat']];
        $texts = [];
        $row = "md1 : active raid1 sda1[0] [2/2] [UU]\n";
        // Text reaches the parser unchanged; malformed observations never reach it or its device probes.
        foreach ([$row, " \t".$row, str_replace("\n", "\r\n", $row), '', " \t\r\n"] as $raw) {
            $texts[] = [[], array_merge($read, [['parse', $raw, 'fixture']])];
        }
        $this->assertSame([[array_fill(0, 18, [[], $read]), true, false, 0, 0, 0], $texts],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedResultsStayUnavailableAndValidResultsKeepTheirContracts(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHealthCaptureResultFixture', ['observe', 'operationObserve']).'require_once '.
            var_export($this->pmssRepoPath('scripts/lib/storageHealth.php'), true).';require_once '.
            var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';';
        $script .= <<<'PHP'
function is_readable($path) { return true; }
function file_get_contents($path) { return $GLOBALS['mdstat']; }
function pmssCommandPath($name) { return '/fixture/'.$name; }
function pmssStorageHealthProbeCommand($kind, $name, $command) {
    return ['command' => $command, 'lock_exit_code' => 75];
}
function pmssCommandCapture($command, $timeout) {
    return observe([$command, $timeout],
        $command === "LC_ALL=C mdadm --detail '/dev/md2'" ? $GLOBALS['success'] : $GLOBALS['response'], 'capture');
}
/** Probe in the same order for each capture case; assertions remain outside this adapter. */
function snapshots($disk) {
    return [pmssStorageHealthSnapshotSmart($disk, [], 'fixture'), pmssStorageHealthSnapshotNvme($disk, [], 'fixture'),
        pmssStorageHealthSnapshotRaid('fixture', '/fixture/mdstat')];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/deviceProbe.php',
            'StorageHealthCaptureResultFixture', ['raid.php']);
        $script .= <<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
$disk = ['path' => '/dev/nvme0n1', 'kname' => 'nvme0n1'];
$mdstat = "md1 : active raid1 sda1[0] [2/2] [UU]\nmd2 : active raid1 sdb1[0] [2/2] [UU]\n".
    "md0 : active raid0 sdc1[0] sdd1[1]\n";
$text = "SMART Health Status: PASSED\ncritical_warning : 0\ntemperature : 42 C\n".
    "Raid Level : raid1\nState : clean\nIntent Bitmap : Internal\n";
$success = ['rc' => 0, 'stdout' => $text, 'stderr' => ''];
$object = pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
$stream = fopen('php://memory', 'r+');
$badFields = [null, false, true, 0, 1.5, [], $object, $stream];
$cases = [null, false, true, 0, 1.5, 'result', $object, $stream, [],
    ['rc' => 0], ['stdout' => $text, 'stderr' => '']];
foreach (\pmssTestingFieldMutations($success, ['rc'],
    [null, false, true, 0.0, -0.5, '0', 'success', '', [], $object, $stream]) as [, $response]) $cases[] = $response;
foreach (\pmssTestingFieldMutations($success, ['stdout'], $badFields) as [, $response]) $cases[] = $response;
$unavailable = \pmssStorageHealthEntryFinalize(\pmssStorageHealthDeviceEntryBuild('smart', $disk, 'fixture', 1),
    ['smartctl_empty'], 'smartctl produced no output');
$raidBase = \pmssStorageHealthRaidEntriesParse($mdstat, 'fixture');
$raidSuccess = \pmssStorageHealthRaidBitmapApply($raidBase[1], true);
$stripe = $raidBase[2] + ['write_intent_bitmap' => null];
$commands = [["smartctl -n standby -H -A -i '/dev/nvme0n1'", 25],
    ["nvme smart-log '/dev/nvme0n1' 2>/dev/null", 20],
    ["LC_ALL=C mdadm --detail '/dev/md1'", 30], ["LC_ALL=C mdadm --detail '/dev/md2'", 30]];
$rows = [];
foreach ($cases as $index => $response) {
    [[$smart, $nvme, $raid], $events] = operationObserve(__NAMESPACE__.'\\snapshots', [$disk]);
    $rows['malformed '.$index] = [$smart === $unavailable, $nvme === null,
        $raid === [\pmssStorageHealthRaidBitmapApply($raidBase[0], null), $raidSuccess, $stripe],
        $events === $commands];
}
// SMART consumes stderr; the other backends must not require unused fields.
$stderrCases = [['rc' => 0, 'stdout' => $text]];
foreach (\pmssTestingFieldMutations($success, ['stderr'], $badFields) as [, $response]) $stderrCases[] = $response;
foreach ($stderrCases as $index => $response) {
    [[$smart, $nvme, $raid], $events] = operationObserve(__NAMESPACE__.'\\snapshots', [$disk]);
    $rows['stderr '.$index] = [$smart === $unavailable,
        $nvme === \pmssStorageHealthParseNvmeOutput($text, $disk, null, 'fixture'),
        $raid === [\pmssStorageHealthRaidBitmapApply($raidBase[0], true), $raidSuccess, $stripe],
        $events === $commands];
}
// SMART nonzero bitmask results remain usable; NVMe and RAID still require zero.
foreach ([0, 1, 2, 4, 8, 16, 32, 64, 128, 124, 75, 137, -1] as $rc) {
    $response = array_replace($success, ['rc' => $rc]);
    [[$smart, $nvme, $raid], $events] = operationObserve(__NAMESPACE__.'\\snapshots', [$disk]);
    $expected = \pmssStorageHealthParseSmartctlOutput($text."\n", $disk, null, 'fixture');
    if ($rc === 124) $expected = \pmssStorageHealthEntryFinalize($expected,
        array_merge($expected['flags'], ['smartctl_timeout']));
    $rows['exit '.$rc] = [$smart === $expected,
        $nvme === ($rc === 0 ? \pmssStorageHealthParseNvmeOutput($text, $disk, null, 'fixture') : null),
        $raid === [\pmssStorageHealthRaidBitmapApply($raidBase[0], $rc === 0 ? true : null), $raidSuccess, $stripe],
        $events === $commands];
}
// Empty captures still distinguish real lock contention from malformed status values.
foreach ([0, 75, 124, '75', null] as $rc) {
    $response = ['rc' => $rc, 'stdout' => '', 'stderr' => ''];
    $expected = $rc === 75 ? \pmssStorageHealthEntryFinalize(
        \pmssStorageHealthDeviceEntryBuild('smart', $disk, 'fixture', 1),
        ['smartctl_probe_locked'], 'smartctl probe already running') : $unavailable;
    $rows['empty '.var_export($rc, true)] = [pmssStorageHealthSnapshotSmart($disk, [], 'fixture') === $expected];
}
fclose($stream);
restore_error_handler();
echo json_encode($rows);
PHP;
        // Pin the 52 full probe records and five SMART-only empty captures independently.
        $this->assertSame(array_merge(array_fill(0, 52, [true, true, true, true]), array_fill(0, 5, [true])),
            array_values($this->pmssRunInlinePhpJson($script)));
    }
}
