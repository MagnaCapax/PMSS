<?php
/** Verify account-integrity tail stream cleanup and unchanged bounded-read results with memory fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class AccountIntegrityTailCleanupSafetyTest extends TestCase
{
    /** Intercept scripts/lib/accountIntegrity/logs.php I/O without opening host logs. */
    private function fixture(): string
    {
        $script = 'namespace AccountIntegrityTailCleanupFixture; require_once '
            .var_export(dirname(__DIR__, 2).'/testing/processFixture.php', true).';'.<<<'PHP'
use function PMSS\Testing\ProcessFixture\{caseStart, caseObserve, observe, releaseThenObserve};
function is_link($path) { return observe('link', $GLOBALS['case'] === 'link'); }
function is_file($path) { return observe('file', $GLOBALS['case'] !== 'missing'); }
function fopen($path, $mode) {
    $GLOBALS['modes'][] = [$path, $mode];
    if (!caseObserve('open')) return false;
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['content']);
}
function fstat($handle) { return caseObserve('stat', ['size' => strlen($GLOBALS['content'])]); }
function fseek($handle, $offset) { return observe('seek', $GLOBALS['case'] === 'seek-false' ? -1 : \fseek($handle, $offset)); }
function stream_get_contents($handle, $length) { return caseObserve('read', \stream_get_contents($handle, $length)); }
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['case'] !== 'close-false'); }
function filemtime($path) { return observe('mtime', 123); }
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/accountIntegrity/logs.php', 'AccountIntegrityTailCleanupFixture');
    }

    public function testObservationFaultsCloseBeforePropagatingAndCleanupFaultsKeepPrecedence(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$GLOBALS['case'] = 'valid';
$GLOBALS['content'] = "discard\nkeep\n";
foreach (['stat', 'seek', 'read', 'close', 'mtime'] as $phase) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        foreach (in_array($phase, ['stat', 'seek', 'read'], true) ? [true, false] : [false] as $combined) {
            caseStart([$phase], $kind);
            $failure = $GLOBALS['faults'][$phase];
            if ($combined) $failure = $GLOBALS['faults']['close'] = new $kind('cleanup');
            [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
                __NAMESPACE__.'\\pmssAccountIntegrityTailRead', $GLOBALS['handles'], ['/fixture/log', 5]);
            $rows[] = [$phase, $combined, $result, $caught === $failure, $live, $GLOBALS['events']];
        }
    }
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(16, count($rows));
        foreach ($rows as [$phase, $combined, $result, $same, $live, $events]) {
            $expected = ['link', 'file', 'open', 'stat'];
            if ($phase !== 'stat') $expected[] = 'seek';
            if (!in_array($phase, ['stat', 'seek'], true)) $expected[] = 'read';
            $expected[] = 'close';
            if ($phase === 'mtime') $expected[] = 'mtime';
            $this->assertSame([null, true, 0, $expected], [$result, $same, $live, $events], $phase);
        }
    }

    public function testOrdinaryRefusalsAndFalseReturnsKeepTheirResultsAndReadOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$GLOBALS['content'] = "discard\nkeep\n";
foreach (['link', 'missing', 'open-false', 'stat-false', 'seek-false', 'read-false', 'close-false'] as $case) {
    caseStart([], null);
    $GLOBALS['case'] = $case;
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssAccountIntegrityTailRead', $GLOBALS['handles'], ['/fixture/log', 5]);
    $rows[] = [$result, $caught, $live, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $prefix = ['link', 'file', 'open', 'stat'];
        $this->assertSame([
            [null, null, 0, ['link']],
            [null, null, 0, ['link', 'file']],
            [null, null, 0, ['link', 'file', 'open']],
            [['text' => 'disca', 'truncated' => false, 'mtime' => 123], null, 0,
                array_merge($prefix, ['read', 'close', 'mtime'])],
            [null, null, 0, array_merge($prefix, ['seek', 'close'])],
            [null, null, 0, array_merge($prefix, ['seek', 'read', 'close'])],
            [['text' => '', 'truncated' => true, 'mtime' => 123], null, 0,
                array_merge($prefix, ['seek', 'read', 'close', 'mtime'])],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testFullAndTruncatedReadsKeepBytesLimitsAndMetadata(): void
    {
        $cases = [['', 5, '', false], ["keep\n", 5, "keep\n", false],
            ["keep\n", 10, "keep\n", false], ["discard\nkeep\n", 7, "keep\n", true],
            ["discard\nkeep\n", 5, '', true], ['longline', 3, '', true]];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$content, $limit]) {
    caseStart([], null);
    $GLOBALS['modes'] = [];
    $GLOBALS['case'] = 'valid';
    $GLOBALS['content'] = $content;
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssAccountIntegrityTailRead', $GLOBALS['handles'], ['/fixture/log', $limit]);
    $rows[] = [$result, $caught, $live, $GLOBALS['modes'], $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$content, $limit, $text, $truncated]) {
            $events = ['link', 'file', 'open', 'stat'];
            if ($truncated) $events[] = 'seek';
            $expected[] = [['text' => $text, 'truncated' => $truncated, 'mtime' => 123], null, 0,
                [['/fixture/log', 'rb']], array_merge($events, ['read', 'close', 'mtime'])];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
