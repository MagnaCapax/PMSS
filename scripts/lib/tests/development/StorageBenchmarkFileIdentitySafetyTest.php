<?php
/** Verify benchmark inode identity types before reservation or removal, without filesystem mutations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StorageBenchmarkFileIdentitySafetyTest extends TestCase
{
    /** Intercept scripts/lib/storageBenchmark/file.php I/O; only memory streams are acquired. */
    private function fixture(): string
    {
        $script = 'namespace BenchmarkFileIdentityFixture; require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';require_once '.
            var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate();
}
function fstat($handle) { $GLOBALS['events'][] = 'inspect'; return $GLOBALS['snapshot']; }
function fclose($handle) { $GLOBALS['events'][] = 'close'; return \fclose($handle); }
function clearstatcache($clear, $path) { $GLOBALS['events'][] = 'clear'; }
function lstat($path) { $GLOBALS['events'][] = 'current'; return $GLOBALS['current']; }
function pmssFilesystemStatSameInode($left, $right) {
    $GLOBALS['events'][] = 'compare';
    return \pmssFilesystemStatSameInode($left, $right);
}
function unlink($path) { $GLOBALS['events'][] = 'unlink'; return true; }
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/storageBenchmark/file.php', 'BenchmarkFileIdentityFixture');
    }

    public function testMalformedMetadataCannotReserveOrAuthorizeRemoval(): void
    {
        $script = $this->fixture().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
$snapshots = [false, [], ['dev' => 7], ['ino' => 19]];
foreach (['dev', 'ino'] as $field) {
    foreach ([null, false, true, '0', '7', 0.0, 7.0, [], [7], new \stdClass(), $stream, $closed] as $value) {
        $snapshots[] = array_replace(['dev' => 7, 'ino' => 19], [$field => $value]);
    }
}
$rows = [];
try {
    foreach ($snapshots as $snapshot) {
        $GLOBALS['snapshot'] = $GLOBALS['current'] = $snapshot;
        $GLOBALS['events'] = [];
        $reserved = storageBenchmarkFileReserve('/fixture/reserved.dat');
        // Even identical malformed fields in both snapshots cannot certify ownership.
        $removed = storageBenchmarkFileCleanup('/fixture/reserved.dat', is_array($snapshot) ? $snapshot : []);
        $rows[] = [$reserved, $removed, $GLOBALS['events'], is_resource($GLOBALS['handle'])];
    }
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen]);
PHP;
        $this->assertSame([array_fill(0, 28, [null, false,
            [['open', '/fixture/reserved.dat', 'x'], 'inspect', 'close', 'clear', 'current'], false]), true],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testEitherMalformedSnapshotRefusesComparisonAndRemoval(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['dev', 'ino'] as $field) {
    foreach ([null, false, true, '7', 7.0, [], new \stdClass()] as $value) {
        $valid = ['dev' => 7, 'ino' => 19];
        $malformed = array_replace($valid, [$field => $value]);
        foreach ([[$valid, $malformed], [$malformed, $valid]] as [$identity, $current]) {
            $GLOBALS['current'] = $current;
            $GLOBALS['events'] = [];
            $rows[] = [storageBenchmarkFileCleanup('/fixture/reserved.dat', $identity), $GLOBALS['events']];
        }
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 28, [false, ['clear', 'current']]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testIntegerIdentitiesRetainValuesClosureAndReplacementGuard(): void
    {
        $identities = [['dev' => 0, 'ino' => 0], ['dev' => 7, 'ino' => 19],
            ['dev' => -1, 'ino' => -1], ['dev' => -PHP_INT_MAX, 'ino' => PHP_INT_MAX],
            ['dev' => PHP_INT_MAX, 'ino' => -PHP_INT_MAX]];
        $script = $this->fixture().'$identities = '.var_export($identities, true).';'.<<<'PHP'
$rows = [];
foreach ($identities as $identity) {
    $GLOBALS['snapshot'] = $identity;
    $GLOBALS['events'] = [];
    $reserved = storageBenchmarkFileReserve('/fixture/reserved.dat');
    $reservation = [$reserved, $GLOBALS['events'], is_resource($GLOBALS['handle'])];
    $cleanups = [];
    foreach ([$identity, array_replace($identity, ['dev' => 3]), array_replace($identity, ['ino' => 5])] as $current) {
        $GLOBALS['current'] = $current;
        $GLOBALS['events'] = [];
        $cleanups[] = [storageBenchmarkFileCleanup('/fixture/reserved.dat', $identity), $GLOBALS['events']];
    }
    $rows[] = [$reservation, $cleanups];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($identities as $identity) {
            $expected[] = [[$identity, [['open', '/fixture/reserved.dat', 'x'], 'inspect', 'close'], false],
                [[true, ['clear', 'current', 'compare', 'unlink']],
                    [false, ['clear', 'current', 'compare']], [false, ['clear', 'current', 'compare']]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
