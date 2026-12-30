<?php
/** Render and run private nginx logging fixtures from the managed templates. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';
require_once dirname(__DIR__, 2).'/nginxConfig/templates.php';
require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogNginxLog.php';
require_once __DIR__.'/NginxHostNoArgsLogFixture.php';

trait NginxNoArgsLogFixture
{
    use NginxHostNoArgsLogFixture;

    private $logQuery = '?q=zzQuerySecret&x=1';
    private $logReferer = 'https://ref.example/zzRefSecret';
    private $logPorts = [];

    /** Use the logging section nginx.conf actually ships, including its default access_log. */
    private function loggingSection(): string
    {
        $conf = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-conf');
        $this->assertSame(1, preg_match('/# Logging Settings\s*##(.*?)\n\s*error_log/s', $conf, $match));
        return $match[1];
    }

    /** Render public names and both default-site blocks with the complete account template. */
    private function render(bool $upstream): array
    {
        $nginx = $this->pmssFindNginx();
        $curl = trim((string) shell_exec('command -v curl'));
        if ($nginx === '' || $curl === '') throw new SkipTest('Needs nginx and curl on the testing machine');
        $dir = $this->pmssMakeTempDir('pl-', 0700);
        $this->logPorts = $this->pmssWebServerFixturePorts(3);
        $servers = '';
        $short = ['public' => 'c', 'publicSuspended' => 'S', 'publicMoved' => 'M']; // short unix socket paths
        foreach (\pmssNginxUserSubdomainTemplates() as $name => $template) {
            $servers .= strtr($template, [
                'listen 80;' => 'listen unix:'.$dir.'/'.$short[$name].'8.sock;',
                'listen 443 ssl;' => 'listen unix:'.$dir.'/'.$short[$name].'4.sock;',
                'http://127.0.0.1:##port##' => 'http://127.0.0.1:'.$this->logPorts[2],
                '##user##' => 'fixtur01', '##host##' => 'localhost', '##ssl_block##' => '', '##movedPage' => 'moved',
                'include /etc/nginx/proxy_params;' => 'proxy_set_header Host $host;',
                'include /etc/nginx/webdav_proxy_params;' => 'proxy_set_header Host $host;',
                '##publicRequestBuffering##' => '', '/var/log/nginx/access.log' => $dir.'/access.log',
            ])."\n";
        }
        $host = $this->renderHost($dir);
        $this->pmssWriteFile($dir.'/host.conf', $host);
        $config = "daemon off; master_process off;\npid {$dir}/nginx.pid;\nlock_file {$dir}/nginx.lock;\nerror_log stderr;\nevents {}\n"
            ."http {\n".str_replace('/var/log/nginx/access.log', $dir.'/access.log', $this->loggingSection())."\n"
            .$this->pmssNginxFixtureTempPaths($dir).$servers.$host
            .($upstream ? 'server { listen 127.0.0.1:'.$this->logPorts[2].'; access_log off; location / { return 200 ok; } }' : '')."\n}\n";
        return [$nginx, $curl, $dir, $this->pmssWriteFile($dir.'/nginx.conf', $config)];
    }

    /** Send marked requests, including raw rejected lines; count every resulting access record. */
    private function serve(array $requests, bool $upstream = true, bool $hostRoutes = false): array
    {
        [$nginx, $curl, $dir, $path] = $this->render($upstream);
        if ($hostRoutes) $requests = $this->hostRequests((string) file_get_contents($dir.'/host.conf'));
        return $this->pmssWebServerFixtureRun($this->pmssNginxFixtureCommand($nginx, $dir, $path), $dir,
            'Could not start fixture nginx', function () use ($curl, $dir, $requests): array {
                $this->pmssNginxFixtureWaitForSocket($dir.'/c8.sock', $dir);
                foreach ($requests as $request) {
                    $host = $request[0] === 'h8' || $request[0] === 'h4';
                    $port = $this->logPorts[$request[0] === 'h8' ? 0 : 1];
                    if (isset($request[3])) {
                        $this->rawRequest($port, $request[3]);
                        continue;
                    }
                    $command = escapeshellarg($curl).' -q --noproxy "*" --max-time 3 -sS -o /dev/null -e '.escapeshellarg($this->logReferer);
                    if (!$host) $command .= ' --unix-socket '.escapeshellarg($dir.'/'.$request[0].'.sock');
                    foreach ($request[2] ?? [] as $argument) $command .= ' '.escapeshellarg($argument);
                    $url = 'http://127.0.0.1'.($host ? ':'.$port : '').$request[1].$this->logQuery;
                    $result = $this->pmssExecShellCommand($command.' '.escapeshellarg($url));
                    $this->assertSame(0, $result['rc'], $request[0].': '.$result['output']);
                }
                return $this->waitForLines($dir.'/access.log', count($requests));
            });
    }

    /** nginx writes the access line after the response, so wait briefly for every request's line. */
    private function waitForLines(string $log, int $count): array
    {
        $lines = [];
        for ($i = 0; $i < 50 && count($lines) < $count; $i++) {
            clearstatcache();
            $lines = array_values(array_filter(explode("\n", (string) @file_get_contents($log))));
            if (count($lines) < $count) usleep(100000);
        }
        $this->assertSame($count, count($lines), 'access log lines: '.implode("\n", $lines));
        return $lines;
    }
}
