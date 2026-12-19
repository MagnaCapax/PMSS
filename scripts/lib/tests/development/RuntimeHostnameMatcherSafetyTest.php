<?php
/** Verify hostname matcher evidence, grammar and probe order without host access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class RuntimeHostnameMatcherSafetyTest extends InputObservationTestCase
{
    public function testWhitespaceMatcherFailureRefusesBeforeIpv4OrShapeChecks(): void
    {
        // Even IPv4 must not bypass an unavailable whitespace check.
        $this->assertSame(array_fill(0, 12, [false, ['space']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['results']['space'] = false;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['node', 'node.example.test', 'Node-01.Example.Test', '192.0.2.1', "node\n", 'node..test'] as $hostname) {
    foreach ([true, false] as $allow) $rows[] = hostnameObserve($hostname, $allow);
}
PHP)));
    }

    public function testOnlyNativeMatcherResultsAuthorizeFurtherValidation(): void
    {
        // Truthy and falsey malformed observations cannot stand in for PCRE's integer results.
        $expected = array_merge(array_fill(0, 7, [false, ['space']]),
            array_fill(0, 10, [false, ['space', 'ipv4', 'shape']]));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, true, '0', '1', [], new \stdClass(), 0.0] as $result) {
    $GLOBALS['results'] = ['space' => $result];
    $rows[] = hostnameObserve();
}
foreach ([false, null, 0, true, '1', 2, [], new \stdClass(), 1.0, -1] as $result) {
    $GLOBALS['results'] = ['shape' => $result];
    $rows[] = hostnameObserve();
}
PHP)));
    }

    public function testNativeResultsRetainHostnameGrammarAndIpv4Policy(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$maximum = str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);
foreach ([
    ['node', true, true], ['Node-01.Example.Test', true, true], ['a', true, true],
    ['192.0.2.1', true, false], ['999.999.999.999', true, true], [$maximum, true, true],
    ['', false, false], [$maximum.'e', false, false], [str_repeat('a', 64).'.test', false, false],
    ['-node.test', false, false], ['node-.test', false, false], ['node..test', false, false],
    ['.node.test', false, false], ['node.test.', false, false], ['node_test', false, false],
    ['node/test', false, false], ['2001:db8::1', false, false], ["n\xc3\xb6de.test", false, false],
    ["node\n", false, false], ["node\r\n", false, false], ["node\tname", false, false],
    [' node', false, false], ["\0node", false, false], ["node\0", false, false],
] as $index => [$hostname, $allowed, $denied]) {
    foreach ([true, false] as $allow) {
        if (hostnameObserve($hostname, $allow)[0] !== ($allow ? $allowed : $denied)) $rows[] = [$index, $allow];
    }
}
PHP)));
    }

    public function testMalformedIpv4EvidenceCannotAuthorizeOrFallThroughToHostnameMatching(): void
    {
        // Failed IPv4 observations must not certify either an address or an invalid DNS name.
        $this->assertSame(array_fill(0, 48, [false, ['space', 'ipv4']]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, true, 0, 1, -1, 0.0, 1.0, '', '192.0.2.2', [], ['192.0.2.1'], new \stdClass()] as $result) {
    $GLOBALS['results'] = ['ipv4' => $result];
    foreach (['192.0.2.1', 'node/example.test'] as $hostname) {
        foreach ([true, false] as $allow) $rows[] = hostnameObserve($hostname, $allow);
    }
}
PHP)));
    }

    public function testShortCircuitOrderAndNativeMatchesStayUnchanged(): void
    {
        $this->assertSame([[false, []], [false, ['space']], [false, ['space']],
            [true, ['space', 'ipv4']], [false, ['space', 'ipv4']],
            [true, ['space', 'ipv4', 'shape']]], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode([hostnameObserve(''), hostnameObserve(str_repeat('a', 254)), hostnameObserve("node\n"),
    hostnameObserve('192.0.2.1'), hostnameObserve('192.0.2.1', false), hostnameObserve()]);
PHP));
    }

    public function testObservationThrowablesRetainIdentityAndStopLaterProbes(): void
    {
        $expected = [];
        foreach ([['space'], ['space', 'ipv4'], ['space', 'ipv4', 'shape']] as $events) {
            foreach ([0, 1] as $kind) $expected[] = [null, true, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(operationFaultRows(array_fill_keys(['space', 'ipv4', 'shape'], 'matcher fault'),
    __NAMESPACE__.'\\pmssHostnameIsValid', ['node.example.test']));
PHP));
    }

    /** Intercept scripts/lib/runtime/filesystemHost.php with child-local observation shims. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('RuntimeHostnameMatcherFixture', 'scripts/lib/runtime/filesystemHost.php',
            \pmssTestingMatcherResultSource('array_key_exists($phase, $GLOBALS[\'results\'])', '$GLOBALS[\'results\'][$phase]',
                '$phase = $pattern === \'/\\s/\' ? \'space\' : \'shape\'; observe($phase);').<<<'PHP'
$GLOBALS['results'] = [];
function filter_var($value, $filter, $flags) {
    observe('ipv4');
    return array_key_exists('ipv4', $GLOBALS['results']) ? $GLOBALS['results']['ipv4'] : \filter_var($value, $filter, $flags);
}
function hostnameObserve($hostname = 'node.example.test', $allow = true) {
    return operationObserve(__NAMESPACE__.'\\pmssHostnameIsValid', [$hostname, $allow]);
}
PHP
        , ['observe', 'operationObserve', 'operationFaultRows', 'warningsThrow']);
    }
}
