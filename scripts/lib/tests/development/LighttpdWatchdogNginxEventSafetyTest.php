<?php
/** Verify malformed nginx observations cannot authorize watchdog recovery. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/lighttpd/watchdogNginxLog.php';
require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class LighttpdWatchdogNginxEventSafetyTest extends TestCase
{
    /** Match the PMSS suffix without opening a log or invoking system commands. */
    private function line(string $headerTime, string $status = '502', string $upstreamStatus = '502'): string
    {
        return 'fixture request pmss_status="'.$status.'" pmss_upstream_addr="127.0.0.1:25000"'
            .' pmss_upstream_status="'.$upstreamStatus.'" pmss_upstream_header_time="'.$headerTime.'"' . "\n";
    }

    /** Rejected observations must neither trigger recovery nor erase prior evidence. */
    private function assertIgnored(string $line): void
    {
        $event = \pmssLighttpdWatchdogNginxEventParse($line);
        $this->assertSame(null, $event);
        // Check both restart/reconfigure thresholds and the already-exhausted stage.
        foreach ([0, 1, 2] as $stage) {
            $users = ['fixtur01' => ['failureCycles' => 2, 'recoveryStage' => $stage]];
            $result = \pmssLighttpdWatchdogNginxStateAdvance(['users' => $users],
                $event === null ? [] : [$event], [25000 => 'fixtur01']);
            $this->assertSame(['users' => $users, 'actions' => []], $result);
        }
    }

    public function testMalformedHeaderTimesDoNotBecomeMissingHeaderEvidence(): void
    {
        foreach (['.', '..', '0.', '.5', '1..2', '1.2.3', '...', '', '1e3', '-1', '+1',
            ' 0.1', '0.1 ', "0.1\n", '0,1'] as $headerTime) {
            $this->assertIgnored($this->line($headerTime));
        }
    }

    public function testNulAnywhereCannotHideBehindValidFailureOrHealthySuffix(): void
    {
        foreach (['-', '0', '0.003'] as $headerTime) {
            $line = $this->line($headerTime);
            // Cover the prefix, every suffix field and both record edges.
            foreach (\pmssTestingNulInsertions($line) as $corrupt) {
                $this->assertIgnored($corrupt);
            }
        }
    }

    public function testValidHeaderTimesKeepResponseClassificationAndWhitespace(): void
    {
        foreach (['0', '00', '1', '0.003', '12.345', str_repeat('9', 80)] as $headerTime) {
            foreach ([['502', '502'], ['401', '401'], ['200', '200']] as $statuses) {
                $line = $this->line($headerTime, $statuses[0], $statuses[1]);
                foreach ([$line, rtrim($line, "\n"), rtrim($line, "\n")." \t\r\n"] as $raw) {
                    $this->assertSame(['port' => 25000, 'outcome' => 'healthy'],
                        \pmssLighttpdWatchdogNginxEventParse($raw));
                }
            }
        }
        $this->assertSame(['port' => 25000, 'outcome' => 'failure'],
            \pmssLighttpdWatchdogNginxEventParse($this->line('-')));
        foreach ([['200', '502'], ['502', '200'], ['504', '504']] as $statuses) {
            $this->assertIgnored($this->line('-', $statuses[0], $statuses[1]));
        }
    }
}
