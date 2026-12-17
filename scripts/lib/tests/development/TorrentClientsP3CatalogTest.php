<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../common/TorrentClientsCardsRenderTrait.php';
require_once dirname(__DIR__, 2).'/torrentClients/catalog.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/torrentClientsResolve.php';

final class TorrentClientsP3CatalogTest extends TestCase
{
    use TorrentClientsCardsRenderTrait;

    private function entry(string $version = '4.1.3'): array
    {
        return ['client' => 'transmission', 'version' => $version,
            'url' => ['https://example.invalid/transmission'], 'sha256' => str_repeat('a', 64),
            'kind' => 'static', 'compatFamily' => '4.1', 'cve' => [],
            'disabled' => false, 'isDefault' => true, 'rpcUnixSocket' => true];
    }

    private function load(array $entry): array
    {
        return \pmssTorrentClientsCatalogLoad($this->pmssWriteTempFile('p3-catalog', json_encode([$entry])));
    }

    public function testStaticSocketEntryLoads(): void
    {
        $entry = $this->entry();
        $this->assertSame([$entry], $this->load($entry));
    }

    public function testOptionalWebPinLoadsOnlyForTransmission(): void
    {
        $entry = $this->entry();
        $entry['web'] = ['url' => ['https://example.invalid/web.tar.gz'], 'sha256' => str_repeat('b', 64)];
        $this->assertSame([$entry], $this->load($entry));
        foreach (['qbittorrent', 'rtorrent', 'deluge'] as $client) {
            $other = $entry;
            $other['client'] = $client;
            unset($other['rpcUnixSocket']);
            $this->assertSame([], $this->load($other));
        }
    }

    public function testMalformedWebMetadataRejectsTheCatalog(): void
    {
        $web = ['url' => ['https://example.invalid/web.tar.gz'], 'sha256' => str_repeat('b', 64)];
        foreach ([null, [], 'archive', ['url' => $web['url']], $web + ['extra' => true],
            array_replace($web, ['sha256' => str_repeat('B', 64)]),
            array_replace($web, ['sha256' => str_repeat('b', 63)]),
            array_replace($web, ['sha256' => []]),
            array_replace($web, ['url' => ['http://example.invalid/web']]),
            array_replace($web, ['url' => ['https://']]),
            array_replace($web, ['url' => []]),
            array_replace($web, ['url' => ['mirror' => 'https://example.invalid/web']]),
            array_replace($web, ['url' => [42]])] as $bad) {
            $entry = $this->entry();
            $entry['web'] = $bad;
            $this->assertSame([], $this->load($entry));
        }
    }

    public function testMissingOrFalseCapabilityDoesNotLoad(): void
    {
        $entry = $this->entry();
        unset($entry['rpcUnixSocket']);
        $this->assertSame([], $this->load($entry));
        $entry['rpcUnixSocket'] = false;
        $this->assertSame([], $this->load($entry));
    }

    public function testSystemAndVenvEntriesDoNotLoad(): void
    {
        foreach (['system', 'venv'] as $kind) {
            $entry = $this->entry();
            $entry['kind'] = $kind;
            $this->assertSame([], $this->load($entry));
        }
    }

    public function testConfigureSwitchWarningsMatchEachClient(): void
    {
        $versions = array_fill_keys(['qbittorrent', 'transmission', 'deluge', 'rtorrent'], ['4.1.3', '4.0.5']);
        $this->withProjection($this->entries($versions), function ($page): void {
            $cards = $page();
            foreach (['qbittorrent' => 'qBittorrent', 'transmission' => 'Transmission',
                'deluge' => 'Deluge', 'rtorrent' => 'rTorrent'] as $client => $label) {
                $expected = $client === 'transmission'
                    ? 'Restart Transmission with this version? Its settings are not part of the configuration backup.'
                    : 'Back up the current configuration and restart '.$label.' with this version?';
                $this->assertStringContainsString($expected, $cards[$client.'-version']);
            }
        });
    }

    public function testConfigureNamesLibtorrentBuildsThroughTheRenderer(): void
    {
        require_once dirname(__DIR__, 4).'/etc/skel/www/configureTorrentClientsVersion.php';
        $this->assertSame('5.2.4 (libtorrent 1.2)', \pmssConfigureTorrentClientVersionLabel('5.2.4-lt1.2'));
        $this->assertSame('4.3.9 (libtorrent 2.0)', \pmssConfigureTorrentClientVersionLabel('4.3.9-lt2.0'));
        $this->assertSame('5.3.0 (libtorrent 2.1)', \pmssConfigureTorrentClientVersionLabel('5.3.0-lt2.1'));
        foreach (['system', '0.16.25', '0.9.8-stickz7.2', 'not running', '5.2.4-lt3.0'] as $plain)
            $this->assertSame($plain, \pmssConfigureTorrentClientVersionLabel($plain));
        $this->withProjection($this->entries(['qbittorrent' => ['5.2.4-lt1.2', '4.3.9-lt2.0']]), function ($page): void {
            $this->assertStringContainsAllStrings(['<option value="5.2.4-lt1.2">5.2.4 (libtorrent 1.2)</option>',
                '<option value="4.3.9-lt2.0">4.3.9 (libtorrent 2.0)</option>'], $page()['qbittorrent-version']);
        });
        // TorrentClientsCardsRenderTest checks actual Configure index order for every card layout.
    }
    public function testResolverRequiresPublishedSocketCapability(): void
    {
        [$root, $home, $store] = $this->pmssTorrentClientStoreFixture('pmss-p3-resolve-',
            'transmission', '4.1.3', ['transmission-daemon' => 'fixture']);
        symlink($store.'/transmission/4.1.3', $home.'/bin/transmission/default');
        $projection = $root.'/projection.json';
        $version = ['client' => 'transmission', 'version' => '4.1.3', 'kind' => 'static'];
        $this->pmssWriteFile($projection, json_encode(['versions' => [$version]]));
        $this->assertSame(null, \pmssTorrentClientResolve($home, 'transmission', $projection, $store));
        $version['rpcUnixSocket'] = true;
        $this->pmssWriteFile($projection, json_encode(['versions' => [$version]]));
        $this->assertSame($store.'/transmission/4.1.3/transmission-daemon',
            \pmssTorrentClientResolve($home, 'transmission', $projection, $store));
    }

    public function testShippedCatalogAndDocumentedVersionPolicy(): void
    {
        $path = dirname(__DIR__, 4).'/etc/seedbox/config/torrentClients.json';
        $entries = array_values(array_filter(\pmssTorrentClientsCatalogLoad($path), static function ($entry) {
            return $entry['client'] === 'transmission';
        }));
        // Which versions are shipped changes with every release; what every shipped entry must be does not.
        $this->assertTrue(count($entries) >= 1);
        $this->assertSame(1, count(array_filter(array_column($entries, 'isDefault'))), 'exactly one default version');
        foreach ($entries as $entry) {
            $this->pmssAssertArraySubsetSame([
                'kind' => 'static', 'rpcUnixSocket' => true, 'disabled' => false, 'cve' => [],
            ], $entry);
            $this->assertMatches('/^[0-9a-f]{64}$/', $entry['sha256'], $entry['version'].' binary');
            $this->assertMatches('/^[0-9a-f]{64}$/', $entry['web']['sha256'], $entry['version'].' web');
            foreach ([$entry['url'], $entry['web']['url']] as $urls) {
                $this->assertTrue(count($urls) >= 1);
                foreach ($urls as $url) {
                    $this->assertMatches('#^https://\S+$#', $url, $entry['version']);
                }
            }
        }
    }
}
