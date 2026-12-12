<?php
/** Verify benchmark target refusal and path forwarding without host filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/storageBenchmark.php';

class StorageBenchmarkTargetInputSafetyTest extends TestCase
{
    public function testMalformedAndOptionShapedTargetsFailBeforeFilesystemProbes(): void
    {
        $cases = $expected = [];
        foreach (['', '/', '///', '-', '--', '-fixture', '--help', '--output=fixture',
            '-fixture/', '--/nested', "\0", "/fixture\0", "fixture\rpath", "fixture\npath"] as $target) {
            foreach ([true, false] as $writable) {
                $cases[] = [$target, $writable];
                $expected[] = [null, "Error: unsafe target directory: {$target}\n", []];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testValidTargetsKeepNormalizationAndProbeOrder(): void
    {
        $cases = $expected = [];
        foreach (['/fixture', '/fixture/', '/fixture//', 'fixture', 'fixture/nested',
            'fixture/-nested', '/-fixture', ' spaced fixture '] as $target) {
            foreach ([true, false] as $writable) {
                $cases[] = [$target, $writable];
                $path = rtrim($target, '/');
                $events = [['segments', $path, true, true, true, true], ['directory', $path]];
                if ($writable) $events[] = ['writable', $path];
                $expected[] = [$path, null, $events];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testExistingFilesystemRefusalsKeepTheirErrorsAndShortCircuits(): void
    {
        $this->assertSame([
            [null, "Error: unsafe target directory: /fixture\n", [
                ['segments', '/fixture', true, true, true, true]]],
            [null, "Error: target not writable: /fixture\n", [
                ['segments', '/fixture', true, true, true, true], ['directory', '/fixture']]],
            [null, "Error: target not found: /fixture\n", [
                ['segments', '/fixture', true, true, true, true], ['directory', '/fixture']]],
            [null, "Error: target not writable: /fixture\n", [
                ['segments', '/fixture', true, true, true, true], ['directory', '/fixture'], ['writable', '/fixture']]],
            ['/fixture', null, [
                ['segments', '/fixture', true, true, true, true], ['directory', '/fixture']]],
        ], $this->observe([
            ['/fixture', true, false], ['/fixture', true, true, false],
            ['/fixture', false, true, false], ['/fixture', true, true, true, false],
            ['/fixture', false, true, true, false],
        ]));
    }

    public function testUnknownFilesystemEvidenceCannotAuthorizeABenchmarkTarget(): void
    {
        $cases = $expected = [];
        $directory = [['segments', '/fixture', true, true, true, true], ['directory', '/fixture']];
        foreach ([null, false, 0, 1, -1, 0.0, 1.0, '', '0', '1', [], ['1']] as $value) {
            foreach ([true, false] as $writable) {
                $cases[] = ['/fixture', $writable, true, $value];
                $expected[] = [null, 'Error: target '.($writable ? 'not writable' : 'not found').": /fixture\n", $directory];
            }
            $cases[] = ['/fixture', true, true, true, $value];
            $expected[] = [null, "Error: target not writable: /fixture\n",
                array_merge($directory, [['writable', '/fixture']])];
            // Read-only mode must still ignore access evidence without probing it.
            $cases[] = ['/fixture', false, true, true, $value];
            $expected[] = ['/fixture', null, $directory];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Export scripts/lib/storageBenchmark/cli.php validation into intercepted filesystem operations. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkTargetInputFixture', ['observe', 'operationObserve']);
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function storageBenchmarkFail($message) { throw new \RuntimeException($message); }
function pmssPathSegmentsAreSafe(...$arguments) {
    return observe(array_merge(['segments'], $arguments), $GLOBALS['case'][2] ?? true, 'segments');
}
function is_dir($path) {
    return observe(['directory', $path], array_key_exists(3, $GLOBALS['case']) ? $GLOBALS['case'][3] : true, 'directory');
}
function is_writable($path) {
    return observe(['writable', $path], array_key_exists(4, $GLOBALS['case']) ? $GLOBALS['case'][4] : true, 'writable');
}
PHP;
        $script .= \pmssTestingFunctionExports(['storageBenchmarkRequireTargetDir'], 'BenchmarkTargetInputFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
// Surface notices as failures, including accidental indexing of an empty target.
\PMSS\Testing\ProcessFixture\warningsThrow();
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    [[$result, $error], $events] = operationObserve('pmssTestingOperationMessageCapture',
        [__NAMESPACE__.'\\storageBenchmarkRequireTargetDir', [$case[0], $case[1]], \RuntimeException::class]);
    $rows[] = [$result, $error, $events];
}
restore_error_handler();
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
