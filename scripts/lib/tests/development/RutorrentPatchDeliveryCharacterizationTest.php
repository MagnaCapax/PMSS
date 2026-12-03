<?php
/** Characterize ruTorrent patch delivery bytes, ordering and interruption boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RutorrentPatchDeliveryCharacterizationTest extends TestCase
{
    public function testPatchWriterReceivesExactOrderedSingleReplacementRequests(): void
    {
        $expected = $this->expectedRequests();
        $script = $this->fixture().'; pmssUserMaintainRutorrentPhpCompatibility(["home" => "/fixture/home/fixtur01"]); echo json_encode($GLOBALS["requests"]);';
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testWriterThrowablesStopBeforeTheNextPatchWithoutChangingTheError(): void
    {
        $expected = $this->expectedRequests();
        foreach ([0, 1, 8, 9, 10, 11, 12, 13, 14, 15] as $at) {
            foreach (['RuntimeException', 'Error'] as $type) {
                $script = $this->fixture().'; $GLOBALS["failAt"] = '.$at.'; $GLOBALS["failure"] = new \\'.$type.'("fixture failure");';
                $script .= <<<'PHP'
[, $error] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserMaintainRutorrentPhpCompatibility',
    [['home' => '/fixture/home/fixtur01']]);
echo json_encode([$error === $GLOBALS['failure'], $GLOBALS['requests']]);
PHP;
                $this->assertSame([true, array_slice($expected, 0, $at + 1)], $this->pmssRunInlinePhpJson($script));
            }
        }
    }

    /** Sentinels isolate the pre-existing RPC catalog, whose complete bytes have their own snapshot, and the erasedata browser patch, which UserRutorrentErasedataDeliveryTest locks. */
    private function fixture(): string
    {
        $script = 'namespace RutorrentPatchFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
$GLOBALS['requests'] = [];
function pmssUserRutorrentRpcCompatibilityPatches() { return [['rpc/sentinel.php', 'rpc legacy', 'rpc patched']]; }
function pmssUserRutorrentEraseDataActionPatches() { return [['plugins/erasedata/init.js', 'erase legacy', 'erase patched']]; }
function pmssUserPatchWritableStrings($path, $replacements) {
    $GLOBALS['requests'][] = [$path, $replacements];
    if (isset($GLOBALS['failAt']) && count($GLOBALS['requests']) - 1 === $GLOBALS['failAt']) throw $GLOBALS['failure'];
}
PHP;
        $module = 'scripts/lib/update/users/rutorrentCompatibility.php';
        // Also characterizes the original layout when this test is run against the baseline tree.
        if (!is_file($this->pmssRepoPath($module))) $module = 'scripts/lib/update/users/rutorrent.php';
        return $script.$this->pmssInlinePhpLibraryInNamespace($module, 'RutorrentPatchFixture');
    }

    /** Literal pre-refactor writer requests; whitespace inside patch anchors is significant. */
    private function expectedRequests(): array
    {
        $legacySettings = "\t\t\$tm = getdate();\n\t\t\$startAt = mktime(\$tm[\"hours\"],";
        $patchedSettings = "\t\t\$tm = getdate();\n\t\t\$interval = (int)\$interval;\n\t\tif(\$interval<1)\n\t\t\t\$interval = 30;\n\t\t\$startAt = mktime(\$tm[\"hours\"],";
        $legacyJson = "\t\$encoded = json_encode(\$value);\n"
            ."\treturn(!function_exists('json_last_error') || json_last_error()==JSON_ERROR_NONE ? \$encoded : json_encode(utf8ize(\$value)));\n";
        $patchedJson = "\t\$encoded = json_encode(\$value);\n"
            ."\tif(!function_exists('json_last_error') || json_last_error()==JSON_ERROR_NONE)\n\t\treturn(\$encoded);\n"
            ."\t\$value = utf8ize(\$value);\n\t\$encoded = json_encode(\$value);\n"
            ."\t// A UTF-16 surrogate pair written as two 3-byte sequences (CESU-8) looks well-formed to utf8ize() and\n"
            ."\t// still fails; substitute it so the response is never an empty body.\n"
            ."\treturn(\$encoded===false ? json_encode(\$value, JSON_INVALID_UTF8_SUBSTITUTE) : \$encoded);\n";
        $patches = [
            ['php/settings.php', $legacySettings, $patchedSettings],
            ['php/settings.php', '((integer)($tm["minutes"]/$interval))*$interval+$interval,', '((integer)($tm["minutes"]/((int)$interval)))*((int)$interval)+((int)$interval),'],
            ['php/Snoopy.class.inc', "\tvar \$accept\t\t\t=\t\"image/gif, image/x-xbitmap, image/jpeg, image/pjpeg, */*\";",
                "\tvar \$accept\t\t\t=\t\"text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\";"],
            ['plugins/rss/action.php', 'ob_flush();', '@ob_flush();'],
            ['plugins/hddquota/action.php', 'return $field;', 'return (int) $field;'],
            ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_upload_rate", MAX_SPEED )', 'new rXMLRPCCommand( "set_upload_rate", 327625*1024 )'],
            ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_download_rate", MAX_SPEED )', 'new rXMLRPCCommand( "set_download_rate", 327625*1024 )'],
            ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_upload_rate", 0 )', 'new rXMLRPCCommand( "set_upload_rate", 327625*1024 )'],
            ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_download_rate", 0 )', 'new rXMLRPCCommand( "set_download_rate", 327625*1024 )'],
            ['rpc/sentinel.php', 'rpc legacy', 'rpc patched'],
            ['plugins/create/conf.php', "\$useExternal = false;\t\t// Valid choices:", "\$useExternal = is_executable('/usr/bin/mktorrent') ? 'mktorrent' : false;\t\t// Valid choices:"],
            ['php/Snoopy.class.inc', 'preg_match("/Content-Encoding: gzip/", $currentHeader)', 'preg_match("/^Content-Encoding:\s*gzip/im", $currentHeader)'],
            ['php/Snoopy.class.inc', 'preg_match("/Content-Encoding: gzip/", $header)', 'preg_match("/^Content-Encoding:\s*gzip/im", $header)'],
            ['plugins/spectrogram/init.js', 'plugin.markLoaded();', "$('.soxplay').hide();\n\t\tplugin.markLoaded();"],
            ['php/util.php', $legacyJson, $patchedJson],
            ['plugins/erasedata/init.js', 'erase legacy', 'erase patched'],
        ];
        return array_map(static function (array $patch): array {
            return ['/fixture/home/fixtur01/www/rutorrent/'.$patch[0], [['legacy' => $patch[1], 'patched' => $patch[2]]]];
        }, $patches);
    }
}
