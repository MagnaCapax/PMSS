<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

class RutorrentRpcForwardTest extends TestCase
{
    public function testEverySenderRefusalPreservesBytesWithoutQueryingVersion(): void
    {
        $script = $this->forwardScript().\pmssTestingJsonReportSource(<<<'PHP'
$cases = [
    ['REQUEST_METHOD' => 'GET'], ['REQUEST_METHOD' => 'post'], ['REQUEST_METHOD' => null],
    ['REMOTE_USER' => 'another'], ['REMOTE_USER' => ''], ['REMOTE_USER' => null],
    ['CONTENT_TYPE' => 'text/xml; charset=utf-8'], ['CONTENT_TYPE' => 'application/xml'],
    ['CONTENT_TYPE' => 'text/xml '], ['CONTENT_TYPE' => 'TEXT/XML'], ['CONTENT_TYPE' => null],
    ['HTTP_ORIGIN' => ''], ['HTTP_ORIGIN' => 'https://example.invalid'],
    ['HTTP_SEC_FETCH_SITE' => 'none'], ['HTTP_SEC_FETCH_MODE' => ''],
    ['HTTP_SEC_FETCH_DEST' => 'empty'], ['HTTP_SEC_FETCH_USER' => '?1'],
    ['AUTH_TYPE' => null], ['AUTH_TYPE' => 'Digest'],
    ['HTTP_COOKIE' => 'other=1; pmss_panel_session='],
    // A request the panel session gate let through never qualifies, whatever else it carries.
    ['PMSS_PANEL_AUTH' => 'cookie'],
    // Authorization evidence the client chose is not the web server's record of a login.
    ['AUTH_TYPE' => null, 'PHP_AUTH_USER' => $owner, 'PHP_AUTH_PW' => 'test-only'],
    ['AUTH_TYPE' => null, 'HTTP_AUTHORIZATION' => 'Basic '.base64_encode($owner.':test-only')],
];
$rows = [];
foreach ($cases as $change) {
    $_SERVER = array_replace($base, $change);
    $versions = 0;
    $queries = 0;
    $rows[] = [pmssRutorrentRpcForward($body), $versions + $queries];
}
$_SERVER = $base;
$_COOKIE = ['pmss_panel_session' => ''];
$versions = 0;
$queries = 0;
$rows[] = [pmssRutorrentRpcForward($body), $versions + $queries];
PHP, '[$body, $rows]', '');
        list($body, $rows) = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(24, count($rows));
        foreach ($rows as $row) $this->assertSame([[$body, false], 0], $row);
    }

    public function testModernBuildsPromoteOwnerBasicClientsAndOldBuildsPreserveBytes(): void
    {
        $script = $this->forwardScript().\pmssTestingJsonReportSource(<<<'PHP'
foreach ([0x908, 0xfff, 0x1000, 0x1019, 0x101a] as $version) {
    foreach ([['AUTH_TYPE' => 'Basic'], ['AUTH_TYPE' => 'basic']] as $auth) {
        $_SERVER = array_merge($base, $auth);
        $rows[] = [$version, pmssRutorrentRpcForward($body)];
    }
}
PHP, '[$body, $rows]');
        list($body, $rows) = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(10, count($rows));
        foreach ($rows as [$version, $sent]) {
            $this->assertSame($version >= 0x1000, $sent[1]);
            if ($version < 0x1000) $this->assertSame($body, $sent[0]);
            else $this->assertStringContainsString('<methodName>system.hostname</methodName>', $sent[0]);
        }
    }

    /** An account whose panel was never opened has no cached version; the daemon's own answer decides, and doubt keeps the legacy bytes. */
    public function testColdOrStaleVersionCacheAsksTheDaemonOnceThroughAnUntrustedGetter(): void
    {
        $script = $this->forwardScript().\pmssTestingJsonReportSource(<<<'PHP'
// [cached version, the daemon's answer]: cold cache, stale older cache, and every answer that is not a plain x.y.z.
foreach ([['cold', '0.16.25'], ['cold', '0.16.26'], ['cold', '1.0.0'], [0x908, '0.16.25'], ['cold', '0.9.8'],
    ['cold', '0.16.256'], ['cold', '0.16'], ['cold', '0.16.25 '], ['cold', 'v0.16.25'], ['cold', ''], ['cold', null],
    [0x908, '0.9.8'], [0x1019, '0.9.8']] as [$cached, $answer]) {
    $version = $cached;
    $daemon = $answer;
    $queries = 0;
    $queryTrust = [];
    $sent = pmssRutorrentRpcForward($body);
    $rows[] = [$cached, $answer, $sent[1], $queries, $queryTrust];
}
PHP);
        $rows = $this->pmssRunInlinePhpJson($script);
        $expected = [
            ['cold', '0.16.25', true, 1, [false]], ['cold', '0.16.26', true, 1, [false]], ['cold', '1.0.0', true, 1, [false]],
            [0x908, '0.16.25', true, 1, [false]], ['cold', '0.9.8', false, 1, [false]],
            ['cold', '0.16.256', false, 1, [false]], ['cold', '0.16', false, 1, [false]], ['cold', '0.16.25 ', false, 1, [false]],
            ['cold', 'v0.16.25', false, 1, [false]], ['cold', '', false, 1, [false]], ['cold', null, false, 1, [false]],
            [0x908, '0.9.8', false, 1, [false]],
            // A cached modern version needs no question at all.
            [0x1019, '0.9.8', true, 0, []],
        ];
        $this->assertSame($expected, $rows);
    }

    public function testClientChosenAuthorizationAndVersionFailuresRemainUntrusted(): void
    {
        $script = $this->forwardScript().\pmssTestingJsonReportSource(<<<'PHP'
foreach (['Bearer test', 'Basic !!!', 'Basic '.base64_encode('another:test'),
    'Basic '.base64_encode($owner), '', 'Basic '.base64_encode($owner.':test-only')] as $auth) {
    $_SERVER = array_replace($base, ['AUTH_TYPE' => null, 'HTTP_AUTHORIZATION' => $auth, 'PHP_AUTH_USER' => $owner, 'PHP_AUTH_PW' => 'x']);
    $rows[] = pmssRutorrentRpcForward($body);
}
$_SERVER = $base;
$version = null;
$rows[] = pmssRutorrentRpcForward($body);
PHP, '[$body, $rows]');
        list($body, $rows) = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(7, count($rows));
        foreach ($rows as $row) $this->assertSame([$body, false], $row);
    }

    public function testPartialHelperDeliveryKeepsLegacySend(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-rpc-helper-');
        $path = $this->pmssWriteRelativeFile($directory, 'pmssRpcForward.php',
            $this->pmssReadRepoFile('etc/skel/www/rutorrent/php/pmssRpcForward.php'));
        $script = $this->forwardScript($path).'echo json_encode([$body, pmssRutorrentRpcForward($body)]);';
        list($body, $sent) = $this->pmssRunInlinePhpJson($script);
        $this->assertSame([$body, false], $sent);
    }

    public function testRejectedBodiesAndLegacyLoadsKeepOriginalBytes(): void
    {
        $script = $this->forwardScript().\pmssTestingJsonReportSource(<<<'PHP'
$load = '<methodCall><methodName>load.raw_start</methodName><params><param><value><string/></value></param>'
    .'<param><value><base64>ZDpl</base64></value></param><param><value> d.custom1.set=TV Shows</value></param></params></methodCall>';
foreach ([$body, str_replace('system.hostname', 'execute', $body),
    str_replace('system.hostname', 'import', $body), str_replace('system.hostname', 'd.erase', $body),
    '<methodCall>', $load, str_replace(' d.custom1.set', 'd.custom1.set', $load)] as $input) {
    foreach ([0x908, 0xfff] as $version) $rows[] = [$input, pmssRutorrentRpcForward($input)];
}
$version = 0x1019;
$mixed = '<methodCall><methodName>system.multicall</methodName><params><param><value><array><data>';
foreach (['system.hostname', 'execute'] as $method) {
    $mixed .= '<value><struct><member><name>methodName</name><value>'.$method.'</value></member>'
        .'<member><name>params</name><value><array><data/></array></value></member></struct></value>';
}
$mixed .= '</data></array></value></param></params></methodCall>';
foreach ([str_replace('system.hostname', 'execute', $body),
    str_replace('system.hostname', 'import', $body), '<methodCall>', $load,
    str_replace(' d.custom1.set=TV Shows', 'd.custom1.set=$execute=id', $load), $mixed] as $input) {
    $rows[] = [$input, pmssRutorrentRpcForward($input)];
}
PHP);
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(20, count($rows));
        foreach ($rows as [$input, $sent]) $this->assertSame([$input, false], $sent);
    }

    /** Isolate the real forwarder from ruTorrent sockets and cached version state. */
    private function forwardScript(?string $path = null): string
    {
        $path = $path ?? $this->pmssRepoPath('etc/skel/www/rutorrent/php/pmssRpcForward.php');
        return 'require '.var_export($path, true).';'.<<<'PHP'
class rTorrentSettings {
    public static function get() {
        ++$GLOBALS['versions'];
        if ($GLOBALS['version'] === null) throw new RuntimeException('No version');
        // A cold cache is the real shape: an object whose iVersion is still null.
        return (object) ['iVersion' => $GLOBALS['version'] === 'cold' ? null : $GLOBALS['version']];
    }
}
class rXMLRPCCommand {
    public $name;
    public function __construct($name) { $this->name = $name; }
}
class rXMLRPCRequest {
    public $val = [];
    private $name;
    public function __construct($command = null) { $this->name = $command ? $command->name : null; }
    /** The daemon's answer to system.client_version; $daemon null is an unreachable or faulting daemon. */
    public function success($trusted) {
        ++$GLOBALS['queries'];
        $GLOBALS['queryTrust'][] = $trusted;
        if ($this->name !== 'system.client_version' || $GLOBALS['daemon'] === null) return false;
        $this->val = [$GLOBALS['daemon']];
        return true;
    }
    public static function send($body, $trusted) { return [$body, $trusted]; }
}
$owner = posix_getpwuid(posix_geteuid())['name'];
$base = ['REQUEST_METHOD' => 'POST', 'REMOTE_USER' => $owner, 'AUTH_TYPE' => 'Basic', 'CONTENT_TYPE' => 'text/xml'];
$_SERVER = $base;
$_COOKIE = [];
$version = 0x1019;
$versions = 0;
$daemon = null;
$queries = 0;
$queryTrust = [];
$body = " \n<methodCall><methodName>system.hostname</methodName><params/></methodCall>\n";
PHP;
    }
}
