<?php
/** Verify complete-write path refusals and writer contracts without filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RuntimeFileWriteInputSafetyTest extends TestCase
{
    public function testUnusablePathsNeverReachEitherWriter(): void
    {
        $script = $this->writeFixture();
        $script .= <<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture/output", "/fixture/out\0put", "/fixture/output\0"] as $path) {
    foreach (['', 'payload'] as $bytes) {
        foreach ([null, $writer] as $callback) {
            $GLOBALS['calls'] = [];
            $GLOBALS['result'] = strlen($bytes);
            $rows[] = [pmssFileWriteComplete($path, $bytes, LOCK_EX, $callback), $GLOBALS['calls']];
        }
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 20, [false, []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testValidWritesKeepExactByteCountsFlagsAndCallbackArguments(): void
    {
        $script = $this->writeFixture();
        $script .= <<<'PHP'
$rows = [];
foreach (['/fixture/output', 'relative-output', '0', ' '] as $path) {
    foreach ([['', 0], ['payload', 7], ["raw\0bytes", 9]] as $sample) {
        [$bytes, $length] = $sample;
        foreach ([false, 0, $length, $length + 1, (string) $length] as $result) {
            foreach ([0, FILE_APPEND | LOCK_EX] as $flags) {
                foreach ([null, $writer] as $callback) {
                    $GLOBALS['calls'] = [];
                    $GLOBALS['result'] = $result;
                    $rows[] = [pmssFileWriteComplete($path, $bytes, $flags, $callback), $GLOBALS['calls']];
                }
            }
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        // Preserve relative/whitespace paths, binary payloads and strict integer byte accounting.
        foreach (['/fixture/output', 'relative-output', '0', ' '] as $path) {
            foreach ([['', 0], ['payload', 7], ["raw\0bytes", 9]] as [$bytes, $length]) {
                foreach ([false, 0, $length, $length + 1, (string) $length] as $result) {
                    foreach ([0, FILE_APPEND | LOCK_EX] as $flags) {
                        $expected[] = [$result === $length, [['native', $path, $bytes, $flags]]];
                        $expected[] = [$result === $length, [['callback', $path, $bytes, 2]]];
                    }
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept the native writer and callback so no target path is ever written. */
    private function writeFixture(): string
    {
        $script = <<<'PHP'
namespace RuntimeFileWriteFixture;
function file_put_contents($path, $bytes, $flags) {
    $GLOBALS['calls'][] = ['native', $path, $bytes, $flags];
    return $GLOBALS['result'];
}
$writer = static function ($path, $bytes) {
    $GLOBALS['calls'][] = ['callback', $path, $bytes, func_num_args()];
    return $GLOBALS['result'];
};
PHP;
        // Load the actual facade into the interception namespace; its includes stay library-relative.
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php', 'RuntimeFileWriteFixture');
    }
}
