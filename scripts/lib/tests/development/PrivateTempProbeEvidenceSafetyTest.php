<?php
/** Verify native filesystem probe evidence before temporary-workspace allocation or removal. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class PrivateTempProbeEvidenceSafetyTest extends TestCase
{
    /** Probe both truthy and falsy corruption; neither establishes filesystem evidence. */
    public function testMalformedProbesCannotAuthorizeAllocationOwnershipOrRemoval(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$values = [null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true', [], [true], new \stdClass()];
foreach (['base-dir', 'base-write', 'file-link', 'file-type', 'create-link', 'directory-link', 'directory-type'] as $phase) {
    foreach ($values as $value) $rows[] = probeObserve($phase, $value);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($this->refusals() as $row) $expected = array_merge($expected, array_fill(0, 15, $row));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Native refusals use the same guarded cleanup as malformed observations. */
    public function testNativeNegativeProbesRetainTheirRefusalsAndCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['base-dir', 'base-write', 'file-link', 'file-type', 'create-link', 'directory-link', 'directory-type'] as $phase) {
    $rows[] = probeObserve($phase, strpos($phase, 'link') !== false);
}
echo json_encode($rows);
PHP;
        $this->assertSame($this->refusals(), $this->pmssRunInlinePhpJson($script));
    }

    /** Exercise each positive gate through its caller, including repeated directory validation. */
    public function testNativeSuccessPreservesPathsModesCommandsAndProbeOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([probeObserve('base-dir', true), probeObserve('base-write', true),
    probeObserve('file-link', false), probeObserve('file-type', true), probeObserve('create-link', false),
    probeObserve('directory-link', false), probeObserve('directory-type', true)]);
PHP;
        $base = ['base-real', 'base-dir', 'base-write'];
        $file = array_merge($base, ['allocate', 'file-link', 'candidate-real', 'file-type']);
        $directory = array_merge($base, ['directory-link', 'candidate-real', 'directory-type']);
        $removed = [0, 'file', array_merge($directory,
            [['run', 'fixture removal', "rm -rf '/fixture/pmss-temp-token'"]])];
        $this->assertSame(array_merge(array_fill(0, 4, ['/fixture/pmss-temp-token', 'file', $file]), [
            ['/fixture/pmss-temp-token', 'directory', array_merge($file,
                ['unlink', ['mkdir', 0700], 'create-link', ['chmod', 0700]], $base,
                ['create-link', 'candidate-real', 'directory-type'])],
            $removed, $removed,
        ]), $this->pmssRunInlinePhpJson($script));
    }

    /** Pin refusal order and cleanup independently of the intercepted implementation. */
    private function refusals(): array
    {
        $base = ['base-real', 'base-dir', 'base-write'];
        $file = array_merge($base, ['allocate', 'file-link', 'candidate-real', 'file-type']);
        return [
            [null, 'file', ['base-real', 'base-dir']],
            [null, 'file', $base],
            [null, null, array_merge($base, ['allocate', 'file-link', 'cleanup-check', 'unlink'])],
            [null, null, array_merge($file, ['cleanup-check', 'unlink'])],
            [null, null, array_merge($file, ['unlink', ['mkdir', 0700], 'create-link', 'rmdir'])],
            [1, 'file', array_merge($base, ['directory-link', 'log'])],
            [1, 'file', array_merge($base, ['directory-link', 'candidate-real', 'directory-type', 'log'])],
        ];
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php; no host filesystem probes or mutations occur. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('PrivateTempProbeFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'.<<<'PHP'
function probe($phase, $native) {
    return observe($phase, $GLOBALS['phase'] === $phase ? $GLOBALS['value'] : $native);
}
// Every filesystem primitive is intercepted; node state exposes cleanup ownership.
function sys_get_temp_dir() { return '/fixture'; }
function realpath($path) { return observe($path === '/fixture' ? 'base-real' : 'candidate-real', $path); }
function is_dir($path) { return probe($path === '/fixture' ? 'base-dir' : 'directory-type', true); }
function is_writable($path) { return probe('base-write', true); }
function is_file($path) { return probe('file-type', true); }
function is_link($path) {
    return probe($GLOBALS['mode'] === 'remove' ? 'directory-link'
        : ($GLOBALS['node'] === 'directory' ? 'create-link' : 'file-link'), false);
}
function tempnam($base, $prefix) { return observe('allocate', '/fixture/pmss-temp-token'); }
function pmssRegularFilePathIsReadable($path) { return observe('cleanup-check', $GLOBALS['node'] === 'file'); }
function unlink($path) { $GLOBALS['node'] = null; return observe('unlink', true); }
function mkdir($path, $mode) { $GLOBALS['node'] = 'directory'; return observe(['mkdir', $mode], true, 'mkdir'); }
function chmod($path, $mode) { return observe(['chmod', $mode], true, 'chmod'); }
function rmdir($path) { $GLOBALS['node'] = null; return observe('rmdir', true); }
function logMessage($message) { observe('log'); }
function probeObserve($phase, $value) {
    $GLOBALS['phase'] = $phase; $GLOBALS['value'] = $value; $GLOBALS['node'] = 'file';
    $GLOBALS['mode'] = strpos($phase, 'directory-') === 0 ? 'remove' : ($phase === 'create-link' ? 'create' : 'file');
    [$result, $events] = operationObserve(static function () {
        if ($GLOBALS['mode'] === 'file') return pmssCreatePrivateTempFile('pmss-temp-');
        if ($GLOBALS['mode'] === 'create') return pmssCreatePrivateTempDir('pmss-temp-');
        return pmssRemovePrivateTempDir('/fixture/pmss-temp-token', 'pmss-temp-', 'fixture removal',
            __NAMESPACE__.'\\logMessage', static function ($description, $command) {
                return observe(['run', $description, $command], 0, 'run');
            });
    });
    return [$result, $GLOBALS['node'], $events];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemTemp.php', 'PrivateTempProbeFixture');
    }
}
