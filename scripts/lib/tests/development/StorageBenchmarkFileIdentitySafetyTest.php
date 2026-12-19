<?php
/** Verify benchmark inode identity types before reservation or removal, without filesystem mutations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkFileIdentitySafetyTest extends InputObservationTestCase
{
    /** Intercept scripts/lib/storageBenchmark/file.php I/O; only memory streams are acquired. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkFileIdentityFixture', 'scripts/lib/storageBenchmark/file.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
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
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
$snapshots = [false, [], ['dev' => 7], ['ino' => 19]];
foreach (\pmssTestingFieldMutations(['dev' => 7, 'ino' => 19], ['dev', 'ino'],
    [null, false, true, '0', '7', 0.0, 7.0, [], [7], new \stdClass(), $stream, $closed]) as [, $snapshot]) $snapshots[] = $snapshot;
$rows = [];
try {
    foreach ($snapshots as $snapshot) {
        $GLOBALS['current'] = $snapshot;
        [[$reserved, $removed], $events] = operationObserve(static function () use ($snapshot) {
            $reserved = storageBenchmarkFileReserve('/fixture/reserved.dat');
            // Even identical malformed fields in both snapshots cannot certify ownership.
            return [$reserved, storageBenchmarkFileCleanup('/fixture/reserved.dat', is_array($snapshot) ? $snapshot : [])];
        });
        $rows[] = [$reserved, $removed, $events, is_resource($GLOBALS['handle'])];
    }
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen]);
PHP));
    }

    public function testEitherMalformedSnapshotRefusesComparisonAndRemoval(): void
    {
        $this->assertSame(array_fill(0, 28, [false, ['clear', 'current']]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$valid = ['dev' => 7, 'ino' => 19];
foreach (\pmssTestingFieldMutations($valid, ['dev', 'ino'],
    [null, false, true, '7', 7.0, [], new \stdClass()]) as [, $malformed]) {
    foreach ([[$valid, $malformed], [$malformed, $valid]] as [$identity, $current]) {
        $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup', ['/fixture/reserved.dat', $identity]);
    }
}
PHP)));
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$identities = '.var_export($identities, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($identities as $identity) {
    $GLOBALS['snapshot'] = $identity;
    [$reserved, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']);
    $reservation = [$reserved, $events, is_resource($GLOBALS['handle'])];
    $cleanups = [];
    foreach ([$identity, array_replace($identity, ['dev' => 3]), array_replace($identity, ['ino' => 5])] as $current) {
        $cleanups[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup', ['/fixture/reserved.dat', $identity]);
    }
    $rows[] = [$reservation, $cleanups];
}
PHP)));
    }
}
