<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/HermesHandoffRenderTrait.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesRuntime.php';
require_once dirname(__DIR__, 2).'/lighttpd/pikkumiesUi.php';
require_once dirname(__DIR__, 2).'/nginxConfig/templates.php';
require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';

/** Panel prefix and authentication contracts; fixtures run only on the testing VM. */
final class HermesPanelRouteTest extends TestCase
{
    use HermesHandoffRenderTrait;

    public function testOnlyAnAccountOnTheExistingServerOriginCanBeConfigured(): void
    {
        $this->assertSame('https://node.example.com/user-qafix01/hermes/', \pmssHermesPanelUrl('qafix01', 'node.example.com'));
        foreach ([['../qafix01', 'node.example.com'], ['qafix01', ''], ['qafix01', 'localhost'], ['qafix01', '127.0.0.1'],
            ['qafix01', 'a@node.example.com'], ['qafix01', 'node.example.com:846'], ['qafix01', "node.example.com\r\n"],
            ['qafix01', 'node..example.com'], ['qafix01', '-node.example.com']] as $case) {
            $this->assertThrowsRuntime(static function () use ($case): void {
                \pmssHermesPanelUrl($case[0], $case[1]);
            }, 'valid panel hostname');
        }
    }

    public function testRelayLeavesThePanelPrefixToLighttpdSoItIsNeverDoubled(): void
    {
        require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesRelay.php';
        $p = '/user-qafix01/hermes';
        $head = "HTTP/1.1 302 Found\r\nLocation: /user-qafix01/hermes/login?next=%2F\r\n"
            ."Set-Cookie: __Secure-hermes_session_at=abc; Path=/user-qafix01/hermes; HttpOnly; Secure; SameSite=Strict\r\n"
            ."Set-Cookie: other=1; Path=/user-qafix01/hermes/api\r\nContent-Type: text/html";
        $this->assertSame("HTTP/1.1 302 Found\r\nLocation: /login?next=%2F\r\n"
            ."Set-Cookie: __Secure-hermes_session_at=abc; Path=/; HttpOnly; Secure; SameSite=Strict\r\n"
            ."Set-Cookie: other=1; Path=/api\r\nContent-Type: text/html", \pmssHermesRelayUnprefixHead($head, $p));
        $this->assertSame("Location: /\r\n", \pmssHermesRelayUnprefixHead("Location: https://node.example.com/user-qafix01/hermes\r\n", $p));
        // Another account's mount, a longer name sharing the prefix, a foreign site and the Pikkumies relay stay as they are.
        foreach (["Location: /user-qafix02/hermes/x", "Location: /user-qafix01/hermesx/", "Location: https://evil.example/",
            "Set-Cookie: a=1; Path=/user-qafix01/hermes2", "X-Note: Path=/user-qafix01/hermes"] as $keep) {
            $this->assertSame($keep, \pmssHermesRelayUnprefixHead($keep, $p));
        }
        $this->assertSame($head, \pmssHermesRelayUnprefixHead($head, ''));
    }

    public function testLighttpdKeepsThePanelZoneAndStripsOnlyTheHermesPrefix(): void
    {
        $route = \pmssLighttpdHermesUiBlock('qafix01', 24000);
        $this->assertStringContainsAllStrings(['^/user-qafix01/hermes/', '"Authorization" => ""',
            '"X-Forwarded-Prefix" => "/user-qafix01/hermes"', '"/user-qafix01/hermes/" => "/"',
            '/home/qafix01/.hermes/pmss-dashboard.sock', '"upgrade" => "enable"'], $route);
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $this->assertTrue(strpos($template, '"mod_auth",') < strpos($template, '"mod_setenv",'));
        $this->assertStringContainsString('"/user-##username/" =>', $template);
        foreach ([['../qafix01', 24000], ['qafix01', 443], ['qafix01', 65536]] as $case)
            $this->assertSame('', \pmssLighttpdHermesUiBlock($case[0], $case[1]));
    }

    /** The route is rendered from the reserved port alone: an account with no installed Hermes already gets it, one without a reservation does not. */
    public function testRouteIsRenderedFromTheReservedPortBeforeAnyInstall(): void
    {
        $script = 'namespace HermesRouteFixture; define("PMSS_TEST_MODE", true); '
            .'function pmssReadRegularFileNetworkPort($path) { return $path === "/etc/seedbox/runtime/ports/media-stack-hermes-fixtur01" ? 24000 : null; } '
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/configRender.php', 'HermesRouteFixture')
            .'$template = \\file_get_contents('.var_export($this->pmssRepoPath('etc/seedbox/config/template.lighttpd'), true).'); '
            .'echo json_encode(array_map(static function ($user) use ($template) { return strpos(pmssLighttpdRenderUserConfig($template, $user, 31234, 0, 0, ["maxProcs" => 2, "children" => 6]), "^/user-".$user."/hermes/") !== false; }, ["fixtur01", "fixtur02"]));';
        $this->assertSame([true, false], $this->pmssRunInlinePhpJson($script));
    }

    public function testNginxCorrectsLighttpdResponseMappingWithoutRewritingUpstreamCode(): void
    {
        $template = str_replace(['##username', '##serverPort', '##PMSS_HERMES_RELAY_HEADERS##'],
            ['qafix01', '12345', \pmssPikkumiesUiRelayHeaders()],
            $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user'));
        $this->assertStringContainsAllStrings(['location ^~ /user-qafix01/hermes/',
            'proxy_pass http://127.0.0.1:12345/user-qafix01/hermes/;',
            'proxy_set_header X-Forwarded-For $remote_addr;', 'proxy_set_header X-Forwarded-Proto https;',
            'proxy_set_header Authorization $http_authorization;', 'access_log off;',
            'if ($http_origin = "https://$host")', '(?s)^GET:/user-qafix01/hermes/api/.*:(cross-site|same-site)$',
            'if ($pmss_hermes_request = "GET::")', 'limit_conn addr 32;',
            'if ($uri = /user-qafix01/hermes/api/cron/fire) { return 404; }'], $template);
        $start = strpos($template, 'location ^~ /user-qafix01/hermes/');
        $template = substr($template, $start, strpos($template, "\n}\n", $start) - $start);
        preg_match('/proxy_redirect ~([^ ]+) ([^;]+);/', $template, $redirect);
        preg_match('/proxy_cookie_path ~([^ ]+) ([^;]+);/', $template, $cookie);
        // lighttpd 1.4.69 mod_proxy.c reverses its mapping on already-prefixed Location and Path values.
        foreach (['/', '/login?next=%2Fuser-qafix01%2Fhermes%2F', '/sessions/1', '/assets/main.js', ''] as $suffix) {
            $double = '/user-qafix01/hermes/user-qafix01/hermes'.$suffix;
            $this->assertSame('/user-qafix01/hermes'.$suffix, preg_replace('#'.$redirect[1].'#', $redirect[2], $double));
            $this->assertSame('/user-qafix01/hermes'.$suffix, preg_replace('#'.$redirect[1].'#', $redirect[2], 'https://node.example.com'.$double));
            $this->assertSame('/user-qafix01/hermes'.$suffix, preg_replace('#'.$cookie[1].'#', $cookie[2], $double));
        }
    }

    public function testPublicRoutesCannotReplaceThePanelBasicRealmAndPortCIsRetired(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        foreach (['public-', '~'] as $prefix) {
            $this->assertSame(1, preg_match('~location /'.preg_quote($prefix, '~').'##username/ \{\s*(?:#[^\n]*\n\s*)?proxy_hide_header WWW-Authenticate;~', $template));
        }
        // The legacy Deluge path also reaches lighttpd outside auth.require.
        $this->assertSame(1, preg_match('~location /deluge-##username/ \{[^}]*proxy_hide_header WWW-Authenticate;~', $template));
        $this->assertStringContainsString('proxy_hide_header WWW-Authenticate;', \pmssNginxUserSubdomainTemplates()['public']);
    }

    /** The handoff page serves origin-based URLs, takes the one-time token only from the URL fragment and is delivered to existing accounts. */
    public function testHandoffUsesOriginBasedUrlsAndOnlyASingleUseFragment(): void
    {
        $page = $this->pmssRenderHermesHandoff('fixtur01');
        $this->assertSame([200, '/user-fixtur01/hermes/'], [$page['status'], $page['base']], $page['body']);

        // Nothing leaves the page by referrer, and the one script it runs is the one its policy allows by hash.
        $this->assertSame([], array_diff(['Referrer-Policy: no-referrer', 'Cache-Control: no-store'], $page['headers']));
        $policy = array_values(array_filter($page['headers'], static function (string $header): bool { return strpos($header, 'Content-Security-Policy:') === 0; }));
        $this->assertSame(1, count($policy));
        $this->assertStringContainsString("script-src 'sha256-".base64_encode(hash('sha256', $page['script'], true))."'", $policy[0]);
        $this->assertStringContainsString("default-src 'none'", $policy[0]);

        // The token is read from the fragment only, removed from the address bar, and sent to the account's own origin.
        foreach (['new URL(base, location.origin)', "new URL(base + 'login', location.origin)", "new URL(base + '__pmss-session', location.origin)",
            "history.replaceState(null, '', location.pathname)", '/^#token=([0-9a-f]{64})$/', "credentials:'same-origin'"] as $needle) {
            $this->assertStringContainsString($needle, $page['script']);
        }
        foreach (['?token=', 'location.href'] as $forbidden) {
            $this->assertFalse(strpos($page['script'], $forbidden) !== false, $forbidden);
        }
        // A name that is not a panel account name gets no page at all.
        $refused = $this->pmssRenderHermesHandoff('Not An Account');
        $this->assertSame([403, ''], [$refused['status'], $refused['body']]);

        // An update delivers the page to an account that already exists.
        $home = $this->pmssMakeTempDir('pmss-hermes-handoff-home-');
        $skeleton = $this->pmssMakeTempDir('pmss-hermes-handoff-skel-');
        $this->pmssWriteFile($skeleton.'/www/hermesLogin.php', $this->pmssReadRepoFile('etc/skel/www/hermesLogin.php'));
        $this->pmssEnsureDir($home.'/fixtur01');
        $this->pmssRunInlinePhp('require '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).'; require '.var_export($this->pmssRepoPath('scripts/lib/update/users.php'), true)
            .'; pmssUserApplySkeletonFiles(["user" => "fixtur01", "home" => getenv("PMSS_HOME_DIR")."/fixtur01"]);', ['PMSS_HOME_DIR' => $home, 'PMSS_SKEL_DIR' => $skeleton], '2>&1');
        $this->assertSame($this->pmssReadRepoFile('etc/skel/www/hermesLogin.php'), $this->pmssReadFileOrEmpty($home.'/fixtur01/www/hermesLogin.php'));
    }

    public function testSessionCookieMustMatchTheNativePanelPrefixAndSecurityAttributes(): void
    {
        $prefix = '/user-qafix01/hermes';
        $cookie = '__Secure-hermes_session_at=token; Path='.$prefix.'; Secure; HttpOnly; SameSite=lax';
        $response = "HTTP/1.1 200 OK\r\nSet-Cookie: ".$cookie."\r\n\r\n";
        $this->assertSame([$cookie], \pmssHermesRelayLoginCookies($response, $prefix));
        foreach ([str_replace('200 OK', '401 No', $response), str_replace('__Secure-', '__Host-', $response),
            str_replace('Path='.$prefix, 'Path=/', $response), str_replace('; Secure', '', $response),
            str_replace('; HttpOnly', '', $response)] as $bad)
            $this->assertSame(null, \pmssHermesRelayLoginCookies($bad, $prefix));
    }
}
