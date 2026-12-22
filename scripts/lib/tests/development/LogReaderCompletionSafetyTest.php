<?php
/** Exercise JSON Lines completion and cleanup faults with isolated memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class LogReaderCompletionSafetyTest extends InputObservationTestCase
{
    public function testCompletionRequiresEofAndClosureWithoutChangingThrowablePrecedence(): void
    {
        $expected = [];
        $row = ['event' => 'ready'];
        foreach (['true', 'false', 'exception', 'error'] as $close) {
            foreach (['valid', 'read-false', 'open-false', 'open', 'read', 'decode', 'handler', 'eof'] as $stage) {
                $throwing = in_array($stage, ['open', 'read', 'decode', 'handler', 'eof'], true);
                $acquired = $stage !== 'open' && $stage !== 'open-false';
                $events = ['open'];
                if ($acquired) $events[] = 'read';
                if (in_array($stage, ['valid', 'decode', 'handler', 'eof'], true)) $events[] = 'decode';
                if (in_array($stage, ['valid', 'handler', 'eof'], true)) $events[] = 'handler';
                if ($stage === 'valid' || $stage === 'eof') $events[] = 'read';
                if (in_array($stage, ['valid', 'read-false', 'eof'], true)) $events[] = 'eof';
                if ($acquired) $events[] = 'close';
                $closeThrows = $acquired && in_array($close, ['exception', 'error'], true);
                $result = $throwing || $closeThrows ? null : ($stage === 'valid' && $close === 'true');
                $entry = [$result, true, false, $events, in_array($stage, ['valid', 'eof'], true) ? [$row] : []];
                foreach ($throwing ? [0, 1] : [0] as $unused) $expected[] = $entry;
            }
        }
        $expected[] = [[$row], $row];
        // Intercept acquisition and I/O: never read a host log or invoke a system command.
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('LogReaderCompletionFixture', 'scripts/lib/log/jsonFiles.php', <<<'PHP'
function pmssLogWritePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssRegularFileOpenVerified($path) {
    observe('open');
    if ($GLOBALS['stage'] === 'open-false') return false;
    return $GLOBALS['handle'] = pmssTestingMemoryStreamCreate("{\"event\":\"ready\"}\n");
}
function fgets($handle) {
    observe('read');
    return $GLOBALS['stage'] === 'read-false' ? false : \fgets($handle);
}
function pmssJsonDecodeAssoc($line) { observe('decode'); return \json_decode($line, true); }
function feof($handle) { observe('eof'); return \feof($handle); }
PHP
            .\pmssTestingMemoryStreamCloseSource('$GLOBALS["closeResult"] instanceof \\Throwable ? $GLOBALS["closeResult"] : null', '$GLOBALS["closeResult"] === true', '"close"'), ['observe', 'caseFailures']).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([true, false, new \RuntimeException('close'), new \Error('close')] as $closeResult) {
    foreach (['valid', 'read-false', 'open-false', 'open', 'read', 'decode', 'handler', 'eof'] as $stage) {
        $throwing = in_array($stage, ['open', 'read', 'decode', 'handler', 'eof'], true);
        foreach (caseFailures($stage, $throwing ? $stage : null) as $failure) {
            $GLOBALS['handle'] = null;
            $seen = [];
            [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssJsonLineFileEach',
                ['/fixture/events.jsonl', static function ($row) use (&$seen) {
                    observe('handler');
                    $seen[] = $row;
                }]);
            $acquired = $stage !== 'open' && $stage !== 'open-false';
            $expectedFailure = $acquired && $closeResult instanceof \Throwable ? $closeResult : $failure;
            $rows[] = [$result, $caught === $expectedFailure, (bool) pmssTestingStreamLeaksClose([$GLOBALS['handle']]),
                $GLOBALS['events'], $seen];
        }
    }
}
// Collecting wrappers still retain delivered rows even when closure returns false.
$GLOBALS['stage'] = 'valid'; $GLOBALS['faults'] = []; $GLOBALS['closeResult'] = false;
$rows[] = [pmssJsonLineFileRead('/fixture/events.jsonl'), pmssJsonLineFileLast('/fixture/events.jsonl')];
PHP)));
    }
}
