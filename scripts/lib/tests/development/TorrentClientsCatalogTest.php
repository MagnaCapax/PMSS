<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/torrentClients/catalog.php';

final class TorrentClientsCatalogTest extends TestCase
{
    /** Fixed manifest baseline; each scenario mutates its own array copy. */
    private const ENTRY = [
        'client' => 'qbittorrent', 'version' => '5.1.0',
        'url' => ['https://example.invalid/qbittorrent'], 'sha256' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'kind' => 'static', 'compatFamily' => '5', 'cve' => [],
        'disabled' => false, 'isDefault' => true,
    ];

    private function load(array $entries): array
    {
        return \pmssTorrentClientsCatalogLoad($this->pmssWriteTempFile('clients-catalog', json_encode($entries)));
    }

    public function testValidManifestLoads(): void
    {
        $this->assertSame([self::ENTRY], $this->load([self::ENTRY]));
    }

    public function testBadChecksumRejectsWholeManifest(): void
    {
        $entry = self::ENTRY;
        $entry['sha256'] = 'bad';
        $this->assertSame([], $this->load([$entry]));
    }

    public function testBadVersionCharsetRejectsWholeManifest(): void
    {
        $entry = self::ENTRY;
        $entry['version'] = '../escape';
        $this->assertSame([], $this->load([$entry]));
    }

    public function testDuplicateClientVersionRejectsWholeManifest(): void
    {
        $this->assertSame([], $this->load([self::ENTRY, self::ENTRY]));
    }

    public function testBadClientAndUrlReject(): void
    {
        $entry = self::ENTRY;
        $entry['client'] = 'other';
        $this->assertSame([], $this->load([$entry]));
        $entry = self::ENTRY;
        $entry['url'] = ['http://example.invalid/app'];
        $this->assertSame([], $this->load([$entry]));
    }

    public function testShippedManifestDefaultsToCuratedRtorrentAndTransmission(): void
    {
        $path = dirname(__DIR__, 4).'/etc/seedbox/config/torrentClients.json';
        $defaults = array_values(array_filter(\pmssTorrentClientsCatalogLoad($path), static function ($entry) {
            return $entry['isDefault'];
        }));
        // qBittorrent and Deluge retain system defaults; rTorrent and Transmission use store builds.
        $this->assertSame(['qbittorrent', 'rtorrent', 'deluge', 'transmission'], array_column($defaults, 'client'));
        $this->assertSame(['system', 'static', 'system', 'static'], array_column($defaults, 'kind'));
        $this->assertSame(['system', '0.16.25', 'system', '4.1.3'], array_column($defaults, 'version'));
    }
}
