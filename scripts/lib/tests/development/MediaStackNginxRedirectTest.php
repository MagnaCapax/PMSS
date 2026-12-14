<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackNginxRedirectTest extends TestCase
{
    private const PUBLIC_SESSION_COOKIE_APPS = [
        'sabnzbd',
        'lidarr',
        'radarr',
        'prowlarr',
        'readarr',
        'sonarr',
        'jellyfin',
        'komga',
        'autobrr',
        'whisparr',
    ];

    private function proxyBlock(string $prefix = 'public-'): string
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        $matches = array();
        preg_match('/location \/'.preg_quote($prefix, '/').'##username\/ \{.*?\n\}/s', $template, $matches);
        $this->assertTrue(isset($matches[0]), 'Expected /'.rtrim($prefix, '-').' nginx location block');

        return $matches[0];
    }

    public function testPublicProxyBlockDoesNotCarryAppSpecificRedirectRules(): void
    {
        $block = $this->proxyBlock();

        foreach (self::PUBLIC_SESSION_COOKIE_APPS as $app) {
            $this->assertStringNotContainsString(
                'proxy_redirect ~^(https?://[^/]+)?/'.$app.'(/.*)?$', $block,
                'Nginx public block must stay app-agnostic for '.$app.' redirects'
            );
        }
    }

    public function testPublicProxyBlockRewritesPublicSessionCookiePaths(): void
    {
        $block = $this->proxyBlock();

        foreach (self::PUBLIC_SESSION_COOKIE_APPS as $app) {
            $this->assertStringContainsString(
                'proxy_cookie_path /'.$app.' /public-##username/'.$app.';', $block,
                'Nginx public block must restore cookie scope for '.$app
            );
        }
    }

    public function testTildeProxyBlockRewritesPublicSessionCookiePaths(): void
    {
        $block = $this->proxyBlock('~');

        foreach (self::PUBLIC_SESSION_COOKIE_APPS as $app) {
            $this->assertStringContainsString(
                'proxy_cookie_path /'.$app.' /~##username/'.$app.';',
                $block
            );
        }
    }

    /** #682: both blocks carry the same three rules, own-host lines first, and no any-host match. */
    public function testBothProxyBlocksRewriteOnlyOwnHostAndPathRedirects(): void
    {
        $rules = [];
        foreach (['public-' => '/public-##username/', '~' => '/~##username/'] as $prefix => $target) {
            preg_match_all('/^\s*proxy_redirect .*$/m', $this->proxyBlock($prefix), $lines);
            $rules[] = str_replace($target, '<P>', implode("\n", array_map('trim', $lines[0])));
        }
        $this->assertSame("proxy_redirect http://\$host/ <P>;\nproxy_redirect https://\$host/ <P>;\n"
            .'proxy_redirect ~^/(?!(?:public-##username|~##username)/)(.+)$ <P>$1;', $rules[0]);
        $this->assertSame($rules[0], $rules[1], 'The /~ alias must stay a faithful copy (ADR 0038)');
    }

    /** #682: run both rendered blocks in a fixture nginx and check the Location each upstream redirect becomes. */
    public function testRenderedBlocksPassForeignRedirectsAndPrefixOwnOnes(): void
    {
        $nginx = $this->pmssFindNginx();
        $curl = trim((string) shell_exec('command -v curl'));
        if ($nginx === '' || $curl === '') {
            throw new SkipTest('Needs nginx and curl on the testing machine (nginx='.($nginx ?: 'missing').', curl='.($curl ?: 'missing').')');
        }
        $dir = $this->pmssMakeTempDir('pmss-682-redirect-', 0700);
        $rendered = strtr($this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user'), ['##username' => 'fixtur01', '##serverPort' => '1']);
        preg_match_all('/^location \/(?:public-|~)fixtur01\/ \{.*?^\}/ms', $rendered, $blocks);
        $this->assertSame(2, count($blocks[0]));
        // The real proxy_params (Host $host); proxy_bind is a TCP source address, not usable on a unix upstream.
        $params = preg_replace('/^proxy_bind .*$/m', '', $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-proxy_params'));
        $locations = strtr(implode("\n", $blocks[0]), [
            'proxy_pass http://127.0.0.1:1/;' => 'proxy_pass http://unix:'.$dir.'/up.sock:/;',
            'include /etc/nginx/proxy_params;' => $params,
        ]);
        $upstream = 'server { listen unix:'.$dir.'/up.sock; absolute_redirect off;'
            .' location = /ext { return 302 "https://indexer.example/api?t=get&id=7"; }'
            .' location = /own-https { return 302 https://$host/prowlarr/login; }'
            .' location = /own-http { return 302 http://$host/sonarr/; }'
            .' location = /path { return 302 /radarr/; }'
            .' location = /installer { return 302 /public-fixtur01/autobrr/; }'
            .' location = /tilde { return 302 /~fixtur01/x; } }';
        $temps = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $temp) {
            $temps .= $temp.'_temp_path '.$dir.'/'.$temp.";\n";
        }
        $conf = $this->pmssWriteFile($dir.'/nginx.conf', "daemon off; master_process off;\npid $dir/nginx.pid;\nlock_file $dir/nginx.lock;\n"
            ."error_log stderr;\nevents {}\nhttp { access_log off; limit_conn_zone \$binary_remote_addr zone=addr:1m;\n$temps"
            .'server { listen unix:'.$dir."/front.sock default_server; server_name _;\n$locations\n}\n$upstream\n}\n");
        $test = $this->pmssExecShellCommand(escapeshellarg($nginx).' -t -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($conf));
        $this->assertSame(0, $test['rc'], 'nginx -t on the rendered blocks: '.$test['output']);
        $process = proc_open('exec '.escapeshellarg($nginx).' -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($conf),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/stdout.log', 'w'], 2 => ['file', $dir.'/stderr.log', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'Could not start fixture nginx');
        try {
            for ($i = 0; $i < 50 && !file_exists($dir.'/front.sock'); $i++) {
                usleep(100000);
            }
            foreach (['/public-fixtur01', '/~fixtur01'] as $p) {
                // nginx makes a rewritten Location absolute on the request's own scheme and host
                // (absolute_redirect defaults on, as in production); untouched ones keep their form.
                $own = 'http://localhost'.$p;
                foreach ([
                    ['/ext', 'localhost', 'https://indexer.example/api?t=get&id=7'],
                    ['/own-https', 'localhost', $own.'/prowlarr/login'],
                    ['/own-https', 'Seedbox.Example:8443', 'http://seedbox.example'.$p.'/prowlarr/login'],
                    ['/own-http', 'localhost', $own.'/sonarr/'],
                    ['/path', 'localhost', $own.'/radarr/'],
                    ['/installer', 'localhost', '/public-fixtur01/autobrr/'],
                    ['/tilde', 'localhost', '/~fixtur01/x'],
                ] as [$uri, $host, $expected]) {
                    $result = $this->pmssExecShellCommand(escapeshellarg($curl).' -q --noproxy "*" --max-time 3 -sS -o /dev/null -D - --unix-socket '
                        .escapeshellarg($dir.'/front.sock').' -H '.escapeshellarg('Host: '.$host).' '.escapeshellarg('http://localhost'.$p.$uri));
                    $this->assertSame(1, preg_match('/^Location: (\S+)\r?$/mi', $result['output'], $m), $p.$uri.': '.$result['output']
                        .substr((string) @file_get_contents($dir.'/stderr.log'), -600));
                    $this->assertSame($expected, $m[1], $p.$uri.' with Host '.$host.' gave '.$m[1]);
                }
            }
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testProxyParamsForwardOriginalScheme(): void
    {
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/template.nginx-proxy_params', 'proxy_set_header X-Forwarded-Proto $scheme;');
    }
}
