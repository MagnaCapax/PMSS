<?php
/** Verify home-array observation types in scripts/lib/storageHealth/raidHome.php without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageHealthHomeArrayObservationSafetyTest extends TestCase
{
    public function testMalformedRowsInvalidateTheWholeTableWithoutConversionsOrLookups(): void
    {
        $script = $this->fixture().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('/dev/md1 /home ext4 rw 0 0', static function ($containers) {
    $rows = [];
    $row = '/dev/md1 /home ext4 rw 0 0';
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers)) as $bad) {
        // Even a valid first /home row cannot certify a corrupt later observation.
        foreach ([[$bad, $row], [$row, $bad]] as $mounts) {
            $GLOBALS['mounts'] = $mounts;
            $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts']);
        }
    }
    return $rows;
});
echo json_encode($observed);
PHP;
        $this->assertSame([array_fill(0, 36, [null, [['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES]]]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedCanonicalObservationsRemainUnknownWithoutConversions(): void
    {
        $script = $this->fixture().<<<'PHP'
$mounts = ['/dev/md1 /home ext4 rw 0 0'];
$observed = \pmssTestingTextContainerCapture('/dev/md7', static function ($containers) {
    $rows = [];
    $badValues = array_merge([null, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers),
        iterator_to_array(\pmssTestingNulInsertions('/dev/md7')));
    foreach ($badValues as $canonical) {
        $GLOBALS['canonical'] = $canonical;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts']);
    }
    return $rows;
});
echo json_encode($observed);
PHP;
        $this->assertSame([array_fill(0, 26, [null, [
            ['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1'],
        ]]), true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidTextKeepsFallbacksEscapesAndFirstHomeSelection(): void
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
    [[$row], '/dev/md/home', null, '/dev/md1'],
    [[$row], '', 'md1', '/dev/md1'],
    [[$row], '0', 'md1', '/dev/md1'],
];
$rows = [];
foreach ($cases as [$mounts, $canonical, $expected, $source]) {
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts']);
    $rows[] = [$result === $expected, $events === [
        ['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES], ['canonical', $source],
    ]];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 10, [true, true]), $this->pmssRunInlinePhpJson($script));
    }

    public function testUnavailableTablesAndDefaultPathsKeepTheirReadContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, false, true, 0, 1.5, 'table', [], [''], ['/dev/md1 /other ext4 rw 0 0']] as $mounts) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', ['/fixture/mounts']);
}
$mounts = ['/dev/md1 /home ext4 rw 0 0'];
foreach ([null, ''] as $path) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', [$path]);
}
foreach (["\0", "/fixture/mounts\0suffix"] as $path) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthHomeArrayResolve', [$path]);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(
            array_fill(0, 9, [null, [['read', '/fixture/mounts', FILE_IGNORE_NEW_LINES]]]),
            array_fill(0, 2, ['md1', [['read', '/proc/mounts', FILE_IGNORE_NEW_LINES], ['canonical', '/dev/md1']]]),
            array_fill(0, 2, [null, []])
        ), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept both filesystem observations; global runtime helpers retain their normal implementation. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHomeArrayObservationFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth/common.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function file($path, $flags) { return observe(['read', $path, $flags], $GLOBALS['mounts'], 'read'); }
function realpath($path) { return observe(['canonical', $path], $GLOBALS['canonical'], 'canonical'); }
$canonical = false;
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/storageHealth/raidHome.php', 'StorageHomeArrayObservationFixture');
    }
}
