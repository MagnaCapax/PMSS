<?php
/** Verify lock descriptor identity metadata before exporting child closures. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class RuntimeLockFdMetadataSafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;

    public function testMalformedHandleMetadataClearsStaleClosuresBeforeScanning(): void
    {
        $this->assertSame(array_fill(0, 3 * $this->snapshotCount(),
            [[false, '', ['directory', 'handle'], true], self::RECOVERED]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$GLOBALS['entries'] = ['9', '5', '3', '03'];
$GLOBALS['candidateStat'] = ['dev' => 7, 'ino' => 20];
foreach (invalidSnapshots() as $invalid)
foreach (\pmssTestingFaults('pending probe fault', true) as $pending) {
    $GLOBALS['handleStat'] = $invalid;
    $GLOBALS['faults'] = array_fill_keys(['scan', '9', '5', '3', '03'], $pending);
    // A failed observation must remove an earlier export rather than preserve stale closures.
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    $failed = closureObserve();
    // Retry on the same borrowed stream without reseeding the export.
    $GLOBALS['faults'] = [];
    $GLOBALS['handleStat'] = ['dev' => 7, 'ino' => 19];
    $rows[] = [$failed, closureObserve()];
}
\fclose($GLOBALS['stream']);
PHP));
    }

    /** A later probe cannot replace the first fault or publish descriptors matched before it. */
    public function testLiveProbeFaultsPreserveIdentityExportAndCallerOwnership(): void
    {
        $phases = ['directory', 'handle', 'scan', '9', '5', '3', '03'];
        $expected = [];
        foreach ($phases as $index => $phase) {
            array_push($expected, ...array_fill(0, 6, [[null, true,
                array_slice($phases, 0, $index + 1), '41', true], self::RECOVERED]));
        }
        $this->assertSame($expected, $this->pmssRunObservationCasesFixture($this->fixture(), $phases, <<<'PHP'
$GLOBALS['handleStat'] = ['dev' => 7, 'ino' => 19];
$GLOBALS['candidateStat'] = ['dev' => 7, 'ino' => 20];
$GLOBALS['entries'] = ['9', '5', '3', '03'];
try {
    foreach ($cases as $index => $phase)
    foreach (\pmssTestingFaultPairs('probe fault', 'pending probe fault') as [$failure, $pending]) {
        $GLOBALS['faults'] = [$phase => $failure] + array_fill_keys(array_slice($cases, $index + 1), $pending);
        putenv('PMSS_UPDATE_LOCK_FDS=41');
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssLockHandleExportChildCloseFds', [$GLOBALS['stream']]);
        $failed = [$result, $caught === $failure, $events, getenv('PMSS_UPDATE_LOCK_FDS'),
            is_resource($GLOBALS['stream']) && \ftell($GLOBALS['stream']) === 2];
        $GLOBALS['faults'] = [];
        $rows[] = [$failed, closureObserve()];
    }
} finally {
    \fclose($GLOBALS['stream']);
}
PHP));
    }

    public function testMalformedDescriptorsCannotSelectClosuresOrHideLaterMatches(): void
    {
        $this->assertSame(array_merge(...array_fill(0, $this->snapshotCount(), [
            [[false, '', ['directory', 'handle', 'scan', '5'], true], self::RECOVERED],
            [['3', 'exec 3>&-; ', ['directory', 'handle', 'scan', '5', '3'], true], self::RECOVERED],
        ])), $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
// Test both an entirely unusable list and continuation to a later verified descriptor.
foreach (invalidSnapshots() as $invalid) foreach ([false, true] as $keepMatch) {
    $GLOBALS['handleStat'] = ['dev' => 7, 'ino' => 19];
    $GLOBALS['candidateStat'] = $invalid;
    $GLOBALS['entries'] = $keepMatch ? ['5', '3'] : ['5'];
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    $failed = closureObserve();
    $GLOBALS['candidateStat'] = ['dev' => 7, 'ino' => 20];
    $GLOBALS['entries'] = ['9', '5', '3', '03'];
    $rows[] = [$failed, closureObserve()];
}
\fclose($GLOBALS['stream']);
PHP));
    }

    public function testNativeIdentitiesPreserveSortedUniqueClosuresAndCallerOwnership(): void
    {
        $this->assertSame(array_fill(0, 4, ['3,9', 'exec 3>&- 9>&-; ',
            ['directory', 'handle', 'scan', '9', '4', '3', '03', '9'], true]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
// Native metadata may contain signed inode values; positivity is not an identity requirement.
foreach ([[7, 19], [0, 0], [-7, -19], [PHP_INT_MIN, PHP_INT_MAX]] as [$dev, $ino]) {
    $GLOBALS['handleStat'] = ['dev' => $dev, 'ino' => $ino];
    $GLOBALS['entries'] = ['9', '1', '4', '3', '03', '9', 'name', '0', '2'];
    $GLOBALS['candidateStat'] = ['dev' => $dev, 'ino' => $ino === 0 ? 1 : 0];
    $rows[] = closureObserve();
}
\fclose($GLOBALS['stream']);
PHP));
    }

    /** Scalar/container cases are shared; the child adds live resources and conversion traps. */
    private const INVALID_VALUES = [null, false, true, '', '0', '7', '19', '7suffix', "7\0", 0.0, 7.0, INF, NAN, [], [7]];

    private const RECOVERED = ['3,9', 'exec 3>&- 9>&-; ', ['directory', 'handle', 'scan', '9', '5', '3', '03'], true];

    /** Include failed snapshots, missing fields, and each invalid value in either identity field. */
    private function snapshotCount(): int { return 5 + 2 * (count(self::INVALID_VALUES) + 3); }

    /** Intercept scripts/lib/runtime/locks.php observations; no proc reads or descriptor closes run. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeLockFdMetadataFixture', 'scripts/lib/runtime/lockDescriptors.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.
            'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'$GLOBALS["invalidValues"] = '.var_export(self::INVALID_VALUES, true).';'.<<<'PHP'
$GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
\fseek($GLOBALS['stream'], 2);
// Keep environment projection, trace and caller ownership in one observation.
function closureObserve() {
    [, $events] = operationObserve(__NAMESPACE__.'\\pmssLockHandleExportChildCloseFds', [$GLOBALS['stream']]);
    return [getenv('PMSS_UPDATE_LOCK_FDS'), pmssLockChildClosePrefix(),
        $events, is_resource($GLOBALS['stream']) && \ftell($GLOBALS['stream']) === 2];
}
function invalidSnapshots() {
    $snapshots = [false, null, [], ['dev' => 7], ['ino' => 19]];
    foreach (\pmssTestingFieldMutations(['dev' => 7, 'ino' => 19], ['dev', 'ino'],
        array_merge($GLOBALS['invalidValues'], [$GLOBALS['stream'], new \stdClass(),
            \pmssTestingStringableValue('', new \RuntimeException('Unexpected metadata conversion'))])) as [, $snapshot]) $snapshots[] = $snapshot;
    return $snapshots;
}
function is_dir($path) { return observe('directory', true); }
function fstat($handle) { return observe('handle', $GLOBALS['handleStat']); }
function pmssDirectoryEntriesRead($path) { return observe('scan', $GLOBALS['entries']); }
function stat($path) {
    $entry = basename($path);
    // The leading-zero alias exercises deduplication after numeric descriptor conversion.
    return observe($entry, in_array($entry, ['3', '03', '9'], true) ? $GLOBALS['handleStat'] : $GLOBALS['candidateStat']);
}
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve']);
    }
}
