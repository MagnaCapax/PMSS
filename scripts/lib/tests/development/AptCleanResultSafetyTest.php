<?php
/** Verify cleanup execution and status evidence in scripts/lib/update/aptMaintenance.php without APT commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class AptCleanResultSafetyTest extends InputObservationTestCase
{
    private const EXEC = ['exec', 'fixture-env apt-get clean 2>&1'];
    private const INVALID = '[WARN] apt-get clean runner returned invalid rc; treating as failure';

    /** Partial output and even a zero status cannot replace native string evidence. */
    public function testMalformedNativeExecutionCannotCertifyCleanup(): void
    {
        foreach ([false, null, true, 0, 1, 1.5, [], ['partial']] as $execution) {
            foreach ([0, 100] as $status) {
                $this->assertSame([false, [self::EXEC,
                    ['log', '[WARN] apt-get clean execution failed; treating as failure']]],
                    $this->fixture(compact('execution', 'status') + ['output' => ['partial']]));
            }
        }
    }

    /** A cast must not turn a malformed native status into successful cleanup. */
    public function testNativeStatusRequiresIntegerEvidenceBeforeConversion(): void
    {
        foreach ([null, false, true, 0.0, 1.5, [], [0], '', '0', '00', '-0', '0suffix', "0\0", "0\n"] as $status) {
            $this->assertSame([false, [self::EXEC,
                ['log', '[WARN] apt-get clean execution failed; treating as failure']]],
                $this->fixture(['execution' => '', 'status' => $status]));
        }
    }

    /** Validate every captured row before implode() can warn or convert its contents. */
    public function testNativeCaptureRequiresArrayOfStringsBeforeJoining(): void
    {
        $captures = [null, false, true, 0, 1.5, '', 'partial'];
        foreach ([null, false, true, 0, 1.5, [], ['partial']] as $row) {
            $captures[] = [$row, 'valid'];
            $captures[] = ['valid', $row];
        }
        foreach ($captures as $output) foreach ([0, 100] as $status) {
            $this->assertSame([false, [self::EXEC,
                ['log', '[WARN] apt-get clean execution failed; treating as failure']]],
                $this->fixture(['execution' => '', 'status' => $status, 'output' => $output]));
        }
        foreach ([[], [''], ['0'], ['first', 'last'], [7 => 'first', 3 => 'last']] as $output) {
            $this->assertSame([true, [self::EXEC]],
                $this->fixture(['execution' => '', 'status' => 0, 'output' => $output]));
        }
    }

    /** Native text is execution evidence, while output rows still supply the diagnostic. */
    public function testSuccessfulNativeExecutionRetainsEmptyAndZeroLikeText(): void
    {
        foreach (['', '0', 'last output line'] as $execution) {
            $this->assertSame([true, [self::EXEC]], $this->fixture(compact('execution') + ['status' => 0]));
        }
        // Missing status evidence keeps the initialized failure code, even after successful execution.
        $this->assertSame([false, [self::EXEC, ['log', '[WARN] apt-get clean failed with rc 1']]],
            $this->fixture(['execution' => '']));
        $this->assertSame([false, [self::EXEC, ['log', "[WARN] apt-get clean failed with rc 100 (first \nsecond)"]]],
            $this->fixture(['execution' => '', 'status' => 100, 'output' => [' first ', 'second ']]));
    }

    /** Edge bytes must not disappear when an apparently numeric status is converted. */
    public function testCustomRunnerRejectsMalformedStatusBeforeIntegerConversion(): void
    {
        foreach ([null, false, true, 0.0, [], '', ' 0', '0 ', '+0', '0suffix', "0\0", "0\r", "0\n", "-0\n", "00\n", "0\n\n"] as $rc) {
            $this->assertSame([false, [['runner'], ['log', self::INVALID]]],
                $this->fixture(['custom' => true, 'result' => ['rc' => $rc, 'output' => 'ignored']]));
        }
    }

    /** Preserve legacy signed/zero-padded decimal support and nonzero diagnostics. */
    public function testCustomRunnerRetainsIntegerAndDecimalStringStatusSemantics(): void
    {
        foreach ([0, '0', '00', '-0', '-00'] as $rc) {
            $this->assertSame([true, [['runner']]],
                $this->fixture(['custom' => true, 'result' => ['rc' => $rc, 'output' => 'ignored']]));
        }
        foreach ([1, 100, -1, '01', '-01', '100', str_repeat('9', 40)] as $rc) {
            $this->assertSame([false, [['runner'], ['log', '[WARN] apt-get clean failed with rc '.(int) $rc.' (detail)']]],
                $this->fixture(['custom' => true, 'result' => ['rc' => $rc, 'output' => ' detail ']]));
        }
    }

    /** Missing fields and scalar containers use the same warning as invalid status fields. */
    public function testMalformedRunnerContainersRetainInvalidStatusFailure(): void
    {
        foreach ([null, false, true, 0, 1.5, '', '0', [], ['output' => 'partial']] as $result) {
            $this->assertSame([false, [['runner'], ['log', self::INVALID]]],
                $this->fixture(['custom' => true, 'result' => $result]));
        }
    }

    /** Both throwable families remain soft failures in native and injected execution. */
    public function testBothExecutionPathsRetainFailSoftThrowableHandling(): void
    {
        foreach ([false, true] as $custom) {
            foreach (['RuntimeException', 'Error'] as $fault) {
                $this->assertSame([false, [$custom ? ['runner'] : self::EXEC,
                    ['log', '[WARN] apt-get clean runner failed: cleanup fault']]],
                    $this->fixture(compact('custom', 'fault')));
            }
        }
    }

    /** Intercept execution and promote warnings so malformed evidence never reaches host commands. */
    private function fixture(array $state): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('AptCleanResultFixture; use \\Throwable',
            'scripts/lib/update/aptMaintenance.php', <<<'PHP'
function pmssAptDpkgEnvPrefix() { return 'fixture-env'; }
function logMessage($message) { $GLOBALS['events'][] = ['log', $message]; }
function exec($command, &$output, &$rc) {
    $GLOBALS['events'][] = ['exec', $command];
    if (isset($GLOBALS['state']['fault'])) throw $GLOBALS['fault'];
    $output = array_key_exists('output', $GLOBALS['state']) ? $GLOBALS['state']['output'] : [];
    if (array_key_exists('status', $GLOBALS['state'])) $rc = $GLOBALS['state']['status'];
    return $GLOBALS['state']['execution'];
}
PHP
            , ['observe'])
            .'$GLOBALS["state"] = '.var_export($state, true).';'.<<<'PHP'
$GLOBALS['events'] = [];
$class = $GLOBALS['state']['fault'] ?? 'RuntimeException';
$GLOBALS['fault'] = new $class('cleanup fault');
$runner = empty($GLOBALS['state']['custom']) ? null : static function () {
    $GLOBALS['events'][] = ['runner'];
    if (isset($GLOBALS['state']['fault'])) throw $GLOBALS['fault'];
    return $GLOBALS['state']['result'];
};
$result = pmssAptRunClean(__NAMESPACE__.'\logMessage', $runner);
echo json_encode([$result, $GLOBALS['events']]);
PHP
        );
    }
}
