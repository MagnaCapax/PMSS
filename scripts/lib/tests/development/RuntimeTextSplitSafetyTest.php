<?php
/** Verify checked line splitting in runtime/config.php without host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class RuntimeTextSplitSafetyTest extends TestCase
{
    public function testFailedAndNonArraySplitsSupplyNoRows(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([false, null, true, 0, 1, -1, 0.0, 1.0, '', "first\nsecond", INF, NAN] as $splitResult) {
    if (pmssTextLines("first\nsecond") !== []) $failures[] = gettype($splitResult);
}
echo json_encode($failures);
PHP));
    }

    public function testSuccessfulArraysKeepTheirKeysAndBytes(): void
    {
        $cases = [[], [''], [7 => " raw\r", 2 => "\0", 9 => '0']];
        $this->assertSame($cases, $this->pmssRunInlinePhpJson($this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $splitResult) {
    $rows[] = pmssTextLines('ignored');
}
echo json_encode($rows);
PHP));
    }

    public function testNonArrayContainersAreNeitherConvertedNorConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('first', static function ($containers, $stream) {
    foreach ($containers as $value) {
        // Arrays are the accepted split result; this case targets all other containers.
        if (is_array($value)) continue;
        $GLOBALS['splitResult'] = $value;
        if (pmssTextLines('first') !== []) return false;
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeSplitsPreserveLineGrammarAndArgumentForwarding(): void
    {
        $cases = [['', -1, ['']], ["a\r\nb\nc", -1, ['a', 'b', 'c']],
            ["a\n\n", -1, ['a', '', '']], [" \t#0\n0\na\rb\0", -1, [" \t#0", '0', "a\rb\0"]],
            ["a\r\nb\nc", 2, ['a', "b\nc"]], ["a\nb", 1, ["a\nb"]]];
        $expected = [];
        foreach ($cases as [$text, $limit, $lines]) $expected[] = [$lines, [['/\r?\n/', $text, $limit, 0]]];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$text, $limit]) {
    $calls = [];
    $rows[] = [pmssTextLines($text, $limit), $calls];
}
echo json_encode($rows);
PHP));
    }

    public function testFailedSplitsLeaveBothTextGeneratorsEmpty(): void
    {
        $this->assertSame([[], [], 2], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$splitResult = false;
echo json_encode([iterator_to_array(pmssConfigTextLines("key=value\nnext=2")),
    iterator_to_array(pmssConfigTextRows("first 1\nsecond 2", 2)), count($calls)]);
PHP));
    }

    public function testSplitterThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('split fault'), new \Error('split fault')] as $fault) {
    foreach ([static function () { return pmssTextLines('first'); },
        static function () { return iterator_to_array(pmssConfigTextLines('first')); },
        static function () { return iterator_to_array(pmssConfigTextRows('first 1')); }] as $operation) {
        [, $caught] = \pmssTestingOperationCapture($operation);
        $rows[] = $caught === $fault;
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept splitting only; native splitting and generator transforms stay available. */
    private function fixture(): string
    {
        return 'namespace RuntimeTextSplitFixture;require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$splitResult = 'native';
$fault = null;
$calls = [];
function preg_split($pattern, $subject, $limit = -1, $flags = 0) {
    $GLOBALS['calls'][] = [$pattern, $subject, $limit, $flags];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    return $GLOBALS['splitResult'] === 'native'
        ? \preg_split($pattern, $subject, $limit, $flags) : $GLOBALS['splitResult'];
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/config.php', 'RuntimeTextSplitFixture');
    }
}
