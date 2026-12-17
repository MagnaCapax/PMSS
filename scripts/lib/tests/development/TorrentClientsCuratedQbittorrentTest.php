<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/torrentClients/catalog.php';
require_once dirname(__DIR__, 2).'/torrentClients/store.php';
require_once dirname(__DIR__, 2).'/torrentClients/projection.php';
require_once dirname(__DIR__, 2).'/update/apps/torrentClientStore.php';
require_once dirname(__DIR__, 2).'/user/qbittorrentVersion.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureTorrentClientsVersion.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/torrentClientsResolve.php';

/** Exercise the shipped catalog through installation, publication and customer reads. */
final class TorrentClientsCuratedQbittorrentTest extends TestCase
{
    public function testPre501BuildsCarryTheCertificateNoteAndNewerOnesDoNot(): void
    {
        $withNote = 0;
        foreach ($this->entries() as $entry) {
            $old = version_compare(explode('-lt', $entry['version'])[0], '5.0.1', '<');
            $this->assertSame($old, isset($entry['note']));
            if (!$old) continue;
            $withNote++;
            $this->assertSame('HTTPS certificate checks are not enforced; fixed in 5.0.1 (CVE-2024-51774).', $entry['note']);
        }
        $this->assertTrue($withNote > 0, 'no build below 5.0.1 is listed to carry the note');
    }

    private function entries(): array
    {
        $catalog = \pmssTorrentClientsCatalogLoad(dirname(__DIR__, 4).'/etc/seedbox/config/torrentClients.json');
        // The userdocs families only; the Enhanced Edition entry has its own test.
        return array_values(array_filter($catalog, static function ($entry) {
            return $entry['client'] === 'qbittorrent' && $entry['kind'] === 'static' && strpos($entry['version'], '-ee-') === false;
        }));
    }

    public function testEverySeriesHasBothPinnedStaticFamilies(): void
    {
        $entries = $this->entries();
        $families = [];
        foreach ($entries as $entry) {
            [$version, $family] = explode('-lt', $entry['version']);
            $families[$version][] = $family;
        }
        $this->assertTrue(count($families) > 0);
        foreach ($families as $version => $listed) {
            // Every series ships the libtorrent 1.2 build and one newer one.
            $this->assertSame(2, count($listed), $version);
            $this->assertSame('1.2', $listed[0], $version);
            $this->assertTrue(in_array($listed[1], ['2.0', '2.1'], true), $version);
        }
        foreach ($entries as $entry) {
            [$version, $family] = explode('-lt', $entry['version']);
            $this->assertMatches('/\A[a-f0-9]{64}\z/', $entry['sha256']);
            $this->assertSame(1, count($entry['url']));
            $prefix = 'https://github.com/userdocs/qbittorrent-nox-static/releases/download/release-';
            $pattern = '~\A'.preg_quote($prefix.$version.'_v'.$family.'.', '~').'[0-9]+/x86_64-qbittorrent-nox\z~';
            $this->assertMatches($pattern, $entry['url'][0]);
            $this->assertFalse($entry['disabled']);
            $this->assertFalse($entry['isDefault']);
            $this->assertSame($family === '1.2' ? 'lt1.2' : $version, $entry['compatFamily']);
            $this->assertSame($family === '1.2' ? null : (version_compare($version, '5.0.1', '>=')
                ? 'SimplePreadPwrite' : 'Posix'), \pmssQbittorrentDiskIoType($entry['compatFamily']));
        }
    }

    public function testInstalledCuratedVersionsReachPickerAndResolver(): void
    {
        $root = $this->pmssMakeTempDir('pmss-qbit-curated-');
        $store = $root.'/pmss/clients';
        $this->pmssEnsureDir(dirname($store));
        $entries = $this->entries();
        $this->pmssWithEnv(['PMSS_TORRENT_CLIENTS_STORE_ROOT' => $store], function () use ($entries, $root, $store): void {
            $this->assertTrue(\pmssTorrentClientsProjectionWrite($entries, $root.'/public/catalog.json'));
            $this->assertSame([], \pmssConfigureTorrentClientVersionsRead($root.'/public/catalog.json'));
            // The injected installer writes fixture bytes only; no network or daemon is used.
            $result = \pmssTorrentClientsStoreConverge($entries, [
                'root' => $store,
                'install' => static function (array $entry, string $binary): bool {
                    return basename($binary) === 'qbittorrent-nox' && file_put_contents($binary, 'fixture') === 7;
                },
            ] + self::pmssMakeCallbacks(['free' => 10 * 1024 ** 3, 'size' => 0, 'log' => null]));
            $this->assertSame(array_fill(0, count($entries), 'installed'), array_values($result));
            $this->assertFalse(file_exists($store.'/qbittorrent/default'));
            $this->assertTrue(\pmssTorrentClientsProjectionWrite($entries, $root.'/public/catalog.json'));
            $picker = \pmssConfigureTorrentClientVersionsRead($root.'/public/catalog.json');
            $this->assertSame(array_column($entries, 'version'), array_keys($picker));
            $this->pmssEnsureDir($root.'/t/bin/qbittorrent');
            foreach ($entries as $entry) {
                $link = $root.'/t/bin/qbittorrent/default';
                symlink($store.'/qbittorrent/'.$entry['version'], $link);
                $binary = $store.'/qbittorrent/'.$entry['version'].'/qbittorrent-nox';
                $this->assertSame($binary, \pmssTorrentClientResolve($root.'/t', 'qbittorrent', $root.'/public/catalog.json', $store));
                $this->assertSame(0755, fileperms($binary) & 0777);
                unlink($link);
            }
            // A catalog entry alone must never advertise an unavailable binary.
            unlink($store.'/qbittorrent/'.$entries[0]['version'].'/qbittorrent-nox');
            $this->assertTrue(\pmssTorrentClientsProjectionWrite($entries, $root.'/public/catalog.json'));
            $this->assertSame(count($entries) - 1, count(\pmssConfigureTorrentClientVersionsRead($root.'/public/catalog.json')));
        });
    }

    public function testExactSpaceReserveSkipsCuratedInstallAndPreservesOldBinary(): void
    {
        $root = $this->pmssMakeTempDir('pmss-qbit-reserve-');
        $this->pmssWriteRelativeFile($root, 'qbittorrent/old/qbittorrent-nox', 'old');
        foreach ([null, 3 * 1024 ** 3, 3 * 1024 ** 3 + 10] as $free) {
            $result = \pmssTorrentClientsStoreConverge($this->entries(), [
                'root' => $root,
                'install' => static function (): bool { throw new \RuntimeException('must not install'); },
            ] + self::pmssMakeCallbacks(['free' => $free, 'size' => 10, 'log' => null]));
            $this->assertSame(array_fill(0, count($this->entries()), 'skipped-space'), array_values($result));
            $this->assertSame('old', file_get_contents($root.'/qbittorrent/old/qbittorrent-nox'));
        }
    }

    public function testOptionalIncludeContainsExceptionsAndErrorsAtEveryStage(): void
    {
        foreach (['load', 'store', 'project'] as $stage) {
            foreach ([\RuntimeException::class, \Error::class] as $type) {
                $events = [];
                $ops = ['load' => function (): array { return $this->entries(); }]
                    + self::pmssMakeCallbacks(['store' => null, 'project' => true]);
                $ops[$stage] = static function () use ($stage, $type, &$events): void {
                    $events[] = $stage;
                    throw new $type('curated fixture failure');
                };
                \pmssTorrentClientStoreRun($ops);
                $this->assertSame([$stage], $events);
            }
        }
    }
}
