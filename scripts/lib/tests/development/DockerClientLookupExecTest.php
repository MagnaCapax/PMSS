<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

/** The default Docker client lookup reads the exit status of the inspect it runs as the account. */
final class DockerClientLookupExecTest extends EntrypointFixtureTestCase
{
    /** An inspect that exits 124 or 137 got no answer; every other failure is Docker answering that the account has no client. */
    public function testDefaultLookupTellsAnInspectThatTimedOutFromNoClient(): void
    {
        $running = json_encode([
            'Name' => '/qbittorrent', 'State' => ['Running' => true],
            'Config' => ['Labels' => ['pmss.client' => 'qbittorrent']],
            'NetworkSettings' => ['Ports' => ['8080/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '23001']]]],
        ]);
        $steps = [[124, []], [137, []], [1, []], [125, []], [127, []], [0, []], [0, [$running]]];
        $source = $this->pmssEntrypointFileSource('scripts/lib/lighttpd/dockerClientProxy.php', [], '/^require_once .*;\n/m');
        $result = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace DockerLookupFixture;
function pmssValidateUsername($user) { return $user === 'customer'; }
function pmssJsonDecodeAssoc($raw) { $decoded = json_decode($raw, true); return is_array($decoded) ? $decoded : null; }
function pmssNetworkPortInRange($port, $minimum) { return $port >= $minimum && $port <= 65535; }
function pmssBuildUserShellCommand($user, $command) { return 'su '.$user.' -c '.$command; }
function posix_getpwnam($user) { return ['uid' => 4242]; }
function filetype($path) { return 'socket'; }
function exec($command, &$output, &$rc) { $step = array_shift($GLOBALS['steps']); $output = $step[1]; $rc = $step[0]; $GLOBALS['execs']++; return ''; }
$GLOBALS['execs'] = 0;
PHP
            .'$GLOBALS["steps"] = '.var_export($steps, true).';'
            .'eval('.var_export('namespace DockerLookupFixture;'.$source, true).');'
            .'$rows = []; foreach (range(1, '.count($steps).') as $i) {'
            .' $timedOut = null; $port = pmssLighttpdDockerClientPort("customer", "qbittorrent", null, $timedOut);'
            .' $rows[] = [$port, $timedOut]; }'
            .'echo json_encode(["rows" => $rows, "execs" => $GLOBALS["execs"]]);');
        $this->assertSame(count($steps), $result['execs']);
        // 124 and 137: no answer in time. 1, 125, 127 and an empty answer: Docker answered, no usable client. A running client keeps its port.
        $this->assertSame([[null, true], [null, true], [null, false], [null, false], [null, false], [null, false], [23001, false]], $result['rows']);
    }
}
