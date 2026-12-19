<?php
/** Verify benchmark capture containers before offset access with intercepted command and publication boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class StorageBenchmarkCaptureContainerSafetyTest extends TextContainerTestCase
{
    public function testMalformedContainersStayUnavailableWithoutOffsetOrConversionHooks(): void
    {
        $expected = [];
        foreach ([0, 1, 124] as $rc) {
            array_push($expected, ...array_fill(0, 22, $this->expected($rc)));
        }
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunTextContainerFixture($this->fixture(), '1048576', <<<'PHP'
    $offsets = new class extends \ArrayObject {
        public function offsetExists($key): bool { throw new \RuntimeException('Unexpected offset inspection'); }
    };
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN, '', 'capture',
        new \ArrayObject(['rc' => 0, 'stdout' => '1048576']), $offsets], $containers);
    $rows = [];
    foreach ([0, 1, 124] as $rc) {
        foreach ($values as $capture) $rows[] = captureObserve($capture, $rc);
    }
    return $rows;
PHP));
    }

    public function testArrayCapturesKeepFieldsDefaultsCommandOrderAndPublication(): void
    {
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['stdout' => null, 'stderr' => null], ['rc' => 0, 'stdout' => '1048576'],
    ['rc' => 0, 'stdout' => " 001048576\n", 'stderr' => null],
    ['rc' => 0, 'stdout' => 'ignored', 'stderr' => '2097152 bytes copied, 0.5 s, 2.1 MB/s']] as $capture) {
    $rows[] = captureObserve($capture, 0);
}
PHP)));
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
        return $this->pmssInputObservationFixture('BenchmarkCaptureContainerFixture',
            'scripts/lib/storageBenchmark.php', <<<'PHP'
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
    [$result, $events] = operationObserve(static function () {
        return [storageBenchmarkCommandFieldRead('fixture command'),
            storageBenchmarkCommandFieldRead('fixture command', true),
            storageBenchmarkDeviceSizeBytesRead('/dev/fixture'), $dd = storageBenchmarkDdSeqread('/dev/fixture', 2, 3),
            storageBenchmarkDdResultEntry(['device' => '/dev/fixture'], 'fixture-dd', 2, 3, $dd)];
    });
    return array_merge($result, [$events]);
}
PHP
        , ['observe', 'operationObserve'], ['storageBenchmark/device.php']);
    }
}
