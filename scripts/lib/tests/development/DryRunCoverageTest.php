<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * ADR 0381: one scan over the product tree. A file under scripts/, etc/ or install.sh that names the --dry-run flag offers a dry
 * run, and a dry run is a promise that the command changes nothing: it needs a case that runs the real command in a mini machine
 * (MiniMachine) and lists what it changed. A file that names the flag and has no case fails here; add the case, then list the
 * file in CASES. NO_CASE_YET is the debt: files that offer the flag and still wait for their case; it only shrinks, and a file
 * cannot be in both lists.
 */
class DryRunCoverageTest extends TestCase
{
    /** Files that name the flag => [test class in this directory, case method that runs the command with it]. */
    const CASES = [
        'install.sh' => ['DryRunInstallCommandsMachineTest', 'testInstallerDryRunReportsThePlanAndTheRealRunChangesTheHost'],
        'scripts/update.php' => ['UpdateDryRunMachineTest', 'testDryRunReachesItsEndAndChangesNothingButItsLogsAndLock'],
        'scripts/terminateUser.php' => ['AccountTerminationMachineTest', 'testDryRunOfATerminationChangesNothingButItsLogs'],
        'scripts/lib/user/termination/filesystem.php' => ['AccountTerminationMachineTest', 'testDryRunOfATerminationChangesNothingButItsLogs'],
        'scripts/cron/cronSpoolCleanup.php' => ['DryRunCronCommandsMachineTest', 'testCronSpoolCleanupDryRunNamesTheOrphanSpoolAndRemovesNothing'],
        'scripts/util/homeOwnerScan.php' => ['DryRunCronCommandsMachineTest', 'testHomeOwnerScanDryRunWritesNoStateAndTheRealRunDoes'],
        'scripts/cron/cgroupBfqWeightApply.php' => ['DryRunCronCommandsMachineTest', 'testDirectBfqWeightDryRunPlansAndWritesNothing'],
        'scripts/cron/cgroupBonusCpuWeightApply.php' => ['DryRunCronCommandsMachineTest', 'testBonusCpuWeightDryRunOnlyAsksTheSliceAndTheRealRunSetsIt'],
        'scripts/cron/cgroupUserSliceMemswApply.php' => ['DryRunCronCommandsMachineTest', 'testUserSliceMemswDryRunPlansTheLimitsAndWritesNothing'],
        'scripts/cron/cgroupAccountMemswApply.php' => ['DryRunCronCommandsMachineTest', 'testAccountMemswDryRunPlansTheBoundAndWritesNothing'],
        'scripts/lib/cgroup/cliInput.php' => ['DryRunCronCommandsMachineTest', 'testUserConfigCgroupDryRunPrintsThePlanAndSetsNothing'],
        'scripts/lib/cgroup/cliDisplay.php' => ['DryRunCronCommandsMachineTest', 'testUserConfigCgroupDryRunPrintsThePlanAndSetsNothing'],
        'scripts/cron/cgroupIopsLimitApply.php' => ['DryRunIopsCronMachineTest', 'testIopsCronDryRunPrintsThePlanAndWritesNothingAndTheRealRunWritesTheCaps'],
        'scripts/lib/cgroup/directIopsCycle.php' => ['DryRunIopsCronMachineTest', 'testIopsCronDryRunPrintsThePlanAndWritesNothingAndTheRealRunWritesTheCaps'],
        'scripts/lib/userTransfer/cliParse.php' => ['DryRunInstallCommandsMachineTest', 'testUserTransferDryRunPlansTheStepsAndTheRealRunReachesForTheRemoteEnd'],
        'etc/skel/bin/dockerInstallLsio.php' => ['DryRunInstallCommandsMachineTest', 'testDockerInstallDryRunPrintsTheStepsAndTheRealRunAsksDocker'],
        'etc/skel/install-media-stack.sh' => ['DryRunMediaStackMachineTest', 'testMediaStackInstallerDryRunReachesItsEndAndChangesNothingButItsLog'],
    ];

    /** Files that name the flag and wait for a case => why. Remove an entry when its case lands. */
    const NO_CASE_YET = [
    ];

    /** @return string[] repository paths of the files that name the flag */
    private function filesNamingTheFlag(): array
    {
        $repo = dirname(__DIR__, 4);
        $found = [];
        foreach (['scripts', 'etc'] as $top) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repo.'/'.$top, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = substr($file->getPathname(), strlen($repo) + 1);
                if (!$file->isFile() || $file->isLink() || $file->getSize() > 2000000 || strpos($path, 'scripts/lib/tests/') === 0) {
                    continue;
                }
                if (strpos((string) file_get_contents($file->getPathname()), '--dry-run') !== false) {
                    $found[] = $path;
                }
            }
        }
        $found[] = 'install.sh';
        sort($found);
        return array_values(array_unique($found));
    }

    public function testEveryCommandThatOffersADryRunHasACaseOrIsListedAsWaiting(): void
    {
        $unknown = array_values(array_diff($this->filesNamingTheFlag(), array_keys(self::CASES), array_keys(self::NO_CASE_YET)));
        $this->assertSame([], $unknown, 'these files offer --dry-run and have no case that runs them in a mini machine; add one and list it in CASES: '.implode(', ', $unknown));
    }

    public function testNoListedFileHasStoppedNamingTheFlagOrIsListedTwice(): void
    {
        $naming = $this->filesNamingTheFlag();
        $stale = array_values(array_diff(array_merge(array_keys(self::CASES), array_keys(self::NO_CASE_YET)), $naming));
        $this->assertSame([], $stale, 'these listed files no longer name --dry-run; remove them from the lists: '.implode(', ', $stale));
        $this->assertSame([], array_values(array_intersect(array_keys(self::CASES), array_keys(self::NO_CASE_YET))), 'a file with a case is not waiting for one');
    }

    public function testEveryListedCaseIsATestThatExists(): void
    {
        foreach (self::CASES as $file => [$class, $method]) {
            $full = __NAMESPACE__.'\\'.$class;
            if (!class_exists($full, false)) {
                require_once __DIR__.'/'.$class.'.php';
            }
            $this->assertTrue(class_exists($full, false) && method_exists($full, $method), $file.' is listed with the case '.$class.'::'.$method.', which does not exist');
        }
    }
}
