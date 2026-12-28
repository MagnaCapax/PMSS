<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FileModeTestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** Lock the browser patch and account delivery without a full ruTorrent replacement. */
class UserRutorrentErasedataDeliveryTest extends FileModeTestCase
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
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-erasedata-home-', 'fixtur01', 'www/rutorrent/plugins/erasedata');
        $target = $this->pmssWriteRelativeFile($home, 'www/rutorrent/'.$relative, $original);
        chmod($target, 0640);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($expected, file_get_contents($target));
        $this->pmssAssertFileUnchanged($target, $expected, function () use ($home): void {
            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        }, 0640);
    }

    public function testBrowserPatchSkipsMissingSymlinkedAndUnrecognizedFiles(): void
    {
        [$relative, $legacy] = \pmssUserRutorrentEraseDataActionPatches()[0];
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-erasedata-safe-', 'fixtur01', 'www/rutorrent/plugins/erasedata');
        $this->pmssAssertFileMutationGuards($home.'/www/rutorrent/'.$relative,
            $this->pmssMakeTempDir('pmss-erasedata-outside-').'/init.js', $legacy, 'custom browser code', function () use ($home): void {
                \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            });
    }
}
