<?php
/** Run private web-server fixtures with caller-owned configurations and probes. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class WebServerTestCase extends TestCase
{
    protected const LIGHTTPD_PATHS = ['/usr/sbin/lighttpd', '/usr/local/sbin/lighttpd', '/usr/bin/lighttpd'];
    protected const CURL_PATHS = ['/usr/bin/curl', '/usr/local/bin/curl'];

    /** Select the first executable candidate; PATH fallbacks and missing-tool policy belong to callers. */
    protected function binary(array $paths): ?string
    {
        foreach ($paths as $path) if (is_executable($path)) return $path;
        return null;
    }

    /** Reserve all requested loopback ports together, then release them before launching children. */
    protected function pmssWebServerFixturePorts(int $count = 1, string $failure = 'No loopback port: '): array
    {
        $sockets = $ports = [];
        try {
            for ($i = 0; $i < $count; $i++) {
                $sockets[] = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
                $this->assertTrue(is_resource($sockets[$i]), $failure.$error);
                $ports[] = (int) substr(strrchr(stream_socket_get_name($sockets[$i], false), ':'), 1);
            }
            return $ports;
        } finally {
            foreach ($sockets as $socket) if (is_resource($socket)) fclose($socket);
        }
    }

    /** Keep caller-owned readiness checks, attempt budgets and the sleep after each failed probe. */
    protected function pmssWebServerFixtureWait(callable $ready, int $attempts = 50, int $interval = 100000): bool
    {
        for ($i = 0; $i < $attempts; $i++) {
            if ($ready()) return true;
            usleep($interval);
        }
        return false;
    }

    /** Probe every listener on each attempt and close successful connections even when a peer is unavailable. */
    protected function pmssWebServerFixtureWaitForPorts(array $ports, float $timeout = 0.1, int $attempts = 50, int $interval = 100000): bool
    {
        return $this->pmssWebServerFixtureWait(static function () use ($ports, $timeout): bool {
            $sockets = [];
            foreach ($ports as $port) $sockets[] = @fsockopen('127.0.0.1', $port, $errno, $error, $timeout);
            $ready = true;
            foreach ($sockets as $socket) {
                if (is_resource($socket)) fclose($socket);
                else $ready = false;
            }
            return $ready;
        }, $attempts, $interval);
    }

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
        if ($this->pmssWebServerFixtureWait(static function () use ($socket): bool {
            $connection = @stream_socket_client('unix://'.$socket, $errno, $error, 0.1);
            if (!is_resource($connection)) return false;
            fclose($connection);
            return true;
        })) return;
        $this->fail('Fixture nginx did not listen: '.substr((string) @file_get_contents($dir.'/stderr.log'), -1200));
    }
}
