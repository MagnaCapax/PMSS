<?php
/** Hermetic first-start file safety checks for customer-local torrent installs. */

namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/dockerInstallLsio.php';

final class DockerTorrentInstallSafetyTest extends TestCase
{
    use MiniMachineCaseTrait;

    public function testPrivateWriterRejectsLinksDirectoriesAndMultipleLinks(): void
    {
        $home = $this->pmssMakeTempDir('pmss-docker-torrent-safety-');
        $outside = $this->pmssWriteFile($home.'/outside', 'preserved');
        $link = $home.'/linked';
        $this->pmssCreateSymlinkOrSkip($outside, $link);
        $dangling = $home.'/dangling';
        $this->pmssCreateSymlinkOrSkip($home.'/absent', $dangling);
        mkdir($home.'/directory');
        $this->assertTrue(link($outside, $home.'/hardlink'));
        foreach ([$link, $dangling, $home.'/directory', $home.'/hardlink'] as $target) {
            $this->assertFalse(\pmssDockerInstallLsioWritePrivateFile($target, 'secret'));
        }
        $this->assertSame('preserved', file_get_contents($outside));
        $this->assertFalse(file_exists($home.'/absent'));
        $this->assertSame([], glob($home.'/.pmss-lsio-*'));
    }

    public function testPrivateWriterRejectsForeignOwnedTarget(): void
    {
        // The writer runs as the account. A credentials file in the account's own directory that belongs to another account is not
        // replaced, although the directory would let the account rename it; the account's own file is replaced.
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        $m->account('fixtur02', 1002);
        $m->put('/home/fixtur01/foreign', 'preserved', 0600);
        $m->put('/home/fixtur01/own', 'old', 0600);
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $m->owner('/home/fixtur01/foreign', 1002, 1002);
        $run = $this->phpIn($m, 'require "/etc/skel/bin/dockerInstallLsio.php";'
            .'$foreign = pmssDockerInstallLsioWritePrivateFile("/home/fixtur01/foreign", "secret");'
            .'$own = pmssDockerInstallLsioWritePrivateFile("/home/fixtur01/own", "secret");'
            .'echo "RESULT ", json_encode([$foreign, $own]), "\n";', 'fixtur01');
        $this->assertSame([false, true], $this->resultOf($run), 'a foreign-owned file is refused and an own file is written');
        $this->assertSame('preserved', $m->read('/home/fixtur01/foreign'), 'the foreign-owned file was replaced');
        $this->assertSame('secret', $m->read('/home/fixtur01/own'));
        $this->assertSame(['content /home/fixtur01/own'], array_values(array_filter($run['changes'], static function (string $change): bool {
            return strpos($change, '/home/') !== false;
        })), 'what the run changed in the home');
    }
    public function testSeedRejectsRedirectedConfigDirectory(): void
    {
        $home = $this->pmssMakeTempDir('pmss-docker-torrent-directory-');
        $outside = $this->pmssMakeTempDir('pmss-docker-torrent-outside-');
        $this->pmssEnsureDir($home.'/docker/qbittorrent/config');
        $this->pmssCreateSymlinkOrSkip($outside, $home.'/docker/qbittorrent/config/qBittorrent');
        $this->assertFalse(\pmssDockerInstallLsioQbittorrentSeed($home, 23002));
        $this->assertSame(['.', '..'], scandir($outside));
        $this->assertFalse(file_exists($home.'/docker/qbittorrent/pmss-credentials.env'));
    }

    public function testSeedRejectsLinkedConfigAndCredentialTargets(): void
    {
        foreach (['config/qBittorrent/qBittorrent.conf', 'pmss-credentials.env'] as $suffix) {
            $home = $this->pmssMakeTempDir('pmss-docker-torrent-links-');
            $directory = $home.'/docker/qbittorrent';
            $this->pmssEnsureDir($directory.'/config/qBittorrent');
            $outside = $this->pmssWriteFile($home.'/outside', 'preserved');
            $this->pmssCreateSymlinkOrSkip($outside, $directory.'/'.$suffix);
            $this->assertFalse(\pmssDockerInstallLsioQbittorrentSeed($home, 23002));
            $this->assertSame('preserved', file_get_contents($outside));
            $this->assertSame([], glob($directory.'/.pmss-lsio-*'));
        }
    }

    public function testConfigHashesUseIndependentSaltsAndVerify(): void
    {
        $previous = null;
        foreach ([1, 23002, 38000, 65534, 65535] as $peer) {
            $config = \pmssDockerInstallLsioQbittorrentConfig($peer, 'service-user', 'service-password');
            $this->assertTrue(preg_match('/@ByteArray\(([^:]+):([^)]*)\)/', $config, $match) === 1);
            $salt = base64_decode($match[1], true);
            $this->assertSame(16, strlen($salt));
            $this->assertSame(hash_pbkdf2('sha512', 'service-password', $salt, 100000, 64, true), base64_decode($match[2], true));
            $this->assertTrue($previous !== $salt);
            $previous = $salt;
            $this->assertStringNotContainsString('service-password', $config);
            $this->assertStringContainsString('Connection\PortRangeMin='.$peer."\n", $config);
        }
    }

    public function testTorrentCommandCannotFallBackToDefaultPeerPort(): void
    {
        foreach (['qbittorrent', 'transmission'] as $app) {
            $spec = \pmssDockerInstallLsioAppSpec($app, '/unused', true);
            foreach ([null, 0, -1, 65536, '23002'] as $invalid) {
                $spec['peerPort'] = $invalid;
                $this->assertThrows(\InvalidArgumentException::class, static function () use ($app, $spec): void {
                    \pmssDockerInstallLsioDockerRunCommand($app, '23001', 'UTC', $spec);
                }, 'reserved peer port');
            }
        }
    }
}
