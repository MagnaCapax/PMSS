<?php
/** Verify account-integrity tail input refusals before I/O and unchanged positive-cap reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class AccountIntegrityTailInputSafetyTest extends TestCase
{
    /** Intercept scripts/lib/accountIntegrity/logs.php without opening host log paths. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('AccountIntegrityTailInputFixture',
            ['caseStart', 'observe', 'releaseThenObserve']).<<<'PHP'
function is_link($path) { return observe('link', false); }
function is_file($path) { return observe('file', true); }
function fopen($path, $mode) {
    $GLOBALS['opened'][] = [$path, $mode];
    observe('open');
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['content']);
}
function fstat($handle) { return observe('stat', ['size' => strlen($GLOBALS['content'])]); }
function fseek($handle, $offset) { $GLOBALS['offsets'][] = $offset; return observe('seek', \fseek($handle, $offset)); }
function stream_get_contents($handle, $length) {
    $GLOBALS['lengths'][] = $length;
    return observe('read', \stream_get_contents($handle, $length));
}
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
function filemtime($path) { return observe('mtime', 123); }
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/accountIntegrity/logs.php', 'AccountIntegrityTailInputFixture');
    }

    public function testInvalidCapsAndPathsReturnNullBeforeFilesystemAccess(): void
    {
        $cases = [['/fixture/log', 0], ['/fixture/log', -1], ['/fixture/log', -2],
            ['/fixture/log', PHP_INT_MIN], ['', 5], ["\0/fixture/log", 5],
            ["/fixture/\0log", 5], ["/fixture/log\0", 5]];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
$GLOBALS['content'] = "discard\nkeep\n";
foreach ($cases as $arguments) {
    caseStart([], null);
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssAccountIntegrityTailRead', $GLOBALS['handles'], $arguments);
    $rows[] = [$result, $caught, $live, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count($cases), [null, null, 0, []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testPositiveCapsRetainReadLimitsOffsetsPartialLinesAndCleanup(): void
    {
        $cases = [['', 1, '', false], ["keep\n", 5, "keep\n", false],
            ["keep\n", 10, "keep\n", false], ["discard\nkeep\n", 7, "keep\n", true],
            ["discard\nkeep\n", 5, '', true], ['longline', 1, '', true]];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$content, $limit]) {
    caseStart([], null);
    $GLOBALS['content'] = $content;
    $GLOBALS['opened'] = $GLOBALS['offsets'] = $GLOBALS['lengths'] = [];
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssAccountIntegrityTailRead', $GLOBALS['handles'], ['/fixture/log', $limit]);
    $rows[] = [$result, $caught, $live, $GLOBALS['events'], $GLOBALS['opened'], $GLOBALS['offsets'], $GLOBALS['lengths']];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$content, $limit, $text, $truncated]) {
            $events = ['link', 'file', 'open', 'stat'];
            if ($truncated) $events[] = 'seek';
            $expected[] = [['text' => $text, 'truncated' => $truncated, 'mtime' => 123], null, 0,
                array_merge($events, ['read', 'close', 'mtime']), [['/fixture/log', 'rb']],
                $truncated ? [strlen($content) - $limit] : [], [$limit]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
