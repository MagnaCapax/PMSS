<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

/** Close-fault rollback in scripts/lib/rtorrent/portReservation.php uses only memory streams. */
class RtorrentReservationCloseSafetyTest extends LibraryFixtureTestCase
{
    public function testRollbackRetriesLiveStreamsAndStillRemovesAfterRetryFaults(): void
    {
        $cases = $expected = [];
        foreach (['before', 'after'] as $firstStage) {
            foreach (['RuntimeException', 'Error'] as $firstType) {
                foreach (['', 'before', 'after'] as $retryStage) {
                    foreach ($retryStage === '' ? [''] : ['RuntimeException', 'Error'] as $retryType) {
                        foreach (['true', 'false', 'RuntimeException', 'Error'] as $unlinkType) {
                            $cases[] = [$firstStage, $firstType, $retryStage, $retryType, $unlinkType];
                            $events = [['open', '/fixture/ports/scgi/4000', 'x'], ['close', 1]];
                            if ($firstStage === 'before') $events[] = ['close', 2];
                            $events[] = ['unlink', '/fixture/ports/scgi/4000'];
                            $expected[] = [null, true, $firstStage === 'before' && $retryStage === 'before', $events];
                        }
                    }
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->pmssLibraryFixture('RtorrentReservationCloseFixture', 'scripts/lib/rtorrent/portReservation.php',
            ' require '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamOperationCapture;
function pmssPathTargetIsSafe($path, $absolute) { return true; }
function pmssDirEnsureExists($path, $mode) { return true; }
function rand($start, $end) { return $start; }
function is_link($path) { return false; }
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    return $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate();
}
function fclose($handle) {
    $attempt = ++$GLOBALS['closes'];
    $GLOBALS['events'][] = ['close', $attempt];
    $stage = $attempt === 1 ? $GLOBALS['firstStage'] : $GLOBALS['retryStage'];
    $fault = $attempt === 1 ? $GLOBALS['firstFault'] : $GLOBALS['retryFault'];
    if ($stage === 'before') throw $fault;
    \fclose($handle);
    if ($stage === 'after') throw $fault;
    return true;
}
function pmssRegularFilePathIsReadable($path) { $GLOBALS['events'][] = ['readable']; return true; }
function unlink($path) {
    $GLOBALS['events'][] = ['unlink', $path];
    if ($GLOBALS['unlinkFault'] !== null) throw $GLOBALS['unlinkFault'];
    return $GLOBALS['unlinkResult'];
}
PHP
            )
            .\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$firstStage, $firstType, $retryStage, $retryType, $unlinkType] = $case;
    $GLOBALS['firstStage'] = $firstStage; $GLOBALS['retryStage'] = $retryStage;
    $GLOBALS['firstFault'] = new $firstType('initial close');
    $GLOBALS['retryFault'] = $retryType === '' ? null : new $retryType('retry close');
    $GLOBALS['unlinkFault'] = in_array($unlinkType, ['RuntimeException', 'Error'], true) ? new $unlinkType('unlink') : null;
    $GLOBALS['unlinkResult'] = $unlinkType !== 'false';
    $GLOBALS['events'] = $GLOBALS['handles'] = []; $GLOBALS['closes'] = 0;
    // Capture counts live streams before releasing any leak left by repeated close faults.
    [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRtorrentPortReserve', $GLOBALS['handles'], ['/fixture/ports', 'scgi', 4000, 4000]);
    $expected = $GLOBALS['unlinkFault'] ?? ($firstStage === 'before' ? $GLOBALS['retryFault'] : null) ?? $GLOBALS['firstFault'];
    $rows[] = [$result, $caught === $expected, (bool) $live, $GLOBALS['events']];
PHP)));
    }
}
