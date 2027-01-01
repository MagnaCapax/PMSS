<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** Exercise real recovery control flow with every package command and clock stubbed. */
class DpkgBaselineRecoveryTest extends LibraryFixtureTestCase
{
    public function testBaselineApplicationKeepsStagingCommandAndCleanupOrder(): void
    {
        $result = $this->fixture(['install' => [0], 'warnings' => true, 'fuse' => true]);
        $this->assertTrue($result['ok']);
        $this->assertSame([
            ['Refreshing dpkg availability database', ' apt-cache dumpavail | dpkg --merge-avail'],
            ['read', '/fixture/selections'],
            ['sanitize', ['alpha install'], 12],
            ['stage', ['alpha install']],
            ['summary'],
            ['Applying dpkg selection baseline', "dpkg --set-selections < '/fixture/staged'"],
            ['Installing packages from selection baseline', 'apt-get dselect-upgrade -y'],
            ['unlink', '/fixture/staged'],
            ['fuse-query'],
            ['Holding fuse3 to block the fuse2 conflict-removal cascade (GH#643)', ' apt-mark hold fuse3 || true'],
            ['WARN', 'Dpkg selection baseline contained ignored entries; proceeding with remaining packages', 0],
        ], $result['trace']);
    }

    public function testMissingBaselineDoesNothingAndReturnsSuccess(): void
    {
        $result = $this->fixture(['baseline' => null]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'trace' => []], $result);
    }

    public function testApplicationReleasesStagedSelectionsBeforePropagatingThrowables(): void
    {
        foreach (['RuntimeException', 'Error'] as $class) {
            foreach ([
                'summary', 'Applying dpkg selection baseline', 'Installing packages from selection baseline',
                'Completing pending dpkg configuration', 'Attempting apt fix-broken install (dpkg baseline)',
                'Retrying package selection install', '[ERROR] Package baseline installation still failing after retry',
            ] as $boundary) {
                $result = $this->fixture(['throwAt' => $boundary, 'throwClass' => $class, 'install' => [100, 100]]);
                $this->pmssAssertArraySubsetSame(['sameFailure' => true, 'cleaned' => true], $result, $boundary.': ');
                $this->assertSame(['unlink', '/fixture/staged'], end($result['trace']));
                $this->assertSame(1, count(array_filter($result['trace'], static function (array $row): bool {
                    return $row[0] === 'unlink';
                })));
            }
            // No staged file exists when the availability command fails.
            $result = $this->fixture(['throwAt' => 'Refreshing dpkg availability database', 'throwClass' => $class]);
            $this->pmssAssertArraySubsetSame(['sameFailure' => true, 'cleaned' => false], $result);
        }
    }

    public function testFailedStagingRefusesRawBaselineBeforeSummaryAndPackageWrites(): void
    {
        $result = $this->fixture(['stage' => null]);
        $this->assertFalse($result['ok']);
        $this->assertSame(['Refreshing dpkg availability database', 'read', 'sanitize', 'stage'], array_column($result['trace'], 0));
        $this->assertFalse($result['cleaned']);
        $this->assertSame(['[ERROR] Refusing to apply raw dpkg selections baseline after sanitized baseline staging failed'], $result['logs']);
    }

    public function testUnreadableAndEmptyPlansKeepRawPathAndDoNotStage(): void
    {
        foreach ([['lines' => false], ['sanitised' => []]] as $options) {
            $result = $this->fixture($options + ['install' => [0]]);
            $this->pmssAssertArraySubsetSame(['ok' => true, 'cleaned' => false], $result);
            $this->assertSame([], array_values(array_filter($result['trace'], static function (array $row): bool { return $row[0] === 'stage'; })));
            $this->assertTrue(in_array(['Applying dpkg selection baseline', "dpkg --set-selections < '/fixture/selections'"], $result['trace'], true));
        }
    }

    public function testFailedSetSelectionsStillInstallsButKeepsFailedResult(): void
    {
        foreach ([[0], [100, 0]] as $install) {
            $result = $this->fixture(['setRc' => 1, 'install' => $install]);
            $this->pmssAssertArraySubsetSame(['ok' => false, 'cleaned' => true], $result);
            $this->assertSame('install', $result['actions'][0]);
        }
    }

    public function testSystemdMaskAndFailedConfigureKeepUnmaskAndRetryOrder(): void
    {
        foreach (['masked', 'enabled'] as $state) {
            $result = $this->fixture(['systemd' => true, 'unit' => $state, 'configure' => [1]]);
            $unmasks = array_values(array_filter($result['trace'], static function (array $row): bool {
                return strpos((string) ($row[1] ?? ''), 'systemctl unmask') === 0;
            }));
            $expected = $state === 'masked' ? [['command', 'systemctl unmask proftpd.service']] : [];
            $expected[] = ['Unmasking proftpd for dpkg retry', 'systemctl unmask proftpd.service || true'];
            $this->assertSame($expected, $unmasks);
            $this->assertSame(['install', 'configure', 'proftpd', 'fix', 'install'], $result['actions']);
        }
    }

    public function testTimeoutAndOrdinaryFailureConfigureDpkgBeforeFixBrokenAndRetry(): void
    {
        foreach ([124, 100, 137] as $rc) {
            $result = $this->fixture(['install' => [$rc, 0]]);
            $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['install', 'configure', 'fix', 'install'], 'time' => 2], $result);
            $this->pmssAssertMessagesContain($result['logs'], 'dpkg lock cleared');
        }
    }

    public function testSuccessfulBaselineNeedsNoRecovery(): void
    {
        $result = $this->fixture(['install' => [0]]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['install'], 'sleeps' => []], $result);
    }

    public function testFailedFixBrokenCompletesDpkgAgainBeforeRetry(): void
    {
        foreach ([100, 124] as $rc) {
            $result = $this->fixture(['fix' => [$rc]]);
            $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['install', 'configure', 'fix', 'configure', 'install'], 'time' => 4], $result);
        }
    }

    public function testReinstallRequiredPackagesAreReinstalledBeforeConfigure(): void
    {
        // iUR: unpack killed mid-way (hypervisor power-off); configure and fix-broken both refuse it until reinstalled.
        $status = "ii  alpha\niUR php8.2-gd\niHR libbeta:amd64\nrc  gamma\n";
        $result = $this->fixture(['install' => [100, 0], 'status' => $status]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['install', 'reinstall', 'configure', 'fix', 'install']], $result);
        $this->assertTrue(in_array(['Reinstalling packages dpkg marks reinstall-required', "apt-get install --reinstall -y 'php8.2-gd' 'libbeta:amd64'"], $result['trace'], true));
    }

    public function testNoReinstallStepWithoutReinstallRequiredPackages(): void
    {
        $result = $this->fixture(['install' => [100, 0], 'status' => "ii  alpha\niU  beta\n"]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['install', 'configure', 'fix', 'install']], $result);
    }

    public function testBusyLockStopsRecoveryWithinSixtySeconds(): void
    {
        $result = $this->fixture(['release' => 1000]);
        $this->pmssAssertArraySubsetSame(['ok' => false, 'actions' => ['install'], 'time' => 60], $result);
        $this->pmssAssertMessagesContain($result['logs'], 'did not clear within 60 seconds');
        $this->assertTrue($result['cleaned'], 'staged selections must be cleaned even when locks stay busy');
    }

    public function testConfigureTimeoutWaitsBeforeProftpdFallbackAndApt(): void
    {
        $result = $this->fixture(['configure' => [124]]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['install', 'configure', 'proftpd', 'fix', 'install'], 'time' => 4], $result);
    }

    public function testBusyLockAfterFixBrokenPreventsBaselineRetry(): void
    {
        $result = $this->fixture(['fix' => [124], 'fixRelease' => 1000]);
        $this->pmssAssertArraySubsetSame(['ok' => false, 'actions' => ['install', 'configure', 'fix'], 'time' => 62], $result);
    }

    public function testFailedRetryReturnsFalseAndLogsReason(): void
    {
        $result = $this->fixture(['install' => [124, 100]]);
        $this->assertFalse($result['ok']);
        $this->pmssAssertMessagesContain($result['logs'], 'still failing after retry');
    }

    public function testStep2RecoveryConfiguresBeforeReapplyingBaseline(): void
    {
        $result = $this->fixture(['entry' => 'step2', 'install' => [0], 'busy' => 2]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'actions' => ['configure', 'fix', 'reapply', 'install'], 'time' => 2], $result);
    }

    public function testStep2BusyLockSkipsFixBrokenAndReapplyAndReportsFailure(): void
    {
        $result = $this->fixture(['entry' => 'step2', 'busy' => 1000]);
        $this->pmssAssertArraySubsetSame(['ok' => false, 'actions' => [], 'time' => 60], $result);
        $this->assertSame('dpkg_baseline', $result['json'][0]['reason']);
    }

    public function testWaitBudgetClampsFinalSleepAndChecksAllLockPaths(): void
    {
        foreach ([0, 1, 7] as $budget) {
            $result = $this->fixture(['entry' => 'wait', 'busy' => 1000, 'budget' => $budget]);
            $this->pmssAssertArraySubsetSame(['ok' => false, 'time' => $budget], $result);
        }
        foreach (['/var/lib/dpkg/lock', '/var/lib/dpkg/lock-frontend', '/var/lib/apt/lists/lock', '/var/cache/apt/archives/lock'] as $lock) {
            $result = $this->fixture(['entry' => 'wait', 'busy' => 2, 'lock' => $lock]);
            $this->pmssAssertArraySubsetSame(['ok' => true, 'time' => 5], $result);
        }
    }

    public function testMissingFuserRetainsWarningFallback(): void
    {
        $result = $this->fixture(['entry' => 'wait', 'fuser' => false]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'sleeps' => [],
            'logs' => ['[WARN] dist-upgrade: fuser not available; skipping dpkg lock checks']], $result);
    }

    /** ADR 0386: the identical retry fails on a MediaArea fetch, so one install runs without that source. */
    public function testRetryFailingOnMediaareaFetchRunsOnceWithoutThatSource(): void
    {
        $fetchError = "W: Some index files failed\nE: Failed to fetch https://mediaarea.net/repo/deb/debian/pool/x.deb  File has unexpected size (1 != 2). Mirror sync in progress?\n";
        $result = $this->fixture(['install' => [100, 100, 0], 'installStderr' => [$fetchError, $fetchError]]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'excluded' => 'mediaarea.net'], $result);
        $this->assertSame(3, count(array_keys($result['actions'], 'install', true)));
        $this->assertTrue(in_array(['Retrying package selection install without the mediaarea.net source',
            "apt-get -o Dir::Etc::sourcelist='/fixture/sources' dselect-upgrade -y"], $result['trace'], true));
        $this->assertTrue(in_array(['unlink', '/fixture/sources'], $result['trace'], true));
        $this->assertSame(1, count(preg_grep('/^\[WARN\] mediaarea\.net source excluded for this run/', $result['logs'])));
        $this->assertSame([], preg_grep('/still failing after retry/', $result['logs']));
    }

    /** A transient fault the identical retry clears keeps today's converged result; no filtered attempt. */
    public function testIdenticalRetryStillRescuesATransientMediaareaFault(): void
    {
        $result = $this->fixture(['install' => [100, 0], 'installStderr' => ["E: Failed to fetch https://mediaarea.net/x.deb  503\n"]]);
        $this->pmssAssertArraySubsetSame(['ok' => true, 'excluded' => ''], $result);
        $this->assertSame([], array_values(array_filter($result['trace'], static function (array $row): bool { return $row[0] === 'stage-sources'; })));
    }

    /** No `E:` line naming the host (other source, host only on a Get or W line, no staged copy): today's failure. */
    public function testOtherFailuresKeepTodaysFailedRetry(): void
    {
        foreach ([
            [["E: Failed to fetch http://deb.debian.org/x.deb\n", "E: Failed to fetch http://deb.debian.org/x.deb\n"], '/fixture/sources'],
            [['', "Get:22 https://mediaarea.net/repo libzen0v5\nW: Failed to fetch https://mediaarea.net/x.deb\n"], '/fixture/sources'],
            [['', "E: Failed to fetch https://mediaarea.net/x.deb\n"], null],
        ] as $i => [$stderr, $sources]) {
            $result = $this->fixture(['install' => [100, 100, 0], 'installStderr' => $stderr, 'sources' => $sources]);
            $this->pmssAssertArraySubsetSame(['ok' => false, 'excluded' => ''], $result, "case $i: ");
            $this->assertSame(2, count(array_keys($result['actions'], 'install', true)), "case $i: ");
            $this->assertSame(1, count(preg_grep('/still failing after retry/', $result['logs'])), "case $i: ");
        }
    }

    /** A filtered attempt that also fails keeps the failed result and still removes the staged copy. */
    public function testFailedFilteredAttemptKeepsFailureAndRemovesStagedSources(): void
    {
        $fetchError = "E: Failed to fetch https://mediaarea.net/x.deb\n";
        $result = $this->fixture(['install' => [100, 100, 100], 'installStderr' => [$fetchError, $fetchError, '']]);
        $this->pmssAssertArraySubsetSame(['ok' => false, 'excluded' => ''], $result);
        $this->assertSame(3, count(array_keys($result['actions'], 'install', true)));
        $this->assertTrue(in_array(['unlink', '/fixture/sources'], $result['trace'], true));
    }

    /** Recovery refused (lock never cleared): no identical retry and no filtered attempt. */
    public function testRefusedRecoveryStartsNoFilteredAttempt(): void
    {
        $result = $this->fixture(['install' => [100], 'installStderr' => ["E: Failed to fetch https://mediaarea.net/x.deb\n"],
            'fix' => [124], 'fixRelease' => 1000]);
        $this->pmssAssertArraySubsetSame(['ok' => false, 'actions' => ['install', 'configure', 'fix']], $result);
        $this->assertSame([], array_values(array_filter($result['trace'], static function (array $row): bool { return $row[0] === 'stage-sources'; })));
    }

    /** Recovery and all non-install steps retain the original override, including zero and unset. */
    public function testOnlyTheThreeSelectionInstallsGetTheLongerDeadline(): void
    {
        $installs = ['Installing packages from selection baseline', 'Retrying package selection install',
            'Retrying package selection install without the mediaarea.net source'];
        foreach ([null, '', '0', '900', '14400'] as $timeout) {
            $error = "E: Failed to fetch https://mediaarea.net/x.deb\n";
            $result = $this->fixture(['timeout' => $timeout, 'install' => [100, 100, 0], 'installStderr' => [$error, $error]]);
            $this->assertTrue($result['ok']);
            $this->assertSame($timeout ?? false, $result['timeout']);
            $seen = [];
            foreach ($result['deadlines'] as [$description, $seconds]) {
                $install = in_array($description, $installs, true);
                $this->assertSame($install ? ($timeout === '14400' ? '14400' : '7200') : ($timeout ?? false), $seconds, $description);
                if ($install) $seen[] = $description;
            }
            $this->assertSame($installs, $seen);
        }
    }

    /** Each install scope must unwind before the existing recovery and cleanup paths run. */
    public function testEverySelectionInstallRestoresTheDeadlineAfterThrowables(): void
    {
        foreach ([null, '', '0', '900', '14400'] as $timeout) foreach (['RuntimeException', 'Error'] as $class) {
            foreach (['Installing packages from selection baseline', 'Retrying package selection install',
                'Retrying package selection install without the mediaarea.net source'] as $boundary) {
                $error = "E: Failed to fetch https://mediaarea.net/x.deb\n";
                $result = $this->fixture(['timeout' => $timeout, 'throwAt' => $boundary, 'throwClass' => $class,
                    'install' => [100, 100, 0], 'installStderr' => [$error, $error]]);
                $this->assertTrue($result['sameFailure']);
                $this->assertSame($timeout ?? false, $result['timeout']);
                $this->assertSame([$boundary, $timeout === '14400' ? '14400' : '7200'], end($result['deadlines']));
            }
        }
    }

    private function fixture(array $options): array
    {
        $script = ' require_once '
            .var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function time() { return $GLOBALS['clock']; }
function sleep($seconds) { $GLOBALS['sleeps'][] = $seconds; $GLOBALS['clock'] += $seconds; }
function pmssCommandPath($name) { return $GLOBALS['options']['fuser'] ? '/fixture/fuser' : ''; }
function exec($command, &$output, &$rc) {
    if (strpos($command, 'db:Status-Abbrev') !== false) {
        $GLOBALS['trace'][] = ['status-query']; $output = explode("\n", $GLOBALS['options']['status'] ?? ''); $rc = 0; return '';
    }
    if (strpos($command, 'fuser ') !== 0) throw new \RuntimeException('Unexpected command');
    $rc = strpos($command, "'".$GLOBALS['options']['lock']."'") !== false && time() < $GLOBALS['busy'] ? 0 : 1;
}
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function logmsg($message) {
    if (($GLOBALS['options']['throwAt'] ?? '') === $message) throw $GLOBALS['failure'];
    logMessage($message);
}
function pmssLogJson($row) { $GLOBALS['json'][] = $row; }
function aptCmd($args) { return 'apt-get '.$args; }
function dpkgCmd($args) { return 'dpkg '.$args; }
function pmssAptDpkgEnvPrefix() { return ''; }
function pmssSystemdRuntimeAvailable() { return $GLOBALS['options']['systemd'] ?? false; }
function pmssSystemdUnitState($verb, $unit) { return $GLOBALS['options']['unit']; }
function runCommand($command) { $GLOBALS['trace'][] = ['command', $command]; return 0; }
function shell_exec($command) {
    $GLOBALS['trace'][] = ['fuse-query']; return !empty($GLOBALS['options']['fuse']) ? 'install ok installed' : ''; }
function file($path, $flags) { $GLOBALS['trace'][] = ['read', $path]; return $GLOBALS['options']['lines']; }
function unlink($path) { $GLOBALS['trace'][] = ['unlink', $path]; $GLOBALS['cleaned'] = true; }
function pmssSelectDpkgSelectionsBaseline($version) { return $GLOBALS['options']['baseline']; }
function pmssDistroVersionFromEnv($version) { return $version; }
function pmssDpkgSelectionsSanitise($lines, $version) {
    $GLOBALS['trace'][] = ['sanitize', $lines, $version];
    return ['sanitised' => $GLOBALS['options']['sanitised'] ?? $lines, 'warnings' => $GLOBALS['options']['warnings'] ?? false];
}
function pmssStageAptSourcesWithoutHost($host) { $GLOBALS['trace'][] = ['stage-sources', $host]; return $GLOBALS['options']['sources']; }
function pmssWriteSanitisedDpkgSelectionsTempFile($lines) { $GLOBALS['trace'][] = ['stage', $lines]; return $GLOBALS['options']['stage']; }
function pmssDpkgSelectionsLogSummary($plan) {
    $GLOBALS['trace'][] = ['summary'];
    if (($GLOBALS['options']['throwAt'] ?? '') === 'summary') throw $GLOBALS['failure'];
}
function pmssLogStatus($level, $message, $rc) { $GLOBALS['trace'][] = [$level, $message, $rc]; }
function pmssRunProfiledCallable($description, $callback, $args) {
    if ($callback !== 'pmssApplyDpkgSelections') throw new \RuntimeException('Unexpected callback');
    $GLOBALS['actions'][] = 'reapply';
    return pmssApplyDpkgSelections(...$args);
}
function runStep($description, $command) {
    $GLOBALS['trace'][] = [$description, $command];
    $GLOBALS['deadlines'][] = [$description, getenv('PMSS_COMMAND_TIMEOUT')];
    if (($GLOBALS['options']['throwAt'] ?? '') === $description) throw $GLOBALS['failure'];
    if ($description === 'Applying dpkg selection baseline') return $GLOBALS['options']['setRc'] ?? 0;
    $action = strpos($command, '--reinstall') !== false ? 'reinstall'
        : (strpos($command, 'dselect-upgrade') !== false ? 'install'
        : (strpos($command, '--fix-broken') !== false ? 'fix'
        : (strpos($command, '--configure -a') !== false ? 'configure'
        : (strpos($command, '--configure proftpd') !== false ? 'proftpd' : ''))));
    if ($action === '') return 0; // availability merge and set-selections are also inert
    if (time() < $GLOBALS['busy']) throw new \RuntimeException('Package writer raced a dying lock owner');
    $GLOBALS['actions'][] = $action;
    $rc = empty($GLOBALS['options'][$action]) ? 0 : array_shift($GLOBALS['options'][$action]);
    if ($action === 'install') {
        $stderr = empty($GLOBALS['options']['installStderr']) ? '' : array_shift($GLOBALS['options']['installStderr']);
        $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => '', 'stderr' => $stderr];
    }
    if ($rc !== 0) $GLOBALS['busy'] = time() + ($GLOBALS['options'][$action.'Release'] ?? $GLOBALS['options']['release']);
    return $rc;
}
PHP;
        $script .= '$GLOBALS["options"] = '.var_export($options + ['entry' => 'baseline', 'install' => [124, 0],
            'release' => 2, 'busy' => 0, 'budget' => 7, 'lock' => '/var/lib/dpkg/lock', 'fuser' => true,
            'baseline' => '/fixture/selections', 'stage' => '/fixture/staged', 'sources' => '/fixture/sources', 'lines' => ['alpha install']], true).';';
        $script = $this->pmssLibraryFixture('DpkgRecoveryFixture', 'scripts/lib/update/dpkgLocks.php', $script,
            ['dpkgRecovery.php', 'dpkgBaselineApply.php', 'environment.php']);
        $script .= 'putenv('.var_export(isset($options['timeout']) ? 'PMSS_COMMAND_TIMEOUT='.$options['timeout'] : 'PMSS_COMMAND_TIMEOUT', true).'); $GLOBALS["deadlines"] = [];';
        $script .= '$GLOBALS["clock"] = 0; $GLOBALS["busy"] = $GLOBALS["options"]["busy"];'
            .'$GLOBALS["trace"] = $GLOBALS["actions"] = $GLOBALS["logs"] = $GLOBALS["json"] = $GLOBALS["sleeps"] = []; $GLOBALS["cleaned"] = false;';
        $script .= '$failureClass = $GLOBALS["options"]["throwClass"] ?? "RuntimeException";'
            .'$GLOBALS["failure"] = new $failureClass("application fault"); [$ok, $caught] = \\pmssTestingOperationCapture(static function () {';
        if (($options['entry'] ?? '') === 'step2') {
            // Execute the actual orchestrator recovery block without running step2's system setup.
            $source = $this->pmssReadRepoFile('scripts/lib/update/packagePhase.php');
            $start = strpos($source, 'if (!$dpkgBaselineOk) {');
            $end = strpos($source, '// Re-apply libssl3', $start);
            $script .= '$dpkgBaselineOk = false; $distribution = ["baselineVersion" => 12];';
            $script .= 'eval('.var_export('namespace DpkgRecoveryFixture;'.substr($source, $start, $end - $start), true).'); return $dpkgBaselineOk;';
        } else {
            $script .= 'return $GLOBALS["options"]["entry"] === "wait" ? pmssWaitForDpkgLocks($GLOBALS["options"]["budget"], 5) : pmssApplyDpkgSelections(12, true);';
        }
        $script .= '}); if ($caught !== null && $caught !== $GLOBALS["failure"]) throw $caught;'
            .'echo json_encode(["ok" => $ok, "sameFailure" => $caught === null ? null : true, "actions" => $GLOBALS["actions"], "logs" => $GLOBALS["logs"],'
            .'"deadlines" => $GLOBALS["deadlines"], "timeout" => getenv("PMSS_COMMAND_TIMEOUT"),'
            .'"json" => $GLOBALS["json"], "time" => $GLOBALS["clock"], "sleeps" => $GLOBALS["sleeps"], "cleaned" => $GLOBALS["cleaned"], "trace" => $GLOBALS["trace"], "excluded" => $GLOBALS["PMSS_PACKAGES_EXCLUDED_SOURCE"] ?? null]);';
        return $this->pmssRunInlinePhpJson($script);
    }
}
