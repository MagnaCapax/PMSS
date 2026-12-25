<?php
/** A failed ruTorrent patch write stops the delivery and reaches the caller unchanged. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class RutorrentPatchDeliveryCharacterizationTest extends LibraryFixtureTestCase
{
    public function testWriterThrowablesStopBeforeTheNextPatchWithoutChangingTheError(): void
    {
        foreach ([0, 1, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20] as $at) {
            foreach (['RuntimeException', 'Error'] as $type) {
                // The failing write is the last one made: nothing after it is attempted.
                $this->assertSame([true, $at + 1],
                    $this->pmssRunInlinePhpJson($this->fixture().'; $GLOBALS["failAt"] = '.$at.'; $GLOBALS["failure"] = new \\'.$type.'("fixture failure");'.<<<'PHP'
[, $error] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserMaintainRutorrentPhpCompatibility',
    [['home' => '/fixture/home/fixtur01']]);
echo json_encode([$error === $GLOBALS['failure'], count($GLOBALS['requests'])]);
PHP));
            }
        }
    }

    public function testSchedulerRouteIsWrittenInsideTheAccountTree(): void
    {
        $paths = $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
pmssUserMaintainRutorrentPhpCompatibility(['home' => '/fixture/home/fixtur01']);
echo json_encode(array_column($GLOBALS['requests'], 0));
PHP
        );
        $this->assertSame(1, count(array_keys($paths,
            '/fixture/home/fixtur01/www/rutorrent/plugins/scheduler/init.js', true)));
    }

    public function testHistoryMenuAndRouteAreWrittenInsideTheAccountTree(): void
    {
        $paths = $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
pmssUserMaintainRutorrentPhpCompatibility(['home' => '/fixture/home/fixtur01']);
echo json_encode(array_column($GLOBALS['requests'], 0));
PHP
        );
        $this->assertSame(2, count(array_keys($paths,
            '/fixture/home/fixtur01/www/rutorrent/plugins/history/init.js', true)));
    }

    /** Sentinels isolate the pre-existing RPC catalog, whose complete bytes have their own snapshot, and the erasedata browser patch, which UserRutorrentErasedataDeliveryTest locks. */
    private function fixture(): string
    {
        return $this->pmssLibraryFixture('RutorrentPatchFixture', 'scripts/lib/update/users/rutorrentCompatibility.php',
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
$GLOBALS['requests'] = [];
function pmssUserRutorrentRpcCompatibilityPatches() { return [['rpc/sentinel.php', 'rpc legacy', 'rpc patched']]; }
function pmssUserRutorrentEraseDataActionPatches() { return [['plugins/erasedata/init.js', 'erase legacy', 'erase patched']]; }
function pmssUserPatchWritableStrings($path, $replacements) {
    $GLOBALS['requests'][] = [$path, $replacements];
    if (isset($GLOBALS['failAt']) && count($GLOBALS['requests']) - 1 === $GLOBALS['failAt']) throw $GLOBALS['failure'];
}
// The dispatcher lives with the external-door entries; here every row goes to the recording writer.
function pmssUserRutorrentRpcCompatibilityPatch($path, $legacy, $patched) {
    pmssUserPatchWritableStrings($path, [['legacy' => $legacy, 'patched' => $patched]]);
}
PHP
        );
    }
}
