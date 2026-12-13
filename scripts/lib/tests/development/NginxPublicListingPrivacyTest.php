<?php
/** Verify public-vhost listing labels without changing upstream paths or unrelated content. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/nginxConfig/templates.php';

class NginxPublicListingPrivacyTest extends TestCase
{
    /** Both listeners retain the confinement prefix and remove both listing-label occurrences. */
    public function testBothPublicLocationsKeepTheirUpstreamBoundary(): void
    {
        $template = \pmssNginxUserSubdomainTemplates()['public'];
        foreach ([
            'proxy_pass http://127.0.0.1:##port##/public-##user##/;',
            'proxy_set_header Accept-Encoding "";',
            "sub_filter 'Index of /public-##user##/' 'Index of /';",
            'sub_filter_once off;',
        ] as $directive) {
            $this->assertSame(2, substr_count($template, $directive), $directive);
        }
        $this->assertStringNotContainsString('sub_filter_types', $template, 'Keep nginx default text/html scope');
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:##port##/webdav-##user##/;', $template);
    }

    /** Run the rendered HTTP and HTTPS location bodies over private sockets on the testing machine. */
    public function testNginxFiltersRootAndNestedListingsButPreservesOtherContent(): void
    {
        $nginx = trim((string) shell_exec('command -v nginx'));
        $curl = trim((string) shell_exec('command -v curl'));
        if ($nginx === '' || $curl === '') {
            throw new SkipTest('Needs nginx with http_sub_module and curl on the testing machine');
        }
        $dir = $this->pmssMakeTempDir('pmss-public-listing-', 0700);
        // UNIX sockets avoid host ports; only TLS transport and external includes are replaced.
        $template = \pmssNginxUserSubdomainTemplates()['public'];
        $servers = strtr($template, [
            'listen 80;' => 'listen unix:'.$dir.'/http.sock;',
            'listen 443 ssl;' => 'listen unix:'.$dir.'/https.sock;',
            'http://127.0.0.1:##port##' => 'http://unix:'.$dir.'/upstream.sock:',
            '##user##' => 'fixtur01', '##host##' => 'localhost', '##ssl_block##' => '',
            'include /etc/nginx/proxy_params;' => 'proxy_set_header Host $host;',
            'include /etc/nginx/webdav_proxy_params;' => 'proxy_set_header Host $host;',
            'root /var/www/acme-challenge;' => 'root '.$dir.';',
            'access_log /var/log/nginx/access.log' => 'access_log '.$dir.'/access.log',
        ]);
        $listing = '<title>Index of $uri</title><h2>Index of $uri</h2>'
            .'<a href="file.txt">/public-fixtur01/file.txt</a><code>$uri</code><p>$http_accept_encoding</p>';
        $custom = '<p>/public-fixtur01/ Index of /public-fixtur99/</p>';
        $upstream = 'server { listen unix:'.$dir.'/upstream.sock;'
            .' location / { default_type text/html; return 200 \''.$listing.'\'; }'
            .' location = /public-fixtur01/plain { default_type text/plain; return 200 \'Index of /public-fixtur01/\'; }'
            .' location = /public-fixtur01/custom.html { default_type text/html; return 200 \''.$custom.'\'; } }';
        // Keep daemon logs, pid and temporary request/response files in the private fixture.
        $temps = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $temp) {
            $temps .= $temp.'_temp_path '.$dir.'/'.$temp.";\n";
        }
        // Production assembles these servers under the main config, whose http
        // block defines the pmss_* log formats (template.nginx-conf); the
        // fixture must define them the same way or a server-level access_log
        // format reference cannot resolve.
        $mainConf = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-conf');
        $this->assertTrue(preg_match_all('/log_format [^;]+;/s', $mainConf, $formatMatches) > 0);
        $formats = implode("\n", $formatMatches[0])."\n";
        $config = "daemon off; master_process off;\npid ".$dir."/nginx.pid;\nlock_file ".$dir."/nginx.lock;\nerror_log stderr;\nevents {}\n"
            ."http { access_log off; limit_conn_zone \$binary_remote_addr zone=addr:1m;\n"
            .$formats.$temps.$servers.$upstream."\n}\n";
        $path = $this->pmssWriteFile($dir.'/nginx.conf', $config);
        $process = proc_open('exec '.escapeshellarg($nginx).' -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($path),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/stdout.log', 'w'], 2 => ['file', $dir.'/stderr.log', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'Could not start fixture nginx');
        try {
            $this->waitForSocket($dir.'/http.sock', $dir);
            foreach (['http', 'https'] as $listener) {
                foreach (['/', '/folder/', '/folder/deep/', '/user-fixtur01/', '/__pmss-ui-c-agentboard/'] as $uri) {
                    $body = $this->request($curl, $dir.'/'.$listener.'.sock', $uri);
                    $this->assertStringContainsAndOmitsStrings(['<title>Index of '.$uri.'</title>', '<h2>Index of '.$uri.'</h2>'],
                        ['Index of /public-fixtur01/'], $body);
                    $this->assertStringContainsAllStrings(['<a href="file.txt">/public-fixtur01/file.txt</a>',
                        '<code>/public-fixtur01'.$uri.'</code>', '<p></p>' => 'Upstream Accept-Encoding must be empty'], $body);
                }
                $this->assertSame('Index of /public-fixtur01/', $this->request($curl, $dir.'/'.$listener.'.sock', '/plain'));
                $this->assertSame($custom, $this->request($curl, $dir.'/'.$listener.'.sock', '/custom.html'));
            }
        } finally {
            // Stop only the foreground child acquired above, before removing fixture files.
            proc_terminate($process);
            proc_close($process);
        }
    }

    /** Bound startup and include only this fixture's diagnostic on failure. */
    private function waitForSocket(string $socket, string $dir): void
    {
        for ($i = 0; $i < 50; $i++) {
            $connection = @stream_socket_client('unix://'.$socket, $errno, $error, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                return;
            }
            usleep(100000);
        }
        $this->fail('Fixture nginx did not listen: '.substr((string) @file_get_contents($dir.'/stderr.log'), -1200));
    }

    /** Advertise compression to prove the proxy clears it, without inherited proxy settings or curl config. */
    private function request(string $curl, string $socket, string $uri): string
    {
        $command = escapeshellarg($curl).' -q --noproxy "*" --max-time 3 -fsS --unix-socket '.escapeshellarg($socket)
            .' -H '.escapeshellarg('Accept-Encoding: gzip').' '.escapeshellarg('http://localhost'.$uri);
        $result = $this->pmssExecShellCommand($command);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $result['output'];
    }
}
