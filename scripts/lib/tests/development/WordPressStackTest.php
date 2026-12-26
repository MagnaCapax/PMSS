<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';

/**
 * Run the commands of the shipped WordPress Compose project against the real nginx and PHP they start.
 * `docker compose config` renders the project (no daemon needed) and the commands it prints are what the
 * containers run. A testing machine without docker, nginx or php-cgi skips the test that needs it.
 */
class WordPressStackTest extends WebServerTestCase
{
    private const SKELETON = 'etc/skel/bin/wordpress';

    /** The argv Compose gives one service of the shipped project (an empty list when the image's own command runs). */
    private function renderedCommand(string $service): array
    {
        $docker = trim((string) shell_exec('command -v docker 2>/dev/null'));
        if ($docker === '' || $this->pmssExecShellCommand(escapeshellarg($docker).' compose version', [], '2>&1')['rc'] !== 0) {
            throw new SkipTest('Needs the docker compose plugin to render the Compose project');
        }
        $dir = $this->pmssMakeTempDir('pmss-wp-compose-', 0700);
        $env = ['DOCKER_CONFIG' => $dir, 'DB_ROOT' => 'root-x', 'DB_PASSWORD' => 'db-x', 'BLOG_HOST' => 'blog.example'];
        $project = $this->pmssRepoPath(self::SKELETON);
        $run = $this->pmssExecShellCommand(escapeshellarg($docker).' compose -p pmsswptest --project-directory '.escapeshellarg($project)
            .' -f '.escapeshellarg($project.'/compose.yaml').' config --format json', $env, '2>'.escapeshellarg($dir.'/stderr'));
        $config = json_decode($run['output'], true);
        $this->assertTrue(is_array($config) && isset($config['services'][$service]),
            'docker compose config did not render the '.$service.' service: '.substr((string) @file_get_contents($dir.'/stderr'), 0, 600));
        $command = $config['services'][$service]['command'];
        return is_array($command) ? array_map('strval', $command) : [];
    }

    /** A 301 from the shipped server block, which only a live nginx running it can answer on $socket. */
    private function redirectFromSocket(string $socket, string $dir): string
    {
        $this->pmssNginxFixtureWaitForSocket($socket, $dir);
        $connection = stream_socket_client('unix://'.$socket, $errno, $error, 2);
        $this->assertTrue(is_resource($connection), 'Could not connect to the fixture socket: '.$error);
        fwrite($connection, "GET /public-fixtur01/blog HTTP/1.0\r\nHost: blog.example\r\n\r\n");
        $reply = (string) stream_get_contents($connection);
        fclose($connection);
        return $reply;
    }

    public function testRenderedWebCommandStartsNginxOverTheSocketAnUncleanStopLeftBehind(): void
    {
        $nginx = $this->pmssFindNginx();
        if ($nginx === '' || trim((string) shell_exec('command -v timeout 2>/dev/null')) === '') {
            throw new SkipTest('Needs nginx and timeout on the testing machine');
        }
        $web = $this->renderedCommand('web');
        $shipped = $this->pmssReadRepoFile(self::SKELETON.'/nginx.conf');
        $this->assertSame(1, preg_match('~listen unix:(\S+);~', $shipped, $listen), 'The shipped nginx.conf listens on no unix socket');
        $dir = $this->pmssMakeTempDir('pmss-wp-web-', 0700);
        $socket = $dir.'/blog.sock';
        // The shipped config, moved into the fixture: its socket, its PHP upstream and a private nginx.
        $conf = preg_replace(['~^user\s+\S+;~m', '~listen unix:\S+;~', '~fastcgi_pass\s+\S+;~', '~\bhttp\s*\{~'],
            ['', 'listen unix:'.$socket.';', 'fastcgi_pass unix:'.$dir.'/php.sock;', "http {\n".$this->pmssNginxFixtureTempPaths($dir)], $shipped);
        $this->pmssWriteFile($dir.'/nginx.conf', "master_process off;\npid $dir/nginx.pid;\nlock_file $dir/nginx.lock;\nerror_log stderr;\n".$conf);
        $this->pmssEnsureDir($dir.'/bin');
        // The container's `nginx` is this private one, so the rendered command runs unchanged.
        $this->pmssWriteFile($dir.'/bin/nginx', "#!/bin/sh\nexec ".escapeshellarg($nginx).' -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($dir.'/nginx.conf')." \"\$@\"\n");
        chmod($dir.'/bin/nginx', 0755);
        $check = $this->pmssExecShellCommand(escapeshellarg($dir.'/bin/nginx').' -t');
        $this->assertSame(0, $check['rc'], 'nginx -t on the shipped config: '.$check['output']);

        // An unclean stop: the process dies without closing its listening socket, as after an OOM kill or a power loss.
        $start = escapeshellarg($dir.'/bin/nginx').' -g '.escapeshellarg('daemon off;');
        $this->pmssWebServerFixtureRun($start, $dir, 'Could not start fixture nginx', function () use ($dir, $socket): void {
            $this->pmssNginxFixtureWaitForSocket($socket, $dir);
            exec('kill -9 '.(int) trim((string) file_get_contents($dir.'/nginx.pid')));
            usleep(300000);
        });
        $this->assertTrue(file_exists($socket), 'A killed nginx should leave its socket file behind');
        // Without the clean-up, this nginx refuses the stale file: the restart loop of the container.
        $again = $this->pmssExecShellCommand('timeout --kill-after=5 10 '.$start);
        if ($again['rc'] === 124) {
            throw new SkipTest('This nginx replaces a stale socket itself, so there is nothing to clear');
        }
        $this->assertTrue($again['rc'] !== 0 && preg_match('/Address (already )?in use/i', $again['output']) === 1, 'Expected a refusal of the stale socket: '.$again['output']);

        // The command Compose renders for the container, with the container's socket path pointed at the fixture.
        $mapped = array_map(static function (string $arg) use ($listen, $socket): string { return str_replace($listen[1], $socket, $arg); }, $web);
        $this->assertTrue($mapped !== [] && $mapped !== $web, 'The rendered web command never names '.$listen[1].', so it cannot clear it: '.json_encode($web));
        $path = (string) getenv('PATH') !== '' ? (string) getenv('PATH') : '/usr/bin:/bin';
        $command = 'env PATH='.escapeshellarg($dir.'/bin:'.$path).' '.implode(' ', array_map('escapeshellarg', $mapped));
        $reply = $this->pmssWebServerFixtureRun($command, $dir, 'Could not start the rendered web command', function () use ($socket, $dir): string {
            return $this->redirectFromSocket($socket, $dir);
        });
        $this->assertMatches('~^HTTP/1\.[01] 301 .*\r\nLocation: /blog/\r\n~s', $reply, 'nginx should serve the shipped config on the old socket path');
    }

    /** A multipart/form-data body holding one file of $bytes bytes, written without holding it in memory. */
    private function multipartBody(string $path, int $bytes, string $boundary): int
    {
        $out = fopen($path, 'wb');
        fwrite($out, "--$boundary\r\nContent-Disposition: form-data; name=\"f\"; filename=\"x.txt\"\r\nContent-Type: text/plain\r\n\r\n");
        $block = str_repeat('A', 1048576);
        for ($left = $bytes; $left > 0; $left -= 1048576) {
            fwrite($out, $left >= 1048576 ? $block : substr($block, 0, $left));
        }
        fwrite($out, "\r\n--$boundary--\r\n");
        fclose($out);
        clearstatcache(true, $path);
        return (int) filesize($path);
    }

    /** POST one file of $mib MiB to a real php-cgi with these -d values; its upload error code and the size it kept. */
    private function cgiUpload(string $cgi, string $dir, int $mib, array $iniArgs): array
    {
        $boundary = 'pmssBoundary7f3a9c';
        $length = $this->multipartBody($dir.'/body.bin', $mib * 1048576, $boundary);
        $run = $this->pmssExecShellCommand(escapeshellarg($cgi).' -n -d display_errors=0 -d upload_tmp_dir='.escapeshellarg($dir).' '.implode(' ', $iniArgs)
            .' '.escapeshellarg($dir.'/upload.php').' < '.escapeshellarg($dir.'/body.bin'), [
                'REDIRECT_STATUS' => '1', 'REQUEST_METHOD' => 'POST', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SCRIPT_FILENAME' => $dir.'/upload.php',
                'CONTENT_TYPE' => 'multipart/form-data; boundary='.$boundary, 'CONTENT_LENGTH' => (string) $length,
            ]);
        $this->assertSame(1, preg_match('/error=(-?\d+) size=(\d+)\s*$/', $run['output'], $found), 'php-cgi printed no result: '.substr($run['output'], 0, 300));
        return ['error' => (int) $found[1], 'size' => (int) $found[2]];
    }

    public function testRenderedWordPressCommandAcceptsUploadsUpToTheBodySizeNginxAllows(): void
    {
        $cgi = trim((string) shell_exec('command -v php-cgi 2>/dev/null'));
        if ($cgi === '') {
            throw new SkipTest('Needs php-cgi on the testing machine');
        }
        $command = $this->renderedCommand('wordpress');
        $this->assertSame('php-fpm', $command[0] ?? '', 'The rendered WordPress command should start php-fpm: '.json_encode($command));
        // php-fpm and php-cgi read -d the same way; php-fpm itself is checked on the QA VM against the real image.
        $iniArgs = [];
        foreach ($command as $i => $arg) {
            if ($arg === '-d' && isset($command[$i + 1])) {
                $iniArgs[] = '-d '.escapeshellarg($command[$i + 1]);
            }
        }
        $dir = $this->pmssMakeTempDir('pmss-wp-upload-', 0700);
        $this->pmssWriteFile($dir.'/upload.php', "<?php\n\$f = isset(\$_FILES['f']) ? \$_FILES['f'] : ['error' => -1, 'size' => 0];\necho 'error=', \$f['error'], ' size=', \$f['size'];\n");
        // PHP's own limits: 2M per file and 8M per request, which stop a 3 MiB upload that nginx lets through.
        $this->assertSame(['error' => 1, 'size' => 0], $this->cgiUpload($cgi, $dir, 3, []));
        // nginx.conf accepts bodies up to 64m: an upload just under that has to reach WordPress whole.
        foreach ([3, 63] as $mib) {
            $got = $this->cgiUpload($cgi, $dir, $mib, $iniArgs);
            $this->assertSame(['error' => 0, 'size' => $mib * 1048576], $got, $mib.' MiB upload with '.json_encode($command).' gave '.json_encode($got));
        }
    }
}
