<?php
/** Verify native lock-path identity evidence and rejection cleanup without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../runtime.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

class RuntimeLockPathMetadataSafetyTest extends FunctionObservationTestCase
{
    public function testMalformedObservedIdentitiesRefuseWithoutConvertingOrClosingCallerStreams(): void
    {
        $script = \pmssTestingJsonReportSource(<<<'PHP'
foreach (invalidSnapshots() as $snapshot) {
    // Either observation alone, or two identically corrupt records, must fail.
    foreach ([[$snapshot, ['dev' => 1, 'ino' => 1]], [['dev' => 1, 'ino' => 1], $snapshot],
        [$snapshot, $snapshot]] as [$opened, $named]) {
        $rows[] = matchObserve();
    }
}
PHP, '[array_unique(array_map(\'json_encode\', $rows)), count($rows)]').'\\fclose($GLOBALS[\'stream\']);';
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame([[json_encode([false, true, ['safe', 'fstat', 'stat'], true, 0])], 3 * self::SNAPSHOT_COUNT],
                $this->pmssRunInlinePhpJson($this->fixture($prefix).$script), $prefix);
        }
    }

    public function testMalformedAcquisitionClosesBeforeLockingAndKeepsBusyFalse(): void
    {
        $this->assertSame([[json_encode([false, false, ['safe', 'open', 'safe', 'fstat', 'stat', 'close'], false])],
            self::SNAPSHOT_COUNT], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach (invalidSnapshots() as $snapshot) {
    $GLOBALS['opened'] = $GLOBALS['named'] = $snapshot;
    $busy = true;
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssLockFileAcquire',
        ['/fixture/lock', true, 'c+', false, false, &$busy]);
    $rows[] = [$result, $busy, $events, is_resource($GLOBALS['acquired'])];
}
PHP, '[array_unique(array_map(\'json_encode\', $rows)), count($rows)]').'\\fclose($GLOBALS[\'stream\']);'));
    }

    /** Real metadata faults must release acquisition-owned streams before propagating, even when close fails. */
    public function testMetadataAndCleanupFaultsPreserveAcquisitionOwnershipAndPrecedence(): void
    {
        $this->assertSame(array_merge(
            array_fill(0, 72, [null, false, true, ['safe', 'open', 'safe', 'fstat', 'close'], false]),
            array_fill(0, 72, [null, false, true, ['safe', 'open', 'safe', 'fstat', 'stat', 'close'], false])
        ), $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
$GLOBALS['opened'] = $GLOBALS['named'] = ['dev' => 1, 'ino' => 1];
foreach (['fstat', 'stat'] as $phase) {
    foreach ([new \RuntimeException('metadata fault'), new \Error('metadata fault')] as $failure)
    foreach ([null, new \RuntimeException('pending path fault'), new \Error('pending path fault')] as $pending)
    foreach ([null, new \RuntimeException('close fault'), new \Error('close fault')] as $cleanup)
    foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
        // The first metadata fault wins until finally; later path and lock faults must never run.
        $GLOBALS['faults'] = [$phase => $failure] + ['stat' => $pending, 'lock' => $pending, 'close' => $cleanup];
        $busy = true;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssLockFileAcquire',
            ['/fixture/lock', $nonBlocking, 'c+', false, $closeOnBusy, &$busy]);
        $rows[] = [$result, $busy, $caught === ($cleanup ?? $failure), $events, is_resource($GLOBALS['acquired'])];
    }
}
\fclose($GLOBALS['stream']);
PHP)));
    }

    public function testNativeIdentitiesPreserveSignedExtremesMismatchesAndSuppliedSnapshotPolicy(): void
    {
        $script = $this->pmssObservationRowsSource(<<<'PHP'
foreach ([0, 1, -1, PHP_INT_MIN, PHP_INT_MAX] as $dev) foreach ([0, 1, -1, PHP_INT_MIN, PHP_INT_MAX] as $ino) {
    $GLOBALS['opened'] = ['dev' => $dev, 'ino' => $ino, 'extension' => ['opaque']];
    foreach ([['dev' => $dev, 'ino' => $ino], ['dev' => $dev === 0 ? 1 : 0, 'ino' => $ino],
        ['dev' => $dev, 'ino' => $ino === 0 ? 1 : 0]] as $named) {
        foreach ([false, true] as $supplied) $rows[] = matchObserve($supplied);
    }
}
// Supplied snapshots retain strict comparison rather than the observed-lock validation policy.
$GLOBALS['opened'] = $GLOBALS['named'] = [];
$rows[] = matchObserve(true);
PHP).<<<'PHP'

\fclose($GLOBALS['stream']);
PHP;
        $expected = [];
        foreach ([true, false, false] as $match) {
            foreach ([['safe', 'fstat', 'stat'], ['fstat']] as $events) $expected[] = [$match, true, $events, true, 0];
        }
        $expected = array_merge(...array_fill(0, 25, $expected));
        $expected[] = [true, true, ['fstat'], true, 0];
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture($prefix).$script), $prefix);
        }
    }

    /** Five incomplete records plus two identity-field mutations for every malformed value. */
    private const SNAPSHOT_COUNT = 5 + 2 * 20;

    /** Export either delivered matcher beside the real acquiring caller and intercepted I/O. */
    private function fixture(string $prefix = 'pmss'): string
    {
        $namespace = 'RuntimeLockPathMetadataFixture';
        // Normalize only fixture-local names so both copies share the same adversarial scenarios.
        return $this->pmssObservationFunctionsFixture($namespace, [$prefix.'StreamHandleIsOpen',
            $prefix.'FilesystemStatSameInode', 'pmssFilesystemStatHasIdentity', $prefix.'LockFileHandleMatchesPath'],
            'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
function invalidSnapshots() {
    $snapshots = [false, null, [], ['dev' => 1], ['ino' => 1]];
    foreach (\pmssTestingFieldMutations(['dev' => 1, 'ino' => 1], ['dev', 'ino'],
        [null, false, true, '', '0', '1', '1suffix', "1\0", 0.0, 1.0, 1.5, INF, -INF, NAN,
        [], [1], new \stdClass(), $GLOBALS['stream'], \pmssTestingStringableValue('1'),
        \pmssTestingStringableValue('1', new \RuntimeException('Unexpected conversion'))]) as [, $stat]) $snapshots[] = $stat;
    return $snapshots;
}
function pmssLockFilePathIsSafe($path) { return observe('safe', true); }
function fstat($handle) { return observe('fstat', $GLOBALS['opened']); }
function stat($path) { return observe('stat', $GLOBALS['named']); }
function fopen($path, $mode) { observe('open'); return $GLOBALS['acquired'] = \pmssTestingMemoryStreamCreate(); }
function flock($handle, $operation) { return observe('lock', true); }
function matchObserve($supplied = false) {
    $metadata = ['stale' => true];
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssLockFileHandleMatchesPath',
        [$GLOBALS['stream'], '/fixture/lock', $supplied ? $GLOBALS['named'] : null, &$metadata]);
    return [$result, $metadata === (is_array($GLOBALS['opened']) ? $GLOBALS['opened'] : null),
        $events, is_resource($GLOBALS['stream']), \ftell($GLOBALS['stream'])];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .\pmssTestingMemoryStreamCloseSource('$GLOBALS["faults"]["close"] ?? null', 'true', '"close"'),
            ['observe', 'operationObserve', 'operationCaptureObserve'], [$prefix => 'pmss'])
            .\pmssTestingFunctionExport('pmssLockFileAcquire', $namespace);
    }
}
