<?php
/** Public account names log the request path without its query string or Referer (ADR 0378, Refs #1368). */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/nginxConfig/templates.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogNginxLog.php';

class NginxPublicNameNoArgsLogTest extends TestCase
{
    private const QUERY = '?q=zzQuerySecret&x=1';
    private const REFERER = 'https://ref.example/zzRefSecret';

    /** The template's logging section (map, formats, default access_log), as nginx.conf carries it. */
    private function loggingSection(): string
    {
        $conf = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-conf');
        $this->assertSame(1, preg_match('/# Logging Settings\s*##(.*?)\n\s*error_log/s', $conf, $match));
        return $match[1];
    }

    /** Join the quoted pieces of one log_format into the line template nginx writes. */
    private function format(string $name): string
    {
        $this->assertSame(1, preg_match('/log_format '.$name.'\s+(.+?);/s', $this->loggingSection(), $format), $name);
        preg_match_all("/'([^']*)'/", $format[1], $parts);
        return implode('', $parts[1]);
    }

    public function testPublicFormatDropsQueryAndRefererButKeepsReaderFields(): void
    {
        $public = $this->format('pmss_public_noargs');
        $combined = $this->format('pmss_combined');
        foreach (['$request"', '$request_uri', '$args', '$query_string', '$http_referer'] as $leak) {
            $this->assertStringNotContainsString($leak, $public, $leak);
        }
        // Same leading fields as pmss_combined, so whitespace readers find path at $7 and status at $9.
        $this->assertSame(0, strpos($public, '$remote_addr - $remote_user [$time_local] "$request_method $pmss_request_path $server_protocol" $status $body_bytes_sent "-" "$http_user_agent" '));
        // The watchdog's end-anchored suffix, request timing included, is byte-identical.
        $suffix = substr($combined, (int) strpos($combined, 'pmss_request_time='));
        $this->assertSame($suffix, substr($public, (int) strpos($public, 'pmss_request_time=')));
        foreach (\pmssNginxUserSubdomainTemplates() as $name => $template) {
            $this->assertSame(2, substr_count($template, 'access_log /var/log/nginx/access.log pmss_public_noargs;'), $name);
        }
    }

    public function testUc10RenderedConfigPassesNginxConfigTest(): void
    {
        [$nginx, , $dir, $path] = $this->render(true);
        $test = $this->pmssExecShellCommand(escapeshellarg($nginx).' -t -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($path));
        $this->assertSame(0, $test['rc'], 'nginx -t: '.$test['output']);
        $this->assertStringContainsString('test is successful', $test['output']);
    }

    public function testUc01PublicNameOverHttpLogsPathWithoutQueryOrReferer(): void
    {
        $this->assertPrivate($this->serve([['c8', '/dir/a.txt']])[0], '/dir/a.txt');
    }

    public function testUc02PublicNameOverHttpsListenerLogsPathWithoutQueryOrReferer(): void
    {
        $this->assertPrivate($this->serve([['c4', '/dir/a.txt']])[0], '/dir/a.txt');
    }

    public function testUc03SuspendedPublicNameLogsNoQueryOrReferer(): void
    {
        $fields = $this->assertPrivate($this->serve([['S8', '/dir/a.txt']])[0], '/dir/a.txt');
        $this->assertSame('302', $fields[8]);
    }

    public function testUc04MovedPublicNameLogsNoQueryOrReferer(): void
    {
        $fields = $this->assertPrivate($this->serve([['M4', '/dir/a.txt']])[0], '/dir/a.txt');
        $this->assertSame('200', $fields[8]);
    }

    /** A decoded path would split at the space and push the status out of field 9. */
    public function testUc05EncodedSpaceStaysOneFieldForWhitespaceReaders(): void
    {
        $fields = $this->assertPrivate($this->serve([['c8', '/my%20dir/a%20b.mkv']])[0], '/my%20dir/a%20b.mkv');
        $this->assertSame('200', $fields[8]);
    }

    /** First-login readers want user $3, /webdav-<user>/ path $7 and a 2xx/3xx status $9. */
    public function testUc06AuthenticatedWebdavKeepsUserPathAndStatusFields(): void
    {
        $line = $this->serve([['c4', '/webdav-fixtur01/f.txt', ['-u', 'fixtur01:pw']]])[0];
        $fields = $this->assertPrivate($line, '/webdav-fixtur01/f.txt');
        $this->assertSame('fixtur01', $fields[2]);
        $this->assertSame(1, preg_match('~^/(user|webdav)-'.$fields[2].'(/|$)~', $fields[6]));
        $this->assertSame(1, preg_match('/^[23][0-9][0-9]$/', $fields[8]));
    }

    public function testUc07ProxiedRequestKeepsWatchdogHealthyEvidence(): void
    {
        $line = $this->serve([['c8', '/dir/a.txt']])[0];
        $this->assertSame(['port' => 25000, 'outcome' => 'healthy'], \pmssLighttpdWatchdogNginxEventParse($this->asLoopback($line)));
    }

    public function testUc08DownLighttpdStillYieldsWatchdogFailureEvidence(): void
    {
        $line = $this->serve([['c8', '/dir/a.txt']], false)[0];
        $this->assertPrivate($line, '/dir/a.txt');
        $this->assertSame(['port' => 25000, 'outcome' => 'failure'], \pmssLighttpdWatchdogNginxEventParse($this->asLoopback($line)));
    }

    /** A block without the public-name directive (the main host) keeps pmss_combined unchanged. */
    public function testUc09MainHostBlockKeepsCombinedFormat(): void
    {
        $line = $this->serve([['h8', '/user-fixtur01/a.txt']])[0];
        $this->assertStringContainsString('"GET /user-fixtur01/a.txt'.self::QUERY.' HTTP/1.1"', $line);
        $this->assertStringContainsString('"'.self::REFERER.'"', $line);
    }

    /** Assert one line holds the path but neither secret, in the pmss_combined field layout. */
    private function assertPrivate(string $line, string $path): array
    {
        $this->assertStringNotContainsString('zzQuerySecret', $line);
        $this->assertStringNotContainsString('zzRefSecret', $line);
        $fields = preg_split('/\s+/', trim($line));
        $this->assertSame(['"GET', $path, 'HTTP/1.1"'], array_slice($fields, 5, 3), $line);
        $this->assertSame('"-"', $fields[10], $line);
        return $fields;
    }

    /** The fixture proxies over a unix socket; the watchdog only reads loopback ports. */
    private function asLoopback(string $line): string
    {
        return (string) preg_replace('/pmss_upstream_addr="unix:[^"]*"/', 'pmss_upstream_addr="127.0.0.1:25000"', $line);
    }

    /** Render the three public templates and a main-host block under the template's logging section. */
    private function render(bool $upstream): array
    {
        // An unprivileged test account's PATH may omit /usr/sbin, where Debian installs nginx.
        $nginx = is_executable('/usr/sbin/nginx') ? '/usr/sbin/nginx' : trim((string) shell_exec('command -v nginx'));
        $curl = trim((string) shell_exec('command -v curl'));
        if ($nginx === '' || $curl === '') {
            throw new SkipTest('Needs nginx and curl on the testing machine');
        }
        $dir = $this->pmssMakeTempDir('pl-', 0700);
        $servers = '';
        $short = ['public' => 'c', 'publicSuspended' => 'S', 'publicMoved' => 'M'];  // unix socket paths are short
        foreach (\pmssNginxUserSubdomainTemplates() as $name => $template) {
            $servers .= strtr($template, [
                'listen 80;' => 'listen unix:'.$dir.'/'.$short[$name].'8.sock;',
                'listen 443 ssl;' => 'listen unix:'.$dir.'/'.$short[$name].'4.sock;',
                'http://127.0.0.1:##port##' => 'http://unix:'.$dir.'/u.sock:',
                '##user##' => 'fixtur01', '##host##' => 'localhost', '##ssl_block##' => '', '##movedPage' => 'moved',
                'include /etc/nginx/proxy_params;' => 'proxy_set_header Host $host;',
                'include /etc/nginx/webdav_proxy_params;' => 'proxy_set_header Host $host;',
                '/var/log/nginx/access.log' => $dir.'/access.log',
            ])."\n";
        }
        $temps = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $temp) {
            $temps .= $temp.'_temp_path '.$dir.'/'.$temp.";\n";
        }
        $config = "daemon off; master_process off;\npid {$dir}/nginx.pid;\nlock_file {$dir}/nginx.lock;\nerror_log stderr;\nevents {}\n"
            ."http {\n".str_replace('/var/log/nginx/access.log', $dir.'/access.log', $this->loggingSection())."\n"
            ."limit_conn_zone \$binary_remote_addr zone=addr:1m;\n".$temps.$servers
            .'server { listen unix:'.$dir.'/h8.sock; location / { return 200 ok; } }'."\n"
            .($upstream ? 'server { listen unix:'.$dir.'/u.sock; access_log off; location / { return 200 ok; } }'."\n" : '')."}\n";
        return [$nginx, $curl, $dir, $this->pmssWriteFile($dir.'/nginx.conf', $config)];
    }

    /** Start the rendered config, send each request with a secret query and Referer, return the log lines. */
    private function serve(array $requests, bool $upstream = true): array
    {
        [$nginx, $curl, $dir, $path] = $this->render($upstream);
        $process = proc_open('exec '.escapeshellarg($nginx).' -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($path),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/stdout.log', 'w'], 2 => ['file', $dir.'/stderr.log', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'Could not start fixture nginx');
        try {
            $this->waitForSocket($dir.'/c8.sock', $dir);
            foreach ($requests as $request) {
                $command = escapeshellarg($curl).' -q --noproxy "*" --max-time 3 -sS -o /dev/null --unix-socket '
                    .escapeshellarg($dir.'/'.$request[0].'.sock').' -e '.escapeshellarg(self::REFERER);
                foreach ($request[2] ?? [] as $argument) $command .= ' '.escapeshellarg($argument);
                $result = $this->pmssExecShellCommand($command.' '.escapeshellarg('http://localhost'.$request[1].self::QUERY));
                $this->assertSame(0, $result['rc'], $request[0].': '.$result['output']);
            }
            return $this->waitForLines($dir.'/access.log', count($requests));
        } finally {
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
