<?php
/** Verify lock descriptor identity metadata before exporting child closures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/filesystem.php';

class RuntimeLockFdMetadataSafetyTest extends TestCase
{
    public function testMalformedHandleMetadataClearsStaleClosuresBeforeScanning(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (invalidSnapshots() as $snapshot) {
    $GLOBALS['handleStat'] = $snapshot;
    $GLOBALS['events'] = [];
    // A failed observation must remove an earlier export rather than preserve stale closures.
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    pmssLockHandleExportChildCloseFds($GLOBALS['stream']);
    $rows[] = [getenv('PMSS_UPDATE_LOCK_FDS'), pmssLockChildClosePrefix(),
        $GLOBALS['events'], is_resource($GLOBALS['stream'])];
}
\fclose($GLOBALS['stream']);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, $this->snapshotCount(), [false, '', ['directory', 'handle'], true]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedDescriptorsCannotSelectClosuresOrHideLaterMatches(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
// Test both an entirely unusable list and continuation to a later verified descriptor.
foreach (invalidSnapshots() as $snapshot) foreach ([false, true] as $keepMatch) {
    $GLOBALS['handleStat'] = ['dev' => 7, 'ino' => 19];
    $GLOBALS['candidateStat'] = $snapshot;
    $GLOBALS['entries'] = $keepMatch ? ['5', '3'] : ['5'];
    $GLOBALS['events'] = [];
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    pmssLockHandleExportChildCloseFds($GLOBALS['stream']);
    $rows[] = [getenv('PMSS_UPDATE_LOCK_FDS'), pmssLockChildClosePrefix(),
        $GLOBALS['events'], is_resource($GLOBALS['stream'])];
}
\fclose($GLOBALS['stream']);
echo json_encode($rows);
PHP;
        $expected = [];
        for ($index = 0; $index < $this->snapshotCount(); ++$index) {
            $expected[] = [false, '', ['directory', 'handle', 'scan', '5'], true];
            $expected[] = ['3', 'exec 3>&-; ', ['directory', 'handle', 'scan', '5', '3'], true];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeIdentitiesPreserveSortedUniqueClosuresAndCallerOwnership(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
// Native metadata may contain signed inode values; positivity is not an identity requirement.
foreach ([[7, 19], [0, 0], [-7, -19], [PHP_INT_MIN, PHP_INT_MAX]] as [$dev, $ino]) {
    $GLOBALS['handleStat'] = ['dev' => $dev, 'ino' => $ino];
    $GLOBALS['entries'] = ['9', '1', '4', '3', '03', '9', 'name', '0', '2'];
    $GLOBALS['candidateStat'] = ['dev' => $dev, 'ino' => $ino === 0 ? 1 : 0];
    $GLOBALS['events'] = [];
    pmssLockHandleExportChildCloseFds($GLOBALS['stream']);
    $rows[] = [getenv('PMSS_UPDATE_LOCK_FDS'), pmssLockChildClosePrefix(),
        $GLOBALS['events'], is_resource($GLOBALS['stream'])];
}
\fclose($GLOBALS['stream']);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 4, ['3,9', 'exec 3>&- 9>&-; ',
            ['directory', 'handle', 'scan', '9', '4', '3', '03', '9'], true]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Scalar/container cases are shared; the child adds live resources and conversion traps. */
    private function invalidValues(): array
    {
        return [null, false, true, '', '0', '7', '19', '7suffix', "7\0", 0.0, 7.0, INF, NAN, [], [7]];
    }

    /** Include failed snapshots, missing fields, and each invalid value in either identity field. */
    private function snapshotCount(): int { return 5 + 2 * (count($this->invalidValues()) + 3); }

    /** Intercept scripts/lib/runtime/locks.php observations; no proc reads or descriptor closes run. */
    private function fixture(): string
    {
        $script = 'namespace RuntimeLockFdMetadataFixture; require '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'$GLOBALS["invalidValues"] = '.var_export($this->invalidValues(), true).';'.<<<'PHP'
$GLOBALS['stream'] = \fopen('php://memory', 'w+');
function invalidSnapshots() {
    $values = array_merge($GLOBALS['invalidValues'], [$GLOBALS['stream'], new \stdClass(), new class {
        public function __toString() { throw new \RuntimeException('Unexpected metadata conversion'); }
    }]);
    $snapshots = [false, null, [], ['dev' => 7], ['ino' => 19]];
    foreach (['dev', 'ino'] as $field) foreach ($values as $value) {
        $snapshot = ['dev' => 7, 'ino' => 19];
        $snapshot[$field] = $value;
        $snapshots[] = $snapshot;
    }
    return $snapshots;
}
function is_dir($path) { $GLOBALS['events'][] = 'directory'; return true; }
function fstat($handle) { $GLOBALS['events'][] = 'handle'; return $GLOBALS['handleStat']; }
function pmssDirectoryEntriesRead($path) { $GLOBALS['events'][] = 'scan'; return $GLOBALS['entries']; }
function stat($path) {
    $entry = basename($path);
    $GLOBALS['events'][] = $entry;
    // The leading-zero alias exercises deduplication after numeric descriptor conversion.
    return in_array($entry, ['3', '03', '9'], true) ? $GLOBALS['handleStat'] : $GLOBALS['candidateStat'];
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        return $script.\pmssTestingFunctionExports(['pmssLockHandleFdList',
            'pmssLockHandleExportChildCloseFds', 'pmssLockChildClosePrefix'], 'RuntimeLockFdMetadataFixture');
    }
}
