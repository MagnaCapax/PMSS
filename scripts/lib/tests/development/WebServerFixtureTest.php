<?php
/** Verify web-fixture executable selection, bounded polling and loopback port lifetimes. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';

class WebServerFixtureTest extends WebServerTestCase
{
    /** Candidate order and executable permissions decide selection, without consulting the host PATH. */
    public function testBinarySelectionSkipsUnavailableCandidatesAndKeepsCallerOrder(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-web-tools-', 0700);
        foreach (['first', 'second'] as $name) $this->pmssWriteExecutableFile($dir.'/'.$name, "#!/bin/sh\nexit 0\n");
        $first = $dir.'/first'; $second = $dir.'/second'; $missing = $dir.'/missing';
        $plain = $this->pmssWriteFile($dir.'/plain', 'not executable');
        $this->assertTrue(chmod($plain, 0600));
        foreach ([[[], null], [[$missing], null], [[$plain], null], [[$missing, $plain, $second], $second],
            [[$first, $second], $first], [[$second, $first], $second]] as [$paths, $expected]) {
            $this->assertSame($expected, $this->binary($paths));
        }
    }

    /** Zero budgets, first/last success and exhausted retries must retain their exact probe counts. */
    public function testReadinessPollingHonoursItsBudgetAndStopsAtSuccess(): void
    {
        foreach ([[0, 1, false, 0], [1, 1, true, 1], [3, 2, true, 2], [3, 3, true, 3], [3, 4, false, 3]] as [$budget, $readyAt, $expected, $count]) {
            $calls = 0;
            $this->assertSame($expected, $this->pmssWebServerFixtureWait(static function () use (&$calls, $readyAt): bool {
                return ++$calls >= $readyAt;
            }, $budget, 0));
            $this->assertSame($count, $calls);
        }
    }

    public function testReadinessPollingPropagatesTheOriginalProbeFault(): void
    {
        $fault = new \RuntimeException('fixture probe fault');
        try {
            $this->pmssWebServerFixtureWait(static function () use ($fault): bool { throw $fault; }, 3, 0);
            $this->fail('A failed readiness probe must propagate');
        } catch (\RuntimeException $caught) {
            $this->assertSame($fault, $caught);
        }
    }

    /** Rebinding proves reservations were released; EOF proves readiness connections were closed. */
    public function testPairedPortsAreDistinctReleasedAndReadyConnectionsAreClosed(): void
    {
        $ports = $this->pmssWebServerFixturePorts(2);
        $this->assertSame(2, count(array_unique($ports)));
        $listeners = [];
        try {
            foreach ($ports as $port) {
                $this->assertTrue(is_int($port) && $port > 0 && $port <= 65535);
                $listeners[] = stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $error);
                $this->assertTrue(is_resource(end($listeners)), $error);
            }
            foreach ([true, false] as $ready) {
                if (!$ready) {
                    fclose($listeners[1]);
                    $listeners[1] = stream_socket_server('tcp://127.0.0.1:'.$ports[1], $errno, $error, STREAM_SERVER_BIND);
                    $this->assertTrue(is_resource($listeners[1]), $error);
                }
                $this->assertSame($ready, $this->pmssWebServerFixtureWaitForPorts($ports, 0.1, 1, 0));
                foreach ($ready ? $listeners : array_slice($listeners, 0, 1) as $listener) {
                    $peer = stream_socket_accept($listener, 1);
                    $this->assertTrue(is_resource($peer));
                    try { stream_set_timeout($peer, 1); $this->assertSame('', fread($peer, 1)); $this->assertTrue(feof($peer)); }
                    finally { fclose($peer); }
                }
            }
        } finally {
            foreach ($listeners as $listener) if (is_resource($listener)) fclose($listener);
        }
    }
}
