<?php
/** Verify benchmark target refusal and path forwarding without host filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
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

    /** Export scripts/lib/storageBenchmark/cli.php validation into intercepted filesystem operations. */
    private function observe(array $cases): array
    {
        $script = <<<'PHP'
namespace BenchmarkTargetInputFixture;
function storageBenchmarkFail($message) { throw new \RuntimeException($message); }
function pmssPathSegmentsAreSafe(...$arguments) {
    $GLOBALS['events'][] = array_merge(['segments'], $arguments);
    return $GLOBALS['case'][2] ?? true;
}
function is_dir($path) {
    $GLOBALS['events'][] = ['directory', $path];
    return $GLOBALS['case'][3] ?? true;
}
function is_writable($path) {
    $GLOBALS['events'][] = ['writable', $path];
    return $GLOBALS['case'][4] ?? true;
}
PHP;
        $script .= \pmssTestingFunctionExports(['storageBenchmarkRequireTargetDir'], 'BenchmarkTargetInputFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
// Surface notices as failures, including accidental indexing of an empty target.
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
foreach ($cases as $case) {
    $GLOBALS['case'] = $case;
    $GLOBALS['events'] = [];
    $result = $error = null;
    try { $result = storageBenchmarkRequireTargetDir($case[0], $case[1]); }
    catch (\RuntimeException $failure) { $error = $failure->getMessage(); }
    $rows[] = [$result, $error, $GLOBALS['events']];
}
restore_error_handler();
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
