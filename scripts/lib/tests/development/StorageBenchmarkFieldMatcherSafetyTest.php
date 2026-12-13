<?php
/** Verify benchmark command-field matcher evidence without commands or filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../storageBenchmark.php';

class StorageBenchmarkFieldMatcherSafetyTest extends TestCase
{
    /** Unknown results cannot authorize either a text field or a positive integer. */
    public function testUnknownEvidenceUsesExistingUnavailableAndRequiredFieldFailures(): void
    {
        $values = [false, null, true, 1, '0', '1', 0.0, 1.0, -1, 2, [], [0], '', INF, NAN];
        $expected = [];
        foreach (array_merge($values, [null, null, null]) as $unused) {
            foreach ([false, true] as $required) foreach ([false, true] as $positive) {
                $expected[] = [null, $required ? "Error: failed to read fixture field.\n" : null,
                    $this->events('001048576')];
            }
        }
        $this->assertSame([$expected, true, 0, 0], $this->pmssRunInlinePhpJson($this->fixture()
            .'$values = '.var_export($values, true).';'.<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('0');
$text = \pmssTestingStringableValue('0');
$values = array_merge($values, [$stream, new \stdClass(), $text]);
$rows = [];
foreach ($values as $evidence) {
    foreach ([false, true] as $required) foreach ([false, true] as $positive) {
        $rows[] = fieldObserve($positive, $required);
    }
}
echo json_encode([$rows, is_resource($stream), \ftell($stream), $text->calls]);
\fclose($stream);
PHP));
    }

    /** Native results retain trimming, internal-byte rejection and positive-integer bounds. */
    public function testNativeMatchingPreservesFieldBytesAndValidation(): void
    {
        $cases = [[" \t001048576\r\n", '001048576', '001048576'], [" ext4\n", 'ext4', null],
            ['/dev/fixture', '/dev/fixture', null], ['0', '0', null], ['-1', '-1', null],
            ["1048\n576", null, null], ["1048\r576", null, null],
            [(string) PHP_INT_MAX, (string) PHP_INT_MAX, (string) PHP_INT_MAX],
            [str_repeat('9', 80), str_repeat('9', 80), null]];
        $expected = [];
        foreach ($cases as [$raw, $text, $integer]) {
            foreach ([false, true] as $required) foreach ([false, true] as $positive) {
                $value = $positive ? $integer : $text;
                $expected[] = [$value, $value === null && $required
                    ? "Error: failed to read fixture field.\n" : null, $this->events(trim($raw))];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .'$cases = '.var_export($cases, true).';'.<<<'PHP'
$evidence = 'native'; $rows = [];
foreach ($cases as [$raw]) {
    $GLOBALS['capture']['stdout'] = $raw;
    foreach ([false, true] as $required) foreach ([false, true] as $positive) {
        $rows[] = fieldObserve($positive, $required);
    }
}
echo json_encode($rows);
PHP));
    }

    /** Observation faults keep their identity through both optional and required reads. */
    public function testMatcherThrowablesPropagateUnchanged(): void
    {
        $this->assertSame(array_fill(0, 8, [true, $this->events('001048576')]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('matcher fault'), new \Error('matcher fault')] as $fault) {
    $GLOBALS['faults'] = ['match' => $fault];
    foreach ([false, true] as $required) foreach ([false, true] as $positive) {
        $GLOBALS['events'] = [];
        [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\'.($required
            ? 'storageBenchmarkRequireCommandField' : 'storageBenchmarkCommandFieldRead'),
            $required ? ['fixture command', 'fixture field', $positive] : ['fixture command', $positive]);
        $rows[] = [$caught === $fault, $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP));
    }

    private function events(string $value): array
    {
        return [['capture', 'fixture command', 30], ['match', '/[\r\n\0]/', $value]];
    }

    /** Export scripts/lib/storageBenchmark.php's reader and its required-field consumer beside shims. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkFieldMatcherFixture', ['observe'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
$capture = ['rc' => 0, 'stdout' => " \t001048576\r\n", 'stderr' => 'diagnostic'];
$evidence = 'native'; $faults = [];
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], $GLOBALS['capture'], 'capture');
}
function preg_match($pattern, $subject, &$matches = null) {
    return observe(['match', $pattern, $subject], $GLOBALS['evidence'] === 'native'
        ? \preg_match($pattern, $subject, $matches) : $GLOBALS['evidence'], 'match');
}
function storageBenchmarkFail($message) { throw new \RuntimeException($message); }
function fieldObserve($positive, $required) {
    $GLOBALS['events'] = [];
    [$value, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\'.($required
        ? 'storageBenchmarkRequireCommandField' : 'storageBenchmarkCommandFieldRead'),
        $required ? ['fixture command', 'fixture field', $positive] : ['fixture command', $positive]);
    return [$value, $caught === null ? null : $caught->getMessage(), $GLOBALS['events']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .\pmssTestingFunctionExports(['storageBenchmarkCommandFieldRead',
                'storageBenchmarkRequireCommandField'], 'BenchmarkFieldMatcherFixture');
    }
}
