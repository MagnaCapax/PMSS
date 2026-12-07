<?php
/** Verify customer-local RAID mount acquisition without host filesystem observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class CustomerStorageHealthMountInputSafetyTest extends TestCase
{
    public function testCorruptPathsCannotReachTheMountReader(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (\pmssTestingNulInsertions('/fixture/mounts') as $path) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', [$path]) === [null, []];
}
echo json_encode([count($rows) > 0, !in_array(false, $rows, true)]);
PHP;
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($script));
    }

    public function testCorruptRowsInvalidateTheWholeTableWithoutConversionOrConsumption(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('/dev/md1 /home ext4 rw 0 0', static function ($containers, $stream) {
    $row = '/dev/md1 /home ext4 rw 0 0';
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers),
        iterator_to_array(\pmssTestingNulInsertions($row)));
    $rows = [];
    foreach ($values as $bad) {
        foreach ([[$bad, $row], [$row, $bad]] as $mounts) {
            $GLOBALS['mounts'] = $mounts;
            $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts'])
                === [null, [['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES]]];
        }
    }
    return [count($rows) > 0, !in_array(false, $rows, true), ftell($stream)];
}));
PHP;
        $this->assertSame([[true, true, 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedCanonicalObservationsCannotSelectAnArray(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('/dev/md7', static function ($containers, $stream) {
    $values = array_merge([null, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers),
        iterator_to_array(\pmssTestingNulInsertions('/dev/md7')));
    $rows = [];
    foreach ($values as $canonical) {
        $GLOBALS['canonical'] = $canonical;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts'])
            === [null, [['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1']]];
    }
    return [count($rows) > 0, !in_array(false, $rows, true), ftell($stream)];
}));
PHP;
        $this->assertSame([[true, true, 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidObservationsRetainFallbacksPathsAndFirstHomeSelection(): void
    {
        $script = $this->fixture().<<<'PHP'
$row = '/dev/md1 /home ext4 rw 0 0';
$cases = [
    [[$row], false, 'md1', '/dev/md1'],
    [[$row], '/dev/md7', 'md7', '/dev/md1'],
    [[" \t/dev/md1\t/home ext4 rw 0 0\r"], false, 'md1', '/dev/md1'],
    [['/fixture/device\040with\040space /home ext4 rw 0 0'], '/dev/md9', 'md9', '/fixture/device with space'],
    [['/dev/vda1 / ext4 rw 0 0', $row, '/dev/md2 /home ext4 rw 0 0'], false, 'md1', '/dev/md1'],
    [['/dev/vda1 /home ext4 rw 0 0', $row], false, null, '/dev/vda1'],
    [[$row], '/dev/vda1', null, '/dev/md1'],
    [[$row], '', 'md1', '/dev/md1'],
    [[$row], '0', 'md1', '/dev/md1'],
];
$rows = [];
foreach ($cases as [$mounts, $canonical, $expected, $source]) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts'])
        === [$expected, [['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES], ['canonical', $source]]];
}
$canonical = false;
foreach ([null, ''] as $path) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', [$path])
        === ['md1', [['read', '/proc/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1']]];
}
foreach ([false, null, true, 0, 1.5, 'table', [], [''], ['/dev/md1 /other ext4 rw 0 0']] as $mounts) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts'])
        === [null, [['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES]]];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 20, true), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept etc/skel/www/storageHealthRaid.php reads; load no operator RAID implementation. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CustomerStorageMountInputFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function file($path, $flags) { return observe(['read', $path, $flags], $GLOBALS['mounts'], 'read'); }
function realpath($path) { return observe(['canonical', $path], $GLOBALS['canonical'], 'canonical'); }
$mounts = ['/dev/md1 /home ext4 rw 0 0'];
$canonical = false;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'etc/skel/www/storageHealthRaid.php', 'CustomerStorageMountInputFixture');
    }
}
