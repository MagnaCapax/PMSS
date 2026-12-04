<?php
/** Verify quota proc discovery boundaries without reading host processes or descriptors. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class UserProcHeldDiscoverySafetyTest extends TestCase
{
    public function testMalformedRootsCannotReachFilesystemDiscovery(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture/proc", "/fixture/proc\0", "/fixture/\0proc",
    "/fixture/proc\0suffix", " \0/fixture/proc\0\n"] as $root) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssUserProcHeldBlocks(1500, 7, $root, $statReader), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 7, [null, []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedPidNamesCannotAliasRepresentableProcesses(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['', '0', '00', '1', '0001', '-2', '+2', '2.0', '2e3', ' 2', '2 ', "2\0",
    PHP_INT_MAX.'0', '000'.PHP_INT_MAX.'0', str_repeat('9', 80)] as $entry) {
    foreach ([false, true] as $withValid) {
        $GLOBALS['pids'] = $withValid ? [$entry, '12345'] : [$entry];
        $GLOBALS['events'] = [];
        $rows[] = [pmssUserProcHeldBlocks(1500, 7, '/fixture/proc', $statReader), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = array_merge(...array_fill(0, 15, [
            [null, $this->discoveryEvents()], [8, $this->discoveryEvents(12345)],
        ]));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testValidPidBoundsAndLeadingZerosKeepNormalizedPaths(): void
    {
        $cases = [['2', 2], ['0002', 2], ['12345', 12345], ['00012345', 12345],
            [(string) PHP_INT_MAX, PHP_INT_MAX], ['000'.PHP_INT_MAX, PHP_INT_MAX]];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$entry]) {
    $GLOBALS['pids'] = [$entry];
    $GLOBALS['events'] = [];
    $rows[] = [pmssUserProcHeldBlocks(1500, 7, '/fixture/proc', $statReader), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [, $pid]) {
            $expected[] = [8, $this->discoveryEvents($pid)];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Pin ordering and normalized paths independently of the discovery implementation. */
    private function discoveryEvents(?int $pid = null): array
    {
        $events = [['directory', '/fixture/proc'], ['entries', '/fixture/proc']];
        return $pid === null ? $events : array_merge($events, [
            ['uid', $pid, '/fixture/proc'], ['entries', '/fixture/proc/'.$pid.'/fd'],
            ['stat', '/fixture/proc/'.$pid.'/fd/3'],
        ]);
    }

    /** Load scripts/lib/user/userProcHeldBlocks.php with every process observation intercepted. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('UserProcHeldDiscoveryFixture', ['observe']).<<<'PHP'
function is_dir($path) { return observe(['directory', $path], true, 'directory'); }
function pmssDirectoryEntriesRead($path) {
    return observe(['entries', $path], substr($path, -3) === '/fd' ? ['3'] : ($GLOBALS['pids'] ?? []), 'entries');
}
function pmssUserConfigProcStatusUid($pid, $root) { return observe(['uid', $pid, $root], 1500, 'uid'); }
$statReader = static function ($path) {
    return observe(['stat', $path], ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8], 'stat');
};
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/user/userProcHeldBlocks.php', 'UserProcHeldDiscoveryFixture');
    }
}
