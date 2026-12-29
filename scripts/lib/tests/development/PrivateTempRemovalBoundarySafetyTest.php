<?php
/** Verify temporary removal validation faults and literal command arguments without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class PrivateTempRemovalBoundarySafetyTest extends CaseRowsTestCase
{
    /** Validation failures must stop before either the injected or default executor. */
    public function testValidationThrowablesNeverReachEitherExecutor(): void
    {
        $phases = ['base-path', 'base-real', 'base-directory', 'base-writable',
            'link', 'target-real', 'target-directory'];
        $expected = [];
        foreach ($phases as $index => $phase) {
            array_push($expected, ...array_fill(0, 4,
                [null, true, array_slice($phases, 0, $index + 1)]));
        }
        $this->assertSame($expected, $this->pmssRunObservationCasesFixture($this->fixture(), array_fill_keys($phases, 'validation fault'), <<<'PHP'
$rows = operationFaultArgumentRows($cases, __NAMESPACE__.'\\remove', [
    ['/fixture/pmss-temp-token', 'pmss-temp-', true],
    ['/fixture/pmss-temp-token', 'pmss-temp-', false],
]);
PHP));
    }

    /** Later failures stay unreachable, preserving the exact validation throwable. */
    public function testValidationFaultsWinOverArmedLoggerAndExecutorFaults(): void
    {
        $phases = ['base-path', 'base-real', 'base-directory', 'base-writable',
            'link', 'target-real', 'target-directory'];
        $expected = [];
        foreach ($phases as $index => $phase) {
            array_push($expected, ...array_fill(0, 4,
                [null, true, array_slice($phases, 0, $index + 1)]));
        }
        $this->assertSame($expected, $this->pmssRunObservationCasesFixture($this->fixture(), $phases, <<<'PHP'
foreach ($cases as $phase) {
    foreach (['RuntimeException', 'Error'] as $kind) {
        foreach ([true, false] as $custom) {
            $primary = new $kind('validation fault');
            $GLOBALS['faults'] = [$phase => $primary, 'log' => new \Error('logger fault'),
                'available' => new \Error('availability fault'), 'execute' => new \Error('executor fault')];
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\remove',
                ['/fixture/pmss-temp-token', 'pmss-temp-', $custom]);
            $rows[] = [$result, $caught === $primary, $events];
        }
    }
}
PHP));
    }

    /** A throwing refusal logger cannot turn rejected input into a removal attempt. */
    public function testRefusalLoggerThrowablesPreserveIdentityAndPreventExecution(): void
    {
        $base = ['base-path', 'base-real', 'base-directory', 'base-writable'];
        $scope = array_merge($base, ['link', 'target-real', 'target-directory', 'log']);
        $cases = [
            ['/fixture/pmss-temp-token', '../pmss-', null, ['log']],
            ["/fixture/pmss-temp-\0", 'pmss-temp-', null, ['log']],
            ['', 'pmss-temp-', null, array_merge($base, ['log'])],
            ['/fixture/pmss-temp-token', 'pmss-temp-', '/outside/pmss-temp-token', $scope],
            ['/fixture/pmss-temp-token', 'pmss-temp-', '/fixture/nested/pmss-temp-token', $scope],
        ];
        $arguments = $expected = [];
        foreach ($cases as [$path, $prefix, $canonical, $events]) {
            foreach ([true, false] as $custom) $arguments[] = [$path, $prefix, $custom, $canonical];
            array_push($expected, ...array_fill(0, 2, [null, true, $events]));
        }
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunObservationCasesFixture($this->fixture(), $arguments, <<<'PHP'
$rows = operationFaultArgumentRows(['log' => 'logger fault'], __NAMESPACE__.'\\remove', $cases);
PHP));
    }

    /** Accepted names remain one quoted argument, including quotes and shell syntax. */
    public function testAcceptedCanonicalPathsKeepExactCommandBytesForBothExecutors(): void
    {
        $cases = [
            ['/fixture/pmss-temp-token', "rm -rf '/fixture/pmss-temp-token'"],
            ["/fixture/pmss-temp-a'b", "rm -rf '/fixture/pmss-temp-a'\\''b'"],
            ['/fixture/pmss-temp-$(fixture);*', "rm -rf '/fixture/pmss-temp-$(fixture);*'"],
            ["/fixture/pmss-temp-tail\t\n", "rm -rf '/fixture/pmss-temp-tail\t\n'"],
        ];
        $expected = [];
        foreach ($cases as [$path, $command]) {
            foreach ([true, false] as $custom) {
                $events = ['base-path', 'base-real', 'base-directory', 'base-writable',
                    'link', 'target-real', 'target-directory'];
                if (!$custom) $events[] = 'available';
                $events[] = [$custom ? 'custom' : 'default', 'fixture removal', $command];
                $expected[] = [23, $events];
            }
        }
        // The raw selector deliberately differs: only the validated canonical path is removed.
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
    foreach ([true, false] as $custom) {
        $rows[] = operationObserve(__NAMESPACE__.'\\remove',
            ['/fixture/pmss-temp-selector', 'pmss-temp-', $custom, $case[0]]);
    }
PHP));
    }

    /** Default-executor availability is checked only after all scope guards succeeded. */
    public function testAvailabilityThrowablesCannotReachTheDefaultExecutor(): void
    {
        $events = ['base-path', 'base-real', 'base-directory', 'base-writable',
            'link', 'target-real', 'target-directory', 'available'];
        $this->assertSame(array_fill(0, 2, [null, true, $events]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(operationFaultArgumentRows(['available' => 'availability fault'],
    __NAMESPACE__.'\\remove', [['/fixture/pmss-temp-token', 'pmss-temp-', false]]));
PHP));
    }

    /** Intercept scripts/lib/runtime/filesystemTemp.php probes and executors, retaining real validation. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('PrivateTempRemovalBoundaryFixture', 'scripts/lib/runtime/filesystemTemp.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'.<<<'PHP'
function sys_get_temp_dir() { return observe('base-path', '/fixture'); }
function realpath($path) {
    return observe($path === '/fixture' ? 'base-real' : 'target-real',
        $path === '/fixture' ? $path : ($GLOBALS['canonical'] ?? $path));
}
function is_dir($path) { return observe($path === '/fixture' ? 'base-directory' : 'target-directory', true); }
function is_writable($path) { return observe('base-writable', true); }
function is_link($path) { return observe('link', false); }
function function_exists($name) { return observe('available', true); }
function logMessage($message) { observe('log'); }
function runStep($description, $command) { return observe(['default', $description, $command], 23, 'execute'); }
function remove($path, $prefix, $custom, $canonical = null) {
    $GLOBALS['canonical'] = $canonical;
    return pmssRemovePrivateTempDir($path, $prefix, 'fixture removal', __NAMESPACE__.'\\logMessage',
        $custom ? static function ($description, $command) {
            return observe(['custom', $description, $command], 23, 'execute');
        } : null);
}
PHP, ['observe', 'operationObserve', 'operationFaultArgumentRows', 'operationCaptureObserve']);
    }
}
