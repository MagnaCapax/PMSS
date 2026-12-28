<?php
/** Verify temporary-file cleanup failures, replacement guards and throwable precedence without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';

class PrivateTempFileCleanupSafetyTest extends FunctionObservationTestCase
{
    /** Both callers reject the candidate after failed or malformed cleanup, without conversion or retries. */
    public function testRejectedFilesKeepOneBestEffortCleanupAttempt(): void
    {
        $cases = $expected = [];
        foreach (['file', 'directory'] as $kind) foreach (['link', 'canonical', 'type'] as $phase) {
            foreach ([null, 'RuntimeException', 'Error'] as $primary) foreach ([false, null, 0, 1, '', '1', [], [true], true] as $cleanupResult) {
                $cases[] = compact('kind', 'phase', 'primary', 'cleanupResult');
                $expected[] = [null, true, $cleanupResult === true ? null : 'file', $this->events($phase)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Neither caller may convert or remove missing paths, directories or replacement links. */
    public function testNonFileReplacementsNeverReachCleanupUnlink(): void
    {
        $cases = $expected = [];
        foreach (['file', 'directory'] as $kind) foreach (['link', 'canonical', 'type'] as $phase) {
            foreach ([null, 'RuntimeException', 'Error'] as $primary) foreach ([null, 'directory', 'link'] as $replacement) {
                $cases[] = compact('kind', 'phase', 'primary', 'replacement');
                $expected[] = [null, true, $replacement,
                    $this->events($phase, $replacement === 'link' ? 'cleanup-link' : 'cleanup-type')];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Cleanup faults retain identity through both callers and cannot enter directory conversion cleanup. */
    public function testCleanupProbeAndUnlinkFaultsKeepFinallyPrecedence(): void
    {
        $cases = $expected = [];
        foreach (['file', 'directory'] as $kind) foreach (['link', 'canonical', 'type'] as $phase) {
            foreach ([null, 'RuntimeException', 'Error'] as $primary) foreach (['cleanup-type', 'cleanup-link', 'unlink'] as $cleanupPhase) {
                foreach (['RuntimeException', 'Error'] as $cleanup) {
                    $cases[] = compact('kind', 'phase', 'primary', 'cleanupPhase', 'cleanup');
                    $expected[] = [null, true, 'file', $this->events($phase, $cleanupPhase)];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Ownership transfer bypasses every cleanup probe and unlink, even with those faults armed. */
    public function testRetainedFilesNeverEnterTheCleanupLifetime(): void
    {
        $cases = [];
        foreach (['cleanup-type', 'cleanup-link', 'unlink'] as $cleanupPhase) {
            foreach (['RuntimeException', 'Error'] as $cleanup) $cases[] = compact('cleanupPhase', 'cleanup') + ['phase' => 'success'];
        }
        $this->assertSame(array_fill(0, 6, ['/fixture/pmss-temp-token', true, 'file', $this->events('success')]),
            $this->observe($cases));
    }

    /** Pin the validated candidate and stop precisely at the first failing cleanup boundary. */
    private function events(string $phase, string $stop = 'unlink'): array
    {
        $path = '/fixture/pmss-temp-token';
        $events = [['allocate', '/fixture', 'pmss-temp-'], ['link', $path]];
        if ($phase !== 'link') $events[] = ['canonical', $path];
        if ($phase === 'type' || $phase === 'success') $events[] = ['type', $path];
        if ($phase !== 'success') foreach (['cleanup-type', 'cleanup-link', 'unlink'] as $cleanupPhase) {
            $events[] = [$cleanupPhase, $path];
            if ($cleanupPhase === $stop) break;
        }
        return $events;
    }

    /** Run scripts/lib/runtime/filesystemTemp.php acquisition and its real guard with intercepted I/O. */
    private function observe(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('PrivateTempFileCleanupFixture',
            ['pmssPrivateTempPrefixIsSafe', 'pmssCreatePrivateTempFile', 'pmssCreatePrivateTempDir', 'pmssRegularFilePathIsReadable',
                'pmssFilesystemPathHasNulByte'], <<<'PHP'
function pmssPrivateTempBaseDirRealpath() { return '/fixture'; }
function tempnam($base, $prefix) { return observe(['allocate', $base, $prefix], '/fixture/pmss-temp-token', 'allocate'); }
function probe($phase, $path, $success, $failure) {
    $refused = $GLOBALS['phase'] === $phase;
    if ($refused) {
        $GLOBALS['finalizing'] = true;
        $GLOBALS['node'] = array_key_exists('replacement', $GLOBALS['case']) ? $GLOBALS['case']['replacement'] : 'file';
    }
    return observe([$phase, $path], $refused ? $failure : $success, $phase);
}
function is_link($path) {
    return $GLOBALS['finalizing'] ? observe(['cleanup-link', $path], $GLOBALS['node'] === 'link', 'cleanup-link')
        : probe('link', $path, false, true);
}
function realpath($path) { return probe('canonical', $path, $path, false); }
function is_file($path) {
    // Native is_file follows a symlink to a regular file; the later link probe must still reject it.
    return $GLOBALS['finalizing'] ? observe(['cleanup-type', $path], in_array($GLOBALS['node'], ['file', 'link'], true), 'cleanup-type')
        : probe('type', $path, true, false);
}
function unlink($path) {
    $result = observe(['unlink', $path], array_key_exists('cleanupResult', $GLOBALS['case'])
        ? $GLOBALS['case']['cleanupResult'] : true, 'unlink');
    if ($result === true) $GLOBALS['node'] = null;
    return $result;
}
// Even unexpected conversion must remain memory-only and visible in the failing event assertion.
function mkdir($path, $mode) { return observe(['mkdir', $path, $mode], false, 'mkdir'); }
function chmod($path, $mode) { return observe(['chmod', $path, $mode], true, 'chmod'); }
function rmdir($path) { return observe(['rmdir', $path], true, 'rmdir'); }
function pmssPrivateTempDirRealpath($path, $prefix) { return observe(['verify', $path, $prefix], $path, 'verify'); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe', 'operationCaptureObserve']).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    $phase = $case['phase'];
    $GLOBALS['node'] = 'file'; $GLOBALS['finalizing'] = false; $GLOBALS['faults'] = [];
    if (isset($case['primary'])) {
        $kind = $case['primary'];
        $GLOBALS['faults'][$phase] = new $kind('validation fault');
    }
    if (isset($case['cleanup'])) {
        $kind = $case['cleanup'];
        $GLOBALS['faults'][$case['cleanupPhase']] = new $kind('cleanup fault');
    }
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\'.(($case['kind'] ?? 'file') === 'file'
            ? 'pmssCreatePrivateTempFile' : 'pmssCreatePrivateTempDir'), ['pmss-temp-']);
    $expectedFault = $phase === 'success' ? null
        : ($GLOBALS['faults'][$case['cleanupPhase'] ?? 'unlink'] ?? $GLOBALS['faults'][$phase] ?? null);
    $rows[] = [$result, $caught === $expectedFault, $GLOBALS['node'], $events];
PHP));
    }
}
