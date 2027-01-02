<?php
/** Render and query private HTTP and TLS nginx listeners for account document transport checks. */
namespace PMSS\Tests;

trait NginxAccountDocumentOriginFixture
{
    /** A complete nginx.conf around the rendered per-user config, runnable without root. */
    private function nginxConfig(string $dir, int $listen, string $userConfig, int $tlsPort = 0): string
    {
        $proxyParams = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-proxy_params');
        $webdavParams = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-webdav_proxy_params');
        $userConfig = str_replace(['include /etc/nginx/proxy_params;', 'include /etc/nginx/webdav_proxy_params;'], [$proxyParams, $webdavParams], $userConfig);
        // A real error page makes POST/PROPFIND exercise the static handler unless the method guard answers first.
        $this->pmssWriteFile($dir.'/www/error-401.html', $this->pmssReadRepoFile('var/www/error-401.html'));
        $userConfig = str_replace('root /var/www;', 'root '.$dir.'/www;', $userConfig);
        $tls = $tlsPort === 0 ? '' : $this->tlsListener($dir, $tlsPort);
        $temps = $this->pmssNginxFixtureTempPaths($dir);

        // nginx reports a Unix-socket peer as "unix:", exercising the outside branch without a public bind.
        return "daemon off;\nmaster_process off;\npid {$dir}/nginx.pid;\nerror_log {$dir}/error.log;\nevents {}\n"
            ."http {\naccess_log off;\n{$temps}limit_conn_zone \$binary_remote_addr zone=addr:1m;\n"
            ."server {\nlisten 127.0.0.1:{$listen};\nlisten unix:{$dir}/outside.sock;\n{$tls}server_name localhost;\nroot {$dir}/www;\n{$userConfig}\n}\n}\n";
    }

    /** Self-signed certificate confined to this fixture; no host certificate or public listener. */
    private function tlsListener(string $dir, int $port): string
    {
        $openssl = trim((string) shell_exec('command -v openssl'));
        if ($openssl === '') throw new SkipTest('openssl binary unavailable for temporary certificate');
        $result = $this->pmssExecShellCommand(escapeshellarg($openssl).' req -x509 -nodes -newkey rsa:2048 -days 1'
            .' -subj '.escapeshellarg('/CN=localhost').' -keyout '.escapeshellarg($dir.'/key.pem')
            .' -out '.escapeshellarg($dir.'/cert.pem').' 2>&1', [], '');
        $this->assertSame(0, $result['rc'], $result['output']);
        return "listen 127.0.0.1:{$port} ssl;\nssl_certificate {$dir}/cert.pem;\nssl_certificate_key {$dir}/key.pem;\n";
    }

    /**
     * @param int|string $port Loopback TCP port, TLS address or outside Unix-socket path.
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request($port, string $method, string $path, array $headers): array
    {
        $target = is_int($port) ? 'tcp://127.0.0.1:'.$port : (strpos($port, 'tls://') === 0 ? $port : 'unix://'.$port);
        // Only the fixture's self-signed loopback listener uses this context.
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = stream_socket_client($target, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
        $this->assertTrue($socket !== false, 'connect: '.$errstr);
        $raw = "{$method} {$path} HTTP/1.1\r\nHost: qa.invalid\r\nConnection: close\r\n";
        foreach ($headers as $name => $value) {
            $raw .= "{$name}: {$value}\r\n";
        }
        fwrite($socket, $raw."\r\n");
        stream_set_timeout($socket, 10);
        $response = stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = array_pad(explode("\r\n\r\n", (string) $response, 2), 2, '');
        $lines = explode("\r\n", $head);
        $this->assertSame(1, preg_match('#^HTTP/1\.[01] (\d{3})#', (string) array_shift($lines), $status), 'status line for '.$path);
        $parsed = [];
        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower(trim($name))] = trim($value);
        }

        return ['status' => (int) $status[1], 'headers' => $parsed, 'body' => $body];
    }

    /** Check actual TLS responses, rejection before upstream and successful retry under the account name. */
    private function assertTlsBasicClients(int $port, string $upstreamLog, string $own): void
    {
        $endpoint = 'tls://127.0.0.1:'.$port;
        $before = (string) file_get_contents($upstreamLog);
        $paths = ['/user-runown/', '/webdav-runown/', '/deluge-runown/'];
        foreach (self::UI_PATHS as $ui) $paths[] = '/user-runown/'.$ui.'/';
        $cases = [
            ['Authorization' => self::basic('fixtur99')],
            ['Authorization' => self::basic('fixtur99'), 'Sec-Fetch-Dest' => 'document',
                'Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://other.invalid'],
            ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'same-origin'],
        ];
        foreach ($paths as $path) {
            foreach (['GET', 'HEAD', 'POST', 'PROPFIND'] as $method) {
                foreach ($cases as $headers) {
                    $login = $this->request($endpoint, $method, $path, $headers + ['Content-Length' => '0']);
                    $this->assertSame(401, $login['status'], $method.' '.$path);
                    $this->assertSame('Basic realm="Password protected area (runown)", charset="UTF-8"', $login['headers']['www-authenticate'] ?? '', $method.' '.$path);
                    $this->assertSame('no-store', $login['headers']['cache-control'] ?? '', $method.' '.$path);
                    $this->assertStringNotContainsString('UPSTREAM', $login['body'], $method.' '.$path);
                    if ($method === 'GET') $this->assertStringContainsString('It is not your email address.', $login['body']);
                }
            }
        }
        foreach (['/public-runown/', '/~runown/'] as $path) {
            $public = $this->request($endpoint, 'GET', $path, ['Authorization' => self::basic('fixtur99')]);
            $this->assertSame(403, $public['status'], $path);
            $this->assertFalse(isset($public['headers']['www-authenticate']), $path);
        }
        $this->assertSame($before, file_get_contents($upstreamLog), 'refused credentials and document requests never reach upstream');
        foreach ($paths as $path) {
            $retry = $this->request($endpoint, 'GET', $path, ['Authorization' => $own]);
            $this->assertSame(200, $retry['status'], $path.' accepts the account login on retry');
            $this->assertStringContainsString('AUTH='.$own, $retry['body'], $path);
        }
        // nginx must leave the account server's own password failures unchanged.
        foreach (['POST', 'PROPFIND'] as $method) {
            $wrongPassword = self::basic('runown', 'wrong');
            $login = $this->request($endpoint, $method, '/user-runown/a401.php', ['Authorization' => $wrongPassword, 'Content-Length' => '0']);
            $this->assertSame(401, $login['status'], $method.' upstream password failure');
            $this->assertSame('Basic realm="Password protected area (runown)"', $login['headers']['www-authenticate'] ?? '');
            $this->assertStringContainsString('UPSTREAM /user-runown/a401.php AUTH='.$wrongPassword, $login['body']);
        }
    }

    /** Observe the real rewrite order; removing the 308 must send the outside cases to the upstream instead. */
    private function assertPlainHttpClients(string $outside, int $loopback, string $own): void
    {
        $cases = [
            [$outside, 'GET', '/user-runown/?view=main&x=1', [], 308],
            [$outside, 'POST', '/user-runown/rutorrent/plugins/httprpc/action.php', [], 308],
            [$outside, 'POST', '/user-runown/x', ['Origin' => 'chrome-extension://abcdefghijklmnopabcdefghijklmnop'], 308],
            [$outside, 'GET', '/user-runown/x', ['Upgrade' => 'websocket', 'Connection' => 'Upgrade', 'Origin' => 'http://qa.invalid'], 308],
            [$outside, 'GET', '/user-runown/', ['Authorization' => self::basic('fixtur99')], 403],
            [$outside, 'GET', '/user-runown/', ['Upgrade-Insecure-Requests' => '1'], 301],
            [$loopback, 'GET', '/user-runown/', [], 200],
            [$loopback, 'POST', '/user-runown/rutorrent/plugins/httprpc/action.php', [], 200],
            [$outside, 'POST', '/deluge-runown/json', [], 200],
        ];
        foreach ($cases as [$endpoint, $method, $path, $headers, $status]) {
            $response = $this->request($endpoint, $method, $path, array_merge([
                'Authorization' => $own, 'Content-Length' => '0',
            ], $headers));
            $label = ($endpoint === $outside ? 'outside ' : 'loopback ').$method.' '.$path;
            $this->assertSame($status, $response['status'], $label);
            if ($status === 308 || $status === 301) {
                $this->assertSame('https://qa.invalid'.$path, $response['headers']['location'] ?? '', $label);
            }
            if ($status === 200) {
                $this->assertStringContainsString('UPSTREAM '.$path.' AUTH='.$own, $response['body'], $label);
            } else {
                $this->assertStringNotContainsString('UPSTREAM', $response['body'], $label);
            }
        }
    }
}
