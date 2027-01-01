<?php
/** Guard allocated and canonical workspace paths before probes, ownership transfer or removal. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class PrivateTempCanonicalInputSafetyTest extends CaseRowsTestCase
{
    /** Malformed text must stop before later probes, while retaining required cleanup and diagnostics. */
    public function testMalformedPathsIgnorePendingDownstreamFaults(): void
    {
        $base = ['base-real', 'directory-probe', 'writable'];
        $cases = [
            ['base', ['directory-probe', 'writable', 'allocate'], [null, ['base-real']]],
            ['allocate-file', ['link', 'candidate-real', 'cleanup-check', 'unlink'], [null, array_merge($base, ['allocate'])]],
            ['allocate-directory', ['link', 'candidate-real', 'cleanup-check', 'unlink'], [null, array_merge($base, ['allocate'])]],
            ['file', ['file-probe', 'run'], [null, array_merge($base, ['allocate', 'link', 'candidate-real', 'cleanup-check', 'unlink'])]],
            ['directory', ['target-directory', 'run'], [null, array_merge($base, ['link', 'candidate-real', 'log'])]],
            ['remove', ['target-directory', 'run'], [1, array_merge($base, ['link', 'candidate-real', 'log'])]],
        ];
        $expected = [];
        foreach ($cases as $case) array_push($expected, ...array_fill(0, 10, $case[2]));
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixtureScript(), $cases, <<<'PHP'
    foreach (['RuntimeException', 'Error'] as $type) {
        $GLOBALS['faults'] = [];
        foreach ($case[1] as $phase) $GLOBALS['faults'][$phase] = new $type('unreachable path fault');
        foreach ([null, false, '', "\0", "/fixture/\0token"] as $value) $rows[] = runCase($case[0], $value);
    }
PHP));
    }

    public function testMalformedCanonicalObservationsRefuseWithoutConversionOrRemoval(): void
    {
        [$rows, $live, $closed, $casts, $exceptions, $errors] = $this->pmssRunTextContainerRowsFixture(
            $this->fixtureScript().'\\PMSS\\Testing\\ProcessFixture\\warningsThrow();', '/fixture/pmss-temp-token', <<<'PHP'
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', "\0", "/fixture/\0token"],
        $containers);
    foreach (['base', 'allocate-file', 'allocate-directory', 'file', 'directory', 'remove'] as $mode) {
        foreach ($values as $value) $rows[$mode][] = runCase($mode, $value);
    }
PHP);
        $this->assertSame([true, false, 0, 0, 0], [$live, $closed, $casts, $exceptions, $errors]);
        $base = ['base-real', 'directory-probe', 'writable'];
        $expected = [
            'base' => [null, ['base-real']],
            'allocate-file' => [null, array_merge($base, ['allocate'])],
            'allocate-directory' => [null, array_merge($base, ['allocate'])],
            'file' => [null, array_merge($base, ['allocate', 'link', 'candidate-real', 'cleanup-check', 'unlink'])],
            'directory' => [null, array_merge($base, ['link', 'candidate-real', 'log'])],
            'remove' => [1, array_merge($base, ['link', 'candidate-real', 'log'])],
        ];
        foreach ($expected as $mode => $row) {
            $this->assertSame(array_fill(0, 22, $row), $rows[$mode], $mode);
        }
    }

    public function testValidCanonicalTextPreservesOwnershipAndRemovalCommand(): void
    {
        $base = ['base-real', 'directory-probe', 'writable'];
        $directory = array_merge($base, ['link', 'candidate-real', 'directory-probe']);
        $this->assertSame([
            ['/fixture', $base],
            ['/fixture/pmss-temp-token', array_merge($base, ['allocate', 'link', 'candidate-real', 'file-probe'])],
            ['/fixture/pmss-temp-token', $directory],
            [0, array_merge($directory, [['run', 'fixture removal', "rm -rf '/fixture/pmss-temp-token'"]])],
        ], $this->pmssRunCaseRowsFixture($this->fixtureScript(), ['base', 'file', 'directory', 'remove'], <<<'PHP'
    $mode = $case;
    $rows[] = runCase($mode, $mode === 'base' ? '/fixture/' : '/fixture/pmss-temp-token');
PHP));
    }

    public function testValidAllocatedPathsRetainBytesAndProbeOrder(): void
    {
        $paths = ['/fixture/pmss-temp-token', '/fixture/pmss-temp-0',
            '/fixture/pmss-temp-with spaces', "/fixture/pmss-temp-tail\t", "/fixture/pmss-temp-tail\n"];
        $expected = [];
        foreach ($paths as $path) $expected[] = [$path,
            ['base-real', 'directory-probe', 'writable', 'allocate', 'link', 'candidate-real', 'file-probe']];
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixtureScript(), $paths, <<<'PHP'
    $rows[] = runCase('allocate-file', $case);
PHP
        ));
    }

    public function testFailedAndOutOfScopeCanonicalPathsKeepExistingRefusals(): void
    {
        $base = ['base-real', 'directory-probe', 'writable'];
        $this->assertSame([
            [null, ['base-real']],
            [null, array_merge($base, ['allocate', 'link', 'candidate-real', 'cleanup-check', 'unlink'])],
            [null, array_merge($base, ['link', 'candidate-real', 'log'])],
            [null, array_merge($base, ['allocate', 'link', 'candidate-real', 'file-probe', 'cleanup-check', 'unlink'])],
            [1, array_merge($base, ['link', 'candidate-real', 'directory-probe', 'log'])],
        ], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
echo json_encode([runCase('base', '/'), runCase('file', false), runCase('directory', false),
    runCase('file', '/outside/pmss-temp-token'), runCase('remove', '/fixture/nested/pmss-temp-token')]);
PHP));
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php without filesystem writes or shell execution. */
    private function fixtureScript(): string
    {
        return $this->pmssObservationLibraryFixture('PrivateTempCanonicalFixture', 'scripts/lib/runtime/filesystemTemp.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function sys_get_temp_dir() { return '/fixture'; }
function realpath($path) {
    $base = $path === '/fixture';
    return observe($base ? 'base-real' : 'candidate-real',
        $base && $GLOBALS['mode'] !== 'base' ? '/fixture' : $GLOBALS['canonical']);
}
function is_dir($path) { return observe('directory-probe', true, $path === '/fixture' ? 'directory-probe' : 'target-directory'); }
function is_writable($path) { return observe('writable', true); }
function is_file($path) { return observe('file-probe', true); }
function is_link($path) { return observe('link', false); }
function tempnam($base, $prefix) {
    // Allocator corruption must stop before canonicalization, including for directory callers.
    return observe('allocate', strpos($GLOBALS['mode'], 'allocate-') === 0
        ? $GLOBALS['canonical'] : '/fixture/pmss-temp-token');
}
function pmssRegularFilePathIsReadable($path) { return observe('cleanup-check', true); }
function unlink($path) { return observe('unlink', true); }
function runCase($mode, $canonical) {
    $GLOBALS['mode'] = $mode; $GLOBALS['canonical'] = $canonical;
    $logger = static function ($message) { observe('log'); };
    [$function, $arguments] = [
        'base' => ['pmssPrivateTempBaseDirRealpath', []], 'file' => ['pmssCreatePrivateTempFile', ['pmss-temp-']],
        'allocate-file' => ['pmssCreatePrivateTempFile', ['pmss-temp-']],
        'allocate-directory' => ['pmssCreatePrivateTempDir', ['pmss-temp-']],
        'directory' => ['pmssPrivateTempDirRealpath', ['/fixture/pmss-temp-token', 'pmss-temp-', $logger]],
    ][$mode] ?? ['pmssRemovePrivateTempDir', ['/fixture/pmss-temp-token', 'pmss-temp-', 'fixture removal', $logger,
        static function ($description, $command) { return observe(['run', $description, $command], 0, 'run'); }]];
    return operationObserve(__NAMESPACE__.'\\'.$function, $arguments);
}
PHP);
    }
}
