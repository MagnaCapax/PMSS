<?php
/** Verify bounded target Eternals hold retries and diagnostics without account commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class UserTransferEternalHoldTest extends LibraryFixtureTestCase
{
    public function testSuccessfulHoldStopsRetriesImmediately(): void
    {
        foreach ([[0], [1, 0], [1, 1, 0]] as $codes) {
            $result = $this->hold($codes);
            $this->assertSame(0, $result['rc']);
            $this->assertSame(count($codes) * 2 - 1, count($result['calls']));
            $this->assertSame(count($codes) - 1, count($result['logs']));
            $holdCommand = $result['calls'][0][1];
            foreach ($result['calls'] as $i => [$label, $command]) {
                if ($i % 2 === 0) {
                    $this->assertSame($holdCommand, $command);
                    $this->assertStringContainsString('attempt '.(int) ($i / 2 + 1).'/3', $label);
                    $this->assertStringContainsString('eternal hold --until 1800000000', $command);
                } else {
                    $this->assertStringContainsAllStrings(['/usr/bin/timeout --kill-after=2s 5s', 'eternal list'], $command);
                }
                $this->assertStringContainsString('account:fixtur01 ', $command);
            }
        }
    }

    public function testExhaustedRetriesReturnTheLastHoldFailure(): void
    {
        foreach ([1, 124, 255] as $lastRc) {
            $result = $this->hold([1, 1, $lastRc]);
            $this->assertSame($lastRc, $result['rc']);
            $this->assertSame(6, count($result['calls']));
            $this->assertSame(3, count($result['logs']));
            $this->assertStringContainsString('attempt 3/3 failed (rc='.$lastRc.', list rc=0)', $result['logs'][2]);
        }
    }

    public function testDiagnosticFailuresDoNotMaskHoldResultsOrPreventRetries(): void
    {
        foreach ([1, 124, 137] as $listRc) {
            foreach ([[1, 0], [1, 1, 255]] as $codes) {
                $result = $this->hold($codes, $listRc, '', 'list unavailable');
                $this->assertSame(end($codes), $result['rc']);
                $this->assertStringContainsString('list rc='.$listRc.'): list unavailable', $result['logs'][0]);
            }
        }
    }

    public function testDiagnosticsCaptureBothStreamsAndBoundLargeOrEmptyOutput(): void
    {
        $result = $this->hold([1, 0], 0, "pm1 stopping\npm2 stopped", 'list warning');
        $this->assertStringContainsString('pm1 stopping pm2 stopped list warning', $result['logs'][0]);
        $result = $this->hold([1, 0], 0, '', '');
        $this->assertStringContainsString('(no output)', $result['logs'][0]);
        $result = $this->hold([1, 0], 0, str_repeat('x', 8192).'omitted');
        $this->assertStringContainsString(str_repeat('x', 8192), $result['logs'][0]);
        $this->assertFalse(strpos($result['logs'][0], 'omitted') !== false);
    }

    public function testCallerKeepsFailureFatalBeforeFinalPassAndArmsCleanup(): void
    {
        // Run the transfer execution with every outside step recorded: a failed hold must stop before the final pass,
        // and the hold flags the caller cleans up on must already be set when the failure is thrown.
        $run = function (int $sourceRc, int $targetRc): array {
            return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TransferExecutionFixture', 'scripts/lib/userTransfer/execution.php', <<<'PHP'
class RuntimeException extends \RuntimeException {}
class UserConfigStore {}
$GLOBALS['steps'] = [];
function runStep($label, $command) { $GLOBALS['steps'][] = $label; return $label === 'Holding source Eternals' ? $GLOBALS['sourceRc'] : 0; }
function pmssBuildCommand($binary, array $args) { return $binary; }
function logMessage($message) {}
function pmssUserTransferParseIdentity($stdout) { return ['rsync' => '3.2.7']; }
function pmssUserTransferReceiverConfig($user, $home, $source) { return ['uid' => 1000, 'gid' => 1000]; }
function pmssUserTransferSenderFiltersXattrs($version) { return true; }
function pmssUserTransferWriteFile($path, $contents, $mode) {}
function pmssUserTransferBuildNamespaceProbe($cfg) { return ''; }
function pmssUserTransferNamespaceRsyncAvailable($local, $remote) { return true; }
function pmssUserTransferScratchPayloads($cfg, $paths) { return []; }
function pmssUserTransferAssertSourceNotOlder($cfg, $home, $paths) {}
function pmssUserTransferSetAsidePikkumiesCheckout($cfg, $head) {}
function pmssUserTransferRecordStart($cfg, $store) {}
function pmssUserTransferRestoreUntouched($cfg, $home, $paths) {}
function pmssUserTransferRunPasses($label, $expect, $script, $passes, $min, $max) { $GLOBALS['steps'][] = $label; return 0; }
function pmssUserTransferRunsHandOver($cfg) { return true; }
function pmssUserTransferBuildEternalSourceCommand($cfg, $until) { return ''; }
function pmssUserTransferTargetEternalHold($user, $until) { $GLOBALS['steps'][] = 'target hold'; return $GLOBALS['targetRc']; }
function pmssUserTransferDockerHandover($cfg, $home, $paths, $recovery) { return 0; }
function pmssUserTransferRsyncRcTransferred($rc) { return true; }
function pmssUserTransferBuildEternalSourceOffCommand($cfg) { return ''; }
function pmssUserTransferRecordCompletion($cfg, $store) {}
PHP
                ).'$GLOBALS["sourceRc"] = '.$sourceRc.'; $GLOBALS["targetRc"] = '.$targetRc.';'
                .'$cfg = ["localUser" => "fixtur01", "mainPasses" => 1, "finalPasses" => 1, "sleepMin" => 0, "sleepMax" => 0, "printPassword" => false];'
                .'$paths = array_fill_keys(["expect", "authProbe", "identityProbe", "namespaceProbe", "sourceHoldScript", "mainScript", "finalScript"], "/fixture/x");'
                .'$source = false; $target = false; $error = null;'
                .'try { pmssUserTransferExecute($cfg, "/home/fixtur01", $paths, "pw", new UserConfigStore(), $source, $target); }'
                .' catch (\Throwable $e) { $error = [$e->getMessage(), $e->getCode()]; }'
                .'echo json_encode([$error, $source, $target, $GLOBALS["steps"]]);');
        };
        [$error, $source, $target, $steps] = $run(0, 1);
        $this->assertSame(['Could not hold target Eternals before final transfer', 1], $error);
        $this->assertSame([true, true], [$source, $target], 'both holds are marked for the caller before the failure is thrown');
        $this->assertFalse(in_array('Pulling volatile data', $steps, true), 'no final pass runs after a failed hold');
        [$error, $source, $target, $steps] = $run(1, 0);
        $this->assertSame(['Could not hold source Eternals before final transfer', 1], $error);
        $this->assertSame([true, false], [$source, $target]);
        $this->assertFalse(in_array('target hold', $steps, true) || in_array('Pulling volatile data', $steps, true));
        [$error, , , $steps] = $run(0, 0);
        $this->assertSame(null, $error);
        $this->assertTrue(in_array('Pulling volatile data', $steps, true), 'with both holds in place the final pass runs');
    }

    /** Run the real helper with intercepted account command construction, execution and logs. */
    private function hold(array $codes, int $listRc = 0, string $stdout = 'pm1 stopped', string $stderr = ''): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TransferEternalHoldFixture',
            'scripts/lib/userTransfer/eternalHold.php', <<<'PHP'
function pmssBuildUserShellNoPamCommand($user, $command) { return 'account:'.$user.' '.$command; }
function pmssLogWhitespaceCollapse($text) { return preg_replace('/\s+/', ' ', $text); }
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function runStep($label, $command) {
    $GLOBALS['calls'][] = [$label, $command];
    if (strpos($command, 'eternal list') !== false) {
        $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => $GLOBALS['stdout'], 'stderr' => $GLOBALS['stderr']];
        return $GLOBALS['listRc'];
    }
    if (!$GLOBALS['codes']) throw new \LogicException('Unexpected hold attempt');
    return array_shift($GLOBALS['codes']);
}
PHP)
            .'$codes = '.var_export($codes, true).'; $listRc = '.$listRc.';'
            .'$stdout = '.var_export($stdout, true).'; $stderr = '.var_export($stderr, true).';'
            .'$calls = $logs = []; $rc = pmssUserTransferTargetEternalHold("fixtur01", 1800000000);'
            .'echo json_encode(["rc" => $rc, "calls" => $calls, "logs" => $logs]);');
    }
}
