<?php
/** Verify complete-write path refusals and writer contracts without filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RuntimeFileWriteInputSafetyTest extends InputObservationTestCase
{
    public function testUnusablePathsNeverReachEitherWriter(): void
    {
        $this->assertSame(array_fill(0, 20, [false, []]), $this->pmssRunInlinePhpJson($this->writeFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/fixture/output", "/fixture/out\0put", "/fixture/output\0"] as $path) {
    foreach (['', 'payload'] as $bytes) {
        foreach ([null, $writer] as $callback) {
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->writeFixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$path, $bytes, $result, $flags, $custom] = $case;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssFileWriteComplete', [$path, $bytes, $flags, $custom ? $writer : null]);
PHP)));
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
