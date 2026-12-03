<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** Lock the browser patch and account delivery without a full ruTorrent replacement. */
class UserRutorrentErasedataDeliveryTest extends TestCase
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
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-erasedata-home-', 'dummy', 'www/rutorrent/plugins/erasedata');
        $target = $this->pmssWriteRelativeFile($home, 'www/rutorrent/'.$relative, $original);
        chmod($target, 0640);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($expected, file_get_contents($target));
        clearstatcache(true, $target);
        $metadata = stat($target);
        $this->assertSame(0640, $metadata['mode'] & 0777);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        clearstatcache(true, $target);
        $this->assertSame($expected, file_get_contents($target));
        $this->assertSame($metadata['ino'], stat($target)['ino']);
    }

    public function testBrowserPatchSkipsMissingSymlinkedAndUnrecognizedFiles(): void
    {
        [$relative, $legacy] = \pmssUserRutorrentEraseDataActionPatches()[0];
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-erasedata-safe-', 'dummy', 'www/rutorrent/plugins/erasedata');
        $target = $home.'/www/rutorrent/'.$relative;
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertTrue(!file_exists($target));
        $outside = $this->pmssWriteRelativeFile($this->pmssMakeTempDir('pmss-erasedata-outside-'), 'init.js', $legacy);
        symlink($outside, $target);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertTrue(is_link($target));
        $this->assertSame($legacy, file_get_contents($outside));
        unlink($target);
        $this->pmssWriteFile($target, 'custom browser code');
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame('custom browser code', file_get_contents($target));
    }

    public function testActionAndBrowserAreInAccountDeliveryLists(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/users/filesystem.php',
            "'www/rutorrent/plugins/erasedata/action.php',");
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/users/rutorrentCompatibility.php',
            'pmssUserRutorrentEraseDataActionPatches()');
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/users/filesystemPatch.php',
            'pmssReplaceUserFilePreservingMetadata($path, $updated)');
        $this->pmssAssertRepoFileContainsString('etc/skel/www/rutorrent/plugins/erasedata/action.php',
            "require_once __DIR__.'/../../php/xmlrpc.php'");
        $this->pmssAssertRepoFileNotContainsString('etc/skel/www/rutorrent/plugins/erasedata/action.php', '/scripts/');
    }

    public function testModernRoutingPrecedesUnchangedLegacyCommands(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/erasedata/init.js');
        $this->assertOrderedStrings([
            'if(theWebUI.systemInfo.rTorrent.iVersion >= 0x1000)',
            'this.mountPoint = "plugins/erasedata/action.php";',
            'this.dataType = "json";',
            'this.content += "&hash[]="+encodeURIComponent(this.hashes[i]);',
            'return;',
            'for( var i = 0; i < this.hashes.length; i++ )',
            'new rXMLRPCCommand( "d.set_custom5" )',
            'new rXMLRPCCommand( "d.delete_tied" )',
            'new rXMLRPCCommand( "d.erase" )',
        ], $source);
        // The server already exposes the version; force gating stays in both branches.
        $this->assertSame(2, substr_count($source, 'plugin.force_delete && plugin.enableForceDeletion ? "2" : "1"'));
    }
}
