<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/torrentClients/identity.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';
require_once dirname(__DIR__, 2).'/user/torrentPort.php';

/**
 * Intent: scripts/lib/tests/development/TorrentClientTermGraceBeforeKillTest.php -- the qBittorrent and deluge-web port repairs stop the
 * client with SIGTERM and a bounded wait before any SIGKILL, so in-flight writes are not cut and the config is not
 * rewritten by a still-exiting client.
 */
final class TorrentClientTermGraceBeforeKillTest extends TestCase
{
    public function testNativeClientStopTermsThenWaitsThenKillsOnlyWhenStillPresent(): void
    {
        foreach (array('exits' => array(array(1), array(1), array()), 'hangs' => array(array(1), array(1), array(1), array(1))) as $case => $polls) {
            $signals = array();
            \pmssTorrentClientNativeStopWithGrace('fixtur01', 'qbittorrent', array(
                'stop' => static function (int $signal) use (&$signals): int { $signals[] = $signal; return 1; },
                'remaining' => static function () use (&$polls): array { return count($polls) > 1 ? array_shift($polls) : $polls[0]; },
                'attempts' => 2,
            ) + self::pmssMakeCallbacks(['pause' => null]));
            $this->assertSame($case === 'exits' ? array(15) : array(15, 9), $signals, $case);
        }
    }

    public function testDelugeWebStopTermsFirstKillsOnlyIfStillRunningAndNeverTouchesDeluged(): void
    {
        // deluge-web exits on SIGTERM: no SIGKILL. It ignores SIGTERM: SIGKILL follows. deluged (pid 11) is never signalled.
        foreach (array(15 => array(array(12, 15)), 9 => array(array(12, 15), array(12, 9))) as $diesOnSignal => $expected) {
            $alive = array(11 => true, 12 => true);
            $signals = array();
            // Both processes belong to the account; only deluge-web may receive a signal.
            $names = array(11 => 'deluged', 12 => 'deluge-web');
            \pmssDelugeWebStopWithGrace('fixtur01', array(
                'pids' => static function (string $user, string $name) use (&$alive): array { return array_keys($alive); },
                'read' => static function (string $path) use ($names) {
                    if (substr($path, -5) === '/comm') return $names[(int) basename(dirname($path))]."\n";
                    return substr($path, -7) === '/status' ? "Uid:\t1000 1000 1000 1000\n" : false;
                },
                'exe' => static function (int $pid) use ($names): string { return '/home/.pmss/clients/deluge/2.1.1/bin/'.$names[$pid]; },
                'signal' => static function (int $pid, int $value) use (&$alive, &$signals, $diesOnSignal): bool {
                    $signals[] = array($pid, $value);
                    if ($value === $diesOnSignal) unset($alive[$pid]);
                    return true;
                },
                'attempts' => 2,
            ) + self::pmssMakeCallbacks(['account' => array('uid' => 1000), 'namespace' => 'mnt:[host]', 'pause' => null]));
            $this->assertSame($expected, $signals, 'dies on '.$diesOnSignal);
            $this->assertSame(array(11), array_keys($alive));
        }
    }

    public function testPortRepairUsesTheGraceHelper(): void
    {
        // A qBittorrent port repair that must change the config stops the client with SIGTERM and edits the config only once the client
        // is gone: SIGKILL follows only for a client that stays. An unchanged port stops nothing.
        foreach (['exits' => [array(1), array(1), array()], 'hangs' => [array(1), array(1), array(1), array(1)], 'unchanged' => null] as $case => $polls) {
            [$user, $home] = $this->repairHome();
            $conf = $this->pmssWriteFile($home.'/.config/qBittorrent/qBittorrent.conf', "[Preferences]\nWebUI\\Port=".($polls === null ? '45678' : '12345')."\n");
            $this->pmssWriteFile($home.'/.qbittorrentPort', "45678\n");
            $signals = $oldConfigSeen = array();
            $this->assertTrue(\pmssQbittorrentPortEnsure($user, $home, null, array(
                'stop' => static function (int $signal) use (&$signals): int { $signals[] = $signal; return 1; },
                'remaining' => static function () use (&$polls, &$oldConfigSeen, $conf): array {
                    $oldConfigSeen[] = strpos((string) file_get_contents($conf), 'Port=12345') !== false;
                    return count((array) $polls) > 1 ? array_shift($polls) : (array) ($polls[0] ?? array());
                },
                'attempts' => 2,
            ) + self::pmssMakeCallbacks(['pause' => null])), $case);
            $this->assertSame($case === 'exits' ? array(15) : ($case === 'hangs' ? array(15, 9) : array()), $signals, $case);
            $this->assertStringContainsString("WebUI\\Port=45678\n", (string) file_get_contents($conf), $case);
            $this->assertSame(array_fill(0, count($oldConfigSeen), true), $oldConfigSeen, $case.': the config changed while the client was still running');
        }
    }

    public function testDelugePortRepairUsesTheDelugeWebGraceStop(): void
    {
        // A deluge-web port repair stops only deluge-web (never deluged), with SIGTERM first, and rewrites web.conf after it is gone.
        foreach (array(15 => array(array(12, 15)), 9 => array(array(12, 15), array(12, 9))) as $diesOnSignal => $expected) {
            [$user, $home] = $this->repairHome();
            $webConf = $this->pmssWriteFile($home.'/.config/deluge/web.conf', '{"file":1,"format":1}{"port":12345,"sessions":[]}');
            $this->pmssWriteFile($home.'/.delugeWebPort', "34567\n");
            $alive = array(11 => true, 12 => true);
            $names = array(11 => 'deluged', 12 => 'deluge-web');
            $signals = $oldConfigSeen = array();
            $this->assertTrue(\pmssDelugePortEnsure($user, $home, array(
                'pids' => static function (string $account, string $name) use (&$alive, &$oldConfigSeen, $webConf): array {
                    $oldConfigSeen[] = strpos((string) file_get_contents($webConf), '"port":12345') !== false;
                    return array_keys($alive);
                },
                'read' => static function (string $path) use ($names) {
                    if (substr($path, -5) === '/comm') return $names[(int) basename(dirname($path))]."\n";
                    return substr($path, -7) === '/status' ? "Uid:\t1000 1000 1000 1000\n" : false;
                },
                'exe' => static function (int $pid) use ($names): string { return '/home/.pmss/clients/deluge/2.1.1/bin/'.$names[$pid]; },
                'signal' => static function (int $pid, int $value) use (&$alive, &$signals, $diesOnSignal): bool {
                    $signals[] = array($pid, $value);
                    if ($value === $diesOnSignal) unset($alive[$pid]);
                    return true;
                },
                'attempts' => 2,
            ) + self::pmssMakeCallbacks(['account' => array('uid' => 1000), 'namespace' => 'mnt:[host]', 'pause' => null])), 'dies on '.$diesOnSignal);
            $this->assertSame($expected, $signals, 'dies on '.$diesOnSignal);
            $this->assertSame(array(11), array_keys($alive));
            $parsed = \pmssDelugeReadWebConf($webConf);
            $this->assertSame(34567, $parsed['config']['port']);
        }
    }

    /** @return array{0:string,1:string} an account name and its empty home below a temporary PMSS_HOME_DIR */
    private function repairHome(): array
    {
        $root = $this->pmssMakeTempDir('pmss-port-repair-home-');
        $user = 'user'.bin2hex(random_bytes(2));
        $this->pmssEnsureDir($root.'/'.$user);
        $this->pmssTrackEnvOverrides(['PMSS_HOME_DIR' => $root]);
        return array($user, $root.'/'.$user);
    }
}
