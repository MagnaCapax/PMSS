<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';
require_once dirname(__DIR__, 2).'/user/add/provisioningRuntime.php';
require_once dirname(__DIR__, 2).'/user/add/orphanCleanup.php';
require_once dirname(__DIR__, 2).'/user/add/failureRollback.php';

final class AddUserFailedProvisionRecoveryTest extends InputObservationTestCase
{
    public function testLatestProvisionSummaryReadsNewestJsonLineForUser(): void
    {
        $logPath = $this->pmssMakeTempFile('pmss-adduser-log-');
        $lines = array(
            '2026-04-01 10:00:00 (fixtur01): ###ADDUSER_JSON:{"event":"adduser_summary","status":"ERROR","user":"fixtur01","message":"user_exists"}',
            '2026-04-01 10:05:00 (fixtur02): ###ADDUSER_JSON:{"event":"adduser_summary","status":"FAIL","user":"fixtur02","message":"user_config_failed"}',
            '2026-04-01 10:10:00 (fixtur01): ###ADDUSER_JSON:{"event":"adduser_summary","status":"FAIL","user":"fixtur01","message":"password_failed"}',
        );
        file_put_contents($logPath, implode(PHP_EOL, $lines).PHP_EOL);

        $this->pmssWithEnv(array('PMSS_ADDUSER_LOG_PATH' => $logPath), function (): void {
            $summary = pmssAddUserLatestProvisionSummary('fixtur01');
            $this->assertTrue(is_array($summary), 'Expected latest addUser summary for fixtur01');
            $this->pmssAssertArraySubsetSame(['status' => 'FAIL', 'message' => 'password_failed'], $summary);
            $this->assertTrue((int) $summary['timestamp'] > 0, 'Expected parsed summary timestamp');
        });
    }

    public function testProvisionLogRequiresVerifiedAcquisitionAndCompleteRead(): void
    {
        $path = $this->pmssMakeTempFile('pmss-provision-evidence-');
        $lines = [
            '2026-04-01 10:00:00: ###ADDUSER_JSON:{"event":"adduser_summary","status":"FAIL","user":"fixtur01"}',
            'invalid JSON: ###ADDUSER_JSON:{',
            '2026-04-01 10:01:00: ###ADDUSER_JSON:{"event":"adduser_summary","status":"FAIL","user":"fixtur02"}',
            '2026-04-01 10:02:00: ###ADDUSER_JSON:{"event":"adduser_summary","status":"OK","user":"fixtur01"}',
        ];
        $content = implode("\n", $lines)."\n";
        $this->pmssWriteFile($path, $content);
        // Faults use memory streams; no provisioning, service or cleanup action runs.
        $script = $this->pmssObservationLibraryFixture('ProvisionLogSafetyFixture', 'scripts/lib/runtime/filesystem.php', <<<'PHP'
function lstat($path) {
    $GLOBALS['snapshot'] = \lstat($path);
    $stat = \pmssTestingFileMetadataSnapshot($GLOBALS['snapshot'], $GLOBALS['case'],
        ['fifo' => 0010600, 'directory' => 0040700, 'symlink' => 0120777]);
    return observe('snapshot', $stat);
}
function fstat($handle) {
    $stat = \pmssTestingFileMetadataOpened($GLOBALS['snapshot'], $GLOBALS['case'], [], 'stat-false');
    return observe('stat', $stat);
}
function fgets($handle) {
    observe('read', null);
    $GLOBALS['reads']++;
    if ($GLOBALS['case'] === 'read-false' || ($GLOBALS['case'] === 'read-partial' && $GLOBALS['reads'] > 1)) return false;
    return \fgets($handle);
}
function feof($handle) { return observe('eof', $GLOBALS['case'] === 'eof-false' ? false : \feof($handle)); }
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
PHP
            .\pmssTestingMemoryStreamOpenSource(<<<'PHP'
    $GLOBALS['modes'][] = $mode;
    observe('open', null);
    if ($GLOBALS['case'] === 'open-false') return false;
    $content = \file_get_contents($path);
    if ($GLOBALS['case'] === 'empty') $content = '';
    if ($GLOBALS['case'] === 'no-newline') $content = rtrim($content, "\n");
PHP, '$GLOBALS["handles"][]', '$content')
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';',
            ['caseFailures', 'observe', 'releaseThenObserve'], ['filesystemStream.php']);
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/orphanCleanup.php', 'ProvisionLogSafetyFixture');
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['valid', 'empty', 'no-newline', 'missing', 'empty-metadata', 'fifo', 'directory', 'symlink',
    'open-false', 'stat-false', 'inode-changed', 'device-changed', 'read-false', 'read-partial', 'eof-false',
    'snapshot-throw', 'open-throw', 'stat-throw', 'read-throw', 'eof-throw'] as $case) {
    foreach (caseFailures($case) as $failure) {
        $GLOBALS['reads'] = 0;
        [$summary, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssAddUserLatestProvisionSummary', $GLOBALS['handles'], ['fixtur01']);
        $rows[] = [$case, $summary, $caught === $failure, (bool) $live, $GLOBALS['events'], $GLOBALS['modes']];
    }
}
PHP);
        $results = $this->pmssRunInlinePhpJson($script, ['PMSS_ADDUSER_LOG_PATH' => $path]);
        $this->assertSame(25, count($results));
        $latest = ['event' => 'adduser_summary', 'status' => 'OK', 'user' => 'fixtur01',
            'timestamp' => strtotime('2026-04-01 10:02:00')];
        foreach ($results as [$case, $summary, $sameFailure, $live, $events, $modes]) {
            $opened = !in_array($case, ['missing', 'empty-metadata', 'fifo', 'directory', 'symlink', 'snapshot-throw'], true);
            $acquired = $opened && !in_array($case, ['open-false', 'open-throw'], true);
            $read = $acquired && !in_array($case, ['stat-false', 'inode-changed', 'device-changed', 'stat-throw'], true);
            $expectedEvents = ['snapshot'];
            if ($opened) $expectedEvents[] = 'open';
            if ($acquired) $expectedEvents[] = 'stat';
            if ($read) {
                $count = $case === 'read-partial' ? 2 : (in_array($case, ['empty', 'read-false', 'read-throw'], true) ? 1 : 5);
                $expectedEvents = array_merge($expectedEvents, array_fill(0, $count, 'read'));
                if ($case !== 'read-throw') $expectedEvents[] = 'eof';
            }
            if ($acquired) $expectedEvents[] = 'close';
            $this->assertSame([in_array($case, ['valid', 'no-newline'], true) ? $latest : null,
                true, false, $expectedEvents, $opened ? ['rbn'] : []],
                [$summary, $sameFailure, $live, $events, $modes], $case);
        }
        $this->assertSame($content, file_get_contents($path));
    }

    public function testProvisionSummaryRecoverableRejectsGuardErrors(): void
    {
        $summary = array('status' => 'ERROR', 'timestamp' => 200);
        $this->assertFalse(pmssAddUserProvisionSummaryRecoverable($summary, 250));
    }

    public function testProvisionSummaryRecoverableRejectsStaleFailures(): void
    {
        $summary = array('status' => 'FAIL', 'timestamp' => 100);
        $this->pmssWithEnv(array('PMSS_ADDUSER_RECOVERY_WINDOW_SECONDS' => '300'), function () use ($summary): void {
            $this->assertFalse(pmssAddUserProvisionSummaryRecoverable($summary, 500));
        });
    }

    public function testProvisionSummaryRecoverableRejectsFutureFailures(): void
    {
        $summary = array('status' => 'FAIL', 'timestamp' => 501);
        $this->assertFalse(pmssAddUserProvisionSummaryRecoverable($summary, 500));
    }

    public function testFailedProvisionCanRecoverRequiresInactiveServices(): void
    {
        $summary = array('status' => 'FAIL', 'timestamp' => 1000);
        $this->assertFalse(
            pmssAddUserFailedProvisionCanRecover(
                'fixtur01',
                $summary,
                array('rtorrent' => true, 'lighttpd' => false),
                1100
            )
        );
        $this->assertTrue(
            pmssAddUserFailedProvisionCanRecover(
                'fixtur01',
                $summary,
                array('rtorrent' => false, 'lighttpd' => false),
                1100
            )
        );
    }

    public function testCleanupTargetValidationRejectsUnsafePaths(): void
    {
        $this->assertTrue(pmssAddUserCleanupFailedProvisionTargetValid('fixtur01', '/home/fixtur01'));

        foreach (array(
            array('Fixtur01', '/home/Fixtur01'),
            array('fixtur01', '/home/fixtur02'),
            array('fixtur01', '/home'),
            array('fixtur01', '/'),
            array('fixtur01', '/home/fixtur01/../fixtur02'),
            array('fixtur01-', '/home/fixtur01-'),
            array('fixtur01', "\0/home/fixtur01"),
        ) as $case) {
            $this->assertFalse(pmssAddUserCleanupFailedProvisionTargetValid($case[0], $case[1]));
        }
    }

    public function testCleanupTargetValidationRejectsUnsafePathState(): void
    {
        $checkedPath = null;
        $this->assertFalse(pmssAddUserCleanupFailedProvisionTargetValid('fixtur01', '/home/fixtur01', static function (string $homePath, bool $directoryTarget, bool $requireParentDirectory, bool $allowEmptySegments) use (&$checkedPath): bool {
            $checkedPath = array($homePath, $directoryTarget, $requireParentDirectory, $allowEmptySegments);
            return false;
        }));
        $this->assertSame(array('/home/fixtur01', true, false, false), $checkedPath);
    }

    /** Run the cleanup with a recording runner: it starts nothing for a target outside the account's own home, and runs the steps in order for its own. */
    public function testCleanupCommandsKeepExpectedRecoverySteps(): void
    {
        $lib = $this->pmssRepoPath('scripts/lib');
        $script = 'require_once '.var_export($lib.'/users.php', true).'; require_once '.var_export($lib.'/user/add/orphanCleanup.php', true).';';
        $script .= <<<'CHILD'
function logProvisionMessage(string $message): void {}
function runProvisionStep(string $label, string $command): int { $GLOBALS['steps'][] = [$label, $command]; return 0; }
class FakeUsers extends users {
    public function __construct() {}
    public function removeUser(string $username): void { $GLOBALS['removed'][] = $username; }
}
CHILD
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'CHILD'
foreach ([['fixtur01', '/home/fixtur01'], ['fixtur01', '/home/fixtur02']] as [$name, $home]) {
    $GLOBALS['steps'] = $GLOBALS['removed'] = [];
    pmssAddUserCleanupFailedProvision(new FakeUsers(), $name, $home);
    $rows[] = $GLOBALS['steps'];
}
CHILD);
        [$own, $other] = $this->pmssRunInlinePhpJson($script);

        // A home that is not the account's own is refused before any command is started.
        $this->assertSame([], $other);
        $labels = array_column($own, 0);
        $positions = [];
        foreach (['Kill lingering user processes', 'Release lighttpd port', 'Disable systemd linger', 'Delete user account and home',
            'Delete user group', 'Cleanup addUser lock files'] as $label) {
            $this->assertTrue(in_array($label, $labels, true), 'missing step: '.$label);
            $positions[] = array_search($label, $labels, true);
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'the recovery steps must run in order');
        $commands = array_column($own, 1, 0);
        $this->assertStringContainsString('/scripts/util/portManager.php release', $commands['Release lighttpd port']);
        $this->assertStringContainsString('timeout --kill-after=5s 45s loginctl disable-linger', $commands['Disable systemd linger']);
        $this->assertStringContainsString('userdel -r', $commands['Delete user account and home']);
        $this->assertStringContainsString('/etc/seedbox/runtime/trafficLimits/fixtur01', $commands['Remove runtime traffic limit']);
    }
    public function testCleanupStepFailureRunsRemainingStepsAndFailsClosed(): void
    {
        $calls = array();
        $steps = array(
            array('first', 'command-one'),
            array('second', 'command-two'),
            array('third', 'command-three'),
        );
        $this->assertFalse(pmssAddUserCleanupStepsRun($steps, static function (string $description, string $command) use (&$calls): int {
            $calls[] = array($description, $command);
            return $description === 'second' ? 9 : 0;
        }));
        $this->assertSame($steps, $calls);
        $this->assertTrue(pmssAddUserCleanupStepsRun($steps, self::pmssMakeCallbacks(['run' => 0])['run']));
    }

    public function testFailureRollbackRunsOnlyForEarlyFailAfterUserCreation(): void
    {
        $summary = array('status' => 'FAIL', 'exit_code' => 1);

        $this->assertTrue(pmssAddUserFailureRollbackShouldRun(
            array('systemUserCreated' => true, 'userConfigApplied' => false, 'cleanupAttempted' => false),
            $summary
        ));
        $this->assertFalse(pmssAddUserFailureRollbackShouldRun(
            array('systemUserCreated' => false, 'userConfigApplied' => false, 'cleanupAttempted' => false),
            $summary
        ));
        $this->assertFalse(pmssAddUserFailureRollbackShouldRun(
            array('systemUserCreated' => true, 'userConfigApplied' => true, 'cleanupAttempted' => false),
            $summary
        ));
        $this->assertFalse(pmssAddUserFailureRollbackShouldRun(
            array('systemUserCreated' => true, 'userConfigApplied' => false, 'cleanupAttempted' => true),
            $summary
        ));
    }

    /** A failure before userConfig finishes rolls the new account back; one after it keeps the configured account. */
    public function testProvisioningPhasesMarkRollbackBoundaries(): void
    {
        $setup = <<<'CHILD'
class users { public function addUser($name, $payload) {} }
function function_exists($name) { return strpos($name, 'pmssAddUserFailureRollbackMark') === 0 || \function_exists($name); }
function logProvisionMessage($message) {}
function runProvisionStep($description, $command) { return 0; }
function pmssEnsureIntelRenderNodeDenies($logger) {}
function pmssReadRegularFileInt($path) { return 0; }
function pmssUpdateQbittorrentPassword($user, $password) { return false; }
function is_file($path) { return false; }
function pmssAddUserRunRequiredProvisionStep($description, $command, $message, $code, ...$rest) {
    if ($GLOBALS['failAt'] === $description) throw new \RuntimeException($code);
}
function pmssAddUserFatalExit($status, $message, $code) { throw new \RuntimeException($code); }
CHILD;
        $script = 'namespace RollbackBoundaryFixture;'.$setup
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/failureRollback.php', 'RollbackBoundaryFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/userConfigApply.php', 'RollbackBoundaryFixture');
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'CHILD'
foreach (['Apply user configuration', ''] as $GLOBALS['failAt']) {
    pmssAddUserFailureRollbackStateWrite(['systemUserCreated' => true, 'userConfigApplied' => false, 'cleanupAttempted' => false]);
    $failure = '';
    try {
        pmssAddUserUserConfigApply(new users(), ['name' => 'fixtur01', 'memory' => 1024, 'quota' => 100], '/fixture/home/fixtur01');
    } catch (\RuntimeException $e) {
        $failure = $e->getMessage();
    }
    $state = pmssAddUserFailureRollbackStateRead();
    $rows[] = [$failure, !empty($state['userConfigApplied']), pmssAddUserFailureRollbackShouldRun($state, ['status' => 'FAIL', 'exit_code' => 1])];
}
CHILD);
        $this->assertSame([['user_config_failed', false, true], ['nginx_config_missing', true, false]], $this->pmssRunInlinePhpJson($script));
    }

    /** The account's .lighttpd directory is made right after the account exists, so the initial password step finds it. */
    public function testPasswordStepRunsOnlyAfterTheLighttpdDirectoryExists(): void
    {
        $setup = <<<'CHILD'
function fileowner($path) { return 1234; }
function pmssUserAccountLookup($name) { return ['uid' => 1234]; }
function pmssUserConfigNormaliseToggleValue($user, $key) { return false; }
function logProvisionMessage($message) {}
function pmssAddUserFatalExit($status, $detail, $code) { throw new \RuntimeException($code); }
function runProvisionStep($description, $command) { $GLOBALS['steps'][] = [$description, null]; return 0; }
// The password step records whether ~/.lighttpd exists at that moment.
function pmssAddUserRunRequiredProvisionStep($description, $command, $detail, $code, $logCommand = null, $stdin = null) {
    $GLOBALS['steps'][] = [$description, is_dir($GLOBALS['home'].'/.lighttpd')];
}
function pmssEnsureUserHomeDir($user, $home, $relative, $mode, $logger) {
    if ($GLOBALS['directoryFails']) return false;
    return mkdir($home.'/'.$relative, 0700);
}
CHILD;
        $script = 'namespace LighttpdDirectoryFixture;'.$setup.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/systemUserCreate.php', 'LighttpdDirectoryFixture');
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'CHILD'
foreach ([false, true] as $directoryFails) {
    $GLOBALS['directoryFails'] = $directoryFails;
    $GLOBALS['steps'] = [];
    $GLOBALS['home'] = getenv($directoryFails ? 'PMSS_TEST_HOME_B' : 'PMSS_TEST_HOME_A');
    $failure = '';
    try {
        pmssAddUserSystemUserCreate(['name' => 'fixtur01', 'password' => 'fixture-password'], $GLOBALS['home']);
    } catch (\RuntimeException $e) {
        $failure = $e->getMessage();
    }
    $rows[] = [$failure, $GLOBALS['steps']];
}
CHILD);
        [$ok, $failed] = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_HOME_A' => $this->pmssMakeTempDir('pmss-lighttpd-dir-a-', 0700),
            'PMSS_TEST_HOME_B' => $this->pmssMakeTempDir('pmss-lighttpd-dir-b-', 0700)]);

        $this->assertSame('', $ok[0]);
        $this->assertSame([['Create system user', null], ['Set initial password', true]], array_slice($ok[1], 0, 2));
        // No directory, no password step: the creation stops there.
        $this->assertSame('lighttpd_directory_failed', $failed[0]);
        $this->assertSame([['Create system user', null]], $failed[1]);
    }
}
