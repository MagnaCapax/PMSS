<?php
/** Verify native mutation success before private temporary directory ownership transfers. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';

class PrivateTempMutationEvidenceSafetyTest extends FunctionObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    /** Containers cannot grant mutation success, trigger conversion hooks, or transfer stream ownership. */
    public function testContainerMutationResultsKeepRefusalsAndBorrowedStreams(): void
    {
        $this->assertSame([array_merge(
            array_fill(0, 9, [null, 'file', ['allocate', 'unlink', 'cleanup-check', 'unlink']]),
            array_fill(0, 9, [null, 'foreign-directory', ['allocate', 'unlink', ['mkdir', 0700], 'cleanup-check']]),
            array_fill(0, 9, [null, null, ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'rmdir']]), [0]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture()
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'
            .TextContainerTestCase::pmssTextContainerRowsSource('true', <<<'PHP'
    \fwrite($stream, 'borrowed'); \rewind($stream);
    foreach (['unlink', 'mkdir', 'chmod'] as $phase) {
        foreach ($containers as $value) $rows[] = mutationObserve($phase, $value);
    }
    $rows[] = \ftell($stream);
PHP)));
    }

    public function testMalformedMutationResultsCannotAuthorizeLaterWorkOrForeignCleanup(): void
    {
        $this->assertSame(array_merge(
            array_fill(0, 16, [null, 'file', ['allocate', 'unlink', 'cleanup-check', 'unlink']]),
            array_fill(0, 16, [null, 'foreign-directory', ['allocate', 'unlink', ['mkdir', 0700], 'cleanup-check']]),
            array_fill(0, 16, [null, null, ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'rmdir']])
        ), $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$values = [false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true', [], [true], new \stdClass()];
foreach (['unlink', 'mkdir', 'chmod'] as $phase) {
    foreach ($values as $value) $rows[] = mutationObserve($phase, $value);
}
PHP));
    }

    public function testNativeSuccessPreservesModeScopeChecksAndOwnershipTransfer(): void
    {
        $this->assertSame(array_fill(0, 3, ['/fixture/pmss-temp-token', 'directory',
            ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'verify']]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (['unlink', 'mkdir', 'chmod'] as $phase) $rows[] = mutationObserve($phase, true);
PHP));
    }

    public function testMutationThrowablesRetainCleanupAndOriginalIdentity(): void
    {
        $expected = [];
        foreach ([['file', ['allocate', 'unlink', 'cleanup-check', 'unlink']],
            [null, ['allocate', 'unlink', ['mkdir', 0700], 'cleanup-check']],
            [null, ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'rmdir']]] as [$node, $events]) {
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $node, $events]));
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (['unlink', 'mkdir', 'chmod'] as $phase) {
    foreach (caseKinds([$phase => 'mutation fault']) as $type) {
        $GLOBALS['node'] = 'file';
        $GLOBALS['value'] = true;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']);
        $rows[] = [$result, $caught === $GLOBALS['faults'][$phase], $GLOBALS['node'], $events];
    }
}
PHP));
    }

    /** Refusals and live faults skip later mutation stages; fresh acquisition still transfers ownership. */
    public function testPendingMutationFaultsRetainCleanupAndPermitFreshAcquisition(): void
    {
        $cases = [
            ['unlink', ['mkdir', 'link', 'chmod', 'verify', 'rmdir'], 'file', 'file',
                ['allocate', 'unlink', 'cleanup-check', 'unlink']],
            ['mkdir', ['link', 'chmod', 'verify', 'rmdir'], 'foreign-directory', null,
                ['allocate', 'unlink', ['mkdir', 0700], 'cleanup-check']],
            ['chmod', ['verify'], null, null,
                ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'rmdir']],
        ];
        $expected = [];
        foreach ($cases as [$phase, $later, $refusedNode, $faultNode, $events]) {
            foreach ([null, 'RuntimeException', 'Error'] as $kind) foreach ([0, 1] as $pending) {
                $expected[] = [[null, true, $kind === null ? $refusedNode : $faultNode, $events],
                    ['/fixture/pmss-temp-token', 'directory',
                        ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'verify']]];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().
            \pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$phase, $later] = $case;
    foreach (\pmssTestingFaults('mutation fault', true) as $failure) foreach (\pmssTestingFaults('pending mutation') as $pending) {
        $GLOBALS['faults'] = array_fill_keys($later, $pending);
        if ($failure !== null) $GLOBALS['faults'][$phase] = $failure;
        $GLOBALS['phase'] = $phase; $GLOBALS['value'] = false; $GLOBALS['node'] = 'file';
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']);
        $failed = [$result, $caught === $failure, $GLOBALS['node'], $events];
        // Clear injected failures only; acquisition itself must rebuild and retain its next candidate.
        $GLOBALS['faults'] = [];
        $rows[] = [$failed, mutationObserve($phase, true)];
    }
PHP
        )));
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php mutations without filesystem operations. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('PrivateTempMutationFixture', ['pmssPrivateTempPrefixIsSafe', 'pmssCreatePrivateTempDir'],
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe('allocate', '/fixture/pmss-temp-token'); }
function unlink($path) {
    $result = observe('unlink', $GLOBALS['phase'] === 'unlink' ? $GLOBALS['value'] : true);
    if ($result === true) $GLOBALS['node'] = null;
    return $result;
}
function mkdir($path, $mode) {
    $result = observe(['mkdir', $mode], $GLOBALS['phase'] === 'mkdir' ? $GLOBALS['value'] : true, 'mkdir');
    // Another actor may occupy the name when our creation did not succeed.
    $GLOBALS['node'] = $result === true ? 'directory' : 'foreign-directory';
    return $result;
}
function is_link($path) { return observe('link', false); }
function chmod($path, $mode) {
    return observe(['chmod', $mode], $GLOBALS['phase'] === 'chmod' ? $GLOBALS['value'] : true, 'chmod');
}
function pmssPrivateTempDirRealpath($path, $prefix) { return observe('verify', $path); }
function pmssRegularFilePathIsReadable($path) { return observe('cleanup-check', $GLOBALS['node'] === 'file'); }
function rmdir($path) { observe('rmdir'); $GLOBALS['node'] = null; return true; }
function mutationObserve($phase, $value) {
    $GLOBALS['phase'] = $phase; $GLOBALS['value'] = $value; $GLOBALS['node'] = 'file';
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']);
    return [$result, $GLOBALS['node'], $events];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe', 'operationObserve', 'operationCaptureObserve', 'caseKinds']);
    }
}
