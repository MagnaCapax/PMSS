<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Per-user nginx locations: proxied responses drop Service-Worker-Allowed, and WebDAV answers only clients, tabs and media. */
class nginxUserLocationHeadersTest extends TestCase
{
    /** The body of each location block in the per-user template, keyed by its location line. */
    private function locations(): array
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        preg_match_all('/^(location [^{\n]+)\{(.*?)^\}/ms', $template, $m, PREG_SET_ORDER);
        $blocks = [];
        foreach ($m as $block) {
            $blocks[trim($block[1])] = $block[2];
        }
        return $blocks;
    }

    public function testEveryProxiedLocationDropsServiceWorkerAllowed(): void
    {
        $proxied = 0;
        foreach ($this->locations() as $name => $body) {
            if (strpos($body, 'proxy_pass ') === false) {
                continue;
            }
            $proxied++;
            $this->assertStringContainsString('proxy_hide_header Service-Worker-Allowed;', $body, "$name must drop Service-Worker-Allowed");
        }
        $this->assertTrue($proxied >= 1, 'the template must still proxy to the account web server');
    }

    public function testQbittorrentDialogQueryDropRendersOnceInsideExistingPrivateLocation(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        foreach (['fixtur01', 'fixtur02'] as $user) {
            // Match the generator's substitutions; keep nested if braces inside the location.
            $rendered = strtr($template, ['##username' => $user, '##serverPort' => '15001']);
            $this->assertSame(1, preg_match('/^location \/user-'.$user.'\/ \{(.*?)^\}/ms', $rendered, $matches));
            $rule = 'if ($uri = /user-'.$user.'/qbittorrent/addtorrent.html) { set $args ""; }';
            $this->assertSame(1, substr_count($rendered, $rule));
            $this->assertSame(1, substr_count($matches[1], $rule));
            $this->assertSame(1, substr_count($rendered, 'set $args'));
            $this->assertSame(1, substr_count($rendered, '/qbittorrent/addtorrent.html'));
            // The dialog keeps the existing upstream, hop/auth headers and connection/rate limits.
            $this->assertStringContainsAllStrings([
                'proxy_pass http://127.0.0.1:15001/user-'.$user.'/;',
                'include /etc/nginx/proxy_params;',
                'proxy_set_header Upgrade $http_upgrade;',
                'limit_rate_after 1024m;',
                'limit_rate 102400k;',
                'limit_conn addr 16;',
            ], $matches[1]);
        }
    }

    public function testWebdavRefusesScriptAndFrameRequestsBeforeProxying(): void
    {
        $body = $this->locations()['location /webdav-##username/'] ?? '';
        $this->assertOrderedStrings([
            'if ($http_sec_fetch_dest !~ ^(|document|image|audio|video|track)$) {',
            'return 403;',
            'proxy_pass http://127.0.0.1:##serverPort/webdav-##username/;',
        ], $body, '', 'the WebDAV destination check must run before the proxy: ');
    }

    /** The shipped WebDAV rule lets clients (no header), browser tabs and embedded media through, and refuses script, frame and worker requests. */
    public function testWebdavDestinationRuleAllowsClientsTabsAndMediaOnly(): void
    {
        $body = $this->locations()['location /webdav-##username/'] ?? '';
        $this->assertSame(1, preg_match('/if \(\$http_sec_fetch_dest !~ (\^\([^)]*\)\$)\) \{\s*return 403;/', $body, $m), 'the destination check is in the WebDAV location');
        $rule = '/'.$m[1].'/';
        foreach (['', 'document', 'image', 'audio', 'video', 'track'] as $dest) {
            $this->assertSame(1, preg_match($rule, $dest), "Sec-Fetch-Dest '$dest' must pass");
        }
        foreach (['empty', 'iframe', 'frame', 'embed', 'object', 'script', 'worker', 'serviceworker', 'style', 'document2', 'Document'] as $dest) {
            $this->assertSame(0, preg_match($rule, $dest), "Sec-Fetch-Dest '$dest' must be refused");
        }
    }
}
