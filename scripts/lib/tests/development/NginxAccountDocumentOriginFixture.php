<?php
/** Render and query loopback and outside nginx listeners for account document transport checks. */
namespace PMSS\Tests;

trait NginxAccountDocumentOriginFixture
{
    /** A complete nginx.conf around the rendered per-user config, runnable without root. */
    private function nginxConfig(string $dir, int $listen, string $userConfig): string
    {
        $proxyParams = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-proxy_params');
        $webdavParams = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-webdav_proxy_params');
        $userConfig = str_replace(['include /etc/nginx/proxy_params;', 'include /etc/nginx/webdav_proxy_params;'], [$proxyParams, $webdavParams], $userConfig);
        $temps = $this->pmssNginxFixtureTempPaths($dir);

        // nginx reports a Unix-socket peer as "unix:", exercising the outside branch without a public bind.
        return "daemon off;\nmaster_process off;\npid {$dir}/nginx.pid;\nerror_log {$dir}/error.log;\nevents {}\n"
            ."http {\naccess_log off;\n{$temps}limit_conn_zone \$binary_remote_addr zone=addr:1m;\n"
            ."server {\nlisten 127.0.0.1:{$listen};\nlisten unix:{$dir}/outside.sock;\nserver_name localhost;\nroot /var/www;\n{$userConfig}\n}\n}\n";
    }

    /**
     * @param int|string $port Loopback TCP port or outside Unix-socket path.
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request($port, string $method, string $path, array $headers): array
    {
        $target = is_int($port) ? 'tcp://127.0.0.1:'.$port : 'unix://'.$port;
        $socket = stream_socket_client($target, $errno, $errstr, 5);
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
