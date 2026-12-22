<?php
/** The add-torrent reply and the directory picker pages print request values and directory names as encoded output. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RutorrentReplyLiteralTest extends TestCase
{
    private const REPLY = 'etc/skel/www/rutorrent/php/addtorrent.php';
    private const PICKERS = ['getdirs' => 'etc/skel/www/rutorrent/plugins/_getdir/getdirs.php', 'getfiles' => 'etc/skel/www/rutorrent/plugins/_getdir/getfiles.php'];
    /** One complete literal: a double-quoted string whose every backslash starts an escape. */
    private const LITERAL = '"(?:[^"\\\\]|\\\\.)*"';

    /** Run the real reply branch with its two includes replaced by recorders; returns the recorded [type, body] pairs. */
    private function reply(array $request): array
    {
        $fixture = $this->pmssMakeTempDir('pmss-addtorrent-reply-');
        $this->pmssWriteFile($fixture.'/php/addtorrent.php', $this->pmssReadRepoFile(self::REPLY));
        $this->pmssWriteFile($fixture.'/php/Snoopy.class.inc', '<?php');
        $this->pmssWriteFile($fixture.'/php/rtorrent.php', '<?php function cachedEcho($content, $type = null) { $GLOBALS["sent"][] = [$type, $content]; }');
        // The request travels as base64 so names that are not valid UTF-8 reach the page byte for byte.
        return $this->pmssRunInlinePhpJson('chdir('.var_export($fixture.'/php', true).'); $sent = []; $_REQUEST = unserialize(base64_decode('
            .var_export(base64_encode(serialize($request)), true).'), ["allowed_classes" => false]); include "addtorrent.php"; echo json_encode($sent);');
    }

    /** Split one served noty() call into its three literals and decode each. */
    private function decodeNotyCall(string $body): array
    {
        $literal = self::LITERAL;
        $this->assertMatches('/^noty\(('.$literal.')\+theUILang\["addTorrent"\+('.$literal.')\\],('.$literal.')\);$/', $body, 'one complete call');
        preg_match('/^noty\(('.$literal.')\+theUILang\["addTorrent"\+('.$literal.')\\],('.$literal.')\);$/', $body, $match);
        return [json_decode($match[1]), json_decode($match[2]), json_decode($match[3])];
    }

    public function testReplyKeepsItsShapeForOrdinaryValues(): void
    {
        $this->assertSame([['text/html', 'noty("a.torrent - "+theUILang["addTorrent"+"Success"],"success");']],
            $this->reply(['result' => ['Success'], 'name' => ['a.torrent']]));
        $this->assertSame([['text/html', 'noty(""+theUILang["addTorrent"+"FailedURL"],"error");']],
            $this->reply(['result' => ['FailedURL']]));
        $this->assertSame([['application/json', '{ "result" : "Success" }']], $this->reply(['result' => ['Success'], 'json' => '1']));
    }

    public function testEveryRequestValueStaysInsideItsOwnLiteral(): void
    {
        $names = ['</p><b class=x>mark</b>', 'a"b\\c\'d', "line\nbreak", "\xff\xfe"];
        foreach ($names as $name) {
            $sent = $this->reply(['result' => ['Success'], 'name' => [$name]]);
            $this->assertSame(1, count($sent));
            $body = $sent[0][1];
            $this->assertStringContainsAndOmitsStrings([], ['<', '>', '&', "'"], $body, 'markup and quote bytes stay out of the reply');
            [$shown, $result, $type] = $this->decodeNotyCall($body);
            // Invalid UTF-8 becomes the replacement character; everything else round-trips exactly.
            $this->assertSame(($name === "\xff\xfe" ? "\u{FFFD}\u{FFFD}" : $name).' - ', $shown);
            $this->assertSame(['Success', 'success'], [$result, $type]);
        }
        $hostile = 'Success"+probe()+"';
        [, $result, $type] = $this->decodeNotyCall($this->reply(['result' => [$hostile]])[0][1]);
        $this->assertSame([$hostile, 'error'], [$result, $type]);
    }

    public function testJsonReplyHoldsOneKeyWhateverTheResultIs(): void
    {
        $hostile = 'Success","x":"y"}//';
        $sent = $this->reply(['result' => [$hostile], 'json' => '1']);
        $decoded = json_decode($sent[0][1], true);
        $this->assertSame(['result' => $hostile], $decoded);
    }

    public function testReplyToleratesScalarAndNestedRequestValues(): void
    {
        $this->assertSame([['text/html', 'noty(""+theUILang["addTorrent"+"Success"],"success");']], $this->reply(['result' => 'Success']));
        $this->assertSame([['text/html', 'noty(" - "+theUILang["addTorrent"+"Success"],"success");']], $this->reply(['result' => ['Success'], 'name' => [['x']]]));
    }

    /** Run a real picker page against a directory that holds hostile names; returns its HTML. */
    private function picker(string $page, array $request): string
    {
        $top = $this->pmssMakeTempDir('pmss-picker-top-').'/';
        $fixture = $this->pmssMakeTempDir('pmss-picker-');
        mkdir($top.'<b>bold');
        $this->pmssWriteFile($top.'plain', 'x');
        $this->pmssWriteFile($top.'<i>it.txt', 'x');
        $this->pmssWriteFile($fixture.'/plugins/_getdir/'.$page.'.php', $this->pmssReadRepoFile(self::PICKERS[$page]));
        $this->pmssWriteFile($fixture.'/php/util.php', '<?php'."\n"
            .'define("PICKER_TOP", '.var_export($top, true).');'."\n"
            .'function getPluginConf($name) { return \'$topDirectory = \'.var_export(PICKER_TOP, true).\'; $checkUserPermissions = false;\'; }'."\n"
            .'function addslash($s) { return (strlen($s) == 0 || $s[strlen($s) - 1] == "/") ? $s : $s."/"; }'."\n"
            .'function fullpath($p) { return rtrim(realpath($p) ?: $p, "/"); }'."\n"
            .'function isLocalMode() { return true; }'."\n"
            .'function isUserHavePermission() { return true; }'."\n"
            .'class LFS { static function is_file($p) { return is_file($p); } }');
        $this->pmssWriteFile($fixture.'/php/settings.php', '<?php class rTorrentSettings { public $uid = -1; public $gid = -1; public $directory = '.var_export($top, true).';'
            .' static function get() { static $s; return $s ?: $s = new self(); } function correctDirectory(&$d) { return true; } }');
        $out = $this->pmssRunInlinePhp('chdir('.var_export($fixture.'/plugins/_getdir', true).'); $_REQUEST = '.var_export($request, true)
            .'; include '.var_export($page.'.php', true).';', [], '2>&1');
        $this->assertStringContainsString('<table class=\'rmenuobj\'', $out, 'the page rendered: '.substr($out, 0, 400));
        return $out;
    }

    public function testPickerPagesPrintOnlyElementIdCharactersIntoScript(): void
    {
        foreach (array_keys(self::PICKERS) as $page) {
            $out = $this->picker($page, ['btn' => "b');probe();//", 'edit' => 'edit_1', 'frame' => ['x']]);
            $this->assertStringContainsAllStrings(["getElementById('edit_1')", "getElementById('bprobe')", '"&frame=" + \'\''], $out, $page.': ');
            $this->assertStringContainsAndOmitsStrings([], ["');probe()", "b');"], $out, $page.': ');
        }
    }

    public function testPickerPagesEscapeNamesBeforePrintingThem(): void
    {
        foreach (array_keys(self::PICKERS) as $page) {
            $out = $this->picker($page, ['btn' => 'b', 'edit' => 'e', 'frame' => 'f']);
            $this->assertStringContainsAndOmitsStrings(['&lt;b&gt;bold'], ['<b>bold', '<i>it'], $out, $page.': ');
        }
        $files = $this->picker('getfiles', ['btn' => 'b', 'edit' => 'e', 'frame' => 'f']);
        $this->assertStringContainsString('&lt;i&gt;it.txt', $files);
    }
}
