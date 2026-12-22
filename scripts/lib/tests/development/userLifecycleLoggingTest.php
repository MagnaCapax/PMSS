<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/userLifecycle.php';

class userLifecycleLoggingTest extends EntrypointFixtureTestCase
{
    public function testSuspendMoveFailureStillExpiresAndKillsAccount(): void
    {
        $source = $this->pmssEntrypointSource($this->pmssReadRepoFile('scripts/suspend.php'));
        $record = $this->pmssMakeTempPath('pmss-suspend-steps-');
        $script = <<<'PHP'
function pmssStdoutHeartbeatStartForStdout() {}
function pmssRequireHomeMounted($name) {}
function pmssUserLifecycleRequireUserRoots($argv, $name, $action) {
    return ['username' => 'fixtur01', 'homeDir' => '/tmp/fixtur01', 'activeRoot' => '/tmp/fixtur01/www', 'disabledRoot' => '/tmp/fixtur01/www-disabled'];
}
function pmssUserLifecycleRequireSignalSafe($action, $user, $allowMissing = false) {}
function pmssUserLifecycleRequireWebRootState($action, $user, $home, $active, $disabled) {
    return ['activeRootExists' => true, 'disabledRootExists' => false];
}
function pmssUserLifecycleContextLogHomeInfo($action, $phase, $user, $home) {}
function pmssUserLifecycleContextLogStatusMessage($action, $phase, $user, $status, $message, $extra = []) {}
function pmssUserLifecycleRunSteps($action, $user, $steps, $dryRun) {
    foreach ($steps as $step) file_put_contents(getenv('PMSS_SUSPEND_STEP_RECORD'), $step[0].' '.$step[1]."\n", FILE_APPEND);
    return [];
}
function pmssAccountPathRun($user, $home, $paths, $command) { return false; }
eval($GLOBALS['suspendSource']);
PHP;
        $script = '$GLOBALS[\'suspendSource\'] = '.var_export($source, true).'; '.$script;
        $result = $this->pmssExecInlinePhp($script,
            ['PMSS_SUSPEND_STEP_RECORD' => $record]
        );
        $this->assertSame(1, $result['rc']);
        $steps = (string) file_get_contents($record);
        $this->assertStringContainsAllStrings(["set_expiry usermod --expiredate 1 'fixtur01'", "kill_processes_after_expiry killall -9 -u 'fixtur01'"], $steps);
        $this->assertOrderedStrings(['set_expiry', 'kill_processes_after_expiry'], $steps);
        // The account is expired before the first kill, so cron cannot start it again during the account-side steps.
        $this->assertOrderedStrings(['set_expiry', 'kill_processes '], $steps);
    }

    public function testFormatTextFieldNormalizesSupportedInputShapes(): void
    {
        $stringable = \pmssTestingStringableValue("hello\nworld");

        foreach (array(
            array('plain text', 'plain text'),
            array("hello\r\nworld\tline", 'hello world line'),
            array(42, '42'),
            array(true, 'true'),
            array(false, 'false'),
            array(null, ''),
            array('', ''),
            array(" \0\t", ''),
            array('0', '0'),
            array(new \stdClass(), 'object'),
            array(array('nested' => 'value'), 'array'),
            array($stringable, 'hello world'),
        ) as $case) {
            $this->assertEquals($case[1], \pmssLogScalarText($case[0]));
            $this->assertSame($case[1] === '' ? 'fallback' : $case[1], \pmssLogScalarText($case[0], 'fallback'));
        }
    }

    /** One lifecycle log event is one text line of normalized fields and one JSON object that keeps the fields as given. */
    public function testUserLifecycleLogEventsCarryNormalizedTextAndStructuredJson(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-lifecycle-log-');
        $script = 'define("PMSS_USER_LOG_TEXT", getenv("FIXTURE_TEXT")); define("PMSS_USER_LOG_JSON", getenv("FIXTURE_JSON")); function pmssUserLogAllowed() { return true; } '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/log.php'), true).'; '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/user/lifecycleLog.php'), true).'; '
            .'pmssUserLifecycleContextLogStatusMessage("suspend", "archive_web_root", "fixtur01", "ERR", "Failed to archive\nFORGED line", ["step" => "mv\r\nforged"]);'
            .'pmssUserLifecycleContextLogHomeInfo("suspend", "start", "fixtur01\nuser=root", "/home/fixtur01");';
        $result = $this->pmssExecInlinePhp($script, ['FIXTURE_TEXT' => $dir.'/users.log', 'FIXTURE_JSON' => $dir.'/users.jsonl']);
        $this->assertSame(0, $result['rc'], $result['output']);

        $text = array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($dir.'/users.log'))));
        $this->assertSame(2, count($text), 'one line per event, whatever the message holds');
        $this->assertMatches('/^\[[0-9: -]+\] user=fixtur01 action=suspend phase=archive_web_root status=ERR step=mv forged msg=Failed to archive FORGED line$/', $text[0]);
        $this->assertMatches('/^\[[0-9: -]+\] user=fixtur01 user=root action=suspend phase=start status=INFO$/', $text[1]);

        $events = array_map(function (string $line): array { return json_decode($line, true); }, array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($dir.'/users.jsonl')))));
        $this->assertSame(2, count($events));
        $this->assertSame(['user_suspend', 'archive_web_root', 'fixtur01', 'ERR', "Failed to archive\nFORGED line"],
            [$events[0]['event'], $events[0]['phase'], $events[0]['username'], $events[0]['status'], $events[0]['message']]);
        $this->assertSame(['INFO', '/home/fixtur01', "fixtur01\nuser=root"], [$events[1]['status'], $events[1]['home_dir'], $events[1]['username']]);
    }

    public function testRunStepsPreservesOrderAndDryRunResults(): void
    {
        list($result, $output) = $this->pmssCaptureStdout(static function (): array {
            return \pmssUserLifecycleRunSteps('test', 'fixtur01', array(
                array('first', 'printf first'),
                array('second', 'printf second'),
            ), true);
        });

        $this->assertSame(array('first' => 0, 'second' => 0), $result);
        $this->assertStringContainsAllStrings(array('[DRY-RUN][test] first: printf first', '[DRY-RUN][test] second: printf second'), $output);
    }

    public function testRefreshNginxConfigKeepsFallbackOrder(): void
    {
        $cases = array(
            array('suspend', 'refresh_nginx_config', 'php /scripts/util/createNginxConfig.php --user \'fixtur01\'', array(), null, array('refresh_nginx_config', 'restart_nginx_systemctl')),
            array('terminate', 'regen_nginx_user_configs', '/scripts/util/createNginxConfig.php', array('systemctlStep' => 'restart_nginx', 'initStep' => 'restart_nginx_init'), 'restart_nginx', array('regen_nginx_user_configs', 'restart_nginx', 'restart_nginx_init')),
        );

        foreach ($cases as $case) {
            $calls = array();
            $result = \pmssUserLifecycleRefreshNginxConfig($case[0], 'fixtur01', false, $case[1], $case[2], $case[3], $this->recordLifecycleSteps($calls, $case[4]));

            $this->assertSame(0, $result);
            $this->assertSame($case[5], array_column($calls, 'step'));
            $this->assertSame('fixtur01', $calls[0]['username']);
            $this->assertFalse($calls[0]['dryRun']);
        }
    }

    public function testRefreshManagedNginxConfigUsesCanonicalSingleUserCommand(): void
    {
        $calls = array();
        $result = \pmssUserLifecycleRefreshManagedNginxConfig(
            'unsuspend',
            'fixtur01',
            true,
            $this->recordLifecycleSteps($calls)
        );

        $this->assertSame(0, $result);
        $this->assertSame(array('refresh_nginx_config', 'restart_nginx_systemctl'), array_column($calls, 'step'));
        $this->pmssAssertArraySubsetSame(array('command' => 'php /scripts/util/createNginxConfig.php --user \'fixtur01\'', 'username' => 'fixtur01'), $calls[0]);
        $this->assertTrue($calls[0]['dryRun']);
    }

    public function testWebStackStartRequiresBothProcesses(): void
    {
        $cases = array(
            array('dry-run', 0, true, array(), 0, array()),
            array('launcher failure', 7, false, array('lighttpd' => false, 'php-cgi' => false), 7, array('lighttpd', 'php-cgi')),
            array('lighttpd missing', 0, false, array('lighttpd' => false, 'php-cgi' => true), 1, array('lighttpd', 'php-cgi')),
            array('php-cgi missing', 0, false, array('lighttpd' => true, 'php-cgi' => false), 1, array('lighttpd', 'php-cgi')),
            array('both running', 0, false, array('lighttpd' => true, 'php-cgi' => true), 0, array('lighttpd', 'php-cgi')),
            array('watchdog won race', 7, false, array('lighttpd' => true, 'php-cgi' => true), 0, array('lighttpd', 'php-cgi')),
        );

        foreach ($cases as $case) {
            $stepCalls = array();
            $processCalls = array();
            $result = \pmssUserLifecycleWebStackStartAndVerify(
                'unsuspend',
                'fixtur01',
                $case[2],
                static function (string $action, string $username, string $step, string $command, bool $dryRun) use (&$stepCalls, $case): int {
                    $stepCalls[] = array($action, $username, $step, $command, $dryRun);
                    return $case[1];
                },
                static function (string $username, string $processName) use (&$processCalls, $case): bool {
                    $processCalls[] = $processName;
                    return (bool) ($case[3][$processName] ?? false);
                }
            );

            $this->assertSame($case[4], $result, $case[0]);
            $this->assertSame(array('unsuspend', 'fixtur01', 'start_lighttpd', "/scripts/startLighttpd 'fixtur01'", $case[2]), $stepCalls[0], $case[0]);
            $this->assertSame($case[5], $processCalls, $case[0]);
        }
    }

    public function testSyncSuspendedStateMirrorsDisabledRootMarker(): void
    {
        $base = $this->pmssMakeTempDir('pmss-user-lifecycle-sync-');
        $disabledRoot = $base.'/www-disabled';
        $calls = array();

        @mkdir($disabledRoot, 0755, true);

        $suspended = \pmssUserLifecycleSyncSuspendedState(
            'fixtur01',
            $disabledRoot,
            static function (string $username, bool $state) use (&$calls): bool {
                $calls[] = array('username' => $username, 'state' => $state);
                return true;
            }
        );
        $active = \pmssUserLifecycleSyncSuspendedState(
            'fixtur01',
            $base.'/missing-marker',
            static function (string $username, bool $state) use (&$calls): bool {
                $calls[] = array('username' => $username, 'state' => $state);
                return true;
            }
        );

        $this->assertTrue($suspended);
        $this->assertFalse($active);
        $this->assertSame(
            array(
                array('username' => 'fixtur01', 'state' => true),
                array('username' => 'fixtur01', 'state' => false),
            ),
            $calls
        );
    }

    public function testWebRootPathGuardRequiresDirectNonSymlinkedHomeChild(): void
    {
        $home = $this->pmssMakeTempDir('pmss-user-lifecycle-webroot-guard-');
        $valid = $home.'/www';
        $missing = $home.'/www-disabled';
        $nested = $home.'/nested/www';
        $outside = $this->pmssMakeTempDir('pmss-user-lifecycle-webroot-outside-').'/www';
        $wrongName = $home.'/public';

        foreach (array($valid, $nested, $outside, $wrongName) as $path) {
            $this->pmssEnsureDir($path);
        }

        foreach (array(
            'active direct child' => array($home, $valid, 'www', true, true),
            'missing disabled marker allowed' => array($home, $missing, 'www-disabled', false, true),
            'missing required marker' => array($home, $missing, 'www-disabled', true, false),
            'nested child' => array($home, $nested, 'www', true, false),
            'outside child' => array($home, $outside, 'www', true, false),
            'wrong basename' => array($home, $wrongName, 'www', true, false),
            'empty home' => array('', $valid, 'www', true, false),
            'unsafe expected name' => array($home, $valid, "bad\nname", true, false),
        ) as $label => $case) {
            $this->assertSame($case[4], \pmssUserLifecycleWebRootPathIsSafe($case[0], $case[1], $case[2], $case[3]), $label);
        }

        $link = $home.'/www-link';
        if (@symlink($valid, $link)) {
            $this->assertFalse(\pmssUserLifecycleWebRootPathIsSafe($home, $link, 'www-link', true));
        }
    }

    public function testSuspendAndUnsuspendGuardWebRootRenameTargets(): void
    {
        $home = $this->pmssMakeTempDir('pmss-user-lifecycle-webroot-state-');
        $activeRoot = $home.'/www';
        $disabledRoot = $home.'/www-disabled';
        $this->pmssEnsureDir($activeRoot);

        $active = \pmssUserLifecycleRequireWebRootState('suspend', 'fixtur01', $home, $activeRoot, $disabledRoot);
        $this->pmssEnsureDir($disabledRoot);
        $suspended = \pmssUserLifecycleRequireWebRootState('unsuspend', 'fixtur01', $home, $activeRoot, $disabledRoot);

        $this->assertSame(array('activeRootExists' => true, 'disabledRootExists' => false), $active);
        $this->assertSame(array('activeRootExists' => true, 'disabledRootExists' => true), $suspended);

        // The scripts run with the real state check and recording stand-ins for the moves: a web root that is a link ends them before any move.
        foreach (array('suspend' => array('www', 'www-disabled'), 'unsuspend' => array('www-disabled', 'www')) as $script => $roots) {
            $control = $this->lifecycleHome($script, null);
            $result = $this->runLifecycleScript($script, $control);
            $this->assertStringContainsString($script === 'suspend' ? 'move mv -T -- ' : 'rename ', implode("\n", $result['record']), $script.' control: '.$result['output']);
            foreach ($roots as $linked) {
                $fixture = $this->lifecycleHome($script, $linked);
                $before = scandir($fixture['outside']);
                $result = $this->runLifecycleScript($script, $fixture);
                // Suspend locks, expires and kills first, then refuses; nothing moves in either script.
                $steps = $script === 'suspend' ? array('step lock_account', 'step set_expiry', 'step list_processes', 'step kill_processes') : array();
                $this->assertSame(array_merge($steps, array('log validate_web_root ERR')), $result['record'], $script.' with linked '.$linked.': '.$result['output']);
                $this->assertStringContainsString('Refusing unsafe', $result['output']);
                $this->assertSame($before, scandir($fixture['outside']));
                $this->assertTrue(is_link($fixture['home'].'/'.$linked));
            }
        }
    }

    /** A home for a lifecycle script run: suspend starts with a web root, unsuspend with a suspended one; $linked becomes a link to an outside directory. */
    private function lifecycleHome(string $script, ?string $linked): array
    {
        $base = $this->pmssMakeTempDir('pmss-lifecycle-run-');
        $home = realpath($base).'/fixtur01';
        $outside = $this->pmssWriteFile($base.'/outside/index.php', 'outside content');
        $this->pmssEnsureDir($home);
        $this->pmssWriteFile($home.'/'.($script === 'suspend' ? 'www' : 'www-disabled').'/index.php', 'content');
        if ($linked !== null) {
            $this->pmssRemoveTree($home.'/'.$linked);
            $this->pmssCreateSymlinkOrSkip(dirname($outside), $home.'/'.$linked);
        }
        return array('home' => $home, 'outside' => dirname($outside));
    }

    /** @return array{output:string, record:array<int, string>} */
    private function runLifecycleScript(string $script, array $fixture): array
    {
        $source = $this->pmssEntrypointSource($this->pmssReadRepoFile('scripts/'.$script.'.php'));
        $record = $this->pmssMakeTempPath('pmss-lifecycle-record-');
        $stubs = 'namespace LifecycleFixture; function pmssStdoutHeartbeatStartForStdout() {} function pmssRequireHomeMounted($name) {} '
            .'function pmssUserLifecycleRequireUserRoots($argv, $name, $action) { $h = \getenv("FIXTURE_HOME"); return ["username" => "fixtur01", "homeDir" => $h, "activeRoot" => $h."/www", "disabledRoot" => $h."/www-disabled"]; } '
            .'function pmssUserLifecycleRequireSignalSafe(...$a) {} function pmssUserLifecycleContextLogHomeInfo(...$a) {} function pmssUserLifecycleContextLogStatusMessage(...$a) {} '
            .'function pmssUserLifecycleRunSteps($action, $user, $steps, $dry) { foreach ($steps as $s) \file_put_contents(\getenv("FIXTURE_RECORD"), "step ".$s[0]."\n", FILE_APPEND); return []; } '
            .'function pmssAccountPathRun($user, $home, $paths, $command) { \file_put_contents(\getenv("FIXTURE_RECORD"), "move ".$command."\n", FILE_APPEND); return false; } '
            .'function rename($from, $to) { \file_put_contents(\getenv("FIXTURE_RECORD"), "rename ".\basename($from)." ".\basename($to)."\n", FILE_APPEND); return true; } '
            .'function pmssCliReturnWithStderr($message) { return 1; } function pmssUserHtpasswdSyncFromShadow(...$a) { return true; } function pmssUserLifecycleFindSuspendedBackup($h) { return null; } '
            .'function pmssUserLifecycleSetSuspendedState(...$a) {} function pmssUserLifecycleSyncSuspendedState(...$a) {} function pmssUserLifecycleRefreshManagedNginxConfig(...$a) {} '
            .'function pmssUserLifecycleWebStackStartAndVerify(...$a) { return 0; } function pmssUserLifecycleStep(...$a) {} ';
        $global = 'require '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).'; '
            .'function pmssUserLifecycleContextLogStatusMessage($action, $phase, $user, $status, ...$rest) { \file_put_contents(\getenv("FIXTURE_RECORD"), "log ".$phase." ".$status."\n", FILE_APPEND); } '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/user/lifecycleWebRoot.php'), true).'; '
            .'$argv = ["x", "fixtur01"]; eval('.var_export($stubs.$source, true).');';
        $result = $this->pmssExecInlinePhp($global, array('FIXTURE_HOME' => $fixture['home'], 'FIXTURE_RECORD' => $record));
        return array('output' => $result['output'], 'record' => array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($record)))));
    }

    public function testFindSuspendedBackupSelectsNewestContentfulCandidate(): void
    {
        $home = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-');
        $old = $home.'/www-suspended-old';
        $new = $home.'/www-suspended-new';
        $empty = $home.'/www-suspended-empty';

        $this->pmssWriteFile($old.'/rutorrent/.keep', '');
        $this->pmssWriteFile($new.'/public/content.txt', '');
        $this->pmssEnsureDir($empty);
        touch($old, 1000);
        touch($new, 2000);
        touch($empty, 3000);

        $this->assertSame($new, \pmssUserLifecycleFindSuspendedBackup($home));

        $tieHome = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-tie-');
        $first = $tieHome.'/www-suspended-a';
        $last = $tieHome.'/www-suspended-z';
        $this->pmssWriteFile($first.'/index.php', '');
        $this->pmssWriteFile($last.'/index.php', '');
        touch($first, 4000);
        touch($last, 4000);

        $this->assertSame($last, \pmssUserLifecycleFindSuspendedBackup($tieHome));

        $emptyHome = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-empty-');
        $this->pmssEnsureDir($emptyHome.'/www-suspended-empty');

        $this->assertSame(null, \pmssUserLifecycleFindSuspendedBackup($emptyHome));
    }

    public function testWebRootContentPredicateAndEmptyMarkerCleanupAreConservative(): void
    {
        $home = $this->pmssMakeTempDir('pmss-user-lifecycle-content-');
        $disabledRoot = $home.'/www-disabled';
        $activeRoot = $home.'/www';
        $this->pmssEnsureDir($disabledRoot);
        $this->pmssEnsureDir($activeRoot);

        $this->assertFalse(\pmssUserLifecycleWebRootContainsUserContent($disabledRoot));
        $this->assertTrue(\pmssUserLifecycleClearEmptySuspendedMarker($home, $disabledRoot));
        $this->assertFalse(is_dir($disabledRoot));

        $this->pmssWriteFile($activeRoot.'/index.php', 'panel');
        $this->pmssEnsureDir($disabledRoot);
        $this->assertTrue(\pmssUserLifecycleWebRootContainsUserContent($activeRoot));
        $this->assertTrue(\pmssUserLifecycleClearEmptySuspendedMarker($home, $disabledRoot));
        $this->pmssWriteFile($disabledRoot.'/rutorrent/.keep', '');
        $this->assertTrue(\pmssUserLifecycleWebRootContainsUserContent($disabledRoot));
        $this->assertFalse(\pmssUserLifecycleClearEmptySuspendedMarker($home, $disabledRoot));
    }

    public function testSuspendedBackupCandidateGuardRequiresDirectHomeDirectory(): void
    {
        $home = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-guard-');
        $valid = $home.'/www-suspended-valid';
        $outside = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-outside-').'/www-suspended-outside';
        $nested = $home.'/nested/www-suspended-nested';
        $wrongPrefix = $home.'/www-disabled';

        foreach (array($valid, $outside, $nested, $wrongPrefix) as $path) {
            $this->pmssWriteFile($path.'/index.php', '');
        }

        foreach (array(
            'direct suspended backup' => array($home, $valid, true),
            'outside path' => array($home, $outside, false),
            'nested path' => array($home, $nested, false),
            'wrong prefix' => array($home, $wrongPrefix, false),
            'empty home' => array('', $valid, false),
        ) as $label => $case) {
            $this->assertSame($case[2], \pmssUserLifecycleSuspendedBackupCandidateIsSafe($case[0], $case[1]), $label);
        }

        $link = $home.'/www-suspended-link';
        if (@symlink($valid, $link)) {
            $this->assertFalse(\pmssUserLifecycleSuspendedBackupCandidateIsSafe($home, $link));
        }
    }

    public function testFindSuspendedBackupSkipsSymlinkedCandidates(): void
    {
        $home = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-link-');
        $target = $this->pmssMakeTempDir('pmss-user-lifecycle-backup-target-');
        $link = $home.'/www-suspended-link';
        $this->pmssCreateSymlinkOrSkip($target, $link);

        $this->pmssWriteFile($target.'/index.php', '');
        $valid = $home.'/www-suspended-valid';
        $this->pmssWriteFile($valid.'/index.php', '');
        touch($target, 3000);
        touch($valid, 1000);

        $this->assertSame($valid, \pmssUserLifecycleFindSuspendedBackup($home));
    }

    private function recordLifecycleSteps(array &$calls, ?string $failStep = null): callable
    {
        return static function (string $action, string $username, string $step, string $command, bool $dryRun) use (&$calls, $failStep): int {
            $calls[] = array('action' => $action, 'username' => $username, 'step' => $step, 'command' => $command, 'dryRun' => $dryRun);
            return $step === $failStep ? 1 : 0;
        };
    }
}
