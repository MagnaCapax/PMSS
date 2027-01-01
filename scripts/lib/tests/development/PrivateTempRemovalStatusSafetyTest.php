<?php
/** Verify private workspace cleanup runner statuses without filesystem mutations or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../runtime/filesystem.php';

class PrivateTempRemovalStatusSafetyTest extends FunctionObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    /** A zero-looking object or resource cannot certify cleanup or invoke conversion/stream operations. */
    public function testContainerStatusesKeepFailureWithoutConversionOrStreamConsumption(): void
    {
        $this->assertSame([array_merge(array_fill(0, 9, [1, $this->events('custom')]), [0]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture()
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'
            .TextContainerTestCase::pmssTextContainerRowsSource('0', <<<'PHP'
    \fwrite($stream, 'borrowed'); \rewind($stream);
    foreach ($containers as $status) $rows[] = removalObserve($status);
    $rows[] = \ftell($stream);
PHP)));
    }

    public function testMalformedStatusesCannotCertifySuccessfulCleanup(): void
    {
        $this->assertSame([array_fill(0, 15, [1, $this->events('custom')]), true, 0], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('fixture');
try {
    foreach ([null, false, true, 0.0, 1.5, INF, NAN, '', '0', '23', 'failure', [], [0],
        new \stdClass(), $stream] as $status) $rows[] = removalObserve($status);
    $live = is_resource($stream);
    $position = \ftell($stream);
} finally {
    \fclose($stream);
}
PHP, '[$rows, $live, $position]'));
    }

    public function testIntegerStatusesKeepTheirValuesAndCommandBytes(): void
    {
        $cases = $expected = [];
        foreach ([0, 1, 23, 126, 255, -1, PHP_INT_MIN, PHP_INT_MAX] as $status) {
            foreach (['custom', 'default'] as $mode) {
                $cases[] = [$status, $mode];
                $expected[] = [$status, $this->events($mode)];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$status, $mode] = $case;
    $rows[] = removalObserve($status, $mode);
PHP)
        ));
    }

    public function testScopeRefusalAndMissingDefaultExecutorKeepFailureHandling(): void
    {
        $validate = $this->events('custom')[0];
        $this->assertSame([[1, [$validate]], [1, [$validate]], [1, [$validate,
            ['log', '[WARN] Unable to remove private temporary directory; runStep unavailable']]],
            [0, $this->events('custom')]], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$GLOBALS['canonical'] = null;
$rows = [removalObserve(0), removalObserve(0, 'default')];
$GLOBALS['canonical'] = '/fixture/pmss-temp-token';
$GLOBALS['available'] = false;
$rows[] = removalObserve(0, 'default');
// An explicit runner does not depend on the default executor being loaded.
$rows[] = removalObserve(0);
PHP));
    }

    /** A scope refusal bypasses diagnostics and both executors even with pending faults. */
    public function testScopeRefusalIgnoresPendingLoggerAndExecutorFaults(): void
    {
        $this->assertSame(array_fill(0, 4, [1, [$this->events('custom')[0]]]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$GLOBALS['canonical'] = null;
$GLOBALS['available'] = false;
foreach (['RuntimeException', 'Error'] as $type) {
    $GLOBALS['faults'] = ['log' => new $type('unreachable logger fault'),
        'execute' => new $type('unreachable executor fault')];
    foreach (['custom', 'default'] as $mode) $rows[] = removalObserve(0, $mode);
}
PHP));
    }

    public function testExecutorExceptionsAndErrorsPropagateWithoutRetry(): void
    {
        $this->assertSame(array_merge(array_fill(0, 2, [null, true, $this->events('custom')]),
            array_fill(0, 2, [null, true, $this->events('default')])), $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (['custom', 'default'] as $mode) {
    array_push($rows, ...operationFaultRows(['execute' => 'fixture execution fault'],
        __NAMESPACE__.'\\removalObserve', [0, $mode]));
}
PHP));
    }

    /** A diagnostic fault cannot authorize a fallback command when runStep is unavailable. */
    public function testUnavailableExecutorLoggerFaultsPropagateWithoutRemoval(): void
    {
        $events = [$this->events('custom')[0],
            ['log', '[WARN] Unable to remove private temporary directory; runStep unavailable']];
        $this->assertSame(array_fill(0, 2, [null, true, $events]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$GLOBALS['available'] = false;
$rows = operationFaultRows(['log' => 'fixture logger fault'],
    __NAMESPACE__.'\\removalObserve', [0, 'default']);
PHP));
    }

    /** Expected validation and exactly one executor call, including shell quoting. */
    private function events(string $mode): array
    {
        return [['validate', '/fixture/pmss-temp-token', 'pmss-temp-'],
            [$mode, 'fixture removal', "rm -rf '/fixture/pmss-temp-token'"]];
    }

    /** Export scripts/lib/runtime/filesystemTemp.php cleanup with isolated validation and executors. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('PrivateTempRemovalStatusFixture', ['pmssRemovePrivateTempDir'],
            <<<'PHP'
function pmssPrivateTempDirRealpath($path, $prefix, $logger) {
    return observe(['validate', $path, $prefix], $GLOBALS['canonical'], 'validate');
}
function function_exists($name) { return $GLOBALS['available']; }
function logMessage($message) { observe(['log', $message], null, 'log'); }
function runStep($description, $command) { return execute('default', $description, $command); }
function execute($mode, $description, $command) {
    return observe([$mode, $description, $command], $GLOBALS['status'], 'execute');
}
function removalObserve($status, $mode = 'custom') {
    $GLOBALS['status'] = $status;
    return operationObserve(__NAMESPACE__.'\\pmssRemovePrivateTempDir',
        ['/fixture/pmss-temp-token', 'pmss-temp-', 'fixture removal',
            __NAMESPACE__.'\\logMessage',
            $mode === 'default' ? null : static function ($description, $command) {
                return execute('custom', $description, $command);
            }]);
}
$GLOBALS['canonical'] = '/fixture/pmss-temp-token';
$GLOBALS['available'] = true;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['operationFaultRows', 'observe', 'operationObserve']);
    }
}
