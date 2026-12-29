<?php
/** Verify ioping target refusal and valid command forwarding without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

class IopingTargetInputSafetyTest extends InputObservationTestCase
{
    public function testMalformedTargetsStopBeforeAcquisitionAcrossAllWrappers(): void
    {
        $this->assertSame(array_fill(0, 20, [[null, null, null], []]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['-', '--', '--help', '-W', '-c1000000', '--interval=0', "-\npath",
    "\0/fixture", "/fixture\0", "/fix\0ture"] as $target) {
    foreach ([false, true] as $keep) {
        $rows[] = operationObserve(static function () use ($target, $keep) {
            return [pmssIopingProbeOutput($target, $keep), pmssIopingAverageMs($target), pmssIopingMedianMs($target, $keep)];
        });
    }
}
PHP)));
    }

    public function testMissingAndBlankTargetsStillReturnUnavailableWithoutCapture(): void
    {
        $this->assertSame(array_fill(0, 4, [null, [['lookup', 'ioping']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, '', ' ', "\t\n"] as $target) $rows[] = operationObserve(__NAMESPACE__.'\\pmssIopingProbeOutput', [$target]);
PHP)));
    }

    public function testFailedLockNameReplacementStopsAllConsumersBeforeLockOrCapture(): void
    {
        $events = array_merge(...array_fill(0, 3, ['lookup', 'quote', 'lookup', 'replace']));
        $this->assertSame([array_fill(0, 100, [[null, null, null], $events]), 0, true],
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$GLOBALS['flock'] = $GLOBALS['replacementFailed'] = true;
$stream = \fopen('php://memory', 'w+');
$text = \pmssTestingStringableValue('', new \RuntimeException('unexpected lock conversion'));
// Non-text observations must neither choose a shared fallback lock nor run conversion hooks.
foreach ([null, false, true, 0, 1.5, [], ['name'], new \stdClass(), $text, $stream] as $GLOBALS['replacementResult']) {
foreach (['/', '/0', '/fixture/data', './-name', "/fixture/space 'path"] as $target) {
    foreach ([false, true] as $keep) {
        [$results, $events] = operationObserve(static function () use ($target, $keep) {
            return [pmssIopingProbeOutput($target, $keep), pmssIopingAverageMs($target), pmssIopingMedianMs($target, $keep)];
        });
        $rows[] = [$results, array_column($events, 0)];
    }
}
}
$observation = [$rows, \ftell($stream), \is_resource($stream)];
\fclose($stream);
PHP, '$observation')));
    }

    public function testMissingFlockDoesNotNeedLockNameReplacement(): void
    {
        $this->assertSame(['time=2 ms', ['lookup', 'quote', 'lookup', 'capture']],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['replacementFailed'] = true;
[$result, $events] = operationObserve(__NAMESPACE__.'\\pmssIopingProbeOutput', ['/fixture/data']);
echo json_encode([$result, array_column($events, 0)]);
PHP));
    }

    public function testLockNameReplacementFaultRetainsItsIdentity(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['flock'] = true;
PHP."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([new \RuntimeException('replacement fault'), new \Error('replacement fault')] as $fault) {
    $GLOBALS['faults'] = ['replace' => $fault];
    [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssIopingProbeOutput', ['/fixture/data']);
    $rows[] = $caught === $fault;
}
PHP)));
    }

    public function testValidTargetsKeepCommandBytesKeepFlagLockAndTimeout(): void
    {
        // Check original bytes: leading spaces are path bytes, and ./ protects dash-named paths.
        $targets = ['/', '/0', '/fixture/data', 'relative/data', './-name', "/fixture/space 'path",
            ' -relative', 'relative/-child'];
        $expected = [];
        foreach ([false, true] as $flock) {
            foreach ($targets as $target) {
                foreach ([false, true] as $keep) {
                    $argv = ['/fixture/bin/ioping', '-c', '60', '-i', '0.1', '-w', '12'];
                    if ($keep) $argv[] = '-k';
                    $argv = array_merge($argv, ['-D', $target]);
                    $command = implode(' ', array_map('escapeshellarg', $argv));
                    $events = [['lookup', 'ioping'], ['quote', $argv], ['lookup', 'flock']];
                    if ($flock) {
                        $name = 'pmss-ioping-'.(preg_replace('#[^A-Za-z0-9]+#', '-', trim($target, '/')) ?: 'root').'.lock';
                        $events[] = ['replace', '#[^A-Za-z0-9]+#', '-', trim($target, '/')];
                        $events[] = ['lock', $name];
                        $command = "'/fixture/bin/flock' -xn -E 75 '/fixture/probe.lock' ".$command;
                    }
                    $events[] = ['capture', $command, 60];
                    $expected[] = ['time=2 ms', $events];
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->fixture().'$targets = '.var_export($targets, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $GLOBALS['flock'])
foreach ($targets as $target) {
    foreach ([false, true] as $keep) $rows[] = operationObserve(__NAMESPACE__.'\\pmssIopingProbeOutput', [$target, $keep]);
}
PHP)));
    }

    /** Intercept scripts/lib/runtime/ioping.php acquisition while using real quoting helpers. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('IopingTargetInputFixture', 'scripts/lib/runtime/ioping.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCommandPath($name) {
    return observe(['lookup', $name], $name === 'flock' && !$GLOBALS['flock'] ? '' : '/fixture/bin/'.$name, 'lookup');
}
function pmssCommandArgvShellQuote($argv) {
    observe(['quote', $argv], null, 'quote');
    return \pmssCommandArgvShellQuote($argv);
}
function preg_replace($pattern, $replacement, $subject) {
    $result = !empty($GLOBALS['replacementFailed']) ? ($GLOBALS['replacementResult'] ?? null) : \preg_replace($pattern, $replacement, $subject);
    return observe(['replace', $pattern, $replacement, $subject], $result, 'replace');
}
function pmssRuntimeLockPath($name) { return observe(['lock', $name], '/fixture/probe.lock', 'lock'); }
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => " time=2 ms\n", 'stderr' => ''], 'capture');
}
$GLOBALS['flock'] = false;
PHP
            .'require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).';');
    }
}
