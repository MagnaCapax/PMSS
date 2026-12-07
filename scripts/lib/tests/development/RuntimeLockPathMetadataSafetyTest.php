<?php
/** Verify native lock-path identity evidence and rejection cleanup without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeLockPathMetadataSafetyTest extends TestCase
{
    public function testMalformedObservedIdentitiesRefuseWithoutConvertingOrClosingCallerStreams(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (invalidSnapshots() as $snapshot) {
    // Either observation alone, or two identically corrupt records, must fail.
    foreach ([[$snapshot, ['dev' => 1, 'ino' => 1]], [['dev' => 1, 'ino' => 1], $snapshot],
        [$snapshot, $snapshot]] as [$opened, $named]) {
        $GLOBALS['opened'] = $opened; $GLOBALS['named'] = $named;
        $rows[] = matchObserve();
    }
}
echo json_encode([array_unique(array_map('json_encode', $rows)), count($rows)]);
\fclose($GLOBALS['stream']);
PHP;
        $expected = [false, true, ['safe', 'fstat', 'stat'], true, 0];
        $this->assertSame([[json_encode($expected)], 3 * $this->snapshotCount()], $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedAcquisitionClosesBeforeLockingAndKeepsBusyFalse(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (invalidSnapshots() as $snapshot) {
    $GLOBALS['opened'] = $GLOBALS['named'] = $snapshot;
    $busy = true;
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssLockFileAcquire',
        ['/fixture/lock', true, 'c+', false, false, &$busy]);
    $rows[] = [$result, $busy, $events, is_resource($GLOBALS['acquired'])];
}
echo json_encode([array_unique(array_map('json_encode', $rows)), count($rows)]);
\fclose($GLOBALS['stream']);
PHP;
        $expected = [false, false, ['safe', 'open', 'safe', 'fstat', 'stat', 'close'], false];
        $this->assertSame([[json_encode($expected)], $this->snapshotCount()], $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeIdentitiesPreserveSignedExtremesMismatchesAndSuppliedSnapshotPolicy(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([0, 1, -1, PHP_INT_MIN, PHP_INT_MAX] as $dev) foreach ([0, 1, -1, PHP_INT_MIN, PHP_INT_MAX] as $ino) {
    $GLOBALS['opened'] = ['dev' => $dev, 'ino' => $ino, 'extension' => ['opaque']];
    foreach ([['dev' => $dev, 'ino' => $ino], ['dev' => $dev === 0 ? 1 : 0, 'ino' => $ino],
        ['dev' => $dev, 'ino' => $ino === 0 ? 1 : 0]] as $named) {
        $GLOBALS['named'] = $named;
        foreach ([false, true] as $supplied) $rows[] = matchObserve($supplied);
    }
}
// Supplied snapshots retain strict comparison rather than the observed-lock validation policy.
$GLOBALS['opened'] = $GLOBALS['named'] = [];
$rows[] = matchObserve(true);
echo json_encode($rows);
\fclose($GLOBALS['stream']);
PHP;
        $expected = [];
        for ($i = 0; $i < 25; ++$i) foreach ([true, false, false] as $match) {
            foreach ([['safe', 'fstat', 'stat'], ['fstat']] as $events) $expected[] = [$match, true, $events, true, 0];
        }
        $expected[] = [true, true, ['fstat'], true, 0];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Five incomplete records plus two identity-field mutations for every malformed value. */
    private function snapshotCount(): int { return 5 + 2 * 20; }

    /** Export scripts/lib/runtime/filesystem.php and the real acquiring caller into intercepted I/O. */
    private function fixture(): string
    {
        $namespace = 'RuntimeLockPathMetadataFixture';
        $script = \PMSS\Testing\ProcessFixture\source($namespace, ['observe', 'operationObserve'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
function invalidSnapshots() {
    $values = [null, false, true, '', '0', '1', '1suffix', "1\0", 0.0, 1.0, 1.5, INF, -INF, NAN,
        [], [1], new \stdClass(), $GLOBALS['stream'], \pmssTestingStringableValue('1'),
        \pmssTestingStringableValue('1', new \RuntimeException('Unexpected conversion'))];
    $snapshots = [false, null, [], ['dev' => 1], ['ino' => 1]];
    foreach (\pmssTestingFieldMutations(['dev' => 1, 'ino' => 1], ['dev', 'ino'], $values) as [, $stat]) $snapshots[] = $stat;
    return $snapshots;
}
function pmssLockFilePathIsSafe($path) { return observe('safe', true); }
function fstat($handle) { return observe('fstat', $GLOBALS['opened']); }
function stat($path) { return observe('stat', $GLOBALS['named']); }
function fopen($path, $mode) { observe('open'); return $GLOBALS['acquired'] = \pmssTestingMemoryStreamCreate(); }
function fclose($handle) { return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], null, true, 'close'); }
function flock($handle, $operation) { throw new \RuntimeException('Rejected metadata reached flock'); }
function matchObserve($supplied = false) {
    $metadata = ['stale' => true];
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssLockFileHandleMatchesPath',
        [$GLOBALS['stream'], '/fixture/lock', $supplied ? $GLOBALS['named'] : null, &$metadata]);
    return [$result, $metadata === (is_array($GLOBALS['opened']) ? $GLOBALS['opened'] : null),
        $events, is_resource($GLOBALS['stream']), \ftell($GLOBALS['stream'])];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssFilesystemStatSameInode',
            'pmssLockFileHandleMatchesPath', 'pmssLockFileAcquire'], $namespace);
    }
}
