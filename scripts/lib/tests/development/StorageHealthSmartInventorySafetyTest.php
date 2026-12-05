<?php
/** Verify SMART inventory type guards without device access or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageHealthSmartInventorySafetyTest extends TestCase
{
    public function testMalformedInventoryUsesUnreadableEntryBeforeAcquisition(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$capture = \pmssTestingTextContainerCapture('/fixture/device', static function ($values, $stream) {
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
            [$entry, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthSnapshotSmart', [$disk, [], 'fixture']);
            $expected = \pmssStorageHealthEntryFinalize(
                \pmssStorageHealthDeviceEntryBuild('smart', $safe, 'fixture', 1),
                ['device_unreadable'], 'device unreadable');
            $rows[] = [$entry === $expected, $events === []];
        }
        $untouched = is_resource($stream) && ftell($stream) === 0
            && $values['stringable']->calls === 0 && $values['exception']->calls === 0 && $values['error']->calls === 0;
    } finally {
        restore_error_handler();
    }
    return [$rows, $untouched];
}, 'Unexpected conversion');
echo json_encode($capture[0]);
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
    [$entry, $observed] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthSnapshotSmart', [$disk, [], 'fixture']);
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
    $rows[] = [$entry === $expected, $observed === $events];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 24, [true, true]), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/storageHealth/deviceProbe.php filesystem and probe boundaries. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('SmartInventorySafetyFixture', ['observe', 'operationObserve']).'require_once '.
            var_export($this->pmssRepoPath('scripts/lib/storageHealth.php'), true).'; require_once '.
            var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';';
        $script .= <<<'PHP'
function is_readable($path) { return observe(['readable', $path], true, 'readable'); }
function pmssCommandPath($name) { return observe(['lookup', $name], '/fixture/smartctl', 'lookup'); }
function pmssStorageHealthProbeCommand($kind, $name, $command) {
    return observe(['probe', $kind, $name, $command], ['command' => $command, 'lock_exit_code' => 75], 'probe');
}
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => "SMART Health Status: PASSED\n", 'stderr' => ''], 'capture');
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/deviceProbe.php',
            'SmartInventorySafetyFixture');
    }
}
