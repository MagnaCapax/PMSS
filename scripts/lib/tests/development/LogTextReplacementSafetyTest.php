<?php
/** Verify log text replacement evidence without host I/O or object conversion. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

final class LogTextReplacementSafetyTest extends LibraryFixtureTestCase
{
    public function testMalformedScalarResultsKeepExistingFallbacks(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$native = false;
foreach ([null, false, true, 0, 1, -1, 0.0, 1.5, INF, -INF, NAN] as $replacement) {
    if ([pmssLogWhitespaceCollapse('raw'), pmssLogControlCharactersReplace('raw'),
        pmssLogLineCompact('raw'), pmssSnapshotWarnToken('raw'),
        pmssLogScalarText('raw', 'default')] !== ['', '', '', 'field', 'default']) {
        $rows[] = gettype($replacement);
    }
}
PHP)));
    }

    public function testContainersAreNeitherConvertedNorConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$native = false;
PHP.TextContainerTestCase::pmssTextContainerSource('plausible', <<<'PHP'
    foreach ($containers as $value) {
        $GLOBALS['replacement'] = $value;
        if ([pmssLogWhitespaceCollapse('raw'), pmssLogControlCharactersReplace('raw'),
            pmssLogLineCompact('raw'), pmssSnapshotWarnToken('raw', 'fallback')]
            !== ['', '', '', 'fallback']) return false;
    }
    return ftell($stream) === 0;
PHP)));
    }

    public function testNativeTransformsPreserveBytesWhitespaceAndTokenLimits(): void
    {
        $cases = [
            ['pmssLogWhitespaceCollapse', " \t0\r\nnext  ", ' 0 next '],
            ['pmssLogWhitespaceCollapse', "a\0b", "a\0b"],
            ['pmssLogControlCharactersReplace', "a  b\0\r\n\tc\x7fd", 'a  b c d'],
            ['pmssLogLineCompact', " \t0\r\nnext\0 \t ", '0 next'],
            ['pmssLogLineCompact', "a\v\fb", "a\v\fb"],
            ['pmssSnapshotWarnToken', " \tbad / code..-\0 ", 'bad_code..-'],
            ['pmssSnapshotWarnToken', '___', 'field'], ['pmssSnapshotWarnToken', '0', '0'],
            ['pmssSnapshotWarnToken', str_repeat('a', 65), str_repeat('a', 64)],
        ];
        $this->assertSame(array_column($cases, 2), $this->pmssRunInlinePhpJson(
            $this->fixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$function, $input] = $case;
    $rows[] = (__NAMESPACE__.'\\'.$function)($input);
PHP)));
    }

    public function testNativeFailuresAndEmptyTextKeepCustomFallbackTruncation(): void
    {
        $this->assertSame(array_fill(0, 3, ['', '', '', str_repeat('f', 64)]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$native = false;
PHP.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, ''] as $replacement) {
    $rows[] = [pmssLogWhitespaceCollapse('raw'), pmssLogControlCharactersReplace('raw'),
        pmssLogLineCompact('raw'), pmssSnapshotWarnToken('raw', str_repeat('f', 65))];
}
PHP)));
    }

    public function testReplacementThrowablesPropagateUnchanged(): void
    {
        $this->assertSame(array_fill(0, 8, true), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([new \RuntimeException('replacement fault'), new \Error('replacement fault')] as $fault) {
    foreach (['pmssLogWhitespaceCollapse', 'pmssLogControlCharactersReplace',
        'pmssLogLineCompact', 'pmssSnapshotWarnToken'] as $function) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$function, ['raw']);
        $rows[] = $caught === $fault;
    }
}
PHP)));
    }

    public function testWarningCompositionRetainsNativeBytesAndFailureFallbacks(): void
    {
        $this->assertSame(["stamp WARN bad_code key_name=a b msg=one two\n", "stamp WARN warn\n"],
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([true, false] as $native) {
    $replacement = null;
    [, $rows[]] = \pmssTestingMemoryStreamCapture(__NAMESPACE__.'\\pmssSnapshotWriteWarn',
        ['stamp', 'bad code', ['key name' => " a\nb "], ['one', 'two']]);
}
PHP)));
    }

    /** Intercept only replacement; load real formatting and memory-stream writers in isolation. */
    private function fixture(): string
    {
        return $this->pmssLibraryFixture('LogTextReplacementFixture', ['scripts/lib/log/text.php',
            'scripts/lib/runtime/snapshot.php', 'scripts/lib/runtime/filesystemStream.php'],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFixtureCapture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/streamFixture.php'), true).';'.<<<'PHP'
$native = true; $replacement = null; $fault = null;
\PMSS\Testing\ProcessFixture\warningsThrow();
function preg_replace($pattern, $replacement, $subject) {
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    return $GLOBALS['native'] ? \preg_replace($pattern, $replacement, $subject) : $GLOBALS['replacement'];
}
PHP);
    }
}
