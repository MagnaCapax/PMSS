<?php
/** Verify descriptor input boundaries in scripts/lib/runtime/lockDescriptors.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

final class RuntimeLockDescriptorInputSafetyTest extends CaseRowsTestCase
{
    public function testMalformedDirectoryEvidenceClearsExportsWithoutScanning(): void
    {
        $values = [null, false, 0, 1, -1, 0.0, 1.0, '', '0', '1', [], [1]];
        $this->assertSame(array_fill(0, 3 * (count($values) + 2), [[false, ['directory'], true],
            ['3,9', ['directory', 'handle', 'scan', '9', '03', '3'], true]]),
            $this->pmssRunObservationCasesFixture($this->fixture(), $values, <<<'PHP'
$handle = \pmssTestingMemoryStreamCreate('state');
\fseek($handle, 2);
$GLOBALS['entries'] = ['9', '03', '3'];
try {
    foreach (array_merge($cases, [new \stdClass(), $handle]) as $value)
    foreach (\pmssTestingFaults('pending probe fault', true) as $pending) {
        $GLOBALS['directory'] = $value;
        // Refused directory evidence must clear the old export before any later observation.
        $GLOBALS['faults'] = array_fill_keys(['handle', 'scan', '3'], $pending);
        $GLOBALS['events'] = [];
        putenv('PMSS_UPDATE_LOCK_FDS=41');
        pmssLockHandleExportChildCloseFds($handle);
        $failed = [\getenv('PMSS_UPDATE_LOCK_FDS'), $GLOBALS['events'], is_resource($handle) && \ftell($handle) === 2];
        // A subsequent successful scan must replace the cleared export using the same stream.
        $GLOBALS['directory'] = true;
        $GLOBALS['faults'] = $GLOBALS['events'] = [];
        pmssLockHandleExportChildCloseFds($handle);
        $rows[] = [$failed, [\getenv('PMSS_UPDATE_LOCK_FDS'), $GLOBALS['events'],
            is_resource($handle) && \ftell($handle) === 2]];
    }
} finally {
    \fclose($handle);
}
PHP));
    }

    public function testOversizedNamesAreSkippedBeforeStatAndValidAliasesRemainSorted(): void
    {
        $this->assertSame(['3,9,'.PHP_INT_MAX, ['directory', 'handle', 'scan',
            '0009', '3', '03', (string) PHP_INT_MAX, '0'.PHP_INT_MAX], true],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$handle = \pmssTestingMemoryStreamCreate();
$GLOBALS['directory'] = true;
$GLOBALS['entries'] = [PHP_INT_MAX.'0', str_repeat('9', 40), '0'.PHP_INT_MAX.'0',
    '0', '1', '2', 'name', '-3', '3.0', '3e0', ' 3', '3 ',
    '0009', '3', '03', (string) PHP_INT_MAX, '0'.PHP_INT_MAX];
$GLOBALS['events'] = [];
try {
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    pmssLockHandleExportChildCloseFds($handle);
    echo json_encode([\getenv('PMSS_UPDATE_LOCK_FDS'), $GLOBALS['events'], is_resource($handle)]);
} finally {
    \fclose($handle);
}
PHP));
    }

    public function testShellPrefixRetainsBoundsWhitespaceAndDuplicateOrder(): void
    {
        $cases = [
            [false, ''], [null, ''], [true, ''], [[], ''], ['', ''], ['0,1,2', ''],
            ['3,03,9,3', 'exec 3>&- 9>&-; '],
            [" \t3\r\n, 9 ", 'exec 3>&- 9>&-; '],
            ['1048576,1048577,3', 'exec 1048576>&- 3>&-; '],
            [PHP_INT_MAX.'0,3', 'exec 3>&-; '],
            ["\0".'3,9', 'exec 9>&-; '], ["3\0,9", 'exec 9>&-; '],
            ["3\0x,9", 'exec 9>&-; '], ["3,\0".'9', 'exec 3>&-; '],
        ];
        $this->assertSame(array_column($cases, 1), $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
    [$GLOBALS['rawFds']] = $case;
    $rows[] = pmssLockChildClosePrefix();
PHP));
    }

    /** Intercept only boundary observations; source helpers retain their real parsing dependencies. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('LockDescriptorInputFixture', 'scripts/lib/runtime/lockDescriptors.php',
            'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function is_dir($path) { return observe('directory', $GLOBALS['directory']); }
function fstat($handle) { return observe('handle', ['dev' => 7, 'ino' => 19]); }
function pmssDirectoryEntriesRead($path) { return observe('scan', $GLOBALS['entries']); }
function stat($path) { return observe(basename($path), ['dev' => 7, 'ino' => 19]); }
// Interception permits corrupt observations that a native environment cannot carry intact.
function getenv($key) { return $GLOBALS['rawFds']; }
PHP
            , ['observe']);
    }
}
