<?php
/** Verify benchmark inode identity types before reservation or removal, without filesystem mutations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class StorageBenchmarkFileIdentitySafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;
    /** Intercept scripts/lib/storageBenchmark/file.php I/O; only memory streams are acquired. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkFileIdentityFixture', 'scripts/lib/storageBenchmark/file.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate();
}
function fstat($handle) { return observe('inspect', $GLOBALS['snapshot']); }
function fclose($handle) { observe('close'); return \fclose($handle); }
function clearstatcache($clear, $path) { observe('clear'); }
function lstat($path) { return observe('current', $GLOBALS['current']); }
function pmssFilesystemStatSameInode($left, $right) {
    observe('compare');
    return \pmssFilesystemStatSameInode($left, $right);
}
function unlink($path) { return observe('unlink', true); }
PHP
        );
    }

    public function testMalformedMetadataCannotReserveOrAuthorizeRemoval(): void
    {
        $this->assertSame([array_fill(0, 28, [null, false,
            [['open', '/fixture/reserved.dat', 'x'], 'inspect', 'close', 'clear', 'current'], false]), true],
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
$snapshots = [false, [], ['dev' => 7], ['ino' => 19]];
foreach (\pmssTestingFieldMutations(['dev' => 7, 'ino' => 19], ['dev', 'ino'],
    [null, false, true, '0', '7', 0.0, 7.0, [], [7], new \stdClass(), $stream, $closed]) as [, $snapshot]) $snapshots[] = $snapshot;
try {
    foreach ($snapshots as $snapshot) {
        $GLOBALS['current'] = $snapshot;
        [[$reserved, $removed], $events] = operationObserve(static function () use ($snapshot) {
            // Even identical malformed fields in both snapshots cannot certify ownership.
            return [storageBenchmarkFileReserve('/fixture/reserved.dat'),
                storageBenchmarkFileCleanup('/fixture/reserved.dat', is_array($snapshot) ? $snapshot : [])];
        });
        $rows[] = [$reserved, $removed, $events, is_resource($GLOBALS['handle'])];
    }
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
PHP, '[$rows, $stillOpen]')));
    }

    public function testEitherMalformedSnapshotRefusesComparisonAndRemoval(): void
    {
        $this->assertSame(array_fill(0, 84, [false, ['clear', 'current']]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$valid = ['dev' => 7, 'ino' => 19];
foreach (\pmssTestingFieldMutations($valid, ['dev', 'ino'],
    [null, false, true, '7', 7.0, [], new \stdClass()]) as [, $malformed]) {
    foreach ([[$valid, $malformed], [$malformed, $valid]] as [$identity, $current]) {
        foreach (\pmssTestingFaults('pending mutation', true) as $pending) {
            // Corrupt metadata must stop before comparison even when both later callbacks would throw.
            $GLOBALS['faults'] = ['compare' => $pending, 'unlink' => $pending];
            $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup', ['/fixture/reserved.dat', $identity]);
        }
    }
}
PHP)));
    }

    /** Malformed raw paths must win over every armed filesystem callback at both lifecycle boundaries. */
    public function testMalformedPathsCannotReachFaultingReservationOrRemovalOperations(): void
    {
        $this->assertSame(array_fill(0, 8, [[null, false], []]), $this->pmssRunCaseRowsFixture(
            $this->fixture(), ['', "\0", "/fixture/\0reserved.dat", "/fixture/reserved.dat\0"], <<<'PHP'
foreach (\pmssTestingFaults('pending I/O') as $pending) {
    $GLOBALS['faults'] = array_fill_keys(['open', 'inspect', 'close', 'clear', 'current', 'compare', 'unlink'], $pending);
    $rows[] = operationObserve(static function () use ($case) {
        return [storageBenchmarkFileReserve($case), storageBenchmarkFileCleanup($case, ['dev' => 7, 'ino' => 19])];
    });
}
PHP));
    }

    /** Metadata containers remain borrowed evidence, never conversion hooks or proof of ownership. */
    public function testMalformedMetadataContainersCannotCertifyOwnershipOrConsumeValues(): void
    {
        $this->pmssAssertTextContainerPredicate($this->fixture(), '7', <<<'PHP'
    $snapshots = array_merge([null, true, 0, 7, 0.0, 7.0, '', '7'], array_values($containers));
    // Cover malformed whole observations and either field of otherwise plausible metadata.
    foreach (\pmssTestingFieldMutations(['dev' => 7, 'ino' => 19], ['dev', 'ino'],
        array_values($containers)) as [, $snapshot]) $snapshots[] = $snapshot;
    $valid = true;
    foreach ($snapshots as $snapshot) {
        $GLOBALS['snapshot'] = $GLOBALS['current'] = $snapshot;
        [$result, $events] = operationObserve(static function () {
            return [storageBenchmarkFileReserve('/fixture/reserved.dat'),
                storageBenchmarkFileCleanup('/fixture/reserved.dat', ['dev' => 7, 'ino' => 19])];
        });
        $valid = $result === [null, false] && $events === [
            ['open', '/fixture/reserved.dat', 'x'], 'inspect', 'close', 'clear', 'current',
        ] && !is_resource($GLOBALS['handle']) && $valid;
    }
    // The acquired reservation closes; a stream supplied as metadata retains its position and lifetime.
PHP, '$valid');
    }

    public function testIntegerIdentitiesRetainValuesClosureAndReplacementGuard(): void
    {
        $identities = [['dev' => 0, 'ino' => 0], ['dev' => 7, 'ino' => 19],
            ['dev' => -1, 'ino' => -1], ['dev' => -PHP_INT_MAX, 'ino' => PHP_INT_MAX],
            ['dev' => PHP_INT_MAX, 'ino' => -PHP_INT_MAX]];
        $expected = [];
        foreach ($identities as $identity) {
            $expected[] = [[$identity, [['open', '/fixture/reserved.dat', 'x'], 'inspect', 'close'], false],
                [[true, ['clear', 'current', 'compare', 'unlink']],
                    [false, ['clear', 'current', 'compare']], [false, ['clear', 'current', 'compare']]]];
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $identities, <<<'PHP'
    $identity = $case;
    $GLOBALS['snapshot'] = $identity;
    [$reserved, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $reservation = [$reserved, $events, is_resource($GLOBALS['handle'])];
    $cleanups = [];
    foreach ([$identity, array_replace($identity, ['dev' => 3]), array_replace($identity, ['ino' => 5])] as $current) {
        $cleanups[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup', ['/fixture/reserved.dat', $identity]);
    }
    $rows[] = [$reservation, $cleanups];
PHP));
    }
}
