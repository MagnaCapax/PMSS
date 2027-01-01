<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/processFailureFixture.php';
require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../user/recreateRestoreSafety.php';

/** Fault coverage for scripts/lib/user/recreateRestoreSafety.php without real probe files. */
class RecreateWriteProbeSafetyTest extends FunctionObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testProbeReleasesResourcesAndPreservesResults(): void
    {
        $trace = ['directory', 'link', 'random', 'open', 'write', 'flush', 'close', 'unlink'];
        $inputs = $expected = [];
        foreach (['success', 'missing', 'linked', 'open-failed', 'write-failed', 'write-short',
            'flush-failed', 'close-failed', 'unlink-failed', 'open', 'write', 'flush', 'close', 'unlink'] as $case) {
            $throws = in_array($case, ['open', 'write', 'flush', 'close', 'unlink'], true);
            $inputs[$case] = $throws ? $case : null;
            $success = $case === 'success';
            $events = $trace;
            if ($case === 'missing') $events = ['directory'];
            elseif ($case === 'linked') $events = ['directory', 'link'];
            elseif ($case === 'open' || $case === 'open-failed') $events = array_slice($trace, 0, 4);
            elseif (in_array($case, ['write', 'write-failed', 'write-short'], true)) {
                $events = array_merge(array_slice($trace, 0, 5), ['close', 'unlink']);
            }
            if ($success) $events = array_merge($trace, $trace);
            $opens = []; $payloads = []; $unlinks = [];
            foreach ($success ? ['first', 'second'] : ['first'] as $directory) {
                $path = '/fixture/'.$directory.'/.pmss-recreate-write-probe-'.str_repeat('61', 16);
                if (in_array('open', $events, true)) $opens[] = [$path, 'x+b', 0077];
                if (in_array('write', $events, true)) $payloads[] = ['1', 0022];
                if (in_array('unlink', $events, true)) $unlinks[] = $path;
            }
            $message = $success ? null : ($throws ? $case : 'Rebuild write pre-flight failed for /fixture/first');
            array_push($expected, ...array_fill(0, $throws ? 2 : 1, [$case, $success || $throws, $message, false,
                in_array($case, ['unlink', 'unlink-failed'], true), 0022, $events, $opens, $payloads, $unlinks]));
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture(
            $this->pmssObservationFunctionsFixture('RecreateProbeFixture', ['pmssFileOpenWithUmask', 'pmssRecreateRequireWritableDirectories'],
                <<<'PHP'
function is_dir($path) { return observe('directory', $GLOBALS['case'] !== 'missing'); }
function is_link($path) { return observe('link', $GLOBALS['case'] === 'linked'); }
function random_bytes($length) { return observe('random', str_repeat('a', $length)); }
function fwrite($handle, $payload) {
    $GLOBALS['payloads'][] = [$payload, umask()];
    return observe('write', ['write-failed' => false, 'write-short' => 0][$GLOBALS['case']] ?? 1);
}
function fflush($handle) { return observe('flush', $GLOBALS['case'] !== 'flush-failed'); }
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['case'] !== 'close-failed'); }
function unlink($path) {
    $GLOBALS['unlinks'][] = $path;
    $removed = observe('unlink', $GLOBALS['case'] !== 'unlink-failed');
    if ($removed) $GLOBALS['exists'] = false;
    return $removed;
}
PHP
                .\pmssTestingMemoryStreamOpenSource('$GLOBALS["opens"][] = [$path, $mode, umask()]; observe("open", null); '
                    .'if ($GLOBALS["case"] === "open-failed") return false; $GLOBALS["exists"] = true;', '$GLOBALS["handles"][]'),
                ['observe', 'caseFailures', 'releaseThenObserve'], ['Throwable' => '\\Throwable', 'RuntimeException' => '\\RuntimeException'])
            .'$cases = '.var_export($inputs, true).';', \pmssTestingProcessFailuresSource('$cases', <<<'PHP'
        $GLOBALS['opens'] = []; $GLOBALS['payloads'] = []; $GLOBALS['unlinks'] = [];
        $GLOBALS['exists'] = false;
        $oldUmask = umask(0022);
        try {
            // Count leaks before native cleanup; the process mask remains observable.
            [, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRecreateRequireWritableDirectories',
                $GLOBALS['handles'], [['/fixture/first', '/fixture/second']]);
            $rows[] = [$case, $caught === $failure, $caught === null ? null : $caught->getMessage(),
                (bool) $live, $GLOBALS['exists'], umask(), $GLOBALS['events'], $GLOBALS['opens'],
                $GLOBALS['payloads'], $GLOBALS['unlinks']];
        } finally { umask($oldUmask); }
PHP)));
    }
}
