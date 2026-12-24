<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

class RutorrentRpcDeliveryTest extends TestCase
{
    public function testEveryCustomerHelperIsDeliveredAndStaysInsideCustomerTree(): void
    {
        $delivery = array_merge(\pmssUserSkeletonHomeFiles(), \pmssUserSkeletonPanelFiles());
        foreach (['pmssRpcForward.php', 'pmssRpcXml.php', 'pmssRpcPolicy.php', 'pmssRpcLoad.php'] as $file) {
            $this->assertTrue(in_array('www/rutorrent/php/'.$file, $delivery, true), $file);
            $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/php/'.$file);
            $this->pmssAssertStringNotContainsString('/scripts/', $source);
        }
        // The cookie marker is shared with the real panel session mechanism.
        $this->pmssAssertRepoFileContainsString('etc/skel/www/panelSessionStore.php', "'pmss_panel_session'");
    }

    public function testBothDoorsUseTheSharedForwarderAndKeepMissingHelperFallback(): void
    {
        foreach (['rpc/rpc.php', 'httprpc/action.php'] as $relative) {
            $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/'.$relative);
            $this->assertStringContainsAllStrings(["is_file(__DIR__.'/../../php/pmssRpcForward.php')",
                "function_exists('pmssRutorrentRpcForward')", '? pmssRutorrentRpcForward($HTTP_RAW_POST_DATA)',
                ': rXMLRPCRequest::send($HTTP_RAW_POST_DATA,false)'], $source);
        }
        $this->pmssAssertRepoFileContainsString('etc/skel/www/rutorrent/plugins/rpc/rpc.php', '/(execute|import)\\s*=/i');
    }

    public function testCatalogRebuildsBothDoorsIdempotentlyWithMetadataPreserved(): void
    {
        $account = posix_getpwuid(posix_geteuid());
        $homeRoot = $this->pmssMakeTempDir('pmss-rpc-delivery-');
        $home = $homeRoot.'/'.$account['name'];
        $patches = \pmssUserRutorrentRpcExternalPatches();
        $this->assertSame(4, count($patches));
        foreach (['plugins/rpc/rpc.php', 'plugins/httprpc/action.php'] as $relative) {
            $expected = $this->pmssReadRepoFile('etc/skel/www/rutorrent/'.$relative);
            $legacy = $expected;
            foreach (array_reverse($patches) as [$path, $original, $patched]) {
                if ($path === $relative) $legacy = str_replace($patched, $original, $legacy);
            }
            $target = $this->pmssWriteRelativeFile($home, 'www/rutorrent/'.$relative, $legacy);
            $metadata = lstat($target);
            // This uses a real current UID, with all file and home paths confined to the fixture.
            $this->pmssWithEnv(['PMSS_HOME_DIR' => $homeRoot], function () use ($patches, $relative, $target, $expected, $metadata): void {
                foreach ([1, 2] as $pass) {
                    foreach ($patches as [$path, $original, $patched]) {
                        if ($path === $relative) $this->assertTrue(\pmssUserRutorrentRpcExternalPatch($target, $original, $patched));
                    }
                    $this->assertSame($expected, file_get_contents($target));
                    $this->pmssAssertPathOwnerAndModeSame($metadata, $target);
                    clearstatcache(true, $target);
                    if ($pass === 1) $inode = lstat($target)['ino'];
                    else $this->assertSame($inode, lstat($target)['ino']);
                }
            });
        }
    }

    public function testDeliverySkipsAbsentUnmatchedAndSymlinkedTargets(): void
    {
        $homeRoot = $this->pmssMakeTempDir('pmss-rpc-skip-');
        $account = posix_getpwuid(posix_geteuid());
        $home = $homeRoot.'/'.$account['name'];
        $original = $this->pmssWriteRelativeFile($home, 'www/rutorrent/original', 'legacy');
        $linked = $home.'/www/rutorrent/linked';
        $this->assertTrue(symlink($original, $linked));
        $this->pmssWithEnv(['PMSS_HOME_DIR' => $homeRoot], function () use ($home, $original, $linked): void {
            foreach ([$linked, $home.'/www/rutorrent/missing', $original] as $path) {
                \pmssUserRutorrentRpcExternalPatch($path, 'unmatched', 'patched');
            }
            \pmssUserRutorrentRpcExternalPatch($linked, 'legacy', 'patched');
        });
        $this->assertSame('legacy', file_get_contents($original));
        $this->assertTrue(is_link($linked));
        $this->assertFalse(file_exists($home.'/www/rutorrent/missing'));
    }

    public function testNewEntriesUseHardenedWriterWithoutWideningLegacyPatchWriter(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/update/users/rutorrentRpcExternal.php');
        $this->assertStringContainsAllStrings(['pmssWriteManagedFile(', 'if (!$written) error_log(',
            "\$metadata['mode'] & 0777", 'pmssUserPatchWritableStrings('], $source);
        $this->pmssAssertStringNotContainsString('file_put_contents(', $source);
        $this->pmssAssertStringNotContainsString('chown(', $source);
    }

    public function testManagedWriterRefusalIsReportedWithoutPublishingOrLoggingContent(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-rpc-writer-');
        $path = $this->pmssWriteRelativeFile($directory, 'door.php', 'legacy');
        $log = $directory.'/stderr';
        $script = 'ini_set("error_log", "php://stderr"); require '.var_export($this->pmssRepoPath('scripts/lib/update/users/rutorrentRpcExternal.php'), true).';'
            .'$path = '.var_export($path, true).';'.<<<'PHP'
function pmssUserPathWithinHomeRoot($path) { return true; }
function pmssReadRegularFileContents($path) { return 'legacy'; }
function pmssUserFileStatIsSingleRegular($metadata) { return is_array($metadata); }
function pmssWriteManagedFile($path, $content, $owner, $group, $mode) {
    $GLOBALS['writes'][] = [$content, $mode];
    return $GLOBALS['accept'];
}
$writes = [];
$results = [];
foreach ([false, true] as $accept) $results[] = pmssUserRutorrentRpcExternalPatch($path, 'legacy', 'private-value');
echo json_encode([$results, $writes]);
PHP;
        list($results, $writes) = $this->pmssRunInlinePhpJson($script, [], '2>'.escapeshellarg($log));
        $this->assertSame([false, true], $results);
        $this->assertSame([['private-value', fileperms($path) & 0777], ['private-value', fileperms($path) & 0777]], $writes);
        $this->assertSame('legacy', file_get_contents($path));
        $diagnostic = (string) file_get_contents($log);
        $this->assertStringContainsString('Unable to publish ruTorrent external RPC compatibility patch', $diagnostic);
        $this->pmssAssertStringNotContainsString('private-value', $diagnostic);
        $this->pmssAssertStringNotContainsString($path, $diagnostic);
    }
}
