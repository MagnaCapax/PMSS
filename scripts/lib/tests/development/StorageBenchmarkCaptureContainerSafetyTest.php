<?php
/** Verify benchmark capture containers before offset access with intercepted command and publication boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkCaptureContainerSafetyTest extends TestCase
{
    public function testMalformedContainersStayUnavailableWithoutOffsetOrConversionHooks(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1048576', static function ($containers) {
    $offsets = new class extends \ArrayObject {
        public function offsetExists($key): bool { throw new \RuntimeException('Unexpected offset inspection'); }
    };
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN, '', 'capture',
        new \ArrayObject(['rc' => 0, 'stdout' => '1048576']), $offsets], array_values($containers));
    $rows = [];
    foreach ([0, 1, 124] as $rc) {
        foreach ($values as $capture) $rows[] = captureObserve($capture, $rc);
    }
    return $rows;
}));
PHP;
        $expected = [];
        foreach ([0, 1, 124] as $rc) {
            array_push($expected, ...array_fill(0, 22, $this->expected($rc)));
        }
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testArrayCapturesKeepFieldsDefaultsCommandOrderAndPublication(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[], ['stdout' => null, 'stderr' => null], ['rc' => 0, 'stdout' => '1048576'],
    ['rc' => 0, 'stdout' => " 001048576\n", 'stderr' => null],
    ['rc' => 0, 'stdout' => 'ignored', 'stderr' => '2097152 bytes copied, 0.5 s, 2.1 MB/s']] as $capture) {
    $rows[] = captureObserve($capture, 0);
}
echo json_encode($rows);
PHP;
        $expected = array_fill(0, 2, $this->expected(0));
        $row = $this->expected(0);
        $row[0] = $row[1] = '1048576';
        $row[2] = 1048576;
        $expected[] = $row;
        $row[0] = $row[1] = '001048576';
        $expected[] = $row;
        $row = $this->expected(0);
        $row[0] = 'ignored';
        $row[3] = ['rc' => 0, 'mbps' => 2.1, 'secs' => 0.5];
        $row[4] = ['device' => '/dev/fixture', 'test' => 'fixture-dd',
            'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 3], 'ok' => true,
            'metrics' => ['seqread_MBps' => 2.1, 'elapsed_s' => 0.5]];
        $expected[] = $row;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Pin missing fields, retained status and the failed publication shape independently. */
    private function expected(int $rc): array
    {
        return [null, null, null, ['rc' => $rc, 'mbps' => null, 'secs' => null],
            ['device' => '/dev/fixture', 'test' => 'fixture-dd',
                'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 3], 'ok' => false,
                'error' => 'dd parse failed'],
            [['fixture command', 30], ['fixture command', 30], ["blockdev --getsize64 '/dev/fixture'", 30],
                ["dd if='/dev/fixture' of=/dev/null bs=1M count=2 skip=3 iflag=direct 2>&1", true]]];
    }

    /** Load scripts/lib/storageBenchmark.php and device.php beside command shims; no host probes run. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkCaptureContainerFixture', ['observe']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCommandCapture($command, $timeout) {
    return observe([$command, $timeout], $GLOBALS['capture'], 'capture');
}
function runCommand($command, $verbose) {
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = $GLOBALS['capture'];
    return observe([$command, $verbose], $GLOBALS['commandRc'], 'execute');
}
function captureObserve($capture, $rc) {
    $GLOBALS['capture'] = $capture;
    $GLOBALS['commandRc'] = $rc;
    $GLOBALS['events'] = [];
    $field = storageBenchmarkCommandFieldRead('fixture command');
    $positive = storageBenchmarkCommandFieldRead('fixture command', true);
    $size = storageBenchmarkDeviceSizeBytesRead('/dev/fixture');
    $dd = storageBenchmarkDdSeqread('/dev/fixture', 2, 3);
    return [$field, $positive, $size, $dd,
        storageBenchmarkDdResultEntry(['device' => '/dev/fixture'], 'fixture-dd', 2, 3, $dd), $GLOBALS['events']];
}
set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkCaptureContainerFixture', ['storageBenchmark/device.php']);
    }
}
