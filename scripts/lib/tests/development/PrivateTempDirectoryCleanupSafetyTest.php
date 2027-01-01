<?php
/** Verify private-directory acquisition cleanup failures and throwable precedence without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';

class PrivateTempDirectoryCleanupSafetyTest extends FunctionObservationTestCase
{
    /** A nonempty or unremovable directory stays rejected; cleanup never retries or escalates. */
    public function testRejectedDirectoriesKeepBestEffortEmptyDirectoryCleanup(): void
    {
        $cases = $expected = [];
        foreach (['link', 'chmod', 'verify'] as $phase) {
            foreach ([false, null, 0, 1, '', '1', [], true] as $cleanup) {
                $cases[] = [$phase, $cleanup, null, null];
                $expected[] = [null, true, $cleanup === true ? null : 'directory', $this->events($phase)];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Both throwable families survive a successful or failed best-effort cleanup unchanged. */
    public function testValidationFaultsPreserveIdentityAfterDirectoryCleanup(): void
    {
        $cases = $expected = [];
        foreach (['link', 'chmod', 'verify'] as $phase) {
            foreach (['RuntimeException', 'Error'] as $kind) {
                foreach ([false, true] as $cleanup) {
                    $cases[] = [$phase, $cleanup, $kind, null];
                    $expected[] = [null, true, $cleanup ? null : 'directory', $this->events($phase)];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** A finalizer fault wins over a refusal or earlier fault, with no second removal attempt. */
    public function testCleanupFaultsKeepNormalFinallyThrowablePrecedence(): void
    {
        $cases = $expected = [];
        foreach (['link', 'chmod', 'verify'] as $phase) {
            foreach ([null, 'RuntimeException', 'Error'] as $primary) {
                foreach (['RuntimeException', 'Error'] as $cleanup) {
                    $cases[] = [$phase, false, $primary, $cleanup];
                    $expected[] = [null, true, 'directory', $this->events($phase)];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Armed cleanup faults must stay unreachable after successful ownership transfer. */
    public function testRetainedDirectoriesNeverEnterTheCleanupLifetime(): void
    {
        $cases = [];
        foreach ([null, 'RuntimeException', 'Error'] as $cleanup) $cases[] = ['success', false, null, $cleanup];
        $this->assertSame(array_fill(0, 3, ['/fixture/pmss-temp-token', true, 'directory', $this->events('success')]),
            $this->observe($cases));
    }

    /** A failed finalizer cannot leak acquisition state into the next successful ownership transfer. */
    public function testRefusalsAndCombinedCleanupFaultsPermitFreshAcquisition(): void
    {
        $cases = $expected = [];
        foreach (['link', 'chmod', 'verify'] as $phase) {
            foreach ([null, 'RuntimeException', 'Error'] as $primary) foreach ([false, true] as $removed) {
                foreach ([null, 'RuntimeException', 'Error'] as $cleanup) {
                    $cases[] = [$phase, $removed, $primary, $cleanup, true];
                    $expected[] = [null, true, $cleanup === null && $removed ? null : 'directory', $this->events($phase)];
                    $expected[] = ['/fixture/pmss-temp-token', true, 'directory', $this->events('success')];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Pin path, private modes and the bounded destructive operation, including short-circuit refusals. */
    private function events(string $phase): array
    {
        $path = '/fixture/pmss-temp-token';
        $events = [['allocate', 'pmss-temp-'], ['unlink', $path], ['mkdir', $path, 0700], ['link', $path]];
        if ($phase !== 'link') $events[] = ['chmod', $path, 0700];
        if ($phase === 'verify' || $phase === 'success') $events[] = ['verify', $path, 'pmss-temp-'];
        if ($phase !== 'success') $events[] = ['rmdir', $path];
        return $events;
    }

    /** Run the real scripts/lib/runtime/filesystemTemp.php directory acquisition with intercepted I/O. */
    private function observe(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('PrivateTempDirectoryCleanupFixture',
            ['pmssPrivateTempPrefixIsSafe', 'pmssCreatePrivateTempDir'], <<<'PHP'
function pmssCreatePrivateTempFile($prefix) {
    $GLOBALS['node'] = 'file';
    return observe(['allocate', $prefix], '/fixture/pmss-temp-token', 'allocate');
}
function unlink($path) { $GLOBALS['node'] = null; return observe(['unlink', $path], true, 'unlink'); }
function mkdir($path, $mode) {
    $GLOBALS['node'] = 'directory';
    return observe(['mkdir', $path, $mode], true, 'mkdir');
}
function is_link($path) { return observe(['link', $path], $GLOBALS['phase'] === 'link', 'link'); }
function chmod($path, $mode) {
    return observe(['chmod', $path, $mode], $GLOBALS['phase'] !== 'chmod', 'chmod');
}
function pmssPrivateTempDirRealpath($path, $prefix) {
    return observe(['verify', $path, $prefix], $GLOBALS['phase'] === 'verify' ? null : $path, 'verify');
}
function pmssRegularFilePathIsReadable($path) { return observe(['cleanup-check', $path], true, 'cleanup-check'); }
function rmdir($path) {
    $result = observe(['rmdir', $path], $GLOBALS['cleanupResult'], 'cleanup');
    if ($result === true) $GLOBALS['node'] = null;
    return $result;
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe', 'operationCaptureObserve']).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$phase, $cleanupResult, $primary, $cleanup] = $case;
    $GLOBALS['faults'] = [];
    if ($primary !== null) $GLOBALS['faults'][$phase] = new $primary('validation fault');
    if ($cleanup !== null) $GLOBALS['faults']['cleanup'] = new $cleanup('cleanup fault');
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']);
    // Success transfers the directory even with a cleanup fault armed; failures preserve exact objects.
    $expectedFault = $phase === 'success' ? null : ($GLOBALS['faults']['cleanup'] ?? $GLOBALS['faults'][$phase] ?? null);
    $rows[] = [$result, $caught === $expectedFault, $GLOBALS['node'], $events];
    if ($case[4] ?? false) {
        // Keep cleanup failures armed; successful ownership transfer must bypass finalization.
        unset($GLOBALS['faults'][$phase]); $GLOBALS['phase'] = 'success';
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']);
        $rows[] = [$result, $caught === null, $GLOBALS['node'], $events];
    }
PHP));
    }
}
