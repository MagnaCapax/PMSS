<?php
/** Verify deadline environment writes in scripts/lib/runtime/commandEnvironment.php without changing the environment. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class RuntimeCommandTimeoutEnvironmentSafetyTest extends LibraryFixtureTestCase
{
    /** Refuse an unusable saved environment before mutation, callbacks or attempted restoration. */
    public function testMalformedReadsCannotAuthorizeEnvironmentWritesOrWork(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixture().TextContainerTestCase::pmssTextContainerSource('900', <<<'PHP'
    $failures = [];
    foreach (array_merge([null, true, 0, 1, -1, 0.0, 1.5, INF, -INF, NAN], $containers) as $key => $prior) {
        [$result, $error] = run($prior, [true, true]);
        $unchanged = $GLOBALS['active'] === $prior
            || (is_float($prior) && is_nan($prior) && is_nan($GLOBALS['active']));
        if ($result !== null || !$error instanceof \RuntimeException
            || $error->getMessage() !== 'Unable to read command timeout override'
            || $GLOBALS['events'] !== [['get', 'PMSS_COMMAND_TIMEOUT']] || $GLOBALS['writes'] !== 0
            || !$unchanged || !is_resource($stream) || ftell($stream) !== 0) $failures[] = $key;
    }
    return $failures;
PHP)));
    }

    public function testFailedWritesCannotAuthorizeCallbackOrSuccessfulCompletion(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().TextContainerTestCase::pmssTextContainerSource('1', <<<'PHP'
    $failures = [];
    $invalid = array_merge([false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true'], $containers);
    foreach ([false, '', '0', '900'] as $prior) foreach (['install', 'restore'] as $phase) {
        foreach ($invalid as $key => $value) {
            [$result, $error] = run($prior, $phase === 'install' ? [$value, true] : [true, $value]);
            $expected = [['get', 'PMSS_COMMAND_TIMEOUT'], ['put', 'PMSS_COMMAND_TIMEOUT=37']];
            if ($phase === 'restore') {
                $expected[] = ['callback', '37', ['argument', 0, false, null]];
                $expected[] = ['put', $prior === false ? 'PMSS_COMMAND_TIMEOUT' : 'PMSS_COMMAND_TIMEOUT='.$prior];
            }
            if ($result !== null || !$error instanceof \RuntimeException
                || $error->getMessage() !== 'Unable to '.($phase === 'install' ? 'set' : 'restore').' command timeout override'
                || $GLOBALS['events'] !== $expected || $GLOBALS['active'] !== ($phase === 'install' ? $prior : '37')
                || !is_resource($stream) || ftell($stream) !== 0) $failures[] = [$prior, $phase, $key];
        }
    }
    return $failures;
PHP)));
    }

    public function testNativeSuccessPreservesResultsArgumentsAndExactPreviousValues(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, '', '0', '900', ' 0900 '] as $prior) foreach ([-1, 0, 37] as $seconds) {
    foreach ([null, false, true, 0, 17, 'value', ['value'], new \stdClass()] as $value) {
        [$result, $error] = run($prior, [true, true], $value, null, null, $seconds);
        if ($result !== $value || $error !== null || $GLOBALS['active'] !== $prior
            || $GLOBALS['events'] !== [['get', 'PMSS_COMMAND_TIMEOUT'], ['put', 'PMSS_COMMAND_TIMEOUT='.$seconds],
                ['callback', (string) $seconds, ['argument', 0, false, null]],
                ['put', $prior === false ? 'PMSS_COMMAND_TIMEOUT' : 'PMSS_COMMAND_TIMEOUT='.$prior]]) {
            $rows[] = [$prior, $seconds, gettype($value)];
        }
    }
}
PHP)));
    }

    public function testObservationAndCallbackFaultsRetainIdentityAndCleanupOrder(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $kind) foreach ([false, '', '900'] as $prior) {
    foreach (['get', 'install', 'callback', 'restore'] as $phase) foreach ([false, true] as $restore) {
        $fault = new $kind('deadline fault');
        [$result, $error] = run($prior, [true, $restore], 17, $phase, $fault);
        $expected = [['get', 'PMSS_COMMAND_TIMEOUT']];
        if ($phase !== 'get') $expected[] = ['put', 'PMSS_COMMAND_TIMEOUT=37'];
        if ($phase === 'callback' || $phase === 'restore') {
            $expected[] = ['callback', '37', ['argument', 0, false, null]];
            $expected[] = ['put', $prior === false ? 'PMSS_COMMAND_TIMEOUT' : 'PMSS_COMMAND_TIMEOUT='.$prior];
        }
        $active = $phase === 'get' || $phase === 'install' || ($phase === 'callback' && $restore) ? $prior : '37';
        if ($result !== null || $error !== $fault || $GLOBALS['events'] !== $expected || $GLOBALS['active'] !== $active) {
            $rows[] = [$kind, $prior, $phase, $restore];
        }
    }
}
PHP)));
    }

    /** Intercept every environment operation; no command or real environment mutation occurs. */
    private function fixture(): string
    {
        return $this->pmssLibraryFixture('TimeoutEnvironmentFixture', 'scripts/lib/runtime/commandEnvironment.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function getenv($key) {
    $GLOBALS['events'][] = ['get', $key];
    if ($GLOBALS['phase'] === 'get') throw $GLOBALS['fault'];
    return $GLOBALS['active'];
}
function putenv($assignment) {
    $GLOBALS['events'][] = ['put', $assignment];
    $index = $GLOBALS['writes']++;
    if ($GLOBALS['phase'] === ($index === 0 ? 'install' : 'restore')) throw $GLOBALS['fault'];
    $result = $GLOBALS['statuses'][$index];
    if ($result === true) {
        $pair = explode('=', $assignment, 2);
        $GLOBALS['active'] = $pair[1] ?? false;
    }
    return $result;
}
function run($prior, $statuses, $value = 17, $phase = null, $fault = null, $seconds = 37) {
    $GLOBALS['active'] = $prior; $GLOBALS['statuses'] = $statuses;
    $GLOBALS['phase'] = $phase; $GLOBALS['fault'] = $fault;
    $GLOBALS['events'] = []; $GLOBALS['writes'] = 0;
    return \pmssTestingOperationCapture(__NAMESPACE__.'\pmssCommandWithTimeout', [$seconds,
        static function (...$arguments) use ($value) {
            $GLOBALS['events'][] = ['callback', $GLOBALS['active'], $arguments];
            if ($GLOBALS['phase'] === 'callback') throw $GLOBALS['fault'];
            return $value;
        }, ['argument', 0, false, null]]);
}
PHP);
    }
}
