<?php
/** Verify private workspace cleanup runner statuses without filesystem mutations or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once __DIR__.'/../../testing/processFixture.php';

class PrivateTempRemovalStatusSafetyTest extends TestCase
{
    public function testMalformedStatusesCannotCertifySuccessfulCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('fixture');
$rows = [];
try {
    foreach ([null, false, true, 0.0, 1.5, INF, NAN, '', '0', '23', 'failure', [], [0],
        new \stdClass(), $stream] as $status) $rows[] = removalObserve($status);
    $live = is_resource($stream);
    $position = \ftell($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $live, $position]);
PHP;
        $this->assertSame([array_fill(0, 15, [1, $this->events('custom')]), true, 0],
            $this->pmssRunInlinePhpJson($script));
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
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$status, $mode]) $rows[] = removalObserve($status, $mode);
echo json_encode($rows);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testScopeRefusalAndMissingDefaultExecutorKeepFailureHandling(): void
    {
        $script = $this->fixture().<<<'PHP'
$GLOBALS['canonical'] = null;
$rows = [removalObserve(0), removalObserve(0, 'default')];
$GLOBALS['canonical'] = '/fixture/pmss-temp-token';
$GLOBALS['available'] = false;
$rows[] = removalObserve(0, 'default');
// An explicit runner does not depend on the default executor being loaded.
$rows[] = removalObserve(0);
echo json_encode($rows);
PHP;
        $validate = $this->events('custom')[0];
        $this->assertSame([[1, [$validate]], [1, [$validate]], [1, [$validate,
            ['log', '[WARN] Unable to remove private temporary directory; runStep unavailable']]],
            [0, $this->events('custom')]], $this->pmssRunInlinePhpJson($script));
    }

    public function testExecutorExceptionsAndErrorsPropagateWithoutRetry(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['custom', 'default'] as $mode) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        $GLOBALS['failure'] = new $kind('fixture execution fault');
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\removalObserve', [0, $mode]);
        $rows[] = [$result, $caught === $GLOBALS['failure'], $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(array_fill(0, 2, [null, true, $this->events('custom')]),
            array_fill(0, 2, [null, true, $this->events('default')])), $this->pmssRunInlinePhpJson($script));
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
        $script = \PMSS\Testing\ProcessFixture\source('PrivateTempRemovalStatusFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssPrivateTempDirRealpath($path, $prefix, $logger) {
    return observe(['validate', $path, $prefix], $GLOBALS['canonical'], 'validate');
}
function function_exists($name) { return $GLOBALS['available']; }
function logMessage($message) { observe(['log', $message], null, 'log'); }
function runStep($description, $command) { return execute('default', $description, $command); }
function execute($mode, $description, $command) {
    observe([$mode, $description, $command], null, 'execute');
    if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
    return $GLOBALS['status'];
}
function removalObserve($status, $mode = 'custom') {
    $GLOBALS['status'] = $status;
    return operationObserve(__NAMESPACE__.'\\pmssRemovePrivateTempDir',
        ['/fixture/pmss-temp-token', 'pmss-temp-', 'fixture removal',
            static function ($message) { logMessage($message); },
            $mode === 'default' ? null : static function ($description, $command) {
                return execute('custom', $description, $command);
            }]);
}
$GLOBALS['canonical'] = '/fixture/pmss-temp-token';
$GLOBALS['available'] = true;
$GLOBALS['failure'] = null;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssRemovePrivateTempDir'], 'PrivateTempRemovalStatusFixture');
    }
}
