<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TemporaryHomeRootTestCase.php';
require_once __DIR__.'/../../user/qbittorrentWatchdog.php';

/** Observe once per cron pass, and allow managed stopped repairs behind a refusal. */
final class QbittorrentWatchdogRecoveryTest extends TemporaryHomeRootTestCase
{
    public function testMissingConfigurationLogsRestoreFailureAndNeverReachesLaunch(): void
    {
        foreach (['home', 'config', 'directory'] as $layout) {
            $home = $this->pmssMakeTempDir('pmss-qbt-missing-').'/fixtur01';
            $this->pmssEnsureDir($home.($layout === 'config' ? '/.config'
                : ($layout === 'directory' ? '/.config/qBittorrent' : '')));
            $logs = []; $notices = [];
            $unreachable = static function (): void { throw new \RuntimeException('Failed restore reached launch preparation'); };
            $ops = ['account' => static function ($user, $home) use (&$notices): bool {
                return \pmssQbittorrentRestore($home, [
                    'notice' => static function ($home, $message) use (&$notices): void { $notices[] = $message; },
                ] + self::pmssMakeCallbacks(['stopped' => true]));
            }, 'log' => static function ($user, $message, $event) use (&$logs): void { $logs[] = [$user, $message, $event]; },
                'port' => $unreachable, 'auth' => $unreachable, 'throttle' => $unreachable,
            ] + self::pmssMakeCallbacks(['running' => false, 'portResolve' => 24000]);
            $this->assertTrue(\pmssQbittorrentWatchdogRunning('fixtur01', $home, $ops));
            $this->assertSame([$layout === 'directory' ? 'qBittorrent.conf could not be read.'
                : 'qBittorrent start refused: the configuration path is unavailable.'], $notices);
            $this->assertSame([['fixtur01',
                'qBittorrent start deferred for fixtur01: account configuration preparation failed; check ~/.tmp, ~/.config/qBittorrent and the panel notice.',
                ['event' => 'qbittorrent_restore_failed', 'level' => 'WARN', 'user' => 'fixtur01'],
            ]], $logs);
            $this->assertFalse(file_exists($home.'/.config/qBittorrent/qBittorrent.conf'));
        }
    }

    public function testStoppedRefusalStillRunsPortAndAuthRepairBeforeRelease(): void
    {
        $events = [];
        $this->assertFalse(\pmssQbittorrentWatchdogRunning('t', '/fixture/t', [
            'account' => static function ($user, $home, $observe = false, $release = false) use (&$events): bool {
                $events[] = $release ? 'release' : 'restore'; return true;
            },
            'log' => static function (): void { throw new \RuntimeException('Successful restore logged a failure'); },
            'throttle' => static function ($user, $running): bool { return $running; },
        ]
            + self::pmssMakeCallbacks(['portResolve' => 45678, 'proxy' => true, 'running' => false])
            + self::pmssMakeCallbacks(['port' => true, 'auth' => false, 'managed' => null], $events)));
        $this->assertSame(['restore', 'port', 'auth', 'managed', 'release'], $events);
    }

    public function testRunningCustomerPortDoesNotReachStoppedPortReconcile(): void
    {
        $events = [];
        $this->assertTrue(\pmssQbittorrentWatchdogRunning('t', '/fixture/t', [
            'account' => static function ($user, $home, $observe) use (&$events): bool {
                $events[] = $observe ? 'observe' : 'restore'; return true;
            },
            'port' => static function (): void { throw new \RuntimeException('Running customer port was reconciled'); },
            'managed' => static function ($user, $running) use (&$events): void { $events[] = $running ? 'running' : 'stopped'; },
            'throttle' => static function ($user, $running): bool { return $running; },
        ] + self::pmssMakeCallbacks(['portResolve' => 45678, 'proxy' => true, 'running' => true, 'auth' => false])));
        $this->assertSame(['observe', 'running'], $events);
    }

    public function testDefaultFallbackStopsAndLogsOnceThenSafeConfigReleasesTheMarker(): void
    {
        $home = $this->pmssMakeTempDir('pmss-qbt-fallback-cycle-');
        $config = "[Meta]\nMigrationVersion=12\n[WebUI]\nPort=23456\nPassword_PBKDF2=@ByteArray(c2FsdA==:aGFzaA==)\n";
        $path = $this->pmssWriteFile($home.'/.config/qBittorrent/qBittorrent.conf', "[Meta]\nMigrationVersion=12\n[WebUI]\nPort=23456\n");
        $this->pmssWriteFile($home.'/.qbittorrentPort', '23456');
        $stops = 0; $notices = 0; $live = true;
        $ops = ['attempts' => 1, 'build' => '5.3.0',
            'pids' => static function () use (&$live): array { return $live ? [101] : []; },
            'stop' => static function () use (&$stops, &$live): bool { $stops++; $live = false; return true; },
            'notice' => static function ($home, $text) use (&$notices): void { $notices++; \pmssQbittorrentFrontendNotice($home, $text); },
            'pause' => static function (): void { throw new \RuntimeException('Per-cycle observation slept'); },
        ] + self::pmssMakeCallbacks(['listeners' => [['address' => '00000000', 'port' => 8080]]]);
        $watchdog = ['running' => static function () use (&$live): bool { return $live; },
            'account' => static function ($user, $home, $observe = false, $release = false) use ($ops): bool {
                if ($observe) return \pmssQbittorrentFrontendSocketWait($home, $ops);
                if (!$release) return true;
                return \pmssQbittorrentFrontendRefusalReady($home, [
                    'build' => '5.3.0',
                ] + self::pmssMakeCallbacks(['accountPids' => []]));
            },
            'throttle' => static function ($user, $running): bool { return $running; },
        ] + self::pmssMakeCallbacks(['portResolve' => 45678, 'proxy' => true, 'port' => true, 'auth' => false, 'managed' => null]);
        for ($cycle = 0; $cycle < 2; $cycle++)
            $this->assertTrue(\pmssQbittorrentWatchdogRunning('t', $home, $watchdog));
        $this->assertSame(1, $stops);
        $this->assertSame(1, $notices);
        $this->pmssWriteFile($path, $config);
        $this->assertFalse(\pmssQbittorrentWatchdogRunning('t', $home, $watchdog));
        $this->assertFalse(file_exists($home.'/.config/pmss/torrentClients/qbittorrent.refused'));
    }
}
