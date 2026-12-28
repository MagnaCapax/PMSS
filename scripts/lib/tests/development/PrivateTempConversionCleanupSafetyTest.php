<?php
/** Verify guarded file cleanup before private temporary directory creation succeeds, without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';

class PrivateTempConversionCleanupSafetyTest extends FunctionObservationTestCase
{
    /** A refusal or fault permits one cleanup unlink only after the regular-file guard succeeds. */
    public function testFailedConversionKeepsOneGuardedCleanupAttempt(): void
    {
        $cases = $expected = [];
        foreach (['unlink', 'mkdir'] as $phase) foreach ([null, 'RuntimeException', 'Error'] as $primary) {
            foreach ([false, true] as $allowed) foreach ([false, true] as $cleanupResult) {
                $cases[] = compact('phase', 'primary', 'allowed', 'cleanupResult');
                $expected[] = [null, true, $allowed && $cleanupResult ? null : 'file', $this->events($phase, $allowed)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** A failed mkdir never grants permission to remove a replacement directory or link. */
    public function testFailedMkdirPreservesNonFileReplacements(): void
    {
        $cases = $expected = [];
        foreach ([null, 'directory', 'link'] as $replacement) foreach ([null, 'RuntimeException', 'Error'] as $primary) {
            $cases[] = compact('replacement', 'primary') + ['phase' => 'mkdir'];
            $expected[] = [null, true, $replacement, $this->events('mkdir', false)];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Guard faults win in finally; the armed unlink fault must remain unreachable. */
    public function testCleanupProbeFaultSupersedesConversionFault(): void
    {
        $cases = $expected = [];
        foreach (['unlink', 'mkdir'] as $phase) foreach ([null, 'RuntimeException', 'Error'] as $primary) {
            foreach (['RuntimeException', 'Error'] as $guard) {
                $cases[] = compact('phase', 'primary', 'guard') + ['cleanup' => 'Error'];
                $expected[] = [null, true, 'file', $this->events($phase, false)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Both cleanup throwable families retain object identity over ordinary refusals and earlier faults. */
    public function testCleanupUnlinkFaultSupersedesConversionFault(): void
    {
        $cases = $expected = [];
        foreach (['unlink', 'mkdir'] as $phase) foreach ([null, 'RuntimeException', 'Error'] as $primary) {
            foreach (['RuntimeException', 'Error'] as $cleanup) {
                $cases[] = compact('phase', 'primary', 'cleanup');
                $expected[] = [null, true, 'file', $this->events($phase, true)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** No candidate means no mutation, cleanup probe, or finalizer, even with cleanup faults armed. */
    public function testAllocationFailuresNeverEnterConversionOrCleanup(): void
    {
        $cases = [];
        foreach ([null, 'RuntimeException', 'Error'] as $primary) {
            $cases[] = compact('primary') + ['phase' => 'allocate', 'guard' => 'Error', 'cleanup' => 'Error'];
        }
        $this->assertSame(array_fill(0, 3, [null, true, null, [['allocate', 'pmss-temp-']]]), $this->observe($cases));
    }

    /** Keep full mutation arguments visible and forbid recursive cleanup or retries. */
    private function events(string $phase, bool $cleanup): array
    {
        $path = '/fixture/pmss-temp-token';
        $events = [['allocate', 'pmss-temp-'], ['unlink', $path]];
        if ($phase === 'mkdir') $events[] = ['mkdir', $path, 0700];
        $events[] = ['cleanup-check', $path];
        if ($cleanup) $events[] = ['cleanup-unlink', $path];
        return $events;
    }

    /** Run scripts/lib/runtime/filesystemTemp.php acquisition with every filesystem boundary intercepted. */
    private function observe(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('PrivateTempConversionCleanupFixture',
            ['pmssPrivateTempPrefixIsSafe', 'pmssCreatePrivateTempDir'], <<<'PHP'
function pmssCreatePrivateTempFile($prefix) {
    $result = observe(['allocate', $prefix], $GLOBALS['phase'] === 'allocate' ? null : '/fixture/pmss-temp-token', 'allocate');
    if ($result !== null) $GLOBALS['node'] = 'file';
    return $result;
}
function unlink($path) {
    $cleanup = ++$GLOBALS['unlinks'] > 1;
    $result = observe([$cleanup ? 'cleanup-unlink' : 'unlink', $path],
        $cleanup ? ($GLOBALS['case']['cleanupResult'] ?? true) : $GLOBALS['phase'] !== 'unlink',
        $cleanup ? 'cleanup' : 'unlink');
    if ($result === true) $GLOBALS['node'] = null;
    return $result;
}
function mkdir($path, $mode) {
    // Another actor may fill the name before failed creation reports its result or fault.
    $GLOBALS['node'] = array_key_exists('replacement', $GLOBALS['case']) ? $GLOBALS['case']['replacement'] : 'file';
    return observe(['mkdir', $path, $mode], false, 'mkdir');
}
function pmssRegularFilePathIsReadable($path) {
    return observe(['cleanup-check', $path], $GLOBALS['node'] === 'file' && ($GLOBALS['case']['allowed'] ?? true), 'guard');
}
function is_link($path) { return observe(['link', $path], false, 'link'); }
function chmod($path, $mode) { return observe(['chmod', $path, $mode], true, 'chmod'); }
function pmssPrivateTempDirRealpath($path, $prefix) { return observe(['verify', $path, $prefix], $path, 'verify'); }
function rmdir($path) { $GLOBALS['node'] = null; return observe(['rmdir', $path], true, 'rmdir'); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe', 'operationCaptureObserve']).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    $phase = $case['phase'];
    $GLOBALS['node'] = null; $GLOBALS['unlinks'] = 0; $GLOBALS['faults'] = [];
    foreach (['primary' => $phase, 'guard' => 'guard', 'cleanup' => 'cleanup'] as $key => $faultPhase) {
        if (isset($case[$key])) {
            $kind = $case[$key];
            $GLOBALS['faults'][$faultPhase] = new $kind($key.' fault');
        }
    }
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']);
    // Acquisition happens outside finally; otherwise the first reached cleanup fault wins.
    $expectedFault = $phase === 'allocate' ? ($GLOBALS['faults'][$phase] ?? null)
        : ($GLOBALS['faults']['guard'] ?? $GLOBALS['faults']['cleanup'] ?? $GLOBALS['faults'][$phase] ?? null);
    $rows[] = [$result, $caught === $expectedFault, $GLOBALS['node'], $events];
PHP));
    }
}
