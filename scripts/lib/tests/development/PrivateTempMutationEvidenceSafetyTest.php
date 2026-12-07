<?php
/** Verify native mutation success before private temporary directory ownership transfers. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once __DIR__.'/../../testing/processFixture.php';

class PrivateTempMutationEvidenceSafetyTest extends TestCase
{
    public function testMalformedMutationResultsCannotAuthorizeLaterWorkOrForeignCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$values = [false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true', [], [true], new \stdClass()];
foreach (['unlink', 'mkdir', 'chmod'] as $phase) {
    foreach ($values as $value) $rows[] = mutationObserve($phase, $value);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(
            array_fill(0, 16, [null, 'file', ['allocate', 'unlink', 'cleanup-check', 'unlink']]),
            array_fill(0, 16, [null, 'foreign-directory', ['allocate', 'unlink', ['mkdir', 0700], 'cleanup-check']]),
            array_fill(0, 16, [null, null, ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'rmdir']])
        ), $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeSuccessPreservesModeScopeChecksAndOwnershipTransfer(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['unlink', 'mkdir', 'chmod'] as $phase) $rows[] = mutationObserve($phase, true);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 3, ['/fixture/pmss-temp-token', 'directory',
            ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'verify']]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMutationThrowablesRetainCleanupAndOriginalIdentity(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['unlink', 'mkdir', 'chmod'] as $phase) {
    foreach (caseKinds([$phase => 'mutation fault']) as $type) {
        $GLOBALS['node'] = 'file';
        $GLOBALS['phase'] = $phase; $GLOBALS['value'] = true;
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\pmssCreatePrivateTempDir', ['pmss-temp-']]);
        $rows[] = [$result, $caught === $GLOBALS['faults'][$phase], $GLOBALS['node'], $events];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([['file', ['allocate', 'unlink', 'cleanup-check', 'unlink']],
            [null, ['allocate', 'unlink', ['mkdir', 0700], 'cleanup-check']],
            [null, ['allocate', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700], 'rmdir']]] as [$node, $events]) {
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $node, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php mutations without filesystem operations. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('PrivateTempMutationFixture', ['observe', 'operationObserve', 'caseKinds']).<<<'PHP'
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
PHP;
        return $script.\pmssTestingFunctionExports(['pmssPrivateTempPrefixIsSafe', 'pmssCreatePrivateTempDir'],
            'PrivateTempMutationFixture');
    }
}
