<?php
/** Verify native boolean evidence at the mounted-device inspection boundary without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class StorageBenchmarkHomeDeviceEvidenceSafetyTest extends CaseRowsTestCase
{
    public function testMalformedBooleanObservationsCannotCertifyDeviceOrMdStatus(): void
    {
        // No object conversion or stream consumption is needed to reject non-booleans.
        $this->assertSame([array_merge(
            array_fill(0, 20, $this->expected('device', null, 'mount device is not a readable block device')),
            array_fill(0, 20, $this->expected('directory', null, 'unable to read md array status')),
            array_fill(0, 20, $this->expected('exists', null, 'unable to read md array status'))
        ), true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixtureScript(), '1', <<<'PHP'
    // Isolate each boundary so an earlier refusal cannot hide a later coercion.
    foreach (\pmssTestingFieldMutations(['device' => true, 'directory' => true, 'exists' => false],
        ['device', 'directory', 'exists'],
        array_merge([null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers)) as [, $GLOBALS['probes']]) {
        $rows[] = operationObserve($resolve);
    }
PHP, ['$resolve']));
    }

    /** Refused evidence must stop before armed later probes, without converting borrowed values. */
    public function testRejectedEvidenceCannotReachPendingProbeFaults(): void
    {
        $expected = [];
        foreach (['device' => 'mount device is not a readable block device',
            'directory' => 'unable to read md array status'] as $phase => $error) {
            array_push($expected, ...array_fill(0, 40, $this->expected($phase, null, $error)),
                ...array_fill(0, 2, $this->expected($phase, null, $phase === 'device' ? $error : null)));
        }
        $this->assertSame([$expected, true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->fixtureScript(), '1', <<<'PHP'
foreach (['device' => ['canonical', 'size', 'rotational', 'directory', 'array_state', 'level', 'degraded', 'exists'],
    'directory' => ['array_state', 'level', 'degraded', 'exists']] as $phase => $later) {
    foreach (array_merge([null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers, [false]) as $value) {
        foreach (\pmssTestingFaults('pending probe fault') as $pending) {
            $GLOBALS['probes'] = array_replace(['device' => true, 'directory' => true, 'exists' => false], [$phase => $value]);
            // A plain disk remains successful when the directory probe returns native false.
            $GLOBALS['faults'] = array_fill_keys($later, $pending);
            $rows[] = operationObserve($resolve);
        }
    }
}
PHP, ['$resolve']));
    }

    public function testNativeBooleansKeepProbeOrderMetadataAndMissingCounterPolicy(): void
    {
        $md = ['array_state' => 'clean', 'degraded' => 0, 'level' => 'raid0'];
        $this->assertSame([
            $this->expected('device', null, 'mount device is not a readable block device'),
            $this->expected('directory'),
            $this->expected('exists', $md),
            $this->expected('exists', null, 'unable to read md array status'),
            $this->expected('exists', array_replace($md, ['level' => 'linear'])),
            $this->expected('exists', null, 'unable to read md array status'),
            $this->expected('status', array_replace($md, ['degraded' => 2])),
            $this->expected('status', array_replace($md, ['level' => 'raid10'])),
        ], $this->pmssRunCaseRowsFixture($this->fixtureScript(),
            // Missing counters are tolerated only for nonredundant arrays; present counters skip the existence probe.
            [['device' => false], ['directory' => false], [], ['exists' => true],
                ['level' => 'linear'], ['level' => 'raid10'], ['exists' => true, 'degraded' => '0002'],
                ['level' => 'raid10', 'degraded' => '0']], <<<'PHP'
    $GLOBALS['probes'] = array_replace(['device' => true, 'directory' => true, 'exists' => false], $case);
    $GLOBALS['metadata'] = array_replace(['rotational' => "0\n", 'array_state' => " clean\n",
        'level' => 'raid0', 'degraded' => false], $case);
    $rows[] = operationObserve($resolve);
PHP));
    }

    /** Pin the result fields and the last permitted observation independently of the inspector. */
    private function expected(string $phase, ?array $md = null, ?string $error = null): array
    {
        $base = ['device' => '/dev/md0', 'rota' => $phase === 'device' ? null : 0,
            'size' => $phase === 'device' ? null : 1048576, 'mode' => 'home-device'];
        $events = [['device', '/dev/md0'], ['canonical', '/dev/md0'], ['size', '/dev/md0'],
            ['read', '/fixture/sys/md0/queue/rotational'], ['directory', '/fixture/sys/md0/md'],
            ['read', '/fixture/sys/md0/md/array_state'], ['read', '/fixture/sys/md0/md/level'],
            ['read', '/fixture/sys/md0/md/degraded'], ['exists', '/fixture/sys/md0/md/degraded']];
        $ends = ['device' => 1, 'directory' => 5, 'status' => 8, 'exists' => 9];
        return [$base + ($md === null ? [] : ['md' => $md])
            + ($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error]),
            array_slice($events, 0, $ends[$phase])];
    }

    /** Intercept scripts/lib/storageBenchmark/homeDeviceInspection.php observations without host I/O. */
    private function fixtureScript(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkHomeDeviceEvidenceFixture',
            'scripts/lib/storageBenchmark.php', 'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['metadata'][basename($path)], basename($path)); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['probes']['directory'], 'directory'); }
function file_exists($path) { return observe(['exists', $path], $GLOBALS['probes']['exists'], 'exists'); }
$GLOBALS['metadata'] = ['rotational' => "0\n", 'array_state' => " clean\n", 'level' => 'raid0', 'degraded' => false];
$resolve = static function () {
    return storageBenchmarkHomeDeviceResolve('/unused', '/dev/md0', '/fixture/sys',
        static function ($path) { return observe(['device', $path], $GLOBALS['probes']['device'], 'device'); },
        static function ($path) { return observe(['canonical', $path], $path, 'canonical'); },
        static function ($path) { return observe(['size', $path], 1048576, 'size'); });
};
PHP
        , ['observe', 'operationObserve'], ['storageBenchmark/homeDeviceInspection.php']);
    }
}
