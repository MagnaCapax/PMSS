<?php
/** Verify temporary allocation scope before candidate probes, cleanup or directory conversion. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class PrivateTempAllocationScopeSafetyTest extends CaseRowsTestCase
{
    /** Foreign allocator results cannot authorize even guarded cleanup in either caller. */
    public function testOutOfScopeAllocationsStopBeforeCandidateProbes(): void
    {
        $paths = ['/outside/pmss-temp-token', '/fixture-other/pmss-temp-token',
            '/fixture/nested/pmss-temp-token', '/fixture/../pmss-temp-token',
            'pmss-temp-token', '/fixture/other-token', '/fixture/xpmss-temp-token', '/fixture'];
        $this->assertSame(array_fill(0, count($paths) * 2, [null, $this->baseEvents()]),
            $this->pmssRunObservationCasesFixture($this->fixture(), $paths, <<<'PHP'
foreach (['file', 'directory'] as $kind) foreach ($cases as $path) $rows[] = allocationObserve($kind, $path, '/fixture/pmss-temp-token');
PHP));
    }

    /** Refused allocations cannot reach pending metadata, mutation or cleanup faults. */
    public function testRefusedAllocationsIgnorePendingCandidateAndCleanupFaults(): void
    {
        $paths = [null, false, '', "\0", "/fixture/pmss-temp-\0", '/outside/pmss-temp-token',
            '/fixture-other/pmss-temp-token', '/fixture/nested/pmss-temp-token',
            '/fixture/../pmss-temp-token', 'pmss-temp-token', '/fixture/other-token', '/fixture'];
        $this->assertSame(array_fill(0, count($paths) * 4, [null, $this->baseEvents()]),
            $this->pmssRunObservationCasesFixture($this->fixture(), $paths, <<<'PHP'
foreach (['file', 'directory'] as $kind) foreach (['RuntimeException', 'Error'] as $type) {
    $GLOBALS['faults'] = [];
    foreach (['link', 'candidate-real', 'file', 'cleanup-check', 'unlink', 'mkdir', 'chmod', 'rmdir', 'log'] as $phase) {
        $GLOBALS['faults'][$phase] = new $type('unreachable candidate fault');
    }
    foreach ($cases as $path) $rows[] = allocationObserve($kind, $path, '/fixture/pmss-temp-token');
}
PHP));
    }

    /** Literal suffix bytes stay intact after scope acceptance. */
    public function testDirectChildrenRetainTheirBytesAndOwnership(): void
    {
        $paths = ['/fixture/pmss-temp-token', '/fixture/pmss-temp-0',
            '/fixture/pmss-temp-with spaces', "/fixture/pmss-temp-tail\t", "/fixture/pmss-temp-tail\n"];
        $expected = [];
        foreach ($paths as $path) $expected[] = [$path,
            array_merge($this->baseEvents(), ['link', 'candidate-real', 'file'])];
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture(
            $this->fixture(), $paths, <<<'PHP'
    $rows[] = allocationObserve('file', $case, $case);
PHP));
    }

    /** Scope acceptance retains the existing cleanup when canonical validation fails. */
    public function testInScopeCandidatesKeepGuardedFailureCleanup(): void
    {
        $events = array_merge($this->baseEvents(), ['link', 'candidate-real']);
        $this->assertSame([
            [null, array_merge($events, ['cleanup-check', 'unlink'])],
            [null, array_merge($events, ['file', 'cleanup-check', 'unlink'])],
        ], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode([
    allocationObserve('file', '/fixture/pmss-temp-token', false),
    allocationObserve('file', '/fixture/pmss-temp-token', '/outside/pmss-temp-token'),
]);
PHP));
    }

    /** Accepted file ownership still leads to the same private directory conversion. */
    public function testInScopeDirectoryKeepsModesAndOperationOrder(): void
    {
        $this->assertSame(['/fixture/pmss-temp-token', array_merge($this->baseEvents(),
            ['link', 'candidate-real', 'file', 'unlink', ['mkdir', 0700], 'link', ['chmod', 0700],
                'base-real', 'directory', 'writable', 'link', 'candidate-real', 'directory'])],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(allocationObserve('directory', '/fixture/pmss-temp-token', '/fixture/pmss-temp-token'));
PHP));
    }

    /** Expected allocation preflight; no candidate observation belongs to this trace. */
    private function baseEvents(): array
    {
        return ['base-real', 'directory', 'writable', 'allocate'];
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php without host filesystem operations. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('PrivateTempAllocationScopeFixture', 'scripts/lib/runtime/filesystemTemp.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'.<<<'PHP'
function sys_get_temp_dir() { return '/fixture'; }
function realpath($path) {
    return observe($path === '/fixture' ? 'base-real' : 'candidate-real',
        $path === '/fixture' ? '/fixture' : $GLOBALS['canonical']);
}
function is_dir($path) { return observe('directory', true); }
function is_writable($path) { return observe('writable', true); }
function is_link($path) { return observe('link', false); }
function is_file($path) { return observe('file', true); }
function tempnam($base, $prefix) { return observe('allocate', $GLOBALS['allocated']); }
function pmssRegularFilePathIsReadable($path) { return observe('cleanup-check', true); }
function unlink($path) { return observe('unlink', true); }
function mkdir($path, $mode) { return observe(['mkdir', $mode], true, 'mkdir'); }
function chmod($path, $mode) { return observe(['chmod', $mode], true, 'chmod'); }
function rmdir($path) { return observe('rmdir', true); }
function logMessage($message) { observe('log'); }
function allocationObserve($kind, $allocated, $canonical) {
    $GLOBALS['allocated'] = $allocated; $GLOBALS['canonical'] = $canonical;
    return operationObserve(__NAMESPACE__.'\\'.($kind === 'file'
        ? 'pmssCreatePrivateTempFile' : 'pmssCreatePrivateTempDir'), ['pmss-temp-']);
}
PHP
        );
    }
}
