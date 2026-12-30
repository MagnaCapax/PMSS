<?php
/** Render account routes and enumerate host logging probes, including error-page targets. */
namespace PMSS\Tests;

trait NginxHostNoArgsLogFixture
{
    /** Only listener, root and include paths change; account routing and guards run unchanged. */
    private function renderHost(string $dir): string
    {
        $account = strtr($this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user'), [
            '##username' => 'fixtur01', '##serverPort' => (string) $this->logPorts[2],
            '##basicOwner' => \pmssNginxBasicOwnerPattern('fixtur01'),
            '##PMSS_HERMES_RELAY_HEADERS##' => \pmssPikkumiesUiRelayHeaders(),
            '##publicRequestBuffering##' => '', '/var/www' => $dir.'/www',
            'include /etc/nginx/proxy_params;' => $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-proxy_params'),
            'include /etc/nginx/webdav_proxy_params;' => $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-webdav_proxy_params'),
        ]);
        foreach (['401', '403', '404', '502', '502-fixtur01'] as $status) {
            $this->pmssWriteFile($dir.'/www/error-'.$status.'.html', 'fixture error '.$status);
        }
        // Both default-site blocks run without TLS; this isolates access-log inheritance from certificates.
        return strtr($this->pmssReadRepoFile('etc/seedbox/config/template.nginx-site-default'), [
            'listen   80 default_server;' => 'listen 127.0.0.1:'.$this->logPorts[0].' default_server;',
            'listen 443 ssl default_server;' => 'listen 127.0.0.1:'.$this->logPorts[1].' default_server;',
            '||SSL_SETTINGS_CONFIGURED_HERE||' => '', 'include /etc/nginx/users/*;' => $account,
            '/var/www' => $dir.'/www',
        ]);
    }

    /** Derive location and error-page coverage from the rendered file, including named redirects. */
    private function hostRequests(string $host): array
    {
        preg_match_all('/^\s*location\s+(?:(?:=|\^~)\s+)?([^\s{]+)\s*\{/m', $host, $locations);
        preg_match_all('/\berror_page\s+(\d{3})(?:\s+=\d*)?\s+([^\s;]+);/', $host, $errors, PREG_SET_ORDER);
        $targets = [];
        foreach ($errors as $error) $targets[$error[2]] = (int) $error[1];
        $requests = [];
        foreach (['h8', 'h4'] as $listener) {
            foreach (array_unique(array_merge($locations[1], array_keys($targets))) as $location) {
                $args = [];
                $path = $location;
                if ($location[0] === '@') {
                    $this->assertTrue(in_array($targets[$location], [401, 418], true), 'named error target '.$location);
                    $path = '/user-fixtur01/a.txt';
                    $args = ['-H', 'Sec-Fetch-Dest: document', '-H',
                        'Sec-Fetch-Site: '.($targets[$location] === 401 ? 'same-origin' : 'cross-site')];
                }
                $requests[] = [$listener, $path, $args];
            }
        }
        return $requests;
    }

    /** Bypass curl's request-line normalization to exercise nginx's own rejection paths. */
    private function rawRequest(int $port, string $bytes): void
    {
        $socket = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 3);
        $this->assertTrue(is_resource($socket), $error);
        try {
            stream_set_timeout($socket, 3);
            $this->assertSame(strlen($bytes), fwrite($socket, $bytes));
            $response = stream_get_contents($socket);
            $this->assertSame(1, preg_match('~^HTTP/1\.[01] 4[0-9]{2} ~', (string) $response), 'nginx must reject the request');
        } finally {
            fclose($socket);
        }
    }
}
