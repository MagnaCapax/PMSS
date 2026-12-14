<?php
/** Cover kernel bind probe extraction and allocator range policy with socket-free shims. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class NetworkPortProbeTest extends TestCase
{
    public function testBothAddressesAndAllocatorPolicyRemainIntactWithoutOpeningSockets(): void
    {
        $script = <<<'PHP'
namespace PortProbeFixture;
require_once REPO_PORT_MANAGER;
function stream_socket_server($address, &$errno, &$error, $flags) {
    $GLOBALS['trace'][] = [$address, $flags];
    return strpos($address, $GLOBALS['fail']) !== false ? false : 'fixture-stream';
}
function fclose($stream) { $GLOBALS['trace'][] = ['close', $stream]; }
$results = [];
PHP;
        $script = str_replace('REPO_PORT_MANAGER', var_export($this->pmssRepoPath('scripts/lib/portManager.php'), true), $script);
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/network/portProbe.php', 'PortProbeFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/portManager/selection.php', 'PortProbeFixture');
        $script .= <<<'PHP'
foreach (['none', '127.0.0.1', '0.0.0.0'] as $fail) {
    $trace = []; $result = pmssNetworkPortBindIsAvailable(45678); $results[] = [$result, $trace];
}
foreach ([0, 80, 1023, 65536] as $port) {
    $trace = []; $result = pmssNetworkPortBindIsAvailable($port); $results[] = [$result, $trace];
}
foreach ([1024, 1999, 38001, 65535] as $port) {
    $trace = []; $result = pmssPortManagerPortIsAvailable($port); $results[] = [$result, $trace];
}
$fail = 'none'; $trace = [];
$results[] = [pmssPortManagerPortIsAvailable(2000), pmssPortManagerPortIsAvailable(38000), count($trace)];
echo json_encode($results);
PHP;
        $flags = STREAM_SERVER_BIND | STREAM_SERVER_LISTEN;
        $loopback = ['tcp://127.0.0.1:45678', $flags];
        $wildcard = ['tcp://0.0.0.0:45678', $flags];
        $close = ['close', 'fixture-stream'];
        $this->assertSame(array_merge([
            [true, [$loopback, $close, $wildcard, $close]],
            [false, [$loopback]], [false, [$loopback, $close, $wildcard]],
        ], array_fill(0, 8, [false, []]), [[true, true, 8]]), $this->pmssRunInlinePhpJson($script));
    }
}
