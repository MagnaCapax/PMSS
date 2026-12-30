<?php
/** Verify quota proc discovery boundaries without reading host processes or descriptors. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class UserProcHeldDiscoverySafetyTest extends CaseRowsTestCase
{
    public function testMalformedRootsCannotReachFilesystemDiscovery(): void
    {
        $this->assertSame(array_fill(0, 21, [null, []]), $this->pmssRunCaseRowsFixture($this->fixture(),
            ['', "\0", "\0/fixture/proc", "/fixture/proc\0", "/fixture/\0proc",
                "/fixture/proc\0suffix", " \0/fixture/proc\0\n"], <<<'PHP'
    foreach ([null, new \RuntimeException('pending discovery'), new \Error('pending discovery')] as $pending) {
        $GLOBALS['faults'] = array_fill(1, 8, $pending);
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssUserProcHeldBlocks', [1500, 7, $case, $statReader]);
    }
PHP));
    }

    /** Invalid account/device selectors must stop even when every observation would throw. */
    public function testMalformedSelectorsCannotReachFilesystemDiscovery(): void
    {
        $this->assertSame(array_fill(0, 15, [null, []]), $this->pmssRunCaseRowsFixture($this->fixture(),
            [[0, 7], [-1, 7], [PHP_INT_MIN, 7], [1500, -1], [1500, PHP_INT_MIN]], <<<'PHP'
    foreach ([null, new \RuntimeException('pending discovery'), new \Error('pending discovery')] as $pending) {
        $GLOBALS['faults'] = array_fill(1, 8, $pending);
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssUserProcHeldBlocks', [$case[0], $case[1], '/fixture/proc', $statReader]);
    }
PHP));
    }

    public function testMalformedPidNamesCannotAliasRepresentableProcesses(): void
    {
        $expected = array_merge(...array_fill(0, 45, [
            [null, $this->discoveryEvents()], [8, $this->discoveryEvents(12345)],
        ]));
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(),
            ['', '0', '00', '1', '0001', '-2', '+2', '2.0', '2e3', ' 2', '2 ', "2\0",
                PHP_INT_MAX.'0', '000'.PHP_INT_MAX.'0', str_repeat('9', 80)], <<<'PHP'
    foreach ([null, new \RuntimeException('pending process'), new \Error('pending process')] as $pending)
    foreach ([false, true] as $withValid) {
        // A refused PID cannot reach UID or descriptor probes, even if they would fail.
        $GLOBALS['faults'] = $withValid ? [] : array_fill(3, 6, $pending);
        $GLOBALS['pids'] = $withValid ? [$case, '12345'] : [$case];
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssUserProcHeldBlocks', [1500, 7, '/fixture/proc', $statReader]);
    }
PHP));
    }

    /** Refused observations cannot reach a later fault or publish an earlier partial sum. */
    public function testRefusedDiscoveryEvidenceStopsBeforeLaterProbes(): void
    {
        $cases = [[1, false], [2, false], [3, null], [3, '1500'], [4, false], [5, false], [7, false], [8, false]];
        $events = array_merge($this->discoveryEvents(12345), array_slice($this->discoveryEvents(12346), 2));
        $expected = [];
        foreach ($cases as [$stopAt]) {
            array_push($expected, ...array_fill(0, 3, [null, array_slice($events, 0, $stopAt)]));
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
$GLOBALS['pids'] = $case[0] > 5 ? ['12345', '12346'] : ['12345'];
$GLOBALS['results'] = [$case[0] => $case[1]];
foreach ([null, new \RuntimeException('pending probe'), new \Error('pending probe')] as $pending) {
    $GLOBALS['faults'] = array_fill($case[0] + 1, 8 - $case[0], $pending);
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssUserProcHeldBlocks', [1500, 7, '/fixture/proc', $statReader]);
}
PHP));
    }

    /** Later failures must not certify a partial sum or be replaced by a pending probe fault. */
    public function testProbeFaultsRetainIdentityAndStopAfterEarlierContributions(): void
    {
        $events = array_merge($this->discoveryEvents(12345), array_slice($this->discoveryEvents(12346), 2));
        $expected = [];
        foreach (range(1, 8) as $failAt) {
            array_push($expected, ...array_fill(0, 6, [null, true, array_slice($events, 0, $failAt)]));
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), range(1, 8), <<<'PHP'
$GLOBALS['pids'] = ['12345', '12346'];
foreach (\pmssTestingFaultPairs('discovery fault', 'pending probe fault') as [$failure, $pending]) {
    $GLOBALS['faults'] = array_fill($case + 1, 8 - $case, $pending);
    $GLOBALS['faults'][$case] = $failure;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssUserProcHeldBlocks',
        [1500, 7, '/fixture/proc', $statReader]);
    $rows[] = [$result, $caught === $failure, $events];
}
PHP));
    }

    public function testValidPidBoundsAndLeadingZerosKeepNormalizedPaths(): void
    {
        $cases = [['2', 2], ['0002', 2], ['12345', 12345], ['00012345', 12345],
            [(string) PHP_INT_MAX, PHP_INT_MAX], ['000'.PHP_INT_MAX, PHP_INT_MAX]];
        $expected = [];
        foreach ($cases as [, $pid]) {
            $expected[] = [8, $this->discoveryEvents($pid)];
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
    [$entry] = $case;
    $GLOBALS['pids'] = [$entry];
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssUserProcHeldBlocks', [1500, 7, '/fixture/proc', $statReader]);
PHP));
    }

    /** Pin ordering and normalized paths independently of the discovery implementation. */
    private function discoveryEvents(?int $pid = null): array
    {
        $events = [['directory', '/fixture/proc'], ['entries', '/fixture/proc']];
        return $pid === null ? $events : array_merge($events, [
            ['uid', $pid, '/fixture/proc'], ['entries', '/fixture/proc/'.$pid.'/fd'],
            ['stat', '/fixture/proc/'.$pid.'/fd/3'],
        ]);
    }

    /** Load scripts/lib/user/userProcHeldBlocks.php with every process observation intercepted. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('UserProcHeldDiscoveryFixture', 'scripts/lib/user/userProcHeldBlocks.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
// Select per-observation evidence without conflating a null result with a missing override.
function discoveryObserve($event, $result) {
    $index = count($GLOBALS['events']) + 1;
    if (array_key_exists($index, $GLOBALS['results'] ?? [])) $result = $GLOBALS['results'][$index];
    return observeNumbered($event, $result);
}
function is_dir($path) { return discoveryObserve(['directory', $path], true); }
function pmssDirectoryEntriesRead($path) {
    return discoveryObserve(['entries', $path], substr($path, -3) === '/fd' ? ['3'] : ($GLOBALS['pids'] ?? []));
}
function pmssUserConfigProcStatusUid($pid, $root) { return discoveryObserve(['uid', $pid, $root], 1500); }
$statReader = static function ($path) {
    return discoveryObserve(['stat', $path], ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8]);
};
PHP
        , ['observeNumbered', 'operationObserve', 'operationCaptureObserve']);
    }
}
