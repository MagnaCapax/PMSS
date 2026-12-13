<?php
/** Verify storage benchmark matcher evidence without host probes or benchmark execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../storageBenchmark.php';

class StorageBenchmarkMatcherEvidenceSafetyTest extends TestCase
{
    public function testUnknownNoMatchEvidenceStopsAllThreePathBoundaries(): void
    {
        $values = [false, null, true, '0', '1', 0.0, 1.0, -1, 2, [], [0]];
        $this->assertSame(array_fill(0, count($values) + 3, $this->refusals()),
            $this->pmssRunInlinePhpJson($this->fixture().'$values = '.var_export($values, true).';'.<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('0');
$values = array_merge($values, [$stream, new \stdClass(),
    \pmssTestingStringableValue('0', new \RuntimeException('unexpected conversion'))]);
$rows = [];
foreach ($values as $evidence) $rows[] = paths();
if (\ftell($stream) !== 0) throw new \RuntimeException('consumed evidence');
\fclose($stream);
echo json_encode($rows);
PHP));
    }

    public function testNativeNoMatchPreservesNormalizationAndPreparationOrder(): void
    {
        $expected = [];
        foreach (['/fixture', '/fixture/', 'fixture', 'fixture/-nested', ' spaced fixture '] as $path) {
            $expected[] = [[rtrim($path, '/'), null, ['segments', 'directory', 'writable']],
                [null, 'stop before allocation', [['free', 'df -PB1 '.escapeshellarg($path)
                    .' | awk '.escapeshellarg('NR==2 {print $4}')]]], [true, null, ['segments']]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$evidence = 0;
$rows = [];
foreach (['/fixture', '/fixture/', 'fixture', 'fixture/-nested', ' spaced fixture '] as $path) $rows[] = paths($path);
echo json_encode($rows);
PHP));
    }

    public function testNativeForbiddenBytesKeepTheirExistingRefusals(): void
    {
        $expected = [];
        foreach (["/fixture\r", "/fixture\n", "/fixture\0", '/fixture'] as $path) {
            $expected[] = $this->refusals($path);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (["/fixture\r", "/fixture\n", "/fixture\0", '/fixture'] as $path) {
    $evidence = $path === '/fixture' ? 1 : 'native';
    $rows[] = paths($path, '/dev'.$path);
}
echo json_encode($rows);
PHP));
    }

    public function testOnlyNativeSummarySuccessCanPublishPopulatedCaptures(): void
    {
        $this->assertSame([array_fill(0, 39, ['rc' => 0, 'mbps' => null, 'secs' => null]),
            [['rc' => 0, 'mbps' => 2.1, 'secs' => 0.5], ['rc' => 0, 'mbps' => 2.1, 'secs' => 0.5]]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = $valid = [];
foreach (['populated', 'empty', 'missing'] as $captureMode) {
    foreach ([false, null, true, '1', 1.0, 0, -1, 2, [], [1], '', INF, NAN] as $evidence) {
        $rows[] = storageBenchmarkDdSeqread('/dev/fixture', 2, 3);
    }
}
$captureMode = 'populated';
foreach ([1, 'native'] as $evidence) $valid[] = storageBenchmarkDdSeqread('/dev/fixture', 2, 3);
echo json_encode([$rows, $valid], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentityAcrossEveryBoundary(): void
    {
        $this->assertSame(array_fill(0, 8, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('matcher fault'), new \Error('matcher fault')] as $fault) {
    foreach (calls() as [$function, $arguments]) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$function, $arguments);
        $rows[] = $caught === $fault;
    }
}
echo json_encode($rows);
PHP));
    }

    private function refusals(string $path = '/fixture'): array
    {
        return [[null, "Error: unsafe target directory: {$path}\n", []],
            [null, "Error: unsafe target directory: {$path}\n", []], [false, null, []]];
    }

    /**
     * Intercept scripts/lib/storageBenchmark/cli.php, scripts/lib/storageBenchmark/file.php
     * and scripts/lib/storageBenchmark/device.php before host I/O or allocation.
     */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkMatcherEvidenceFixture', ['operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
$evidence = 'native'; $captureMode = 'populated'; $fault = null;
function preg_match($pattern, $subject, &$matches = null) {
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    $result = \preg_match($pattern, $subject, $matches);
    if ($GLOBALS['captureMode'] === 'empty') $matches = [];
    if ($GLOBALS['captureMode'] === 'missing') $matches = null;
    return $GLOBALS['evidence'] === 'native' ? $result : $GLOBALS['evidence'];
}
function pmssPathSegmentsAreSafe(...$arguments) { $GLOBALS['events'][] = 'segments'; return true; }
function is_dir($path) { $GLOBALS['events'][] = 'directory'; return true; }
function is_writable($path) { $GLOBALS['events'][] = 'writable'; return true; }
function storageBenchmarkFail($message) { throw new \RuntimeException($message); }
function storageBenchmarkRequireCommandField($command, $label, $positive) {
    $GLOBALS['events'][] = ['free', $command]; throw new \RuntimeException('stop before allocation');
}
function runCommand($command, $verbose) {
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => 'copied, 0.5 s, 2.1 MB/s']; return 0;
}
function calls($path = '/fixture', $device = '/dev/fixture') {
    return [['storageBenchmarkRequireTargetDir', [$path]],
        ['storageBenchmarkRunFileTests', [$path, '', '', '', '', '', '', 4096, 1]],
        ['storageBenchmarkDevicePathIsSafe', [$device]], ['storageBenchmarkDdSeqread', [$device, 2, 3]]];
}
function paths($path = '/fixture', $device = '/dev/fixture') {
    $rows = [];
    foreach (array_slice(calls($path, $device), 0, 3) as [$function, $arguments]) {
        [[$result, $message], $events] = operationObserve('pmssTestingOperationMessageCapture',
            [__NAMESPACE__.'\\'.$function, $arguments]);
        $rows[] = [$result, $message, $events];
    }
    return $rows;
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .\pmssTestingFunctionExports(['storageBenchmarkRequireTargetDir', 'storageBenchmarkRunFileTests',
                'storageBenchmarkDevicePathIsSafe', 'storageBenchmarkDdSeqread'], 'BenchmarkMatcherEvidenceFixture');
    }
}
