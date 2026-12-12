<?php
/** Guard allocated and canonical workspace paths before probes, ownership transfer or removal. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class PrivateTempCanonicalInputSafetyTest extends TestCase
{
    public function testMalformedCanonicalObservationsRefuseWithoutConversionOrRemoval(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
echo json_encode(\pmssTestingTextContainerCapture('/fixture/pmss-temp-token', static function ($containers) {
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', "\0", "/fixture/\0token"],
        $containers);
    $rows = [];
    foreach (['base', 'allocate-file', 'allocate-directory', 'file', 'directory', 'remove'] as $mode) {
        foreach ($values as $value) $rows[$mode][] = runCase($mode, $value);
    }
    return $rows;
}));
PHP;
        [$rows, $live, $closed, $casts, $exceptions, $errors] = $this->pmssRunInlinePhpJson($script);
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
        $script = $this->fixtureScript().<<<'PHP'
$rows = [];
foreach (['base', 'file', 'directory', 'remove'] as $mode) {
    $rows[] = runCase($mode, $mode === 'base' ? '/fixture/' : '/fixture/pmss-temp-token');
}
echo json_encode($rows);
PHP;
        $base = ['base-real', 'directory-probe', 'writable'];
        $directory = array_merge($base, ['link', 'candidate-real', 'directory-probe']);
        $this->assertSame([
            ['/fixture', $base],
            ['/fixture/pmss-temp-token', array_merge($base, ['allocate', 'link', 'candidate-real', 'file-probe'])],
            ['/fixture/pmss-temp-token', $directory],
            [0, array_merge($directory, [['run', 'fixture removal', "rm -rf '/fixture/pmss-temp-token'"]])],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidAllocatedPathsRetainBytesAndProbeOrder(): void
    {
        $paths = ['/fixture/pmss-temp-token', '/fixture/pmss-temp-0',
            '/fixture/pmss-temp-with spaces', "/fixture/pmss-temp-tail\t", "/fixture/pmss-temp-tail\n"];
        $expected = [];
        foreach ($paths as $path) $expected[] = [$path,
            ['base-real', 'directory-probe', 'writable', 'allocate', 'link', 'candidate-real', 'file-probe']];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixtureScript()
            .'$paths = '.var_export($paths, true).';'.<<<'PHP'
echo json_encode(array_map(static function ($path) { return runCase('allocate-file', $path); }, $paths));
PHP
        ));
    }

    public function testFailedAndOutOfScopeCanonicalPathsKeepExistingRefusals(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
echo json_encode([runCase('base', '/'), runCase('file', false), runCase('directory', false),
    runCase('file', '/outside/pmss-temp-token'), runCase('remove', '/fixture/nested/pmss-temp-token')]);
PHP;
        $base = ['base-real', 'directory-probe', 'writable'];
        $this->assertSame([
            [null, ['base-real']],
            [null, array_merge($base, ['allocate', 'link', 'candidate-real', 'cleanup-check', 'unlink'])],
            [null, array_merge($base, ['link', 'candidate-real', 'log'])],
            [null, array_merge($base, ['allocate', 'link', 'candidate-real', 'file-probe', 'cleanup-check', 'unlink'])],
            [1, array_merge($base, ['link', 'candidate-real', 'directory-probe', 'log'])],
        ], $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php without filesystem writes or shell execution. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('PrivateTempCanonicalFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        $script .= <<<'PHP'
function sys_get_temp_dir() { return '/fixture'; }
function realpath($path) {
    $base = $path === '/fixture';
    return observe($base ? 'base-real' : 'candidate-real',
        $base && $GLOBALS['mode'] !== 'base' ? '/fixture' : $GLOBALS['canonical']);
}
function is_dir($path) { return observe('directory-probe', true); }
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
        static function ($description, $command) { return observe(['run', $description, $command], 0); }]];
    return operationObserve(__NAMESPACE__.'\\'.$function, $arguments);
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/runtime/filesystemTemp.php', 'PrivateTempCanonicalFixture');
    }
}
