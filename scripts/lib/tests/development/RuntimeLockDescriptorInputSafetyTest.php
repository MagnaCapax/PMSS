<?php
/** Verify descriptor input boundaries in scripts/lib/runtime/lockDescriptors.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeLockDescriptorInputSafetyTest extends TestCase
{
    public function testMalformedDirectoryEvidenceClearsExportsWithoutScanning(): void
    {
        $values = [null, false, 0, 1, -1, 0.0, 1.0, '', '0', '1', [], [1]];
        $script = '$values = '.var_export($values, true).';'.<<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach (array_merge($values, [new \stdClass(), $handle]) as $value) {
        $GLOBALS['directory'] = $value;
        $GLOBALS['events'] = [];
        putenv('PMSS_UPDATE_LOCK_FDS=41');
        pmssLockHandleExportChildCloseFds($handle);
        $rows[] = [\getenv('PMSS_UPDATE_LOCK_FDS'), $GLOBALS['events'], is_resource($handle)];
    }
} finally {
    \fclose($handle);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count($values) + 2, [false, ['directory'], true]),
            $this->pmssRunInlinePhpJson($this->fixture().$script));
    }

    public function testOversizedNamesAreSkippedBeforeStatAndValidAliasesRemainSorted(): void
    {
        $script = <<<'PHP'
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
PHP;
        $this->assertSame(['3,9,'.PHP_INT_MAX, ['directory', 'handle', 'scan',
            '0009', '3', '03', (string) PHP_INT_MAX, '0'.PHP_INT_MAX], true],
            $this->pmssRunInlinePhpJson($this->fixture().$script));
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
        $script = '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$raw, $expected]) {
    $GLOBALS['rawFds'] = $raw;
    $rows[] = pmssLockChildClosePrefix();
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_column($cases, 1), $this->pmssRunInlinePhpJson($this->fixture().$script));
    }

    /** Intercept only boundary observations; exported functions retain their real parsing dependencies. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('LockDescriptorInputFixture', ['warningsThrow'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .<<<'PHP'
function is_dir($path) { $GLOBALS['events'][] = 'directory'; return $GLOBALS['directory']; }
function fstat($handle) { $GLOBALS['events'][] = 'handle'; return ['dev' => 7, 'ino' => 19]; }
function pmssDirectoryEntriesRead($path) { $GLOBALS['events'][] = 'scan'; return $GLOBALS['entries']; }
function stat($path) { $GLOBALS['events'][] = basename($path); return ['dev' => 7, 'ino' => 19]; }
// Interception permits corrupt observations that a native environment cannot carry intact.
function getenv($key) { return $GLOBALS['rawFds']; }
warningsThrow();
PHP
            .\pmssTestingFunctionExports(['pmssLockHandleFdList', 'pmssLockHandleExportChildCloseFds',
                'pmssLockChildClosePrefix'], 'LockDescriptorInputFixture');
    }
}
