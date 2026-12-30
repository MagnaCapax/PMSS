<?php
/** Verify complete-write path refusals and writer contracts without filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeFileWriteInputSafetyTest extends CaseRowsTestCase
{
    public function testUnusablePathsNeverReachEitherWriter(): void
    {
        $this->assertSame(array_fill(0, 60, [false, []]), $this->pmssRunInlinePhpJson($this->writeFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/fixture/output", "/fixture/out\0put", "/fixture/output\0"] as $path) {
    foreach (['', 'payload'] as $bytes) {
        foreach ([null, $writer] as $callback)
        foreach ([null, new \RuntimeException('pending writer fault'), new \Error('pending writer fault')] as $pending) {
            // Invalid selectors must refuse before either writer can observe or throw.
            $GLOBALS['faults'] = ['write' => $pending];
            $GLOBALS['result'] = strlen($bytes);
            $rows[] = operationObserve(__NAMESPACE__.'\\pmssFileWriteComplete', [$path, $bytes, LOCK_EX, $callback]);
        }
    }
}
PHP)
        ));
    }

    public function testValidWritesKeepExactByteCountsFlagsAndCallbackArguments(): void
    {
        $cases = $expected = [];
        // Preserve relative/whitespace paths, binary payloads and strict integer byte accounting.
        foreach (['/fixture/output', 'relative-output', '0', ' '] as $path) {
            foreach ([['', 0], ['payload', 7], ["raw\0bytes", 9]] as [$bytes, $length]) {
                foreach ([false, 0, $length, $length + 1, (string) $length] as $result) {
                    foreach ([0, FILE_APPEND | LOCK_EX] as $flags) {
                        foreach ([false, true] as $custom) $cases[] = [$path, $bytes, $result, $flags, $custom];
                        $expected[] = [$result === $length, [['native', $path, $bytes, $flags]]];
                        $expected[] = [$result === $length, [['callback', $path, $bytes, 2]]];
                    }
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->writeFixture(), $cases, <<<'PHP'
    [$path, $bytes, $result, $flags, $custom] = $case;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssFileWriteComplete', [$path, $bytes, $flags, $custom ? $writer : null]);
PHP));
    }

    public function testMalformedWriteCountsNeverCertifyCompletionOrConvertValues(): void
    {
        $this->assertSame([[], 0, true, 'stream-context'], $this->pmssRunInlinePhpJson($this->writeFixture()
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.\pmssTestingJsonReportSource(<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
$values = \pmssTestingInvalidStreamValues($context, [null, false, true, -1, PHP_INT_MIN, PHP_INT_MAX,
    0.0, 1.0, 9.0, INF, NAN, '', '0', '1', '9', [9]]);
$values[] = $text = \pmssTestingStringableValue('9', new \Error('unexpected conversion'));
$values[] = $stream = \pmssTestingMemoryStreamCreate();
try {
    // Neither empty nor binary payloads authorize coercion, retries or fallback to another writer.
    foreach ($values as $index => $result) {
        foreach (['', '0', "raw\0bytes"] as $bytes) {
            foreach ([false, true] as $custom) {
                [$value, $events] = operationObserve(__NAMESPACE__.'\\pmssFileWriteComplete',
                    ['/fixture/output', $bytes, FILE_APPEND | LOCK_EX, $custom ? $writer : null]);
                if ($value !== false || $events !== [$custom ? ['callback', '/fixture/output', $bytes, 2]
                    : ['native', '/fixture/output', $bytes, FILE_APPEND | LOCK_EX]]) $failures[] = [$index, $bytes, $custom];
            }
        }
    }
    // Observed resources belong to the fixture even when returned as bogus byte counts.
    $live = is_resource($stream);
} finally {
    \fclose($stream);
}
PHP, '[$failures, $text->calls, $live, get_resource_type($context)]', '$failures = [];')));
    }

    public function testWriterThrowablesKeepTheirIdentityWithoutRetryOrFallback(): void
    {
        $expected = [];
        foreach (['', 'payload', "raw\0bytes"] as $bytes) {
            $expected[] = [null, true, [['native', '/fixture/output', $bytes, FILE_APPEND | LOCK_EX]]];
            $expected[] = [null, true, [['callback', '/fixture/output', $bytes, 2]]];
        }
        // The shared fault matrix runs both RuntimeException and Error with exact object identity.
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunInlinePhpJson($this->writeFixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach (['', 'payload', "raw\0bytes"] as $bytes) {
    foreach ([null, $writer] as $callback) {
        $argumentSets[] = ['/fixture/output', $bytes, FILE_APPEND | LOCK_EX, $callback];
    }
}
$result = 0;
PHP, '\\PMSS\\Testing\\ProcessFixture\\operationFaultArgumentRows([\'write\' => \'write fault\'],
    __NAMESPACE__.\'\\\\pmssFileWriteComplete\', $argumentSets)', '$argumentSets = [];')));
    }

    /** Intercept the native writer and callback so no target path is ever written. */
    private function writeFixture(): string
    {
        // Load the actual facade into the interception namespace; its includes stay library-relative.
        return $this->pmssObservationLibraryFixture('RuntimeFileWriteFixture', 'scripts/lib/runtime/filesystem.php', <<<'PHP'
function file_put_contents($path, $bytes, $flags) { return observe(['native', $path, $bytes, $flags], $GLOBALS['result'], 'write'); }
$writer = static function ($path, $bytes) {
    return observe(['callback', $path, $bytes, func_num_args()], $GLOBALS['result'], 'write');
};
PHP);
    }
}
