<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class FilemanagerSkeletonContractTest extends TestCase
{
    /** The php-cgi that matches the PHP running the suite: the web server runs the panel through it. */
    private function phpCgi(): string
    {
        foreach ([dirname(PHP_BINARY).'/php-cgi'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION, dirname(PHP_BINARY).'/php-cgi'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        throw new SkipTest('php-cgi is missing next to '.PHP_BINARY.'; the panel pages cannot be requested');
    }

    /**
     * Request the file manager page the way the web server does, one request through php-cgi.
     *
     * @return array{0: array<int, string>, 1: string} header lines and body
     */
    private function requestPage(string $account, string $query, string $body = '', string $contentType = '', array $env = [], string $script = '/filemanager.php'): array
    {
        $dir = $this->pmssMakeTempDir('pmss-filemanager-cgi-');
        $entry = '<?php define("FM_EMBED", true); umask(027);'
            .' $_SERVER["USER"] = '.var_export('../'.ltrim($account, '/'), true).'; $_SERVER["HTTP_HOST"] = "localhost";'
            .' $_SERVER["PHP_SELF"] = $_SERVER["SCRIPT_NAME"] = '.var_export($script, true).'; $_SERVER["REQUEST_URI"] = "/filemanager.php?'.$query.'";'
            .' $_SESSION = ["filemanager" => ["action_token" => str_repeat("a", 64)]];'
            .' require '.var_export($this->pmssRepoPath('etc/skel/www/filemanager.php'), true).';';
        $this->pmssWriteFile($dir.'/entry.php', $entry);
        $this->pmssWriteFile($dir.'/body', $body);
        $output = $this->pmssRunShellCommand($this->phpCgi().' -d cgi.force_redirect=0 < '.escapeshellarg($dir.'/body'),
            $env + ['REQUEST_METHOD' => $body === '' ? 'GET' : 'POST', 'QUERY_STRING' => $query, 'CONTENT_TYPE' => $contentType,
                'CONTENT_LENGTH' => (string) strlen($body), 'REDIRECT_STATUS' => '200', 'SCRIPT_FILENAME' => $dir.'/entry.php']);
        $parts = explode("\r\n\r\n", $output, 2);
        return [explode("\r\n", $parts[0]), $parts[1] ?? ''];
    }

    /** Every file (with its content hash) and folder (with its mode) below a directory, by relative path. */
    private function treeState(string $root): array
    {
        $state = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            $state[substr($item->getPathname(), strlen($root) + 1)] = $item->isDir() ? $item->getPerms() & 07777 : md5((string) file_get_contents($item->getPathname()));
        }
        ksort($state);
        return $state;
    }

    /** An upload lands in the open folder whatever its name says, and the folders it creates give nothing to other accounts. */
    public function testUploadPathStaysInsideTheCurrentFolder(): void
    {
        $account = $this->pmssMakeTempDir('pmss-filemanager-upload-');
        $this->pmssWriteFile($account.'/open/existing.txt', 'keep');
        $this->pmssWriteFile($account.'/other/secret.txt', 'keep');
        $boundary = 'fmtestboundary';
        foreach (['new.txt' => 'open/new.txt', 'a/b/new.txt' => 'open/a/b/new.txt', '../../escaped.txt' => '', '..\\..\\escaped.txt' => '',
            'a/../../escaped.txt' => '', '/etc/escaped.txt' => '', '../other/secret.txt' => ''] as $name => $landing) {
            $before = $this->treeState($account);
            $body = '';
            foreach (['action_token' => str_repeat('a', 64), 'fullpath' => $name, 'file' => 'payload'] as $field => $value) {
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$field\"".($field === 'file' ? '; filename="upload.txt"' : '')."\r\n\r\n$value\r\n";
            }
            [, $response] = $this->requestPage($account, 'p=open', $body."--$boundary--\r\n", 'multipart/form-data; boundary='.$boundary);
            $this->assertSame(['status' => 'success', 'info' => 'file upload successful'], json_decode($response, true), $name.': '.$response);

            $after = $this->treeState($account);
            $added = array_diff_key($after, $before);
            $this->assertSame([], array_diff_assoc($before, $after), 'nothing existing changed: '.$name);
            foreach ($added as $path => $state) {
                $this->assertSame('open/', substr($path, 0, 5), 'new item outside the open folder: '.$name.' -> '.$path);
                if (is_int($state)) {
                    $this->assertSame(0, $state & 0007, 'folder open to other accounts: '.$path);
                } else {
                    $this->assertSame(md5('payload'), $state, $path);
                }
            }
            $files = array_filter($added, 'is_string');
            $this->assertSame(1, count($files), $name.': '.implode(', ', array_keys($added)));
            if ($landing !== '') {
                $this->assertSame([$landing], array_keys($files), $name);
            }
        }
    }

    public function testDeleteRejectsGetAndInvalidPostButAcceptsValidPost(): void
    {
        $home = $this->pmssMakeTempDir('pmss-filemanager-action-');
        $source = $this->pmssRepoPath('etc/skel/www/filemanager.php');
        foreach (['GET', 'POST-invalid', 'POST-valid'] as $case) {
            $this->pmssWriteFile($home.'/victim', 'keep');
            $method = $case === 'GET' ? 'GET' : 'POST';
            $token = $case === 'POST-valid' ? str_repeat('a', 64) : 'invalid';
            $script = 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
define('FM_EMBED', true);
$_SERVER = ['USER' => %s, 'HTTP_HOST' => 'localhost', 'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php', 'REQUEST_URI' => '/filemanager.php?p=', 'REQUEST_METHOD' => %s];
$_SESSION = ['filemanager' => ['action_token' => str_repeat('a', 64)]];
$_GET = ['p' => '']; $_POST = []; $_FILES = $_REQUEST = [];
if (%s === 'GET') $_GET['del'] = 'victim';
else $_POST = ['del' => 'victim', 'action_token' => %s];
pmssTestingStdoutShutdownCapture(static function () { return json_encode([http_response_code(), file_exists(%s)]); });
require %s;
PHP;
            $run = $this->pmssExecInlinePhp(sprintf(
                $script, var_export('../'.ltrim($home, '/'), true), var_export($method, true),
                var_export($method, true), var_export($token, true), var_export($home.'/victim', true), var_export($source, true)
            ));
            $this->assertSame(0, $run['rc'], $run['output']);
            $result = $this->pmssDecodeJsonArray($run['output'], $run['output']);
            $this->assertSame($case === 'POST-valid', !$result[1], $case);
            if ($case !== 'POST-valid') $this->assertSame(403, $result[0]);
        }
    }

    public function testChangingRoutesRequireTokenAndReadOnlyAjaxRemainsAvailable(): void
    {
        $home = $this->pmssMakeTempDir('pmss-filemanager-routes-');
        $this->pmssWriteFile($home.'/victim', 'keep');
        $source = $this->pmssRepoPath('etc/skel/www/filemanager.php');
        $actions = [
            'logout' => ['logout' => '1'],
            'delete' => ['del' => 'victim'],
            'new' => ['new' => 'created', 'type' => 'file'],
            'copy' => ['copy' => 'victim', 'finish' => '1'],
            'group-copy' => ['file' => ['victim'], 'copy_to' => 'other', 'finish' => '1'],
            'rename' => ['ren' => 'victim', 'to' => 'renamed'],
            'file-upload' => [],
            'group-delete' => ['group' => '1', 'delete' => '1', 'file' => ['victim']],
            'archive' => ['group' => '1', 'zip' => '1', 'file' => ['victim']],
            'unzip' => ['unzip' => 'victim'],
            'chmod' => ['chmod' => 'victim', 'ur' => '1'],
            'ajax-save' => ['ajax' => '1', 'type' => 'save', 'content' => 'changed'],
            'ajax-backup' => ['ajax' => '1', 'type' => 'backup', 'file' => 'victim'],
            'ajax-settings' => ['ajax' => '1', 'type' => 'settings'],
            'ajax-remote-upload' => ['ajax' => '1', 'type' => 'upload'],
            'savedata' => ['savedata' => 'changed'],
            'ajax-unknown' => ['ajax' => '1', 'type' => 'future-action'],
            'ajax-json-true' => [],
            'ajax-json-false' => [],
            'ajax-json-number' => [],
            'ajax-json-array' => [],
            'ajax-json-null' => [],
            'readonly-pwdhash' => ['ajax' => '1', 'type' => 'pwdhash', 'inputPassword2' => ''],
            'readonly-search' => ['ajax' => '1', 'type' => 'search', 'path' => '', 'content' => 'no-match'],
        ];
        $script = 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
define('FM_EMBED', true);
$_SERVER = ['USER' => %s, 'HTTP_HOST' => 'localhost', 'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php', 'REQUEST_URI' => '/filemanager.php?p=', 'REQUEST_METHOD' => 'POST'];
$_SESSION = ['filemanager' => ['action_token' => str_repeat('a', 64)]];
$_GET = ['p' => '', 'edit' => 'victim']; $_POST = %s; $_FILES = %s; $_REQUEST = [];
$GLOBALS['fmTestInput'] = %s;
// Feed the actual php://input read in an isolated CLI process, without a listener.
class FM_TestInput {
    public $context;
    private $offset = 0;
    public function stream_open($path, $mode, $options, &$openedPath) { return $path === 'php://input'; }
    public function stream_read($count) {
        $chunk = substr($GLOBALS['fmTestInput'], $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }
    public function stream_eof() { return $this->offset >= strlen($GLOBALS['fmTestInput']); }
    public function stream_stat() { return []; }
}
if ($GLOBALS['fmTestInput'] !== '') {
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'FM_TestInput');
}
pmssTestingStdoutShutdownCapture(static function () { return json_encode([http_response_code(), file_get_contents(%s)]); });
require %s;
PHP;
        foreach ($actions as $name => $post) {
            $files = $name === 'file-upload' ? ['file' => ['name' => 'upload']] : [];
            $types = ['ajax-json-true' => true, 'ajax-json-false' => false,
                'ajax-json-number' => 1, 'ajax-json-array' => [], 'ajax-json-null' => null];
            $body = array_key_exists($name, $types)
                ? json_encode(['ajax' => 1, 'type' => $types[$name], 'x' => 'save', 'content' => 'changed']) : '';
            $run = $this->pmssExecInlinePhp(sprintf(
                $script, var_export('../'.ltrim($home, '/'), true), var_export($post, true),
                var_export($files, true), var_export($body, true), var_export($home.'/victim', true), var_export($source, true)
            ));
            $this->assertSame(0, $run['rc'], $name.': '.$run['output']);
            $result = $this->pmssDecodeJsonArray($run['output'], $run['output']);
            if (strpos($name, 'readonly-') === 0) {
                $this->assertTrue($result[0] !== 403, $name);
                $this->assertSame('keep', $result[1], $name);
            } else {
                $this->assertSame([403, 'keep'], $result, $name);
            }
        }
    }

    public function testCreateRenameAndSavedataStillWorkWithSessionToken(): void
    {
        $home = $this->pmssMakeTempDir('pmss-filemanager-valid-');
        $source = $this->pmssRepoPath('etc/skel/www/filemanager.php');
        $script = 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
define('FM_EMBED', true);
$_SERVER = ['USER' => %s, 'HTTP_HOST' => 'localhost', 'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php', 'REQUEST_URI' => '/filemanager.php?p=', 'REQUEST_METHOD' => 'POST'];
$_SESSION = ['filemanager' => ['action_token' => str_repeat('a', 64)]];
$_GET = ['p' => '', 'edit' => 'renamed']; $_POST = %s; $_POST['action_token'] = str_repeat('a', 64);
$_FILES = $_REQUEST = [];
pmssTestingStdoutShutdownCapture(static function () { return ''; });
require %s;
PHP;
        foreach ([
            ['new' => 'created', 'type' => 'file'],
            ['ren' => 'created', 'to' => 'renamed'],
            ['savedata' => 'updated through the legacy editor'],
        ] as $post) {
            $run = $this->pmssExecInlinePhp(sprintf(
                $script, var_export('../'.ltrim($home, '/'), true), var_export($post, true), var_export($source, true)
            ));
            $this->assertSame(0, $run['rc'], $run['output']);
        }
        $this->assertFalse(file_exists($home.'/created'));
        $this->assertTrue(is_file($home.'/renamed'));
        $this->assertSame('updated through the legacy editor', file_get_contents($home.'/renamed'));
    }

    public function testSettingsSurviveSkeletonRefresh(): void
    {
        $home = $this->pmssMakeTempDir('pmss-filemanager-settings-');
        $source = $this->pmssRepoPath('etc/skel/www/filemanager.php');
        $local = $home.'/filemanager.php';
        $this->assertTrue(copy($source, $local));
        $script = <<<'PHP'
define('FM_EMBED', true);
$_SERVER = array(
    'USER' => %s,
    'HTTP_HOST' => 'localhost',
    'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php',
    'REQUEST_URI' => '/filemanager.php?p=',
);
$_GET = array('p' => '');
$_POST = $_FILES = $_REQUEST = array();
ob_start();
require %s;
ob_end_clean();
$settings = %s;
$source = %s;
$local = %s;
$defaults = (new FM_Config())->data;
$createdOnRead = file_exists($settings);
$cfg->data['show_hidden'] = true;
$cfg->data['calc_folder'] = true;
$saved = $cfg->save();
$sourceUnchanged = hash_file('sha1', $local) === hash_file('sha1', $source);
copy($source, $local);
$afterRefresh = (new FM_Config())->data;
file_put_contents($settings, '{"show_hidden":true}');
$partial = (new FM_Config())->data;
file_put_contents($settings, '{invalid');
$malformed = (new FM_Config())->data;
echo json_encode(compact('defaults', 'createdOnRead', 'saved', 'sourceUnchanged', 'afterRefresh', 'partial', 'malformed'));
PHP;
        $script = sprintf(
            $script,
            var_export('../'.ltrim($home, '/'), true),
            var_export($local, true),
            var_export($home.'/.config/filemanager-settings.json', true),
            var_export($source, true),
            var_export($local, true)
        );
        $run = $this->pmssExecInlinePhp($script);
        $this->assertSame(0, $run['rc'], 'Filemanager settings probe failed: '.$run['output']);
        $result = $this->pmssDecodeJsonArray($run['output'], 'Filemanager settings probe did not return JSON: '.$run['output']);
        $this->assertSame(['lang', 'error_reporting', 'show_hidden', 'hide_Cols', 'calc_folder'], array_keys($result['defaults']));
        $this->assertFalse($result['createdOnRead']);
        $this->assertTrue($result['saved']);
        $this->assertTrue($result['sourceUnchanged']);
        $this->assertTrue($result['afterRefresh']['show_hidden']);
        $this->assertTrue($result['afterRefresh']['calc_folder']);
        $this->assertSame($result['defaults']['calc_folder'], $result['partial']['calc_folder']);
        $this->assertSame($result['defaults'], $result['malformed']);
    }

    private function runRemoteUrlProbe(): array
    {
        $root = $this->pmssMakeTempDir('pmss-filemanager-url-');
        $source = $this->pmssRepoPath('etc/skel/www/filemanager.php');
        $user = '../'.ltrim($root, '/');
        $script = <<<'PHP'
define('FM_EMBED', true);
$_SERVER = array(
    'USER' => %s,
    'HTTP_HOST' => 'localhost',
    'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php',
    'REQUEST_URI' => '/filemanager.php?p=',
);
$_GET = array('p' => '');
$_POST = $_FILES = $_REQUEST = array();
ob_start();
require %s;
ob_end_clean();
$tempFile = tempnam(sys_get_temp_dir(), 'fm-url-test-');
$fileinfo = new stdClass();
$error = false;
$result = array(
    'addresses' => array(
        'public-v4' => fm_remote_url_address_is_public('8.8.8.8'),
        'private-v4' => fm_remote_url_address_is_public('10.0.0.1'),
        'loopback-v4' => fm_remote_url_address_is_public('127.0.0.1'),
        'link-local-v4' => fm_remote_url_address_is_public('169.254.1.1'),
        'carrier-v4' => fm_remote_url_address_is_public('100.64.0.1'),
        'documentation-v4' => fm_remote_url_address_is_public('192.0.2.1'),
        'multicast-v4' => fm_remote_url_address_is_public('224.0.0.1'),
        'public-v6' => fm_remote_url_address_is_public('2606:4700:4700::1111'),
        'loopback-v6' => fm_remote_url_address_is_public('::1'),
        'private-v6' => fm_remote_url_address_is_public('fc00::1'),
        'link-local-v6' => fm_remote_url_address_is_public('fe80::1'),
        'multicast-v6' => fm_remote_url_address_is_public('ff02::1'),
        'documentation-v6' => fm_remote_url_address_is_public('2001:db8::1'),
        'mapped-v6' => fm_remote_url_address_is_public('::ffff:127.0.0.1'),
        'invalid' => fm_remote_url_address_is_public('not-an-address'),
    ),
    'targets' => array(
        'public-v4' => fm_remote_url_target('http://8.8.8.8/file'),
        'public-v6' => fm_remote_url_target('https://[2606:4700:4700::1111]/file'),
        'custom-port' => fm_remote_url_target('https://8.8.8.8:8443/file'),
        'private-v4' => fm_remote_url_target('http://10.0.0.1/file'),
        'private-v6' => fm_remote_url_target('http://[::1]/file'),
        'credentials' => fm_remote_url_target('https://user:pass@8.8.8.8/file'),
        'wrong-scheme' => fm_remote_url_target('ftp://8.8.8.8/file'),
        'backslash' => fm_remote_url_target("http://8.8.8.8\\@127.0.0.1/file"),
        'invalid-host' => fm_remote_url_target('http://bad_host/file'),
    ),
    'blocked-download' => fm_remote_url_download('http://127.0.0.1/file', $tempFile, $fileinfo, $error),
    'blocked-error' => $error,
);
@unlink($tempFile);
echo json_encode($result);
PHP;
        $script = sprintf($script, var_export($user, true), var_export($source, true));
        $run = $this->pmssExecInlinePhp($script);
        $this->assertSame(0, $run['rc'], 'Filemanager helper probe failed: '.$run['output']);
        return $this->pmssDecodeJsonArray($run['output'], 'Filemanager helper probe did not return JSON: '.$run['output']);
    }

    /** No page the browser gets asks the project's site for configuration, or runs what it would answer with. */
    public function testPageNeitherFetchesNorEvaluatesRemoteConfiguration(): void
    {
        $account = $this->pmssMakeTempDir('pmss-filemanager-pages-');
        $this->pmssWriteFile($account.'/file.txt', 'content');
        // The listing, the help page and the editor; each carries a link to the project's pages, and the editor its own controls.
        foreach (['p=' => 'https://tinyfilemanager.github.io" target="_blank"', 'p=&help=1' => 'https://github.com/prasathmani/tinyfilemanager/wiki',
            'p=&edit=file.txt&env=ace' => 'id="js-ace-fullscreen"'] as $query => $rendered) {
            [, $html] = $this->requestPage($account, $query);
            $this->assertStringContainsString($rendered, $html, $query." len=".strlen($html)." ".substr(preg_replace("/\\s+/", " ", strip_tags($html)), 0, 300));
            foreach (['config.json', 'getJSON', 'window.config', 'window.curi', 'window.name', 'new Function', 'latest_release_info', 'js-tpl-modal'] as $word) {
                $this->assertStringNotContainsString($word, $html, $query.' must not carry '.$word);
            }
        }
    }

    /** A download names the file in one quoted header value that no file name can break out of, and answers a range as asked. */
    public function testSkeletonKeepsDownloadHeaderAndRangeFixes(): void
    {
        $account = $this->pmssMakeTempDir('pmss-filemanager-download-');
        $names = ['quoted' => 'a"b.txt', 'line break' => "x\r\nSet-Cookie: stolen=1.txt"];
        foreach ($names as $name) {
            $this->pmssWriteFile($account.'/'.$name, '0123456789');
        }
        [$headers, $body] = $this->requestPage($account, 'p=&dl='.rawurlencode($names['quoted']), '', '', ['HTTP_RANGE' => 'bytes=2-4']);
        $this->assertTrue(in_array('Content-Disposition: attachment;filename="a\\"b.txt"', $headers, true), implode(' | ', $headers));
        $this->assertTrue(in_array('Content-Range: bytes 2-4/10', $headers, true), implode(' | ', $headers));
        $this->assertSame(['Status: 206 Partial Content', '234'], [$headers[0], $body]);

        [$headers] = $this->requestPage($account, 'p=&dl='.rawurlencode($names['line break']));
        $this->assertTrue(in_array('Content-Disposition: attachment;filename="x__Set-Cookie: stolen=1.txt"', $headers, true), implode(' | ', $headers));
        $this->assertSame([], preg_grep('/^Set-Cookie:/i', $headers));
    }

    /** Links to the account's files carry the per-user prefix of the address the page was requested under. */
    public function testSkeletonPreservesPerUserUrlBaseAfterMappedRootSelection(): void
    {
        $account = $this->pmssMakeTempDir('pmss-filemanager-links-');
        $this->pmssWriteFile($account.'/sub/note.txt', 'text');
        [, $html] = $this->requestPage($account, 'p=sub', '', '', [], '/user-fixtur01/filemanager.php');
        $this->assertStringContainsString('href="https://localhost/user-fixtur01/sub/note.txt"', $html);
    }

    public function testSkeletonRemoteUrlAddressValidationRejectsNonPublicRanges(): void
    {
        $addresses = $this->runRemoteUrlProbe()['addresses'];
        $this->assertTrue($addresses['public-v4']);
        $this->assertTrue($addresses['public-v6']);
        foreach ($addresses as $name => $allowed) {
            if ($name === 'public-v4' || $name === 'public-v6') {
                continue;
            }
            $this->assertFalse($allowed, 'Expected non-public address to be rejected: '.$name);
        }
    }

    public function testSkeletonRemoteUrlTargetParsingFailsClosed(): void
    {
        $targets = $this->runRemoteUrlProbe()['targets'];
        $this->assertSame('8.8.8.8', $targets['public-v4']['host']);
        $this->assertSame(80, $targets['public-v4']['port']);
        $this->assertSame(443, $targets['public-v6']['port']);
        $this->assertSame(8443, $targets['custom-port']['port']);
        $this->assertSame('8.8.8.8', $targets['credentials']['host']);
        foreach (['private-v4', 'private-v6', 'wrong-scheme', 'backslash', 'invalid-host'] as $name) {
            $this->assertFalse($targets[$name], 'Expected unsafe URL to be rejected: '.$name);
        }
    }

    public function testSkeletonRemoteUrlDownloadRejectsLoopbackBeforeFetch(): void
    {
        $probe = $this->runRemoteUrlProbe();
        $this->assertFalse($probe['blocked-download']);
        $this->assertSame('Remote URL is not allowed', $probe['blocked-error']['message']);
    }

    /**
     * Run the real remote download loop with curl and DNS answered from a script: one scripted answer per hop.
     * Returns the download result, the error, and what each fetch was told (url, pinned address, redirect handling).
     */
    private function runRemoteDownloadProbe(string $url, array $dns, array $hops): array
    {
        $root = $this->pmssMakeTempDir('pmss-filemanager-hop-');
        // The script picks its two public addresses as whichever ones the file manager itself accepts, so the test names no particular range.
        $script = "define('FM_EMBED', true); \$_SERVER = ['USER' => ".var_export('../'.ltrim($root, '/'), true).", 'HTTP_HOST' => 'localhost',"
            ." 'PHP_SELF' => '/filemanager.php', 'SCRIPT_NAME' => '/filemanager.php', 'REQUEST_URI' => '/filemanager.php?p='];"
            .' $_GET = [\'p\' => \'\']; $_POST = $_FILES = $_REQUEST = []; ob_start(); require '.var_export($this->pmssRepoPath('etc/skel/www/filemanager.php'), true).'; ob_end_clean();'
            .' require '.var_export($this->pmssRepoPath('scripts/lib/testing/filesystem.php'), true).';'
            .' if (!function_exists("curl_init")) { eval("function curl_init() {}"); }'
            .' $public = []; foreach (range(2, 250) as $octet) { $candidate = $octet.".20.30.40"; if (fm_remote_url_address_is_public($candidate)) { $public[] = $candidate; } if (count($public) === 2) { break; } }'
            .' $swap = ["{p1}" => $public[0], "{p2}" => $public[1]];'
            .' $GLOBALS["dns"] = '.var_export($dns, true).'; $GLOBALS["hops"] = '.var_export($hops, true).'; $GLOBALS["fetches"] = [];'
            .' foreach (["dns", "hops"] as $key) { array_walk_recursive($GLOBALS[$key], function (&$value) use ($swap) { if (is_string($value)) { $value = strtr($value, $swap); } }); }'
            .' eval("namespace FmHopFixture; const CURLOPT_FILE = 10001, CURLOPT_FAILONERROR = 45, CURLOPT_FOLLOWLOCATION = 52, CURLOPT_PROTOCOLS = 181,'
            .' CURLOPT_PROXY = 10004, CURLOPT_RESOLVE = 10203, CURLPROTO_HTTP = 1, CURLPROTO_HTTPS = 2;'
            .' function dns_get_record(\$host) { \$ip = \$GLOBALS[\"dns\"][rtrim(\$host, \".\")] ?? null; return \$ip === null ? [] : [[\"ip\" => \$ip]]; }'
            .' function curl_init(\$url) { \$GLOBALS[\"fetches\"][] = [\"url\" => \$url]; return \$url; }'
            .' function curl_setopt_array(\$ch, \$o) { \$i = count(\$GLOBALS[\"fetches\"]) - 1; \$GLOBALS[\"fetches\"][\$i] += [\"resolve\" => \$o[CURLOPT_RESOLVE] ?? null,'
            .' \"follow\" => \$o[CURLOPT_FOLLOWLOCATION] ?? null, \"proxy\" => \$o[CURLOPT_PROXY] ?? null, \"protocols\" => \$o[CURLOPT_PROTOCOLS] ?? null]; return true; }'
            .' function curl_exec(\$ch) { return true; }'
            .' function curl_getinfo(\$ch) { return \$GLOBALS[\"hops\"][count(\$GLOBALS[\"fetches\"]) - 1]; }'
            .' function curl_close(\$ch) {}");'
            .' eval(pmssTestingFunctionExports(["fm_remote_url_target", "fm_remote_url_download"], "FmHopFixture"));'
            .' $temp = tempnam(sys_get_temp_dir(), "fm-hop-"); $info = new stdClass(); $err = false;'
            .' $ok = \FmHopFixture\fm_remote_url_download('.var_export($url, true).', $temp, $info, $err); @unlink($temp);'
            .' echo json_encode(["ok" => $ok, "error" => $err, "fetches" => $GLOBALS["fetches"], "public" => $public]);';
        $run = $this->pmssExecInlinePhp($script);
        $this->assertSame(0, $run['rc'], 'Filemanager hop probe failed: '.$run['output']);
        return $this->pmssDecodeJsonArray($run['output'], 'Filemanager hop probe did not return JSON: '.$run['output']);
    }

    /** A redirect is followed one validated hop at a time: each hop is resolved again, refused when it is not public, and fetched only at the address that was validated. */
    public function testSkeletonRemoteUrlDownloadPinsEachValidatedHop(): void
    {
        // {p1} and {p2} stand for two addresses the file manager accepts as public; the probe picks them.
        $dns = ['first.example' => '{p1}', 'second.example' => '{p2}', 'internal.example' => '10.0.0.5'];
        $redirect = static function (string $to, string $from = '{p1}'): array { return ['primary_ip' => $from, 'http_code' => 302, 'redirect_url' => $to]; };
        $done = ['primary_ip' => '{p2}', 'http_code' => 200, 'size_download' => 5, 'content_type' => 'text/plain'];

        foreach (['http://127.0.0.1/secret', 'http://internal.example/x', 'http://[::1]/x', 'http://localhost/x'] as $target) {
            $probe = $this->runRemoteDownloadProbe('http://first.example/a', $dns, [$redirect($target)]);
            $this->assertFalse($probe['ok'], 'a redirect to '.$target.' is not followed');
            $this->assertSame('Remote URL is not allowed', $probe['error']['message']);
            $this->assertSame(1, count($probe['fetches']), 'nothing is fetched from '.$target);
        }

        $probe = $this->runRemoteDownloadProbe('http://first.example/a', $dns, [$redirect('http://second.example/f'), $done]);
        $this->assertTrue($probe['ok']);
        $this->assertSame(['http://first.example/a', 'http://second.example/f'], array_column($probe['fetches'], 'url'));
        [$p1, $p2] = $probe['public'];
        $this->assertSame(['first.example:80:'.$p1, 'second.example:80:'.$p2], array_map(static function (array $fetch): string { return $fetch['resolve'][0]; }, $probe['fetches']));
        foreach ($probe['fetches'] as $fetch) {
            $this->assertFalse($fetch['follow'], 'curl never follows a redirect on its own');
            $this->assertSame('', $fetch['proxy']);
            $this->assertSame(3, $fetch['protocols'], 'only http and https may be spoken');
        }

        // The connection that was made must be to an address that was validated, not whatever the name answered later.
        $probe = $this->runRemoteDownloadProbe('http://first.example/a', $dns, [['primary_ip' => '10.0.0.5', 'http_code' => 200]]);
        $this->assertFalse($probe['ok']);
        $this->assertSame('Remote download failed', $probe['error']['message']);
    }
}
