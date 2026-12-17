<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/torrentClients/identity.php';

final class TorrentClientsP6IdentityTest extends LibraryFixtureTestCase
{
    public function testInterpreterScriptPathDistinguishesVersionsAndDaemons(): void
    {
        $scripts = [101 => '/home/.pmss/clients/deluge/1.3.15/bin/deluged',
            102 => '/home/.pmss/clients/deluge/2.1.1/bin/deluged',
            103 => '/home/.pmss/clients/deluge/2.1.1/bin/deluge-web'];
        $ops = self::pmssMakeCallbacks(['account' => ['uid' => 1000], 'pids' => [101, 102, 103],
            'namespace' => 'mnt:[1]', 'exe' => '/usr/bin/python3.9']) + [
            'read' => static function (string $path) use ($scripts): string {
                preg_match('~/proc/([0-9]+)/([^/]+)$~', $path, $match);
                $pid = (int) ($match[1] ?? 0); $leaf = $match[2] ?? '';
                if ($leaf === 'comm') return "python3\n";
                if ($leaf === 'status') return "Uid:\t1000 1000 1000 1000\n";
                return "python3\0".($scripts[$pid] ?? '')."\0";
            },
            'storeOnly' => true,
        ];
        $this->assertSame([101, 102], \pmssTorrentClientNativeStopPids('t', 'deluge', $ops));
        $ops['scriptPath'] = $scripts[102];
        $this->assertSame([102], \pmssTorrentClientNativeStopPids('t', 'deluge', $ops));
        $ops['processName'] = 'deluge-web';
        unset($ops['scriptPath']);
        $this->assertSame([103], \pmssTorrentClientNativeStopPids('t', 'deluge', $ops));
    }

    public function testDelugeWebNativeStopMatchesSystemAndAccountScripts(): void
    {
        $home = $this->pmssMakeTempDir('pmss-deluge-web-home-');
        $this->pmssEnsureDir($home.'/bin/deluge/custom');
        $scripts = [101 => '/usr/bin/deluge-web', 102 => '/usr/local/bin/deluge-web',
            103 => '/app/deluge-web', 104 => '/home/.pmss/clients/deluge/2.1.1/bin/deluge-web',
            105 => '/usr/bin/deluge-web', 106 => '/usr/bin/deluge-web',
            107 => '/usr/bin/deluge-web', 108 => $home.'/bin/deluge/custom/deluge-web'];
        $exes = array_fill_keys(array_keys($scripts), '/usr/bin/python3.9');
        $exes[105] = '/usr/bin/python3.9 (deleted)';
        $exes[106] = false;
        $exes[107] = '/usr/bin/deluge-web';
        $signals = [];
        $ops = self::pmssMakeCallbacks(['account' => ['uid' => 1000, 'home' => $home, 'email' => 't@localhost'],
            'pids' => array_keys($scripts), 'namespace' => 'mnt:[1]']) + [
            'exe' => static function (int $pid) use ($exes) { return $exes[$pid]; },
            'read' => static function (string $path) use ($scripts) {
                preg_match('~/proc/([0-9]+)/([^/]+)$~', $path, $match);
                $pid = (int) ($match[1] ?? 0);
                if (($match[2] ?? '') === 'comm') return $pid === 107 ? "deluge-web\n" : "python3\n";
                if (($match[2] ?? '') === 'status') return "Uid:\t1000 1000 1000 1000\n";
                return "python3\0".($scripts[$pid] ?? '')."\0";
            },
            'accountRoots' => ['/home/.pmss/clients/deluge/', $home.'/bin/deluge/'],
            'processName' => 'deluge-web',
            'signal' => static function (int $pid, int $signal) use (&$signals): bool {
                $signals[] = [$pid, $signal]; return true;
            },
        ];
        $expected = [101, 102, 104, 105, 107, 108];
        $this->assertSame($expected, \pmssTorrentClientNativeStopPids('t', 'deluge', $ops));
        $this->assertSame(6, \pmssTorrentClientNativeStop('t', 'deluge', 15, $ops));
        $this->assertSame(array_map(static function (int $pid): array { return [$pid, 15]; }, $expected), $signals);
        $ops['storeOnly'] = true;
        $this->assertSame([104], \pmssTorrentClientNativeStopPids('t', 'deluge', $ops));
    }

    /**
     * Run one stop site over a process table of three processes: this account's deluge-web (101), another account's deluge-web (102)
     * and this account's deluged (103). deluge-web ignores SIGTERM and dies on SIGKILL. Returns every signal sent, in order.
     */
    private function signalsFromStopSite(string $library, string $call, array $files): array
    {
        $home = $this->pmssMakeTempDir('pmss-deluge-stop-home-');
        $this->pmssWriteFiles($home, $files);
        $setup = <<<'PHP'
require_once LIBRARY_DIR.'/torrentClients/identity.php';
function fakeTable() {
    $uids = [101 => 1000, 102 => 2000, 103 => 1000];
    $scripts = [101 => '/usr/bin/deluge-web', 102 => '/usr/bin/deluge-web', 103 => '/usr/bin/deluged'];
    return [
        'account' => static function ($user) { return ['uid' => 1000, 'home' => '/home/'.$user]; },
        'pids' => static function ($user, $name) use ($scripts) {
            return array_values(array_filter(array_keys($scripts), static function ($pid) use ($scripts, $name) {
                return substr($scripts[$pid], -strlen($name)) === $name && !in_array($pid, $GLOBALS['dead'], true);
            }));
        },
        'namespace' => static function ($pid) { return 'mnt:[1]'; },
        'exe' => static function ($pid) { return '/usr/bin/python3.9'; },
        'read' => static function ($path) use ($uids, $scripts) {
            preg_match('~/proc/([0-9]+)/([^/]+)$~', $path, $match);
            if ($match[2] === 'comm') return "python3\n";
            if ($match[2] === 'status') return "Uid:\t".$uids[(int) $match[1]]." 0 0 0\n";
            return "python3\0".$scripts[(int) $match[1]]."\0";
        },
        'accountRoots' => ['/home/.pmss/clients/deluge/'],
        'signal' => static function ($pid, $signal) { $GLOBALS['signals'][] = [$pid, $signal]; if ($signal === 9) $GLOBALS['dead'][] = $pid; return true; },
    ];
}
// The sites call the identity stop as they always do; the process table behind it is the fake one.
function pmssTorrentClientNativeStop(string $user, string $client, int $signal = 15, array $ops = []) { return \pmssTorrentClientNativeStop($user, $client, $signal, $ops + fakeTable()); }
function pmssDelugeWebStopWithGrace(string $user, array $ops = []) { \pmssDelugeWebStopWithGrace($user, $ops + fakeTable() + ['pause' => static function () {}]); }
$GLOBALS['signals'] = $GLOBALS['dead'] = [];
PHP;
        $script = $this->pmssLibraryFixture('StopSiteFixture', $library, str_replace('LIBRARY_DIR', var_export($this->pmssRepoPath('scripts/lib'), true), $setup))
            .str_replace('HOME', var_export($home, true), $call).' echo json_encode($GLOBALS["signals"]);';
        return $this->pmssRunInlinePhpJson($script, ['PMSS_HOME_DIR' => $home, 'PMSS_SEEDBOX_CONFIG_DIR' => $home], '2>&1');
    }

    /** Where an account's deluge-web is restarted after its configuration changed, only that account's deluge-web gets SIGTERM. */
    public function testDelugeWebStopSitesKeepTheirSignals(): void
    {
        $webConf = "{\"file\":1,\"format\":1}{\"port\":12345,\"sessions\":[]}";
        // Restart after a hostlist change, with Deluge enabled on the account.
        $this->assertSame([[101, 15]], $this->signalsFromStopSite('scripts/lib/user/delugeManagedConfig.php',
            'pmssDelugeRestartWebIfEnabled("fixtur01");', ['fixtur01/.delugeEnable' => '']));
        // Web.conf rewritten for a changed session list.
        $this->assertSame([[101, 15]], $this->signalsFromStopSite('scripts/lib/lighttpd/delugeWebConf.php',
            'pmssLighttpdDelugeWebPortFromConfig("fixtur01", HOME."/web.conf");', ['web.conf' => $webConf]));
        // The third site sits inside the full account configuration, which needs the port manager and shell steps; its call is read.
        $source = $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/user/deluge.php', [], ['killall']);
        $this->assertSame(1, substr_count($source, "pmssTorrentClientNativeStop(\$username, 'deluge', 15, ['processName' => 'deluge-web']);"));
    }

    /** A port repair stops the account's deluge-web with SIGTERM, waits, then SIGKILL; another account's deluge-web and its own deluged survive. */
    public function testDelugePortRepairStopsDelugeWebWithGraceThroughTheScopedIdentityStop(): void
    {
        $this->assertSame([[101, 15], [101, 9]], $this->signalsFromStopSite('scripts/lib/user/torrentPort.php',
            'pmssDelugePortEnsure("fixtur01", HOME."/fixtur01");', ['fixtur01/.delugePort' => "34567\n",
                'fixtur01/.config/deluge/web.conf' => "{\"file\":1,\"format\":1}{\"port\":12345,\"sessions\":[]}"]));
    }
}
