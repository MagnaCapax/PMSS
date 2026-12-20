<?php
/** Cover kernel bind probe extraction and allocator range policy with socket-free shims. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class NetworkPortProbeTest extends LibraryFixtureTestCase
{
    public function testBothAddressesAndAllocatorPolicyRemainIntactWithoutOpeningSockets(): void
    {
        $flags = STREAM_SERVER_BIND | STREAM_SERVER_LISTEN;
        $loopback = ['tcp://127.0.0.1:45678', $flags];
        $wildcard = ['tcp://0.0.0.0:45678', $flags];
        $close = ['close', 'fixture-stream'];
        $this->assertSame(array_merge([
            [true, [$loopback, $close, $wildcard, $close]],
            [false, [$loopback]], [false, [$loopback, $close, $wildcard]],
        ], array_fill(0, 8, [false, []]), [[true, true, 8]]),
            $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('PortProbeFixture', 'scripts/lib/network/portProbe.php',
                'require_once '.var_export($this->pmssRepoPath('scripts/lib/portManager.php'), true).";\n".<<<'PHP'
function stream_socket_server($address, &$errno, &$error, $flags) {
    $GLOBALS['trace'][] = [$address, $flags];
    return strpos($address, $GLOBALS['fail']) !== false ? false : \fopen('php://memory', 'w+');
}
function fclose($stream) { $GLOBALS['trace'][] = ['close', 'fixture-stream']; return \fclose($stream); }
PHP
            , ['../portManager/selection.php']).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['none', '127.0.0.1', '0.0.0.0'] as $fail) {
    $trace = []; $result = pmssNetworkPortBindIsAvailable(45678); $rows[] = [$result, $trace];
}
foreach ([0, 80, 1023, 65536] as $port) {
    $trace = []; $result = pmssNetworkPortBindIsAvailable($port); $rows[] = [$result, $trace];
}
foreach ([1024, 1999, 38001, 65535] as $port) {
    $trace = []; $result = pmssPortManagerPortIsAvailable($port); $rows[] = [$result, $trace];
}
$fail = 'none'; $trace = [];
$rows[] = [pmssPortManagerPortIsAvailable(2000), pmssPortManagerPortIsAvailable(38000), count($trace)];
PHP)));
    }

    /** Use live memory streams while intercepting bind results and close acknowledgements. */
    private function safetyFixture(): string
    {
        return $this->pmssLibraryFixture('PortProbeSafetyFixture', 'scripts/lib/network/portProbe.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/portManager.php'), true).';'.<<<'PHP'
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
PHP);
    }

    public function testMalformedOrRetiredBindResultsStopBeforeCloseOrNextAddress(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->safetyFixture().<<<'PHP'
$retired = \fopen('php://memory', 'w+'); \fclose($retired);
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, 0, 1, 1.0, '', 'fixture-stream', [], new \stdClass(), $retired] as $invalid) {
    foreach ([0, 1] as $position) {
        $memory = \fopen('php://memory', 'w+');
        $servers = [$memory, $memory]; $servers[$position] = $invalid;
        $binds = []; $closes = []; $closeResults = [true, true];
        $rows[] = pmssNetworkPortBindIsAvailable(45678) === false
            && count($binds) === $position + 1 && count($closes) === $position;
        // The unvisited second stream remains owned by this fixture.
        if (is_resource($memory)) \fclose($memory);
    }
}
PHP));
        $this->assertSame(array_fill(0, 22, true), $rows);
    }

    public function testOnlyNativeCloseSuccessAllowsTheProbeToContinue(): void
    {
        $rows = $this->pmssRunInlinePhpJson($this->safetyFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([true, false, null, 0, 1, 0.0, 1.0, '', '1', [], new \stdClass()] as $evidence) {
    foreach ([0, 1] as $position) {
        $servers = [\fopen('php://memory', 'w+'), \fopen('php://memory', 'w+')];
        $binds = []; $closes = []; $closeResults = [true, true]; $closeResults[$position] = $evidence;
        $rows[] = pmssNetworkPortBindIsAvailable(45678) === ($evidence === true)
            && count($binds) === ($evidence === true ? 2 : $position + 1)
            && $closes === array_fill(0, count($binds), 'stream');
        foreach ($servers as $stream) if (is_resource($stream)) \fclose($stream);
    }
}
// Close faults retain their identity and stop before the wildcard probe.
foreach ([new \RuntimeException('close fault'), new \Error('close fault')] as $fault) {
    $servers = [\fopen('php://memory', 'w+')]; $binds = []; $closes = [];
    try { pmssNetworkPortBindIsAvailable(45678); $rows[] = false; }
    catch (\Throwable $caught) { $rows[] = $caught === $fault && count($binds) === 1 && $closes === ['stream']; }
}
PHP));
        $this->assertSame(array_fill(0, 24, true), $rows);
    }
}
