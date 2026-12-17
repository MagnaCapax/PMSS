<?php
/** A failed ruTorrent patch write stops the delivery and reaches the caller unchanged. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class RutorrentPatchDeliveryCharacterizationTest extends LibraryFixtureTestCase
{
    public function testWriterThrowablesStopBeforeTheNextPatchWithoutChangingTheError(): void
    {
        foreach ([0, 1, 8, 9, 10, 11, 12, 13, 14, 15, 16] as $at) {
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
PHP
        );
    }
}
