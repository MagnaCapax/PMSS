<?php
/** Verify raw NUL rejection before iptables normalization without firewall or log operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/network/iptables.php';

class NetworkIptablesRawInputSafetyTest extends TestCase
{
    private const RULE = '-A OUTPUT -j ACCEPT';

    /** Export scripts/lib/network/iptables.php and rules.php helpers beside isolated host shims. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('NetworkIptablesRawInputFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/network/iptables.php', true).';'.<<<'PHP'
function exec($command, &$output, &$rc) {
    observe(['exec', $command], null, 'exec');
    $output = [];
    $rc = $GLOBALS['status'] ?? 0;
}
function networkIptablesLog($level, $message) { observe(['log', $level, $message], null, 'log'); }
PHP;
        return $script.\pmssTestingFunctionExports([
            'networkIptablesCommandSafe', 'networkRunIptables', 'networkParseMonitoringCommands',
        ], 'NetworkIptablesRawInputFixture');
    }

    public function testRunnerRejectsNulAtEveryNormalizationBoundary(): void
    {
        $rules = ["\0".self::RULE, self::RULE."\0", " \t\0".self::RULE."\0\r\n",
            "-A OUTPUT\0 -j ACCEPT", self::RULE."\0suffix", "\0", " \0\t"];
        $script = $this->fixture().'$rules = '.var_export($rules, true).';'.<<<'PHP'
$rows = [];
foreach ($rules as $rule) {
    $rows[] = operationObserve('pmssTestingStdoutCapture',
        [__NAMESPACE__.'\\networkRunIptables', [$rule]]);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($rules as $rule) {
            $expected[] = [[null, ''], [['log', 'ERROR', 'rejected unsafe iptables rule: '.trim($rule)]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testRunnerPreservesValidCommandsStdoutAndExitLogging(): void
    {
        $rules = [self::RULE, ' '.self::RULE, self::RULE."\t", " \t".self::RULE."\r\n",
            '-F INPUT', '-t nat -A POSTROUTING -j MASQUERADE'];
        $script = $this->fixture().'$rules = '.var_export($rules, true).';'.<<<'PHP'
$rows = [];
foreach ($rules as $rule) {
    foreach ([0, 1, 124] as $status) {
        $GLOBALS['status'] = $status;
        $rows[] = operationObserve('pmssTestingStdoutCapture',
            [__NAMESPACE__.'\\networkRunIptables', [$rule]]);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($rules as $rule) {
            $command = '/sbin/iptables '.trim($rule);
            foreach ([0, 1, 124] as $status) {
                $events = [['exec', $command]];
                if ($status !== 0) $events[] = ['log', 'ERROR', $command];
                $expected[] = [[null, 'Executing: '.$command."\n"], $events];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testParserRejectsCorruptLinesAndRetainsValidNeighbors(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$rule = '-A OUTPUT -j ACCEPT';
foreach (['', 'iptables ', 'sbin/iptables ', '/sbin/iptables '] as $prefix) {
    $line = $prefix.$rule;
    foreach (["\0".$line, $line."\0", " \t\0".$line."\0\r", $prefix."\0".$rule,
        $prefix."-A OUTPUT\0 -j ACCEPT", $line."\0suffix"] as $corrupt) {
        $raw = " # comment\r\niptables -F OUTPUT\n".$corrupt
            ."\r\n\t/sbin/iptables -A INPUT -j DROP\r\n".$line."\n".$line;
        $rows[] = operationObserve(__NAMESPACE__.'\\networkParseMonitoringCommands', [$raw]);
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 24, [['-A INPUT -j DROP', self::RULE, self::RULE], []]),
            $this->pmssRunInlinePhpJson($script));
    }
}
