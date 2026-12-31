<?php
/** Verify cleanup ownership and fault precedence in both independently delivered regular-file openers. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';

class RegularFileOpenCleanupSafetyTest extends CaseRowsTestCase
{
    public function testRejectedInodesClearMetadataRegardlessOfCleanupReturnEvidence(): void
    {
        $cases = $expected = [];
        foreach ([false, true] as $supplied) foreach (['match', 'open-false', 'mismatch', 'false', 'retired'] as $scenario) {
            foreach ([true, false, null, 0, 1, '1', []] as $closeResult) {
                $cases[] = [$supplied, $scenario, $closeResult];
                $events = $supplied ? [] : ['cache', 'lstat'];
                $events[] = ['open', '/fixture/state', 'rbn'];
                if ($scenario !== 'open-false') $events[] = 'fstat';
                if ($scenario === 'mismatch' || $scenario === 'false') $events[] = 'close';
                $accepted = $scenario === 'match';
                // Cleanup evidence cannot rescue a rejected inode or consume a transferred stream.
                $expected[] = [!$accepted, $accepted,
                    $accepted ? ['mode' => 0100600, 'dev' => 7, 'ino' => 19] : null,
                    true, $events, $accepted];
            }
        }
        $this->assertCopies($expected, $cases);
    }

    public function testProbeFaultsCloseOnlyAcquiredLiveStreamsAndKeepTheirIdentity(): void
    {
        $cases = $expected = [];
        foreach ([false, true] as $supplied) foreach (['cache', 'lstat', 'open', 'fstat'] as $phase) {
            if ($supplied && ($phase === 'cache' || $phase === 'lstat')) continue;
            foreach (['RuntimeException', 'Error'] as $kind) foreach (['match', 'retired'] as $scenario) {
                foreach ([true, false, null, 0, 1, '1', []] as $closeResult) {
                    $cases[] = [$supplied, $scenario, $closeResult, $phase, $kind];
                    $events = $supplied ? [] : ['cache'];
                    if (!$supplied && $phase !== 'cache') $events[] = 'lstat';
                    if ($phase === 'open' || $phase === 'fstat') $events[] = ['open', '/fixture/state', 'rbn'];
                    if ($phase === 'fstat') {
                        $events[] = 'fstat';
                        if ($scenario !== 'retired') $events[] = 'close';
                    }
                    // Retirement during a probe must not provoke a second close in finally.
                    $expected[] = [false, false, null, true, $events, false];
                }
            }
        }
        $this->assertCopies($expected, $cases);
    }

    public function testCleanupFaultsOverrideProbeFaultsAfterMetadataIsCleared(): void
    {
        $cases = $expected = [];
        foreach ([false, true] as $supplied) foreach (['mismatch', 'false', 'fault'] as $scenario) {
            foreach (['RuntimeException', 'Error'] as $kind) foreach (['RuntimeException', 'Error'] as $closeKind) {
                foreach ([false, true] as $before) {
                    $cases[] = [$supplied, $scenario, true, $scenario === 'fault' ? 'fstat' : null,
                        $kind, $closeKind, $before];
                    $events = $supplied ? [] : ['cache', 'lstat'];
                    $events = array_merge($events, [['open', '/fixture/state', 'rbn'], 'fstat', 'close']);
                    // A close fault may leave its stream live; observe that before fixture cleanup.
                    $expected[] = [false, false, null, true, $events, $before];
                }
            }
        }
        $this->assertCopies($expected, $cases);
    }

    /** Each copy must meet independent expected outcomes, including the customer-local delivery. */
    private function assertCopies(array $expected, array $cases): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->observeOpens($prefix, $cases), $prefix.' cleanup lifetime');
        }
    }

    /** Keep the real opener and inode matcher; only native boundaries use memory streams. */
    private function observeOpens(string $prefix, array $cases): array
    {
        return $this->pmssRunCaseRowsFixture($this->pmssObservationFixture('RegularFileOpenCleanupFixture',
            $prefix === 'pmss' ? 'scripts/lib/runtime/filesystem.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php', <<<'PHP'
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['stat']); }
function fstat($handle) {
    \fstat($handle);
    if ($GLOBALS['scenario'] === 'retired') \fclose($handle);
    observe('fstat');
    if ($GLOBALS['scenario'] === 'false') return false;
    $stat = $GLOBALS['stat'];
    if ($GLOBALS['scenario'] === 'mismatch') ++$stat['ino'];
    return $stat;
}
function fclose($handle) {
    if ($GLOBALS['before']) return observe('close');
    return releaseThenObserve('close', $handle, $GLOBALS['closeResult']);
}
PHP
            .\pmssTestingMemoryStreamOpenSource('observe(["open", $path, $mode], null, "open"); if ($GLOBALS["scenario"] === "open-false") return false;')
            , ['observe', 'releaseThenObserve', 'operationCaptureObserve'], $prefix === 'pmss' ? ['filesystemStream.php'] : [])
            .'$opener = '.var_export('RegularFileOpenCleanupFixture\\'.$prefix.'RegularFileOpenVerified', true).';',
            $cases, <<<'PHP'
    $case += [3 => null, 4 => null, 5 => null, 6 => false];
    [$supplied, $scenario, $closeResult, $phase, $kind, $closeKind, $before] = $case;
    $GLOBALS['stat'] = ['mode' => 0100600, 'dev' => 7, 'ino' => 19];
    $GLOBALS['handle'] = null;
    $GLOBALS['faults'] = [];
    $expectedFault = null;
    if ($phase !== null) $GLOBALS['faults'][$phase] = $expectedFault = new $kind('probe fault');
    if ($closeKind !== null) $GLOBALS['faults']['close'] = $expectedFault = new $closeKind('cleanup fault');
    $metadata = ['stale' => true];
    try {
        [$result, $caught, $events] = operationCaptureObserve($opener,
            ['/fixture/state', $supplied ? $GLOBALS['stat'] : null, &$metadata]);
        $live = is_resource($GLOBALS['handle']);
        $rows[] = [$result === false, $live && $result === $GLOBALS['handle'], $metadata,
            $caught === $expectedFault, $events, $live];
    } finally {
        // Successful transfers and failed closes remain observable before fixture-owned release.
        \pmssTestingStreamLeaksClose([$GLOBALS['handle']]);
    }
PHP);
    }
}
