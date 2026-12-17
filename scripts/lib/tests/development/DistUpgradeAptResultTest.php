<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/update/distUpgrade.php';

/**
 * The apt phase of a dist-upgrade must report failure when apt fails, so update.php stops with
 * EXIT_DIST instead of logging "Dist-upgrade complete" on a host that never upgraded.
 */
class DistUpgradeAptResultTest extends FunctionObservationTestCase
{
    public function testOnlyTheFullUpgradeResultDecidesTheAptPhase(): void
    {
        foreach ([
            'all succeed' => [[], true],
            'upgrade recovered' => [['ENV apt-get upgrade' => [1, 0]], true],
            // full-upgrade can resolve what upgrade could not
            'upgrade still failing, full-upgrade ok' => [['ENV apt-get upgrade' => [1, 1]], true],
            'full-upgrade recovered' => [['ENV apt-get full-upgrade' => [1, 0]], true],
            'full-upgrade still failing' => [['ENV apt-get full-upgrade' => [100, 100]], false],
            'full-upgrade lock timeout' => [['ENV apt-get full-upgrade' => [null]], false],
            'recovery lock timeout' => [['ENV apt-get full-upgrade' => [1], 'ENV apt-get -f install -y' => [null]], false],
            'initial update lock timeout' => [['ENV apt-get update' => [null]], false],
        ] as $scenario => [$rcs, $expected]) {
            $run = $this->runAptPhase($rcs);
            $this->assertSame($expected, $run['result'], $scenario);
            $failed = in_array('[ERROR] dist-upgrade: full-upgrade still failing after recovery', $run['logs'], true);
            $this->assertSame(!$expected && $scenario !== 'initial update lock timeout', $failed, $scenario.': error line');
        }
    }

    public function testFailedFullUpgradeSkipsAutoremove(): void
    {
        $run = $this->runAptPhase(['ENV apt-get full-upgrade' => [100, 100]]);
        $this->assertSame(2, count(array_keys($run['commands'], 'ENV apt-get full-upgrade', true)));
        $this->assertFalse(in_array('ENV apt-get autoremove -y', $run['commands'], true));
    }

    public function testDistUpgradeChecksTheReachedReleaseBeforeContinuing(): void
    {
        // os-release is cached per run; the check must read the file again after apt has replaced it, and stop unless Debian 12 was reached.
        foreach ([
            // [apt reports success, release in os-release after apt] => [exit code, boot readiness reached]
            'upgraded' => [true, '12', 0, true],
            'apt succeeded but the release did not change' => [true, '11', 1, false],
            'apt failed although the release file now says 12' => [false, '12', 1, false],
        ] as $scenario => [$aptOk, $onDisk, $rc, $finished]) {
            $run = $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('DistUpgradeReachedRelease', ['pmssRunDistUpgrade'],
                '$GLOBALS["aptOk"] = '.var_export($aptOk, true).'; $GLOBALS["onDisk"] = '.var_export($onDisk, true).';'
                .'$GLOBALS["disk"] = "11"; $GLOBALS["cache"] = null; $GLOBALS["events"] = [];'
                .'function requireRoot() {} function getDistroName() { return "debian"; }'
                .'function getDistroVersion() { return $GLOBALS["cache"] ?? ($GLOBALS["cache"] = $GLOBALS["disk"]); }'
                .'function pmssResolveTargetVersion($target) { return "12"; }'
                .'function pmssResolveDistUpgradeStep($current, $max) { return ["action" => "upgrade", "from" => "11", "to" => "12", "message" => ""]; }'
                .'function pmssExecuteUpgrade() { $GLOBALS["disk"] = $GLOBALS["onDisk"]; return $GLOBALS["aptOk"]; }'
                .'function pmssResetOsReleaseCache() { $GLOBALS["cache"] = null; }'
                .'function logMessage($message) {}'
                .'function pmssEnsureInitrdAfterDistUpgrade() { $GLOBALS["events"][] = "initrd"; }'
                .'function pmssVerifyDistUpgradeBootReadiness() { $GLOBALS["events"][] = "boot-readiness"; }'
                .'function pmssRemoveLegacyWireguardDkms($from, $to) {} function pmssRewriteSources($from, $to) {} function pmssEnsureLibcryptBeforeUpgrade($from, $to) {}'
                .'function pmssRepairNginxAfterDistUpgrade() {} function pmssEnsureFuseOverlayfsAfterDistUpgrade($next) {} function pmssRepairDockerRootlessAfterDistUpgrade($next) {}'
                .'function pmssEnsureBootDefaults(...$arguments) {}', [])
                .'echo json_encode(["rc" => pmssRunDistUpgrade("12"), "events" => $GLOBALS["events"]]);');
            $this->assertSame($rc, $run['rc'], $scenario);
            $this->assertSame($finished, in_array('boot-readiness', $run['events'], true), $scenario);
            // A stopped upgrade still leaves a bootable kernel behind.
            $this->assertSame(!$finished, in_array('initrd', $run['events'], true) && $run['rc'] === 1, $scenario);
        }
    }

    public function testAptStepsGetTheirOwnDeadlineAndRestoreTheCallersOne(): void
    {
        foreach ([
            // [apt override, caller override, active deadline, throwable class or null]
            'default two hours, caller unset' => [null, null, '7200', null],
            'default two hours, caller set' => [null, '900', '7200', null],
            'override' => ['14400', '900', '14400', null],
            'leading zeroes, zero caller' => ['014400', '0', '14400', null],
            'no deadline' => ['0', null, '0', null],
            'empty caller' => [null, '', '7200', null],
            'invalid override' => ['invalid', null, '7200', null],
            'exception' => [null, '900', '7200', \RuntimeException::class],
            'error' => [null, null, '7200', \Error::class],
        ] as $scenario => [$aptTimeout, $callerTimeout, $seen, $throw]) {
            // Exercise scripts/lib/runtime/commandEnvironment.php through the locked wrapper with a recording runner.
            $run = $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('DistUpgradeAptDeadline',
                ['pmssCommandWithTimeout', 'pmssDistUpgradeAptTimeoutSeconds', 'pmssDistUpgradeRunLockedCommand'],
                'require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'
                .($aptTimeout === null ? 'putenv("PMSS_DIST_UPGRADE_APT_TIMEOUT");' : 'putenv("PMSS_DIST_UPGRADE_APT_TIMEOUT='.$aptTimeout.'");')
                .($callerTimeout === null ? 'putenv("PMSS_COMMAND_TIMEOUT");' : 'putenv("PMSS_COMMAND_TIMEOUT='.$callerTimeout.'");')
                .'$GLOBALS["seen"] = null; $GLOBALS["throw"] = '.var_export($throw, true).';'
                .'function pmssEnvReadDigits($key) { return (($v = getenv($key)) !== false && ctype_digit($v)) ? (int) $v : null; }'
                .'function pmssDistUpgradeWaitForLocksOrLog($message) { return true; }'
                .'function runCommand($command, $verbose, $logger, $tty) { $GLOBALS["seen"] = (string) getenv("PMSS_COMMAND_TIMEOUT"); if ($class = $GLOBALS["throw"]) { throw new $class("x"); } return 0; }',
                [], ["'runCommand'" => var_export('DistUpgradeAptDeadline\\runCommand', true)])
                .'[$rc, $error] = pmssTestingOperationCapture(__NAMESPACE__."\\\\pmssDistUpgradeRunLockedCommand", ["apt-get full-upgrade", "lock"]);'
                .'$after = getenv("PMSS_COMMAND_TIMEOUT");'
                .'echo json_encode(["rc" => $error === null ? $rc : get_class($error), "seen" => $GLOBALS["seen"], "after" => $after === false ? "unset" : $after]);');
            $this->assertSame(['rc' => $throw ?? 0, 'seen' => $seen, 'after' => $callerTimeout ?? 'unset'], $run, $scenario);
        }
    }

    /** Run the real apt-phase functions against scripted command results. */
    private function runAptPhase(array $rcs): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('DistUpgradeAptResult',
            ['pmssExecuteUpgrade', 'pmssRunUpgradeWithRecovery'],
            '$GLOBALS["rcs"] = '.var_export($rcs, true).'; $GLOBALS["commands"] = []; $GLOBALS["logs"] = [];'
            .'function pmssDistUpgradeAptEnv() { return ["ENV", false]; }'
            .'function pmssDistUpgradeAptCommand($env, $action) { return $env." apt-get ".$action; }'
            .'function logMessage($message) { $GLOBALS["logs"][] = $message; }'
            .'function pmssDistUpgradeRunLockedCommand($command, $lockMessage, $inheritTty = false) {'
            .'  $GLOBALS["commands"][] = $command;'
            .'  if (!empty($GLOBALS["rcs"][$command])) { return array_shift($GLOBALS["rcs"][$command]); }'
            .'  return 0; }', [])
            .'echo json_encode(["result" => pmssExecuteUpgrade(), "commands" => $GLOBALS["commands"], "logs" => $GLOBALS["logs"]]);');
    }
}
