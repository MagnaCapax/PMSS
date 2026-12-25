<?php
/** Run private web-server fixtures with caller-owned configurations and probes. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class WebServerTestCase extends TestCase
{
    /** Own only the foreground child started here; preserve probe results and finally cleanup order. */
    protected function pmssWebServerFixtureRun(string $command, string $dir, string $failure, callable $probe)
    {
        $process = proc_open('exec '.$command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/stdout.log', 'w'], 2 => ['file', $dir.'/stderr.log', 'w']], $pipes);
        $this->assertTrue(is_resource($process), $failure);
        try {
            return $probe();
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    /** The version of the lighttpd at $binary, such as 1.4.69 ('' when it does not say). */
    protected function pmssLighttpdVersion(string $binary): string
    {
        exec(escapeshellarg($binary).' -v 2>&1', $lines);
        return preg_match('~lighttpd/(\d+\.\d+\.\d+)~', implode(' ', $lines), $match) === 1 ? $match[1] : '';
    }

    /** Keep every nginx temporary request/response path inside the private fixture directory. */
    protected function pmssNginxFixtureTempPaths(string $dir): string
    {
        $temps = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $temp) {
            $temps .= $temp.'_temp_path '.$dir.'/'.$temp.";\n";
        }
        return $temps;
    }

    /** Use the same explicit prefix/config for syntax checks and foreground launches. */
    protected function pmssNginxFixtureCommand(string $nginx, string $dir, string $path, bool $check = false): string
    {
        return escapeshellarg($nginx).($check ? ' -t' : '').' -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($path);
    }

    /** Bound startup and include only this fixture's diagnostic on failure. */
    protected function pmssNginxFixtureWaitForSocket(string $socket, string $dir): void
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
}
