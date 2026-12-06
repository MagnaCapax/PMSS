<?php
/** Guard iostat device arguments against option injection without running probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/diskIostat.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class DiskIostatDeviceArgumentSafetyTest extends TestCase
{
    public function testFixtureCaptureKeepsResultsReferencesAndExceptionClasses(): void
    {
        require_once dirname(__DIR__, 2).'/testing/outputFixture.php';
        foreach ([null, false, 0, '', [], "binary\0"] as $value) {
            $this->assertSame([$value, null], \pmssTestingOperationMessageCapture(self::pmssMakeCallbacks(['value' => $value])['value']));
        }
        $value = 0;
        $this->assertSame([1, null], \pmssTestingOperationMessageCapture(static function (&$value) { return ++$value; }, [&$value]));
        $this->assertSame(1, $value);
        foreach ([new \RuntimeException('fixture'), new \Error('fixture')] as $error) {
            $operation = static function () use ($error) { throw $error; };
            $this->assertSame([null, 'fixture'], \pmssTestingOperationMessageCapture($operation));
            $this->assertSame([null, 'fixture'], \pmssTestingOperationMessageCapture($operation, [], get_class($error)));
            [, $caught] = \pmssTestingOperationCapture('pmssTestingOperationMessageCapture', [$operation, [], \InvalidArgumentException::class]);
            $this->assertSame($error, $caught);
        }
    }

    public function testOptionShapedDevicesFailBeforeBinaryLookupOrQuoting(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('DiskIostatDeviceArgumentFixture', ['observe', 'operationObserve']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
class RuntimeException extends \RuntimeException {}
function pmssCommandPath($name) { return observe(['lookup', $name], '/fixture/iostat', 'lookup'); }
function escapeshellarg($value) { observe(['quote', $value], null, 'quote'); return \escapeshellarg($value); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat/devices.php', 'DiskIostatDeviceArgumentFixture');
        $script .= <<<'PHP'
$results = [];
foreach (['-', '--', '--help', '-V', '-x', '-123', '-disk.name', '--disk_name'] as $device) {
    foreach (['', '/fixture/iostat'] as $binary) {
        // A valid prefix must not cause any command preparation before the bad entry is checked.
        foreach ([[$device], ['sda', $device], [$device, 'sda']] as $devices) {
            [[$result, $error], $events] = operationObserve('pmssTestingOperationMessageCapture',
                [__NAMESPACE__.'\\pmssDiskIostatBuildCommand', [$devices, $binary], \RuntimeException::class]);
            $results[] = [pmssDiskIostatDeviceNameIsSafe($device), $error ?? $result, $events];
        }
    }
}
echo json_encode($results);
PHP;
        $this->assertSame(array_fill(0, 48, [false, 'Unsafe block device name for iostat', []]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testValidDeviceArgumentsRetainTheirCommandBytes(): void
    {
        foreach (['sda', 'nvme0n1', 'dm-0', 'disk.name', 'disk_name', 'disk+name', '.disk', '+disk', '_disk'] as $device) {
            $this->assertTrue(\pmssDiskIostatDeviceNameIsSafe($device));
            $this->assertSame("'/fixture/io stat' -xm 120 2 -g grp1 '".$device."' 2>&1",
                \pmssDiskIostatBuildCommand([$device], '/fixture/io stat'));
        }
        // Empty discovery and multiple ordered devices keep the existing command framing.
        $this->assertSame("'/fixture/iostat' -xm 120 2 -g grp1 2>&1",
            \pmssDiskIostatBuildCommand([], '/fixture/iostat'));
        $this->assertSame("'/fixture/iostat' -xm 120 2 -g grp1 'dm-0' 'sda' 2>&1",
            \pmssDiskIostatBuildCommand(['dm-0', 'sda'], '/fixture/iostat'));
    }
}
