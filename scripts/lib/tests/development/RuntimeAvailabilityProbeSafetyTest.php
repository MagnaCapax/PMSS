<?php
/** Verify runtime availability evidence without executable or systemd host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

final class RuntimeAvailabilityProbeSafetyTest extends CaseRowsTestCase
{
    /** Load the real gates beside intercepted probes; retain global runtime dependencies. */
    private function fixtureScript(): string
    {
        return $this->pmssInputObservationFixture('RuntimeAvailabilityFixture', 'scripts/lib/runtime/system.php', 'require_once '
            .var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function shell_exec($command) { return observe(['lookup', $command], $GLOBALS['resolved'], 'lookup'); }
function is_executable($path) { return observe(['executable', $path], $GLOBALS['evidence'], 'executable'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['evidence'], 'directory'); }
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve'], ['commandLookup.php']);
    }

    public function testOnlyNativeTrueEstablishesExecutableOrRuntimeAvailability(): void
    {
        // Both probes reject containers without conversion hooks or input-stream consumption.
        $this->assertSame([[array_fill(0, 110, true), 0], true, false, 0, 0, 0],
            $this->pmssRunTextContainerFixture($this->fixtureScript(), '1', <<<'PHP'
    $checks = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $GLOBALS['evidence']) {
        // Successful discovery retains legacy trimming and the exact lookup command.
        $GLOBALS['resolved'] = " \t/fixture/bin/php\r\n";
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', [' php ']) === [
            $GLOBALS['evidence'] === true ? '/fixture/bin/php' : '',
            [['lookup', "command -v 'php' 2>/dev/null"], ['executable', '/fixture/bin/php']],
        ];
        foreach ([null, '/fixture/systemd'] as $path) {
            $checks[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable', $path === null ? [] : [$path]) === [$GLOBALS['evidence'] === true,
                [['directory', $path ?? '/run/systemd/system']]];
        }
        // A refused observation must not poison either gate's next native success.
        $GLOBALS['evidence'] = true;
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', ['php']) === ['/fixture/bin/php',
            [['lookup', "command -v 'php' 2>/dev/null"], ['executable', '/fixture/bin/php']]];
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable') === [true, [['directory', '/run/systemd/system']]];
    }
    return [$checks, ftell($stream)];
PHP));
    }

    public function testInvalidRuntimePathsNeverReachTheDirectoryProbe(): void
    {
        $this->assertSame(array_fill(0, 36, true), $this->pmssRunCaseRowsFixture($this->fixtureScript().<<<'PHP'
// Even a successful probe must not certify invalid bytes; faults detect any accidental probe.
$GLOBALS['evidence'] = true;
PHP, ['', "\0", "\0/fixture/systemd", "/fixture/\0systemd", "/fixture/systemd\0", "/fixture/systemd\0/other"], <<<'PHP'
    foreach (\pmssTestingFaults('pending directory probe', true) as $pending) {
        $GLOBALS['faults'] = ['directory' => $pending];
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable', [$case]) === [false, []];
        $GLOBALS['faults'] = [];
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable') === [true, [['directory', '/run/systemd/system']]];
    }
PHP));
    }

    public function testValidRuntimePathsRetainExactBytesAndNativeEvidencePolicy(): void
    {
        $this->assertSame(array_fill(0, 36, true), $this->pmssRunCaseRowsFixture($this->fixtureScript(),
            [true, false, null, 0, 1, '1'], <<<'PHP'
    $evidence = $case;
    // Preserve relative paths, separators and whitespace rather than normalizing the caller's path.
    foreach (['/fixture/systemd', 'relative/systemd', '/', '/fixture/systemd/', ' /fixture/systemd ', "\t/fixture/systemd\n"] as $path) {
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable', [$path]) === [
            $evidence === true, [['directory', $path]],
        ];
    }
PHP));
    }

    public function testInvalidLookupInputsAndCapturesNeverReachTheExecutableProbe(): void
    {
        $this->assertSame([[array_fill(0, 75, true), 0], true, false, 0, 0, 0],
            $this->pmssRunTextContainerFixture($this->fixtureScript(), '/fixture/bin/php', <<<'PHP'
    $checks = [];
    $GLOBALS['evidence'] = true;
    foreach (\pmssTestingFaults('pending lookup or executable probe', true) as $pending) {
        $GLOBALS['resolved'] = '/fixture/bin/php';
        $GLOBALS['faults'] = ['lookup' => $pending, 'executable' => $pending];
        foreach (['', '../php', 'php;id', "php\0", "php\nother"] as $binary) {
            $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', [$binary]) === ['', []];
        }
        $GLOBALS['faults'] = ['executable' => $pending];
        foreach (array_merge([null, false, true, 0, 1, '', 'relative/php', "/fixture/php\0",
            "/fixture/php\nwarning", "/fixture/php\rwarning"], $containers) as $GLOBALS['resolved']) {
            $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', ['php']) === ['', [['lookup', "command -v 'php' 2>/dev/null"]]];
        }
        $GLOBALS['faults'] = [];
        $GLOBALS['resolved'] = '/fixture/bin/php';
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', ['php']) === ['/fixture/bin/php',
            [['lookup', "command -v 'php' 2>/dev/null"], ['executable', '/fixture/bin/php']]];
    }
    return [$checks, ftell($stream)];
PHP));
    }

    public function testProbeFaultsRetainIdentityAndOrderAndFreshCallsRecover(): void
    {
        $this->assertSame(array_fill(0, 20, true), $this->pmssRunCaseRowsFixture($this->fixtureScript(),
            ['lookup', 'executable', 'directory'], <<<'PHP'
    $GLOBALS['resolved'] = " \t/fixture/bin/php\r\n";
    $GLOBALS['evidence'] = true;
    $operation = __NAMESPACE__.($case === 'directory' ? '\\pmssSystemdRuntimeAvailable' : '\\pmssCommandPath');
    $arguments = $case === 'directory' ? [] : [' php '];
    $complete = $case === 'directory' ? [['directory', '/run/systemd/system']]
        : [['lookup', "command -v 'php' 2>/dev/null"], ['executable', '/fixture/bin/php']];
    foreach (\pmssTestingFaultPairs('probe fault', $case === 'lookup' ? 'pending executable fault' : null) as [$failure, $pending]) {
        // Later probe faults cannot replace the original lookup throwable or add events.
        $GLOBALS['faults'] = [$case => $failure];
        if ($case === 'lookup') $GLOBALS['faults']['executable'] = $pending;
        [$result, $caught, $events] = operationCaptureObserve($operation, $arguments);
        $rows[] = $result === null && $caught === $failure
            && $events === ($case === 'lookup' ? array_slice($complete, 0, 1) : $complete);
        // The same callable must be usable immediately after the injected fault.
        $GLOBALS['faults'] = [];
        $rows[] = operationObserve($operation, $arguments) === [$case === 'directory' ? true : '/fixture/bin/php', $complete];
    }
PHP));
    }
}
