<?php
/** Verify native boolean evidence at the mounted-device inspection boundary without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkHomeDeviceEvidenceSafetyTest extends TestCase
{
    public function testMalformedBooleanObservationsCannotCertifyDeviceOrMdStatus(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers) use ($resolve) {
    $values = array_merge([null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], array_values($containers));
    $rows = [];
    // Isolate each boundary so an earlier refusal cannot hide a later coercion.
    foreach (\pmssTestingFieldMutations(['device' => true, 'directory' => true, 'exists' => false],
        ['device', 'directory', 'exists'], $values) as [, $probes]) {
        $GLOBALS['probes'] = $probes;
        $rows[] = operationObserve($resolve);
    }
    return $rows;
}));
PHP;
        $expected = array_merge(
            array_fill(0, 20, $this->expected('device', null, 'mount device is not a readable block device')),
            array_fill(0, 20, $this->expected('directory', null, 'unable to read md array status')),
            array_fill(0, 20, $this->expected('exists', null, 'unable to read md array status'))
        );
        // No object conversion or stream consumption is needed to reject non-booleans.
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeBooleansKeepProbeOrderMetadataAndMissingCounterPolicy(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$rows = [];
// Missing counters are tolerated only for nonredundant arrays; present counters skip the existence probe.
foreach ([['device' => false], ['directory' => false], [], ['exists' => true],
    ['level' => 'linear'], ['level' => 'raid10'], ['exists' => true, 'degraded' => '0002'],
    ['level' => 'raid10', 'degraded' => '0']] as $case) {
    $GLOBALS['probes'] = array_replace(['device' => true, 'directory' => true, 'exists' => false], $case);
    $GLOBALS['metadata'] = array_replace(['rotational' => "0\n", 'array_state' => " clean\n",
        'level' => 'raid0', 'degraded' => false], $case);
    $rows[] = operationObserve($resolve);
}
echo json_encode($rows);
PHP;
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
        ], $this->pmssRunInlinePhpJson($script));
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
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkHomeDeviceEvidenceFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        $script .= <<<'PHP'
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['metadata'][basename($path)], 'read'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['probes']['directory'], 'directory'); }
function file_exists($path) { return observe(['exists', $path], $GLOBALS['probes']['exists'], 'exists'); }
$GLOBALS['metadata'] = ['rotational' => "0\n", 'array_state' => " clean\n", 'level' => 'raid0', 'degraded' => false];
$resolve = static function () {
    return storageBenchmarkHomeDeviceResolve('/unused', '/dev/md0', '/fixture/sys',
        static function ($path) { return observe(['device', $path], $GLOBALS['probes']['device'], 'device'); },
        static function ($path) { return observe(['canonical', $path], $path, 'canonical'); },
        static function ($path) { return observe(['size', $path], 1048576, 'size'); });
};
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/storageBenchmark/homeDeviceInspection.php', 'BenchmarkHomeDeviceEvidenceFixture');
    }
}
