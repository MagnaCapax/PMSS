<?php
/** Verify mounted-device inspection fault isolation without commands or host filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../storageBenchmark.php';

class StorageBenchmarkHomeDeviceFaultSafetyTest extends FunctionObservationTestCase
{
    /** Pin discovery, alias validation and canonical sysfs observation order independently of the inspector. */
    private const PROBES = [
        'discover' => ['discover', "df -P '/fixture/target' | awk 'NR==2 {print $1}'"],
        'mount' => ['segments', '/dev/mapper/fixture', false, false],
        'device' => ['device', '/dev/mapper/fixture'],
        'canonical' => ['canonical', '/dev/mapper/fixture'],
        'resolved' => ['segments', '/dev/md0', false, false],
        'size' => ['size', '/dev/mapper/fixture'],
        'rotational' => ['read', '/fixture/sys/md0/queue/rotational'],
        'directory' => ['directory', '/fixture/sys/md0/md'],
        'array_state' => ['read', '/fixture/sys/md0/md/array_state'],
        'level' => ['read', '/fixture/sys/md0/md/level'],
        'degraded' => ['read', '/fixture/sys/md0/md/degraded'],
        'exists' => ['exists', '/fixture/sys/md0/md/degraded'],
    ];

    /** Neither throwable family may become a partial success or permit another probe. */
    public function testDiscoveredDeviceFaultsStopAtEveryObservation(): void
    {
        $this->assertSame($this->expectedFaults(false), $this->faultRows(false));
    }

    /** Explicit devices omit discovery while retaining every subsequent fault boundary. */
    public function testExplicitDeviceFaultsSkipDiscoveryAndStopLaterProbes(): void
    {
        $this->assertSame($this->expectedFaults(true), $this->faultRows(true));
    }

    /** Completed inspections retain metadata, field order and the missing-counter policy. */
    public function testCompleteInspectionsKeepPlainDiskAndMdResults(): void
    {
        $expected = [];
        foreach ([false, true] as $explicit) {
            foreach ([[false, 'raid0', false], [true, 'raid0', false], [true, 'linear', false],
                [true, 'raid10', false], [true, 'raid10', '0002'], [true, 'raid0', '0']] as $case) {
                [$directory, $level, $degraded] = $case;
                $entry = ['device' => '/dev/mapper/fixture', 'rota' => 0, 'size' => 1048576, 'mode' => 'home-device'];
                $end = !$directory ? 'directory' : ($degraded === false ? 'exists' : 'degraded');
                if ($directory && $level === 'raid10' && $degraded === false) {
                    $entry += ['ok' => false, 'error' => 'unable to read md array status'];
                } else {
                    if ($directory) $entry['md'] = ['array_state' => 'clean', 'degraded' => (int) $degraded, 'level' => $level];
                    $entry['ok'] = true;
                }
                $expected[] = [$entry, $this->events($explicit, $end)];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().self::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $explicit) {
    foreach ([[false, 'raid0', false], [true, 'raid0', false], [true, 'linear', false],
        [true, 'raid10', false], [true, 'raid10', '0002'], [true, 'raid0', '0']] as $case) {
        [$directory, $level, $degraded] = $case;
        caseStart([], null);
        $rows[] = operationObserve(__NAMESPACE__.'\\resolve');
    }
}
PHP)));
    }

    /** Expectations require the original fault object and only the permitted event prefix. */
    private function expectedFaults(bool $explicit): array
    {
        $expected = [];
        foreach (array_keys(self::PROBES) as $phase) {
            if ($explicit && $phase === 'discover') continue;
            array_push($expected, ...array_fill(0, 6, [null, true, $this->events($explicit, $phase)]));
        }
        return $expected;
    }

    /** Keep expected traces local instead of deriving them from runtime observations. */
    private function events(bool $explicit, string $end): array
    {
        $probes = self::PROBES;
        if ($explicit) unset($probes['discover']);
        return array_slice(array_values($probes), 0, array_search($end, array_keys($probes), true) + 1);
    }

    /** Cross both original throwable families with absent or armed later faults at every probe. */
    private function faultRows(bool $explicit): array
    {
        $phases = array_keys(self::PROBES);
        if ($explicit) array_shift($phases);
        return $this->pmssRunInlinePhpJson($this->fixture().'$explicit = '.var_export($explicit, true).';'
            .'$phases = '.var_export($phases, true).';'.self::pmssObservationRowsSource(<<<'PHP'
foreach ($phases as $index => $phase) {
    foreach ([new \RuntimeException('inspection fault'), new \Error('inspection fault')] as $failure) {
        foreach ([null, new \RuntimeException('pending probe fault'), new \Error('pending probe fault')] as $pending) {
            // Only the earliest observation may run; preserve its exact throwable object.
            $GLOBALS['faults'] = [$phase => $failure] + array_fill_keys(array_slice($phases, $index + 1), $pending);
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\resolve');
            $rows[] = [$result, $caught === $failure, $events];
        }
    }
}
PHP));
    }

    /** Export scripts/lib/storageBenchmark/homeDeviceInspection.php beside intercepted system boundaries. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkHomeDeviceFaultFixture',
            ['pmssFilesystemPathHasNulByte', 'pmssUnsignedDecimalIntParse',
                'storageBenchmarkDevicePathIsSafe', 'storageBenchmarkHomeDeviceResolve'], <<<'PHP'
function storageBenchmarkCommandFieldRead($command) { return observe(['discover', $command], '/dev/mapper/fixture', 'discover'); }
function pmssPathSegmentsAreSafe($path, $missing, $symlinks) {
    return observe(['segments', $path, $missing, $symlinks], true, $path === '/dev/md0' ? 'resolved' : 'mount');
}
function deviceCheck($path) { return observe(['device', $path], true, 'device'); }
function canonicalPath($path) { return observe(['canonical', $path], '/dev/md0', 'canonical'); }
function sizeRead($path) { return observe(['size', $path], 1048576, 'size'); }
function file_get_contents($path) {
    $key = basename($path);
    $values = ['rotational' => "0\n", 'array_state' => " clean\n", 'level' => $GLOBALS['level'], 'degraded' => $GLOBALS['degraded']];
    return observe(['read', $path], $values[$key], $key);
}
function is_dir($path) { return observe(['directory', $path], $GLOBALS['directory'], 'directory'); }
function file_exists($path) { return observe(['exists', $path], false, 'exists'); }
function resolve() {
    return storageBenchmarkHomeDeviceResolve('/fixture/target', $GLOBALS['explicit'] ? '/dev/mapper/fixture' : null,
        '/fixture/sys///', __NAMESPACE__.'\deviceCheck', __NAMESPACE__.'\canonicalPath', __NAMESPACE__.'\sizeRead');
}
$explicit = false; $directory = true; $level = 'raid0'; $degraded = false;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe', 'caseStart', 'operationObserve', 'operationCaptureObserve']);
    }
}
