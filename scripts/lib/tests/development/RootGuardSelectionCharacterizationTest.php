<?php
/** Lock scan results and read order across scripts/lib/arrRootGuard.php and arrRootGuard/proc.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/arrRootGuard.php';

final class RootGuardSelectionCharacterizationTest extends TestCase
{
    /** Intercept every proc operation; no host processes, sockets or filesystem entries are inspected. */
    private function fixtureScript(): string
    {
        $script = 'namespace RootGuardSelectionFixture; require_once '
            .var_export($this->pmssRepoPath('scripts/lib/arrRootGuard.php'), true).';'.<<<'PHP'
function glob($path, $flags = 0) { $GLOBALS['events'][] = 'glob '.$path; return $GLOBALS['paths'][$path] ?? []; }
function readlink($path) { $GLOBALS['events'][] = 'link '.$path; return $GLOBALS['links'][$path] ?? false; }
function file_get_contents($path) { $GLOBALS['events'][] = 'read '.$path; return $GLOBALS['status'][$path] ?? false; }
function file($path, $flags) { $GLOBALS['events'][] = 'table '.$path; return $GLOBALS['tables'][$path] ?? false; }
PHP;
        return $script.\pmssTestingFunctionExports(['pmssRootGuardScan', 'pmssRootGuardProcessUid',
            'pmssRootGuardListeningSocketInodes', 'pmssRootGuardProcessHasListeningPort'], 'RootGuardSelectionFixture');
    }

    public function testScanSnapshotAndAcquisitionOrder(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$events = [];
$paths = ['/fixture/proc/[0-9]*' => []];
$links = $status = [];
foreach ([101 => ['/opt/Radarr/app', 0, '301'], 102 => ['/opt/Radarr/app', 1046, '401'],
    103 => ['/opt/Radarr/app', 1046, '302'], 104 => ['/fixture/unknown', 0, null],
    105 => ['/usr/bin/bash', 0, null], 106 => ['/opt/Radarr/app', null, null],
    107 => [false, 0, null], 108 => ['/usr/bin/qbittorrent-nox', 0, null],
    109 => ['/home/fixtur01/.bin/Radarr', 1046, null]] as $pid => [$exe, $uid, $inode]) {
    $dir = '/fixture/proc/'.$pid;
    $paths['/fixture/proc/[0-9]*'][] = $dir;
    $links[$dir.'/exe'] = $exe;
    $status[$dir.'/status'] = $uid === null ? false : "Uid:\t".$uid."\t0\t0\t0\n";
    if ($inode !== null) {
        $paths[$dir.'/fd/*'] = [$dir.'/fd/3'];
        $links[$dir.'/fd/3'] = 'socket:['.$inode.']';
    }
}
$tables = ['/fixture/net/tcp' => [
    '0: 0100007F:1EC6 0:0 0A 0 0 0 0 0 301',
    '1: 0100007F:1EC6 0:0 01 0 0 0 0 0 302',
    '2: 0100007F:ZZZZ 0:0 0A 0 0 0 0 0 303',
    '3: 0100007F:1EC6 0:0 0A 0 0 0 0 0 not-an-inode', 'short row',
], '/fixture/net/tcp6' => ['0: 00000000000000000000000000000000:1EC6 0:0 0A 0 0 0 0 0 401']];
echo json_encode([pmssRootGuardScan('/fixture/proc', '/opt', '/fixture/net'), $events]);
PHP;
        [$found, $events] = $this->pmssRunInlinePhpJson($script);
        $this->assertSame([
            101 => ['app' => 'Radarr', 'uid' => 0, 'exe' => '/opt/Radarr/app', 'action' => 'kill', 'predicate' => 'uid0,default_port'],
            102 => ['app' => 'Radarr', 'uid' => 1046, 'exe' => '/opt/Radarr/app', 'action' => 'kill', 'predicate' => 'default_port'],
            104 => ['app' => null, 'uid' => 0, 'exe' => '/fixture/unknown', 'action' => 'alert', 'predicate' => 'uid0'],
            108 => ['app' => 'qBittorrent', 'uid' => 0, 'exe' => '/usr/bin/qbittorrent-nox', 'action' => 'kill', 'predicate' => 'uid0'],
        ], $found);
        $this->assertSame([
            'table /fixture/net/tcp', 'table /fixture/net/tcp6', 'glob /fixture/proc/[0-9]*',
            'link /fixture/proc/101/exe', 'read /fixture/proc/101/status', 'glob /fixture/proc/101/fd/*', 'link /fixture/proc/101/fd/3',
            'link /fixture/proc/102/exe', 'read /fixture/proc/102/status', 'glob /fixture/proc/102/fd/*', 'link /fixture/proc/102/fd/3',
            'link /fixture/proc/103/exe', 'read /fixture/proc/103/status', 'glob /fixture/proc/103/fd/*', 'link /fixture/proc/103/fd/3',
            'link /fixture/proc/104/exe', 'read /fixture/proc/104/status',
            'link /fixture/proc/105/exe', 'read /fixture/proc/105/status',
            'link /fixture/proc/106/exe', 'read /fixture/proc/106/status', 'link /fixture/proc/107/exe',
            'link /fixture/proc/108/exe', 'read /fixture/proc/108/status',
            'link /fixture/proc/109/exe', 'read /fixture/proc/109/status',
        ], $events);
    }

    public function testMissingTablesSkipDescriptorReadsAndMissingProcListIsEmpty(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$events = $paths = $links = $status = $tables = [];
$empty = pmssRootGuardScan('/fixture/proc', '/opt', '/fixture/net');
$noPort = pmssRootGuardProcessHasListeningPort('/fixture/proc/101', 7878, []);
echo json_encode([$empty, $noPort, $events]);
PHP;
        $this->assertSame([[], false, ['table /fixture/net/tcp', 'table /fixture/net/tcp6',
            'glob /fixture/proc/[0-9]*']], $this->pmssRunInlinePhpJson($script));
    }
}
