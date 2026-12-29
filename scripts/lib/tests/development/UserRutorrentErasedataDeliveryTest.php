<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/RutorrentMaintenanceTestCase.php';

/** Lock the browser patch and account delivery without a full ruTorrent replacement. */
class UserRutorrentErasedataDeliveryTest extends RutorrentMaintenanceTestCase
{
    public function testLegacyBrowserConvergesAndKeepsMetadataOnRepeat(): void
    {
        $patches = \pmssUserRutorrentEraseDataActionPatches();
        $this->assertSame(1, count($patches));
        [$relative, $legacy, $patched] = $patches[0];
        $this->assertSame('plugins/erasedata/init.js', $relative);
        $expected = $this->pmssReadRepoFile('etc/skel/www/rutorrent/'.$relative);
        $this->assertSame(1, substr_count($expected, $patched));
        $original = str_replace($patched, $legacy, $expected);
        $this->pmssRutorrentMaintainedScript('pmss-erasedata-home-', 'www/rutorrent/'.$relative, $original, $expected);
    }

    public function testBrowserPatchSkipsMissingSymlinkedAndUnrecognizedFiles(): void
    {
        [$relative, $legacy] = \pmssUserRutorrentEraseDataActionPatches()[0];
        $this->pmssAssertRutorrentFileMutationGuards('pmss-erasedata-', 'www/rutorrent/'.$relative, $legacy, 'custom browser code');
    }
}
