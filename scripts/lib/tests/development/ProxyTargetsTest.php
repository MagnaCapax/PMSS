<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../lighttpd/proxyTargets.php';

/** The route decision reads ports and kernel evidence through seams, never the host's own state. */
final class ProxyTargetsTest extends TestCase
{
    /** Decide with fixed marker files, holders and clients; every app is switched on unless the ops say otherwise. */
    private function decide(array $ports, array $holders, array $ops = []): array
    {
        $account = ['uid' => 1001];
        return \pmssLighttpdProxyTargets('fixtur01', '/home/fixtur01', $ops + [
            'account' => static function () use ($account): array { return $account; },
            'port' => static function (string $path) use ($ports): ?int { return $ports[basename($path)] ?? null; },
            'holder' => static function (int $port, int $uid) use ($holders): string { return $uid === 1001 ? ($holders[$port] ?? 'none') : 'foreign'; },
            'docker' => static function (): ?int { return null; },
            'webConf' => static function (): ?array { return null; },
            'rcloneSocket' => static function (): ?string { return null; },
            'switched' => static function (): bool { return true; },
        ]);
    }

    /** A port the account listens on is routed; a port it does not hold is not. */
    public function testTcpRoutesNeedTheAccountsOwnListener(): void
    {
        $ports = ['qbittorrent-fixtur01' => 24000, '.rclonePort' => 24001, '.invidiousPort' => 24002, '.delugeWebPort' => 24003];
        $own = $this->decide($ports, [24000 => 'own', 24001 => 'own', 24002 => 'own', 24003 => 'own']);
        $this->assertSame(['qbittorrent' => 24000, 'deluge' => 24003, 'rclone' => 24001, 'invidious' => 24002, 'transmission' => null], $own);
        // Nothing of the account listens there: the routes stay idle, never pointed at the port.
        $idle = ['qbittorrent' => '/home/fixtur01/.lighttpd/qbittorrent-idle.sock', 'deluge' => '/home/fixtur01/.lighttpd/deluge-idle.sock',
            'rclone' => '/home/fixtur01/.lighttpd/rclone-idle.sock', 'invidious' => '/home/fixtur01/.lighttpd/invidious-idle.sock', 'transmission' => null];
        foreach (['none', 'foreign', 'unknown'] as $state) {
            $this->assertSame($idle, $this->decide($ports, [24000 => $state, 24001 => $state, 24002 => $state, 24003 => $state]), $state);
        }
    }

    /** An app the account switched off has no route at all, even when the account holds its port; Invidious needs a pinned port. */
    public function testSwitchedOffAppsHaveNoRoute(): void
    {
        $ports = ['qbittorrent-fixtur01' => 24000, '.rclonePort' => 24001, '.invidiousPort' => 24002, '.delugeWebPort' => 24003];
        $all = [24000 => 'own', 24001 => 'own', 24002 => 'own', 24003 => 'own'];
        $off = ['switched' => static function (): bool { return false; }];
        $targets = $this->decide($ports, $all, $off);
        $this->assertSame(['qbittorrent' => null, 'deluge' => null, 'rclone' => null, 'invidious' => 24002, 'transmission' => null], $targets);
        $this->assertSame(null, $this->decide([], $all, $off)['invidious'], 'no pinned port, no Invidious route');
        // Only the switches the watchdogs test decide: one app on, the others off.
        $onlyDeluge = ['switched' => static function (string $path): bool { return basename($path) === '.delugeEnable'; }];
        $this->assertSame(['qbittorrent' => null, 'deluge' => 24003, 'rclone' => null, 'invidious' => 24002, 'transmission' => null],
            $this->decide($ports, $all, $onlyDeluge));
    }

    /** The switch is read at the files the app watchdogs test. */
    public function testSwitchesAreTheWatchdogMarkerFiles(): void
    {
        $asked = [];
        $this->decide([], [], ['switched' => static function (string $path) use (&$asked): bool { $asked[] = $path; return false; }]);
        $this->assertSame(['/home/fixtur01/.qbittorrentEnable', '/home/fixtur01/.delugeEnable', '/home/fixtur01/.rcloneEnable'], $asked);
    }

    /** The account's marker may differ from the reservation: the first candidate the account holds is the route. */
    public function testFirstOwnedCandidateWins(): void
    {
        $ports = ['qbittorrent-fixtur01' => 24000, '.qbittorrentPort' => 25000];
        $this->assertSame(25000, $this->decide($ports, [24000 => 'foreign', 25000 => 'own'])['qbittorrent']);
        $this->assertSame(24000, $this->decide($ports, [24000 => 'own', 25000 => 'own'])['qbittorrent']);
        $this->assertSame('/home/fixtur01/.lighttpd/qbittorrent-idle.sock', $this->decide($ports, [24000 => 'foreign', 25000 => 'foreign'])['qbittorrent']);
    }

    /** A moved Deluge web port is followed through its own config, with the markers as fallbacks. */
    public function testDelugeFollowsItsWebConfig(): void
    {
        $webConf = static function (): array { return ['config' => ['port' => 24100]]; };
        $targets = $this->decide(['.delugeWebPort' => 24003], [24100 => 'own', 24003 => 'own'], ['webConf' => $webConf]);
        $this->assertSame(24100, $targets['deluge']);
        $targets = $this->decide(['.delugeWebPort' => 24003], [24100 => 'foreign', 24003 => 'own'], ['webConf' => $webConf]);
        $this->assertSame(24003, $targets['deluge']);
        $targets = $this->decide(['.delugePort' => 24200], [24201 => 'own']);
        $this->assertSame(24201, $targets['deluge']);
    }

    /** A running Docker client owns its route, native or not, whatever the switch says; a stopped one leaves none. */
    public function testDockerClientsFollowTheirRunningContainer(): void
    {
        $docker = static function (string $user, string $app): ?int { return ['qbittorrent' => 24500, 'transmission' => 24501][$app] ?? null; };
        $targets = $this->decide(['qbittorrent-fixtur01' => 24000], [24000 => 'own'], ['docker' => $docker, 'switched' => static function (): bool { return false; }]);
        $this->assertSame(24500, $targets['qbittorrent']);
        $this->assertSame(24501, $targets['transmission']);
    }

    /** The private rclone socket is the route while rclone listens on it, ahead of any TCP port. */
    public function testRcloneSocketReplacesTheTcpRoute(): void
    {
        $socket = static function (string $home, int $uid): string { return $home.'/.lighttpd/rclone/rc.sock'; };
        $targets = $this->decide(['.rclonePort' => 24001], [24001 => 'own'], ['rcloneSocket' => $socket]);
        $this->assertSame('/home/fixtur01/.lighttpd/rclone/rc.sock', $targets['rclone']);
    }

    /** An unknown account, or a system uid, gets no route at all and no port is read. */
    public function testNoAccountMeansNoRoutes(): void
    {
        $reads = 0;
        foreach ([false, ['uid' => 0], ['uid' => null]] as $account) {
            $targets = \pmssLighttpdProxyTargets('fixtur01', '/home/fixtur01', [
                'account' => static function () use ($account) { return $account; },
                'port' => static function () use (&$reads): ?int { $reads++; return 24000; },
            ]);
            $this->assertSame(array_fill_keys(PMSS_LIGHTTPD_PROXY_ROUTES, null), $targets);
        }
        $this->assertSame(0, $reads);
    }

    /** Out-of-range candidates never reach the kernel check. */
    public function testOutOfRangeCandidatesAreSkipped(): void
    {
        $asked = [];
        $targets = \pmssLighttpdProxyTargets('fixtur01', '/home/fixtur01', [
            'account' => static function (): array { return ['uid' => 1001]; },
            'port' => static function (string $path): ?int { return basename($path) === '.rclonePort' ? 80 : null; },
            'holder' => static function (int $port) use (&$asked): string { $asked[] = $port; return 'own'; },
            'docker' => static function (): ?int { return null; },
            'webConf' => static function (): ?array { return ['config' => ['port' => 70000]]; },
            'rcloneSocket' => static function (): ?string { return null; },
            'switched' => static function (): bool { return true; },
        ]);
        $this->assertSame([], $asked);
        // Switched on, with no candidate worth asking the kernel about: the routes are idle.
        $this->assertSame('/home/fixtur01/.lighttpd/rclone-idle.sock', $targets['rclone']);
        $this->assertSame('/home/fixtur01/.lighttpd/deluge-idle.sock', $targets['deluge']);
    }
}
