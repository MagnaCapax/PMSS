<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

/**
 * The file manager prints names in text, attributes, URLs and script strings. Each test renders the
 * skeleton page in a separate PHP process against a temporary home.
 */
class FilemanagerOutputTest extends TestCase
{
    use NodeBrowserTrait;

    /** Legal Linux names that contain every character with a meaning in HTML, URLs or JavaScript. */
    private const NAMES = [
        "a&b 'c' \"d\" <e>.txt", '<b id=x1>.txt', '"><i id=x2>.txt', "');x3();(' .txt", '" x4="1" .txt',
        '\\\'x5.txt', "line\nbreak.txt", '100%25 #1 ?q=1&w=2.txt', '<!--<script>.txt', "\xe9latin.txt", '[1,2].txt',
        'x."});x6();({y:"', "javascript:x7().txt",
    ];

    /** Render one request in a separate process; bridge the global recursive callback for namespaced loads. */
    private function render(string $home, array $get, array $post = [], string $systemValues = ''): string
    {
        $script = sprintf(
            <<<'PHP'
define('FM_EMBED', true);
$_SERVER = ['USER' => %s, 'HTTP_HOST' => 'localhost', 'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php', 'REQUEST_URI' => '/filemanager.php', 'REQUEST_METHOD' => 'POST'];
$_SESSION = ['filemanager' => ['action_token' => str_repeat('a', 64)]];
$_GET = unserialize(base64_decode(%s)); $_POST = unserialize(base64_decode(%s)); $_FILES = []; $_REQUEST = $_POST;
register_shutdown_function(function () { echo "\n[message]", $_SESSION['filemanager']['message'] ?? ''; });
%s
PHP,
            var_export('../'.ltrim($home, '/'), true),
            var_export(base64_encode(serialize($get + ['p' => ''])), true),
            var_export(base64_encode(serialize($post)), true),
            $systemValues === '' ? 'require '.var_export($this->pmssRepoPath('etc/skel/www/filemanager.php'), true).';'
                : 'function fm_object_to_array($obj) { return \FmFixture\fm_object_to_array($obj); } eval("namespace FmFixture; use RecursiveIteratorIterator, RecursiveDirectoryIterator, RegexIterator, EmptyIterator, SplFileInfo, FilesystemIterator, ZipArchive, PharData, Exception;".'.var_export($systemValues, true).'.substr(file_get_contents('.var_export($this->pmssRepoPath('etc/skel/www/filemanager.php'), true).'), 5));'
        );
        // The size helper's stat command writes to stderr for a name that is not valid UTF-8.
        $run = $this->pmssExecInlinePhp($script, [], '2>/dev/null');
        $this->assertSame(0, $run['rc'], $run['output']);
        return (string) $run['output'];
    }

    /** Characters that open or close markup, counted so that a name may not add any. */
    private function markup(string $output): array
    {
        return array_map(static function (string $char) use ($output): int {
            return substr_count($output, $char);
        }, ['<', '>', '"', "'"]);
    }

    /** Make a home whose files, folder and link carry the given base name. */
    private function makeHome(string $name): string
    {
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        $this->pmssEnsureDir($home.'/'.$name.'.d', 0755);
        $this->pmssWriteFile($home.'/'.$name.'.d/inner', 'text');
        foreach (['', '.png'] as $suffix) $this->pmssWriteFile($home.'/'.$name.$suffix, 'text');
        $this->assertTrue(symlink($name, $home.'/link'));
        $this->assertTrue(symlink($name.'.d', $home.'/linkd'));
        return $home;
    }

    public function testNoPageGainsMarkupFromAName(): void
    {
        $pages = [
            'listing' => ['p' => ''], 'folder' => ['p' => '%s.d'], 'upload' => ['p' => '%s.d', 'upload' => '1'],
            'settings' => ['p' => '%s.d', 'settings' => '1'], 'help' => ['p' => '%s.d', 'help' => '1'],
            'copy' => ['p' => '', 'copy' => '%s'], 'copy folder' => ['p' => '%s.d', 'copy' => '%s'],
            'view' => ['p' => '', 'view' => '%s'], 'quick view' => ['p' => '', 'view' => '%s', 'quickView' => '1'],
            'view image' => ['p' => '', 'view' => '%s.png'], 'view in folder' => ['p' => '%s.d', 'view' => 'inner'],
            'edit' => ['p' => '', 'edit' => '%s'], 'edit ace' => ['p' => '', 'edit' => '%s', 'env' => 'ace'],
            'chmod' => ['p' => '', 'chmod' => '%s'], 'chmod in folder' => ['p' => '%s.d', 'chmod' => 'inner'],
        ];
        $fill = static function (array $query, string $name): array {
            return array_map(static function (string $value) use ($name): string {
                return str_replace('%s', $name, $value);
            }, $query);
        };
        // The same pages for a plain name fix the amount of markup each page has.
        $plainHome = $this->makeHome('plain');
        foreach ($pages as $page => $query) $expected[$page] = $this->markup($this->render($plainHome, $fill($query, 'plain')));
        $expected['mass copy'] = $this->markup($this->render($plainHome, [], ['copy' => '1', 'file' => ['plain']]));
        $expected['mass copy in folder'] = $this->markup($this->render($plainHome, ['p' => 'plain.d'], ['copy' => '1', 'file' => ['inner']]));

        foreach (self::NAMES as $name) {
            // Single actions read "\" as a separator and trim spaces, so those names stay on the listing.
            $home = $this->makeHome($name);
            foreach ($pages as $page => $query) {
                if ($page !== 'listing' && strpos($name, '\\') !== false) continue;
                $output = $this->render($home, $fill($query, $name));
                $this->assertTrue(strpos($output, '</html>') !== false || $page === 'quick view', $page.' did not render for '.$name);
                // A text file name may pick the syntax class; it never adds a quote or a bracket.
                $this->assertSame($expected[$page], $this->markup($output), $page.': '.$name);
            }
            $output = $this->render($home, [], ['copy' => '1', 'file' => [$name]]);
            $this->assertSame($expected['mass copy'], $this->markup($output), 'mass copy: '.$name);
            if (strpos($name, '\\') !== false) continue;
            $output = $this->render($home, ['p' => $name.'.d'], ['copy' => '1', 'file' => ['inner']]);
            $this->assertSame($expected['mass copy in folder'], $this->markup($output), 'mass copy in folder: '.$name);
        }
    }

    public function testNoPageGainsMarkupFromTheHomePath(): void
    {
        $parent = $this->pmssMakeTempDir('pmss-fm-output-');
        foreach (['plain', 'a"<b>\'c&'] as $folder) {
            $this->pmssWriteFile($parent.'/'.$folder.'/file', 'text');
            $markup[$folder] = [
                $this->markup($this->render($parent.'/'.$folder, [])),
                $this->markup($this->render($parent.'/'.$folder, [], ['copy' => '1', 'file' => ['file']])),
                $this->markup($this->render($parent.'/'.$folder.'/missing', [])),
            ];
        }
        $this->assertSame($markup['plain'], end($markup));
    }

    public function testNamesSurviveTheEncodingInEveryContext(): void
    {
        foreach (self::NAMES as $name) {
            $shown = mb_check_encoding($name, 'UTF-8') ? $name : "\u{FFFD}latin.txt";
            $home = $this->pmssMakeTempDir('pmss-fm-output-');
            $this->pmssWriteFile($home.'/'.$name, 'text');
            $output = $this->render($home, []);
            $this->assertTrue(preg_match('~name="file\[\]" value="([^"]*)"~', $output, $value) === 1, $name);
            $this->assertSame($shown, html_entity_decode($value[1], ENT_QUOTES, 'UTF-8'));
            $this->assertTrue(preg_match('~&amp;view=([^"&]*)" title="([^"]*)">\s*<i [^>]*></i> ([^<]*?)\s*</a>~', $output, $link) === 1, $name);
            $this->assertSame($name, urldecode($link[1]));
            $this->assertSame([$shown, $shown], array_map(static function (string $text): string {
                return html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            }, [$link[2], $link[3]]));
            $this->assertTrue(preg_match('~rename\(\'([^\']*)\', \'([^\']*)\'\);return false;"~', $output, $call) === 1, $name);
            $this->assertSame($shown, json_decode('"'.$call[2].'"'));
            $this->assertTrue(preg_match('~data-title="([^"]*)"~', $output, $title) === 1, $name);
            $markup = html_entity_decode($title[1], ENT_QUOTES, 'UTF-8');
            $this->assertSame($shown, html_entity_decode($markup, ENT_QUOTES, 'UTF-8'));
            $this->assertTrue(preg_match('~href="https://localhost/([^"?]*)" target="_blank"~', $output, $direct) === 1, $name);
            $this->assertSame($name, rawurldecode($direct[1]));
        }
    }

    public function testRowsInsideAFolderKeepBothNames(): void
    {
        foreach (self::NAMES as $name) {
            if (strpos($name, '\\') !== false) continue;
            $home = $this->pmssMakeTempDir('pmss-fm-output-');
            $this->pmssWriteFile($home.'/'.$name.'/'.$name.'/inner', 'text');
            $this->pmssWriteFile($home.'/'.$name.'/'.$name.'.png', 'text');
            $shown = mb_check_encoding($name, 'UTF-8') ? $name : "\u{FFFD}latin.txt";
            $output = $this->render($home, ['p' => $name]);
            $script = static function (string $text) { return json_decode('"'.html_entity_decode($text, ENT_QUOTES, 'UTF-8').'"'); };
            preg_match_all('~onclick="rename\(\'(.*?)\', \'(.*?)\'\);return false;"~', $output, $calls, PREG_SET_ORDER);
            $this->assertSame([[$shown, $shown], [$shown, $shown.'.png']], array_map(static function (array $call) use ($script): array {
                return [$script($call[1]), $script($call[2])];
            }, $calls));
            $this->assertTrue(preg_match('~onclick="newfolder\(\'(.*?)\'\);return false;"~', $output, $call) === 1, $name);
            $this->assertSame($shown, $script($call[1]));
            preg_match_all('~(?:href|data-preview-image)="https://localhost/([^"]*)"~', $output, $links);
            $this->assertSame([$name.'/'.$name.'/', $name.'/'.$name.'.png', $name.'/'.$name.'.png'], array_map(static function (string $link): string {
                return rawurldecode(html_entity_decode($link, ENT_QUOTES, 'UTF-8'));
            }, $links[1]));
            $output = $this->render($home, ['p' => $name, 'edit' => $name.'.png']);
            $this->assertTrue(preg_match('~data-url="https://localhost/([^"]*)"~', $output, $link) === 1, $name);
            $this->assertSame($name.'/'.$name.'.png', rawurldecode(html_entity_decode($link[1], ENT_QUOTES, 'UTF-8')));
        }
    }

    public function testOrdinaryNamesKeepTheirMarkup(): void
    {
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        $this->pmssWriteFile($home.'/docs/Show.S01E01.1080p-GRP_x~1.txt', 'text');
        $output = $this->render($home, ['p' => 'docs']);
        $this->assertStringContainsAllStrings([
            'name="file[]" value="Show.S01E01.1080p-GRP_x~1.txt">',
            '<a href="?p=docs&amp;view=Show.S01E01.1080p-GRP_x%7E1.txt" title="Show.S01E01.1080p-GRP_x~1.txt">',
            '<i class="fa fa-file-text-o"></i> Show.S01E01.1080p-GRP_x~1.txt',
            'data-title="Show.S01E01.1080p-GRP_x~1.txt" data-max-width="100%"',
            'onclick="rename(\'docs\', \'Show.S01E01.1080p-GRP_x~1.txt\');return false;"',
            'href="https://localhost/docs/Show.S01E01.1080p-GRP_x~1.txt" target="_blank"',
            'onclick="newfolder(\'docs\');return false;"',
            'href="docs" id="js-search-modal"',
        ], $output, 'Listing changed for an ordinary name: ');
        $output = $this->render($this->pmssMakeTempDir('pmss-fm-output-'), []);
        $this->assertTrue(strpos($output, 'href="." id="js-search-modal"') !== false);
    }

    public function testFolderLinksOpenTheFolder(): void
    {
        foreach (["a&b 'c' #1 100%25+?", 'javascript:x7()', 'plain'] as $folder) {
            $home = $this->pmssMakeTempDir('pmss-fm-output-');
            $this->pmssWriteFile($home.'/'.$folder.'/inner', 'text');
            $output = $this->render($home, ['p' => $folder, 'upload' => '1']);
            foreach (['~<form action="[^"]*\?p=([^"]*)"~', '~href="\?p=([^"]*)" class="float-right"~'] as $pattern) {
                $this->assertTrue(preg_match($pattern, $output, $link) === 1, $folder);
                $this->assertSame($folder, urldecode($link[1]));
            }
            // The search dialog reads its folder from this address, which must stay a path on this page.
            $this->assertTrue(preg_match('~href="([^"]*)" id="js-search-modal"~', $output, $search) === 1, $folder);
            $search = html_entity_decode($search[1], ENT_QUOTES, 'UTF-8');
            $this->assertSame(strpos($folder, ':') === false ? $folder : './'.$folder, $search);
            $output = $this->render($home, [], ['ajax' => '1', 'type' => 'search', 'path' => $search, 'content' => 'inner']);
            $this->assertSame('inner', json_decode(strtok($output, "\n"), true)[0]['name'] ?? null, $output);
        }
        // A refused address answers with JSON; the message depends on whether PHP has curl.
        $output = $this->render($this->pmssMakeTempDir('pmss-fm-output-'), [], ['ajax' => '1', 'type' => 'upload',
            'uploadurl' => 'http://127.0.0.1/a', 'action_token' => str_repeat('a', 64)]);
        $this->assertTrue(preg_match('~^\{"fail":\{"message":"Remote URL [a-z ]+"\}\}$~m', $output) === 1, $output);
    }

    public function testDocumentViewersGetTheWholeAddress(): void
    {
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        $this->pmssWriteFile($home.'/a&b #1 50%.pdf', 'text');
        $output = $this->render($home, ['view' => 'a&b #1 50%.pdf']);
        $this->assertTrue(preg_match('~<iframe src="https://docs\.google\.com/viewer\?embedded=true&hl=en&url=([^"&]*)"~', $output, $frame) === 1, $output);
        $this->assertSame('https://localhost/a%26b%20%231%2050%25.pdf', rawurldecode($frame[1]));
    }

    public function testActionsWorkOnANameWithEverySpecialCharacter(): void
    {
        $name = "a&b 'c' \"d\" <e>.txt";
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        $this->pmssWriteFile($home.'/'.$name, 'content of the file');
        $token = ['action_token' => str_repeat('a', 64)];

        $this->assertTrue(strpos($this->render($home, ['view' => $name]), 'content of the file') !== false, 'open');
        $this->assertTrue(strpos($this->render($home, ['dl' => $name]), 'content of the file') !== false, 'download');
        $this->render($home, [], ['ren' => $name, 'to' => 'renamed.txt'] + $token);
        $this->assertTrue(is_file($home.'/renamed.txt') && !file_exists($home.'/'.$name), 'rename');
        $this->assertTrue(rename($home.'/renamed.txt', $home.'/'.$name));
        $this->pmssEnsureDir($home.'/to', 0755);
        $this->render($home, ['p' => 'to'], ['copy' => $name, 'finish' => '1'] + $token);
        $this->assertTrue(is_file($home.'/to/'.$name), 'copy');
        if (class_exists('ZipArchive')) {
            $this->render($home, [], ['group' => '1', 'zip' => '1', 'file' => [$name]] + $token);
            $archives = glob($home.'/*.zip');
            $this->assertSame(1, count($archives), 'zip');
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($archives[0]) === true && $zip->getFromName($name) === 'content of the file', 'zip content');
            $zip->close();
        }
        $output = $this->render($home, [], ['del' => $name] + $token);
        $this->assertTrue(!file_exists($home.'/'.$name), 'delete');
        $this->assertTrue(strpos($output, '[message]File <b>a&amp;b &#039;c&#039; &quot;d&quot; &lt;e&gt;.txt</b> deleted') !== false, $output);
    }

    public function testMessagesAndJsonCarryNoMarkupFromAName(): void
    {
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        $this->pmssWriteFile($home."/docs/<i id=x1>\xe9.txt", 'text');
        $token = ['action_token' => str_repeat('a', 64)];
        $output = $this->render($home, [], ['ajax' => '1', 'type' => 'search', 'path' => 'docs', 'content' => 'x1']);
        $json = substr($output, 0, (int) strpos($output, "\n[message]"));
        $this->assertSame(0, strpbrk($json, '<>&\'') === false ? 0 : 1, $json);
        $this->assertSame("<i id=x1>\u{FFFD}.txt", json_decode($json, true)[0]['name'] ?? null, $json);
        $output = $this->render($home, [], ['new' => "a&b'c", 'type' => 'folder'] + $token);
        $this->assertTrue(strpos($output, '<b>a&amp;b&#039;c</b>') !== false, $output);
        $this->assertTrue(is_dir($home."/a&b'c"));
    }

    public function testArchiveEntriesAreText(): void
    {
        // The viewer lists zip files through zip_open().
        $this->pmssSkipUnlessFunctionExists('zip_open');
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        foreach (['plain' => 'plain.txt', 'other' => '<b id=x1>.txt'] as $archive => $entry) {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($home.'/'.$archive.'.zip', \ZipArchive::CREATE) === true);
            $zip->addFromString($entry, 'text');
            $zip->close();
        }
        $output = $this->render($home, ['view' => 'other.zip']);
        $this->assertTrue(strpos($output, '&lt;b id=x1&gt;.txt (4 B)<br>') !== false, $output);
        $this->assertSame($this->markup($this->render($home, ['view' => 'plain.zip'])), $this->markup($output));
    }

    public function testValuesNoTestHomeCanVaryAreEncoded(): void
    {
        // Type, owner and group come from the system, so the page is rendered with values that carry markup.
        $system = <<<'PHP'
function posix_getpwuid($uid) { return ['name' => '<b id=owner>"\'&']; }
function posix_getgrgid($gid) { return ['name' => '<i id=group>']; }
function finfo_file($handle, $path) { return '<u id=mime>"x'; }
PHP;
        $home = $this->pmssMakeTempDir('pmss-fm-output-');
        $this->pmssWriteFile($home.'/plain.txt', 'text');
        // The owner column is on when the account has not hidden the permission columns.
        $this->pmssWriteFile($home.'/.config/filemanager-settings.json', '{"hide_Cols":false}');
        $listing = $this->render($home, [], [], $system);
        $this->assertTrue(strpos($listing, '&lt;b id=owner&gt;') !== false, 'the owner and group are shown, encoded');
        $view = $this->render($home, ['view' => 'plain.txt'], [], $system);
        $this->assertTrue(strpos($view, 'MIME-type: &lt;u id=mime&gt;') !== false, 'the type is shown, encoded');
        foreach (['<b id=owner>', '<i id=group>', '<u id=mime>'] as $raw) {
            $this->assertFalse(strpos($listing.$view, $raw) !== false, $raw.' must not reach the page as markup');
        }
    }

    public function testDownloadHeaderQuotesTheName(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/filemanager.php');
        $this->assertTrue(preg_match('~\n    (\$fileName = addcslashes\([^\n]+;)\n~', $source, $line) === 1);
        $script = '$fileName = "a\r\nb \"c\" \\\\ d.txt";'.$line[1].'echo json_encode($fileName);';
        $this->assertSame('a__b \\"c\\" \\\\ d.txt', json_decode($this->pmssExecInlinePhp($script)['output']));
    }

    /**
     * The page's own script, run in node against a page stand-in whose text-to-HTML step escapes as the DOM does: a name or
     * a message that carries markup reaches the toast as text, and the upload result and the search list as escaped text.
     */
    public function testClientSideTextIsNotInsertedAsMarkup(): void
    {
        $page = $this->pmssReadRepoFile('etc/skel/www/filemanager.php');
        $functions = [];
        foreach (['toast', 'fm_text', 'upload_from_url', 'search_template'] as $name) $functions[] = $this->pmssJsFunctionSource($page, $name);
        $result = $this->pmssNodeRunJson($this->pmssNodeJqueryStandIn().'const SCRIPT = '.json_encode(implode("\n", $functions)).';'.<<<'JS'

global.setTimeout = function () { return 1; };
console.error = function () {};
const snackbar = { className: '', style: {}, markup: null, set innerHTML(value) { this.markup = value; } };
global.document = { getElementById: function (id) { return id === 'snackbar' ? snackbar : null; } };
// What a text node becomes when it is read back as HTML; markup put in with html() is read back as it was.
function textToHtml(text) { return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
$.special['<i>'] = function () {
    let value = '';
    let markup = false;
    const node = {
        text: function (text) { value = text; markup = false; return node; },
        html: function () { if (arguments.length) { value = arguments[0]; markup = true; return node; } return markup ? value : textToHtml(value); }
    };
    return node;
};
const appended = [];
$.special['div#js-url-upload__list'] = function () { return { append: function (html) { appended.push(html); return this; } }; };
global.$ = $;
vm.runInThisContext(SCRIPT);
toast('<img src=x onerror=alert(1)>', 'red');
const toasted = { text: snackbar.textContent, markup: snackbar.markup, className: snackbar.className, color: snackbar.style.backgroundColor };
upload_from_url({});
ajaxCalls[0].success(JSON.stringify({ done: { name: '<img src=x onerror=alert(1)>' } }));
ajaxCalls[0].success(JSON.stringify({ fail: { message: '<b>x</b> & "q"' } }));
const listed = search_template([{ path: 'a"><script>', name: '<b>x' }]);
console.log(JSON.stringify({ toasted: toasted, appended: appended, listed: listed, text: fm_text('<i>&</i>') }));
JS
        );
        $this->assertSame(['text' => '<img src=x onerror=alert(1)>', 'markup' => null, 'className' => 'show', 'color' => 'red'], $result['toasted']);
        $this->assertSame([
            '<div class="alert alert-success row">Uploaded Successful: &lt;img src=x onerror=alert(1)&gt;</div>',
            '<div class="alert alert-danger row">Error: &lt;b&gt;x&lt;/b&gt; &amp; "q"</div>',
        ], $result['appended']);
        $this->assertSame('<li><a href="?p=a%22%3E%3Cscript%3E&amp;view=%3Cb%3Ex">a"&gt;&lt;script&gt;/&lt;b&gt;x</a></li>', $result['listed']);
        $this->assertSame('&lt;i&gt;&amp;&lt;/i&gt;', $result['text']);
    }
}
