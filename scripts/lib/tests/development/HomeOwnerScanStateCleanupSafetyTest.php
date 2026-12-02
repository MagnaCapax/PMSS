<?php
/** Verify ownership-scan writer lock cleanup, publication order and unchanged failure results. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
// Also load the existing scripts/lib/user/homeOwnerScanState.php facade for dependency coverage.
require_once __DIR__.'/../../user/homeOwnerScanState.php';

class HomeOwnerScanStateCleanupSafetyTest extends TestCase
{
    /** Intercept scripts/lib/user/homeOwnerScanStateWrite.php without touching host state or locks. */
    private function results(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('HomeOwnerScanStateCleanupFixture',
            ['caseStart', 'caseObserve', 'observe', 'releaseThenObserve']).<<<'PHP'
function pmssEnsureSafeDir($dir, $mode) {
    $GLOBALS['requests'][] = [$dir, $mode];
    return caseObserve('directory');
}
function pmssHomeOwnerScanLock($dir, $seconds) {
    $GLOBALS['requests'][] = [$dir, $seconds];
    if (!caseObserve('lock')) return false;
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate('');
}
function pmssHomeOwnerScanStateRead($dir) { return observe('read', ['state' => 1]); }
function pmssHomeOwnerScanMerge($state, $out, $now) { return observe('merge', $state); }
function pmssHomeOwnerScanSummary($state, $now) { return observe('summary', ['summary' => 1]); }
function pmssJsonEncodeSafe($value, $flags) {
    return caseObserve(isset($value['state']) ? 'encode-state' : 'encode-summary', \json_encode($value, $flags));
}
function pmssHomeOwnerScanEventsAppend($dir, $events) { return caseObserve('events'); }
function pmssWriteManagedFile($path, $bytes, $owner, $group, $mode) {
    $GLOBALS['writes'][] = [$path, $bytes, $owner, $group, $mode];
    return caseObserve(basename($path) === 'state.json' ? 'write-state' : 'write-summary');
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['case'] !== 'close-false'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/user/homeOwnerScanStateWrite.php', 'HomeOwnerScanStateCleanupFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$writer, $case, $faults, $kind]) {
    caseStart($faults, $kind);
    $GLOBALS['case'] = $case;
    $GLOBALS['writes'] = $GLOBALS['requests'] = [];
    $commit = $writer === 'commit';
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\'.($commit ? 'pmssHomeOwnerScanCommit' : 'pmssHomeOwnerScanUnknown'),
        $GLOBALS['handles'], ['/fixture/state', $commit ? ['events' => []] : 600, $commit ? 600 : 'fixture']);
    $rows[] = [$result, $caught === $GLOBALS['lastFault'], $live, $GLOBALS['events'], $GLOBALS['writes'], $GLOBALS['requests']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Both entrypoints keep their original sequence, including encoding before short-circuit writes. */
    private function traces(): array
    {
        return [
            'commit' => ['directory', 'lock', 'read', 'merge', 'summary', 'encode-state', 'encode-summary',
                'events', 'write-state', 'write-summary', 'close'],
            'unknown' => ['directory', 'lock', 'read', 'summary', 'encode-summary', 'write-summary', 'close'],
        ];
    }

    public function testSuccessAndOrdinaryRefusalsKeepTheirResultsAndOrder(): void
    {
        $cases = $expected = [];
        foreach ($this->traces() as $writer => $trace) {
            $cases[] = [$writer, 'valid', [], null];
            $expected[] = [true, true, 0, $trace];
            foreach (['directory', 'lock', 'encode-state', 'encode-summary', 'events', 'write-state', 'write-summary', 'close'] as $phase) {
                if (!in_array($phase, $trace, true)) continue;
                $cases[] = [$writer, $phase.'-false', [], null];
                $end = $phase === 'encode-state' ? 'encode-summary' : $phase;
                $events = array_slice($trace, 0, array_search($end, $trace, true) + 1);
                if (!in_array($phase, ['directory', 'lock', 'close'], true)) $events[] = 'close';
                $expected[] = [$phase === 'close', true, 0, $events];
            }
        }
        foreach ($this->results($cases) as $index => $row) {
            $this->assertSame($expected[$index], array_slice($row, 0, 4), implode(':', array_slice($cases[$index], 0, 2)));
        }
    }

    public function testThrowablesReleaseOwnedLocksAndCleanupFailuresKeepPrecedence(): void
    {
        $cases = $expected = [];
        foreach ($this->traces() as $writer => $trace) {
            foreach ($trace as $index => $phase) {
                foreach ([\RuntimeException::class, \Error::class] as $kind) {
                    // Failures before acquisition own no handle; later faults may coincide with a close fault.
                    foreach ($index >= 2 && $phase !== 'close' ? [false, true] : [false] as $combined) {
                        $cases[] = [$writer, 'fault', $combined ? [$phase, 'close'] : [$phase], $kind];
                        $events = array_slice($trace, 0, $index + 1);
                        if ($index >= 2 && $phase !== 'close') $events[] = 'close';
                        $expected[] = [null, true, 0, $events];
                    }
                }
            }
        }
        foreach ($this->results($cases) as $index => $row) {
            $this->assertSame($expected[$index], array_slice($row, 0, 4), json_encode($cases[$index]));
        }
    }

    public function testSuccessfulPublicationKeepsBytesMetadataAndDefaultWaits(): void
    {
        [$commit, $unknown] = $this->results([['commit', 'valid', [], null], ['unknown', 'valid', [], null]]);
        $this->assertSame([
            ['/fixture/state/state.json', "{\"state\":1}\n", 'root', 'root', 0600],
            ['/fixture/state/summary.json', "{\"summary\":1}\n", 'root', 'root', 0600],
        ], $commit[4]);
        $this->assertSame([
            ['/fixture/state/summary.json', "{\"status\":\"unknown\",\"reason\":\"fixture\",\"summary\":1}\n", 'root', 'root', 0600],
        ], $unknown[4]);
        $this->assertSame([['/fixture/state', 0700], ['/fixture/state', 60]], $commit[5]);
        $this->assertSame([['/fixture/state', 0700], ['/fixture/state', 30]], $unknown[5]);
    }
}
