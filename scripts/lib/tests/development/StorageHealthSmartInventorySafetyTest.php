<?php
/** Verify SMART inventory type guards without device access or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StorageHealthSmartInventorySafetyTest extends TestCase
{
    public function testMalformedInventoryUsesUnreadableEntryBeforeAcquisition(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$values = \pmssTestingTextContainerValues('/fixture/device', $stream, 'Unexpected conversion');
$base = ['path' => '/fixture/device', 'kname' => 'fixture0', 'model' => 'Fixture',
    'serial' => 'fixture-serial', 'rota' => 0, 'size' => '1T'];
$cases = [];
foreach ($values as $value) {
    foreach (\pmssTestingFieldMutations($base, array_keys($base), [$value]) as [$field, $disk]) {
        $safe = $base;
        unset($safe[$field]);
        $cases[] = [$disk, $safe];
    }
    // Sanitize every malformed field before constructing the failure entry.
    $cases[] = [array_fill_keys(array_keys($base), $value), []];
}
$safe = $base;
unset($safe['path']);
$cases[] = [$safe, $safe];
$cases[] = [array_replace($base, ['path' => null]), $safe];
$rows = [];
set_error_handler(static function ($severity, $message): void { throw new \RuntimeException($message); });
try {
    foreach ($cases as [$disk, $safe]) {
        $GLOBALS['events'] = [];
        $entry = pmssStorageHealthSnapshotSmart($disk, [], 'fixture');
        $expected = \pmssStorageHealthEntryFinalize(
            \pmssStorageHealthDeviceEntryBuild('smart', $safe, 'fixture', 1),
            ['device_unreadable'], 'device unreadable');
        $rows[] = [$entry === $expected, $GLOBALS['events'] === []];
    }
    $untouched = is_resource($stream) && ftell($stream) === 0
        && $values['stringable']->calls === 0 && $values['exception']->calls === 0 && $values['error']->calls === 0;
} finally {
    restore_error_handler();
    fclose($stream);
}
echo json_encode([$rows, $untouched]);
PHP;
        $this->assertSame([array_fill(0, 65, [true, true]), true], $this->pmssRunInlinePhpJson($script));
    }

    public function testScalarConversionsAndNullDefaultsKeepCommandsAndPayloads(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$disks = [['path' => '/fixture/device']];
foreach ([null, false, true, 0, 1, 1.5, NAN, INF, -INF, '', 'fixture'] as $value) {
    $disks[] = ['path' => '/fixture/device'] + array_fill_keys(['kname', 'model', 'serial', 'rota', 'size'], $value);
}
// Extra inventory keys do not participate in the backend's entry or probe contract.
$disks[] = ['path' => '/fixture/device', 'extra' => new \stdClass()];
foreach ([false, true, 0, 1, 1.5, NAN, INF, -INF, '', '/fixture/device', " /fixture/'device "] as $path) {
    $disks[] = ['path' => $path];
}
$rows = [];
foreach ($disks as $disk) {
    $GLOBALS['events'] = [];
    $entry = pmssStorageHealthSnapshotSmart($disk, [], 'fixture');
    $path = (string) $disk['path'];
    if ($path === '' || strpos($path, '-') === 0) {
        $expected = \pmssStorageHealthEntryFinalize(
            \pmssStorageHealthDeviceEntryBuild('smart', $disk, 'fixture', 1),
            ['device_unreadable'], 'device unreadable');
        $events = [];
    } else {
        $command = 'smartctl -n standby -H -A -i '.escapeshellarg($path);
        $events = [['readable', $path], ['lookup', 'smartctl'],
            ['probe', 'smart', (string) ($disk['kname'] ?? ''), $command], ['capture', $command, 25]];
        $expected = \pmssStorageHealthParseSmartctlOutput("SMART Health Status: PASSED\n\n", $disk, null, 'fixture');
    }
    $rows[] = [$entry === $expected, $GLOBALS['events'] === $events];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 24, [true, true]), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/storageHealth/smart.php filesystem and probe boundaries. */
    private function fixtureScript(): string
    {
        $script = 'namespace SmartInventorySafetyFixture; require_once '.
            var_export($this->pmssRepoPath('scripts/lib/storageHealth.php'), true).'; require_once '.
            var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';';
        $script .= <<<'PHP'
function is_readable($path) { $GLOBALS['events'][] = ['readable', $path]; return true; }
function pmssCommandPath($name) { $GLOBALS['events'][] = ['lookup', $name]; return '/fixture/smartctl'; }
function pmssStorageHealthProbeCommand($kind, $name, $command) {
    $GLOBALS['events'][] = ['probe', $kind, $name, $command];
    return ['command' => $command, 'lock_exit_code' => 75];
}
function pmssCommandCapture($command, $timeout) {
    $GLOBALS['events'][] = ['capture', $command, $timeout];
    return ['rc' => 0, 'stdout' => "SMART Health Status: PASSED\n", 'stderr' => ''];
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/smart.php',
            'SmartInventorySafetyFixture');
    }
}
