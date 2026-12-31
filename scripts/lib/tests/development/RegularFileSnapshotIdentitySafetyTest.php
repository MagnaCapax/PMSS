<?php
/** Verify native identity evidence before regular-file acquisition in both filesystem copies. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RegularFileSnapshotIdentitySafetyTest extends TextContainerTestCase
{
    public function testMalformedSnapshotsCannotAuthorizeAnOpenEvenWhenHandleMetadataWouldMatch(): void
    {
        $snapshot = ['mode' => 0100644, 'dev' => 1, 'ino' => 2];
        $snapshots = [];
        // A matching missing/null pair is not evidence that the path identifies an inode.
        // Mutate one required field while the remaining stat record stays usable.
        foreach (['mode', 'dev', 'ino'] as $field) {
            $missing = $snapshot;
            unset($missing[$field]);
            $snapshots[] = $missing;
            foreach (\pmssTestingFieldMutations($snapshot, [$field],
                [null, false, true, 0.0, 1.0, 1.5, INF, NAN, '1', '33188', '', [], [1], new \stdClass()]) as [, $invalid]) $snapshots[] = $invalid;
        }
        // Rejection clears stale metadata without reaching fopen or fstat.
        $expected = array_merge(...array_fill(0, count($snapshots) * 3, [
            [true, false, null, true, ['cache', 'lstat']], [true, false, null, true, []],
        ]));
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->observeSnapshots($prefix, $snapshots, true), $prefix.' malformed snapshots');
        }
    }

    public function testNativeIdentityExtremesKeepMetadataAndCallerOwnedStreams(): void
    {
        $snapshots = [];
        // Preserve the matcher's existing integer range, including zero and signed identities.
        foreach ([0, 1, PHP_INT_MAX, PHP_INT_MIN] as $dev) {
            foreach ([0, 2, PHP_INT_MAX, PHP_INT_MIN] as $ino) {
                // Extension fields stay opaque and transfer unchanged on success.
                $snapshots[] = ['mode' => 0100600, 'dev' => $dev, 'ino' => $ino,
                    'extension' => ['ignored' => true]];
            }
        }
        $expected = [];
        foreach ($snapshots as $snapshot) {
            foreach ([['cache', 'lstat'], []] as $events) {
                $expected[] = [false, true, $snapshot, true, array_merge($events, [['open', '/fixture/state', 'rbn'], 'fstat'])];
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->observeSnapshots($prefix, $snapshots), $prefix.' native snapshots');
        }
    }

    /** Objects and resources cannot supply inode evidence or be consumed during rejection. */
    public function testSnapshotContainersStayUnconvertedUnconsumedAndCallerOwned(): void
    {
        $expected = array_merge(...array_fill(0, 27 * 3, [
            [true, false, null, true, ['cache', 'lstat']], [true, false, null, true, []],
        ]));
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame([[$expected, true, 0], true, false, 0, 0, 0],
                $this->pmssRunTextContainerRowsFixture($this->fixture($prefix)
                    .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';', '1', <<<'PHP'
    // A nonempty stream exposes accidental reads through its final cursor position.
    \fwrite($stream, 'snapshot bytes'); \rewind($stream);
    $snapshots = [];
    foreach (\pmssTestingFieldMutations(['mode' => 0100644, 'dev' => 1, 'ino' => 2],
        ['mode', 'dev', 'ino'], array_values($containers)) as [, $snapshot]) $snapshots[] = $snapshot;
PHP
                    .$this->snapshotRowsSource($prefix, true), [], 'Unexpected snapshot conversion',
                    '[$rows, is_resource($stream), \\ftell($stream)]'), $prefix.' snapshot containers');
        }
    }

    /** Run the same acquisition observations for parent-built scalar snapshots. */
    private function observeSnapshots(string $prefix, array $snapshots, bool $pendingFaults = false): array
    {
        return $this->pmssRunInlinePhpJson($this->fixture($prefix)
            .'$snapshots = '.var_export($snapshots, true).';'
            .FunctionObservationTestCase::pmssObservationRowsSource($this->snapshotRowsSource($prefix, $pendingFaults)));
    }

    /** Intercept only observation boundaries; the real inode matcher runs on memory streams. */
    private function fixture(string $prefix): string
    {
        // Keep the real matcher so identical malformed observations expose the original gap.
        return $this->pmssObservationLibraryFixture('RegularFileSnapshotIdentityFixture',
            $prefix === 'pmss' ? 'scripts/lib/runtime/filesystem.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php', <<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function clearstatcache($clear, $path) { observe('cache'); }
function lstat($path) { return observe('lstat', $GLOBALS['snapshot']); }
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['handle'] = pmssTestingMemoryStreamCreate();
}
function fstat($handle) { return observe('fstat', $GLOBALS['snapshot']); }
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
PHP
            , ['observe', 'operationCaptureObserve', 'releaseThenObserve'], $prefix === 'pmss' ? ['filesystemStream.php'] : []);
    }

    /** Keep callback-local snapshot inputs visible to the namespaced observation shims. */
    private function snapshotRowsSource(string $prefix, bool $pendingFaults = false): string
    {
        return str_replace(['__OPENER__', '__PENDING__'], [$prefix.'RegularFileOpenVerified',
            var_export($pendingFaults ? [null, 'RuntimeException', 'Error'] : [null], true)], <<<'PHP'
foreach ($snapshots as $snapshot) foreach (__PENDING__ as $pending) {
    $GLOBALS['snapshot'] = $snapshot;
    // Neither supplied nor observed malformed snapshots may enter later faulting operations.
    $GLOBALS['faults'] = array_fill_keys(['open', 'fstat', 'close'],
        $pending === null ? null : new $pending('pending snapshot fault'));
    // Cover both observed and explicitly supplied snapshots with the same evidence.
    foreach ([false, true] as $supplied) {
        $GLOBALS['handle'] = null;
        $metadata = ['stale' => true];
        try {
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\__OPENER__',
                ['/fixture/state', $supplied ? $snapshot : null, &$metadata]);
            $rows[] = [$result === false, is_resource($result) && $result === $GLOBALS['handle'],
                $metadata, $caught === null, $events];
        } finally {
            // Successful acquisition transfers ownership; only the fixture closes its stream.
            pmssTestingStreamLeaksClose([$GLOBALS['handle']]);
        }
    }
}
PHP
        );
    }
}
