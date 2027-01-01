<?php
/** Verify pre-read rejection and stream cleanup in scripts/lib/runtime/filesystemRead.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeFileReadAdmissionSafetyTest extends CaseRowsTestCase
{
    public function testInvalidPathsAndLimitsSkipAllFilesystemOperations(): void
    {
        $cases = [];
        foreach (['', "\0", "\0/fixture/record", "/fixture/re\0cord", "/fixture/record\0"] as $path) {
            foreach ([null, 1, 4] as $limit) $cases[] = [$path, $limit];
        }
        foreach (['record', '0', './record', '../record'] as $path) $cases[] = [$path, 4];
        foreach ([PHP_INT_MIN, -1, 0, PHP_INT_MAX] as $limit) $cases[] = ['/fixture/record', $limit];
        // Stale output metadata must be cleared even when no path probe is allowed.
        $this->assertSame(array_fill(0, count($cases), [null, null, [], 0, true]), $this->runCases($cases));
    }

    public function testInvalidSnapshotsRejectBeforeReadingAndCloseOnlyAcquiredStreams(): void
    {
        $snapshots = [null, false, 0, 'stat', [], ['mode' => 0100600], ['nlink' => 1]];
        foreach ([null, false, true, '33152', 33152.0, [], 0040700, 0120700, 0010600] as $mode) {
            $snapshots[] = ['mode' => $mode, 'nlink' => 1];
        }
        foreach ([null, false, true, 0, 2, -1, '1', 1.0, []] as $links) {
            $snapshots[] = ['mode' => 0100600, 'nlink' => $links];
        }
        $cases = [];
        foreach ($snapshots as $snapshot) foreach ([null, 4] as $limit) {
            // A rejected pathname snapshot owns no handle; rejected opened metadata does.
            $cases[] = ['/fixture/record', $limit, $snapshot];
            $cases[] = ['/fixture/record', $limit, true, $snapshot];
        }
        $this->assertSame(array_merge(...array_fill(0, 2 * count($snapshots), [
            [null, null, ['cache', 'lstat'], 0, true],
            [null, null, ['cache', 'lstat', 'open', 'close'], 0, true],
        ])), $this->runCases($cases));
    }

    public function testFailedAcquisitionClearsMetadataWithoutReadingOrClosing(): void
    {
        // Native open failure transfers no stream, for either read policy.
        $this->assertSame(array_fill(0, 2, [null, null, ['cache', 'lstat', 'open'], 0, true]),
            $this->runCases([['/fixture/record', null, true, true, false],
                ['/fixture/record', 4, true, true, false]]));
    }

    public function testAcceptedPathsAndRepresentableLimitsRetainTheirReadPolicy(): void
    {
        $cases = $expected = [];
        foreach (['/fixture/record', 'record', '0', './record', '../record', ' record '] as $path) {
            $cases[] = [$path, null];
            $expected[] = ['x', ['mode' => 0100600, 'nlink' => 1, 'size' => 1],
                ['cache', 'lstat', 'open', ['read', 33554433], 'close'], 0, true];
        }
        // Intercept the read length so the largest legal limit needs no huge allocation.
        foreach ([1, 4, PHP_INT_MAX - 1] as $limit) {
            $cases[] = ['/fixture/record', $limit];
            $expected[] = ['x', ['mode' => 0100600, 'nlink' => 1, 'size' => 1],
                ['cache', 'lstat', 'open', ['read', $limit + 1], 'close'], 0, true];
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    /** Refusals skip armed later operations and leave the next read's ownership and metadata intact. */
    public function testRefusalsSkipPendingFaultsAndPermitFreshReads(): void
    {
        $cases = $expected = [];
        foreach ([null, 4] as $limit) {
            $recovered = ['x', ['mode' => 0100600, 'nlink' => 1, 'size' => 1],
                ['cache', 'lstat', 'open', ['read', ($limit ?? 33554432) + 1], 'close'], 0, true];
            foreach ([['', true, true, true, []], ["/fixture/re\0cord", true, true, true, []],
                ['/fixture/record', false, true, true, ['cache', 'lstat']],
                ['/fixture/record', ['mode' => 0040700, 'nlink' => 1], true, true, ['cache', 'lstat']],
                ['/fixture/record', true, true, false, ['cache', 'lstat', 'open']],
                ['/fixture/record', true, false, true, ['cache', 'lstat', 'open', 'close']]]
                as [$path, $entry, $opened, $acquired, $events]) {
                foreach ([null, 'RuntimeException', 'Error'] as $kind) {
                    // Required cleanup stays live; only operations beyond the refusal are armed.
                    $pending = array_values(array_diff(['cache', 'lstat', 'open', 'read', 'close'], $events));
                    $cases[] = [$path, $limit, $entry, $opened, $acquired, $kind, $pending];
                    $expected[] = [[null, null, $events, 0, true], $recovered];
                }
            }
        }
        $this->assertSame($expected, $this->runCases($cases, true));
    }

    /** Run the real reader beside intercepted probes, recording leaks before fixture cleanup. */
    private function runCases(array $cases, bool $recovery = false): array
    {
        return $this->pmssRunCaseRowsFixture($this->pmssObservationFixture('RuntimeReadAdmissionFixture', 'scripts/lib/runtime/filesystemRead.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).';'.<<<'PHP'
function clearstatcache($clear, $path) { observe('cache'); pathCheck($path); }
function lstat($path) { observe('lstat'); pathCheck($path); return $GLOBALS['entry']; }
function pmssRegularFileOpenVerified($path, $entry, &$opened) {
    observe('open');
    pathCheck($path);
    if ($entry !== $GLOBALS['entry']) throw new \RuntimeException('changed path snapshot');
    $opened = $GLOBALS['opened'];
    if (!$GLOBALS['acquired']) return false;
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate('x');
}
function stream_get_contents($handle, $length = -1) { observe(['read', $length], null, 'read'); return 'x'; }
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
// Every admitted selector must reach the boundary byte-for-byte, including whitespace.
function pathCheck($path) {
    if ($path !== $GLOBALS['path']) throw new \RuntimeException('changed path bytes');
}
function readObserve($path, $limit, $entry = true, $opened = true, $acquired = true, $kind = null, $pending = []) {
    $stat = ['mode' => 0100600, 'nlink' => 1, 'size' => 1];
    $GLOBALS['path'] = $path;
    $GLOBALS['entry'] = $entry === true ? $stat : $entry;
    $GLOBALS['opened'] = $opened === true ? $stat : $opened;
    $GLOBALS['acquired'] = $acquired;
    $GLOBALS['faults'] = array_fill_keys($pending, $kind === null ? null : new $kind('pending read operation'));
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
        $GLOBALS['handles'], [$path, null, $limit, &$metadata]);
    return [$value, $metadata, $GLOBALS['events'], $live, $caught === null];
}
PHP
            , ['observe', 'releaseThenObserve']).'$recovery = '.var_export($recovery, true).';', $cases, <<<'PHP'
    $failed = readObserve(...$case);
    $rows[] = $recovery ? [$failed, readObserve('/fixture/record', $case[1])] : $failed;
PHP);
    }
}
