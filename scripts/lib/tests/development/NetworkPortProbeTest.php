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
    return strpos($address, $GLOBALS['fail']) !== false ? false : \fopen('php://memory', 'w+');
}
function fclose($stream) { $GLOBALS['trace'][] = ['close', 'fixture-stream']; return \fclose($stream); }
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

    /** Use live memory streams while intercepting bind results and close acknowledgements. */
    private function safetyFixture(): string
    {
        return 'namespace PortProbeSafetyFixture; require_once '
            .var_export($this->pmssRepoPath('scripts/lib/portManager.php'), true).';'.<<<'PHP'
function stream_socket_server($address, &$errno, &$error, $flags) {
    $GLOBALS['binds'][] = [$address, $flags, $errno, $error];
    return $GLOBALS['servers'][count($GLOBALS['binds']) - 1];
}
function fclose($stream) {
    $GLOBALS['closes'][] = get_resource_type($stream);
    \fclose($stream);
    if (isset($GLOBALS['fault'])) throw $GLOBALS['fault'];
    return $GLOBALS['closeResults'][count($GLOBALS['closes']) - 1];
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/network/portProbe.php', 'PortProbeSafetyFixture');
    }

    public function testMalformedOrRetiredBindResultsStopBeforeCloseOrNextAddress(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->safetyFixture().<<<'PHP'
$retired = \fopen('php://memory', 'w+'); \fclose($retired);
$checks = [];
foreach ([false, null, true, 0, 1, 1.0, '', 'fixture-stream', [], new \stdClass(), $retired] as $invalid) {
    foreach ([0, 1] as $position) {
        $memory = \fopen('php://memory', 'w+');
        $servers = [$memory, $memory]; $servers[$position] = $invalid;
        $binds = []; $closes = []; $closeResults = [true, true];
        $checks[] = pmssNetworkPortBindIsAvailable(45678) === false
            && count($binds) === $position + 1 && count($closes) === $position;
        // The unvisited second stream remains owned by this fixture.
        if (is_resource($memory)) \fclose($memory);
    }
}
echo json_encode($checks);
PHP);
        $this->assertSame(array_fill(0, 22, true), $rows);
    }

    public function testOnlyNativeCloseSuccessAllowsTheProbeToContinue(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->safetyFixture().<<<'PHP'
$checks = [];
foreach ([true, false, null, 0, 1, 0.0, 1.0, '', '1', [], new \stdClass()] as $evidence) {
    foreach ([0, 1] as $position) {
        $servers = [\fopen('php://memory', 'w+'), \fopen('php://memory', 'w+')];
        $binds = []; $closes = []; $closeResults = [true, true]; $closeResults[$position] = $evidence;
        $checks[] = pmssNetworkPortBindIsAvailable(45678) === ($evidence === true)
            && count($binds) === ($evidence === true ? 2 : $position + 1)
            && $closes === array_fill(0, count($binds), 'stream');
        foreach ($servers as $stream) if (is_resource($stream)) \fclose($stream);
    }
}
// Close faults retain their identity and stop before the wildcard probe.
foreach ([new \RuntimeException('close fault'), new \Error('close fault')] as $fault) {
    $servers = [\fopen('php://memory', 'w+')]; $binds = []; $closes = [];
    try { pmssNetworkPortBindIsAvailable(45678); $checks[] = false; }
    catch (\Throwable $caught) { $checks[] = $caught === $fault && count($binds) === 1 && $closes === ['stream']; }
}
echo json_encode($checks);
PHP);
        $this->assertSame(array_fill(0, 24, true), $rows);
    }
}
