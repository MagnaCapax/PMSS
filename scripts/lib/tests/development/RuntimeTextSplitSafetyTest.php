<?php
/** Verify checked line and column splitting in runtime/config.php without host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class RuntimeTextSplitSafetyTest extends LibraryFixtureTestCase
{
    public function testFailedAndNonArraySplitsSupplyNoRows(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([false, null, true, 0, 1, -1, 0.0, 1.0, '', "first\nsecond", INF, NAN] as $splitResult) {
    if (pmssTextLines("first\nsecond") !== [] || pmssConfigLineColumns('first second') !== []) $failures[] = gettype($splitResult);
}
echo json_encode($failures);
PHP));
    }

    public function testSuccessfulArraysKeepTheirKeysAndBytes(): void
    {
        $cases = [[], [''], [7 => " raw\r", 2 => "\0", 9 => '0']];
        $this->assertSame(array_map(static function ($case) { return [$case, $case]; }, $cases),
            $this->pmssRunInlinePhpJson($this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $splitResult) {
    $rows[] = [pmssTextLines('ignored'), pmssConfigLineColumns('ignored')];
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
        if (pmssTextLines('first') !== [] || pmssConfigLineColumns('first') !== []) return false;
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    /** A bad field anywhere must refuse the whole result before lazy consumers can publish rows. */
    public function testMalformedFieldsNeverConvertOrPublishPartialResults(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('first', static function ($containers, $stream) {
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], array_values($containers)) as $value) {
        foreach ([0, 1, 2] as $index) {
            $GLOBALS['splitResult'] = ['first', 'middle', 'last'];
            $GLOBALS['splitResult'][$index] = $value;
            if (pmssTextLines('first') !== [] || pmssConfigLineColumns('first second') !== []
                || iterator_to_array(pmssConfigTextLines('first')) !== []
                || iterator_to_array(pmssConfigTextRows('first second')) !== []
                || iterator_to_array(pmssConfigRows(['first second'])) !== []) return false;
        }
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeColumnsKeepCommentsMinimumsLimitsAndLegacyTrimming(): void
    {
        $cases = [['', 0, ['#'], -1, []], [' # comment', 0, ['#'], -1, []],
            [" first\tsecond third ", 2, [], 2, ['first', 'second third']],
            ['first', 2, [], -1, []], ['# data', 2, [], -1, ['#', 'data']],
            [" a b\0", 0, [], -1, ['a', 'b']]];
        $this->assertSame(array_column($cases, 4), $this->pmssRunInlinePhpJson(
            $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$line, $minimum, $comments, $limit]) $rows[] = pmssConfigLineColumns($line, $minimum, $comments, $limit);
echo json_encode($rows);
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
        $this->assertSame(array_fill(0, 8, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('split fault'), new \Error('split fault')] as $fault) {
    foreach ([static function () { return pmssTextLines('first'); },
        static function () { return pmssConfigLineColumns('first second'); },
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
        return $this->pmssLibraryFixture('RuntimeTextSplitFixture', 'scripts/lib/runtime/config.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$splitResult = 'native';
$fault = null;
$calls = [];
function preg_split($pattern, $subject, $limit = -1, $flags = 0) {
    $GLOBALS['calls'][] = [$pattern, $subject, $limit, $flags];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    return $GLOBALS['splitResult'] === 'native'
        ? \preg_split($pattern, $subject, $limit, $flags) : $GLOBALS['splitResult'];
}
PHP);
    }
}
