<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/add/provisioningRuntime.php';
require_once dirname(__DIR__, 2).'/user/add/preflight.php';
require_once dirname(__DIR__, 2).'/user/identity.php';
require_once dirname(__DIR__, 2).'/user/add/systemUserCreate.php';

class AddUserProvisioningGuardTest extends TestCase
{
    public function testHelpLoadsLibrariesFromScriptDirectory(): void
    {
        $cwd = $this->pmssMakeTempDir('pmss-adduser-cwd-', 0777);
        mkdir($cwd.'/lib/user/add', 0777, true);
        $marker = $cwd.'/loaded';
        file_put_contents($cwd.'/lib/user/add/cli.php', '<?php file_put_contents('.var_export($marker, true).', "yes");');
        $command = 'cd '.escapeshellarg($cwd).' && '.escapeshellarg(PHP_BINARY).' '
            .escapeshellarg($this->pmssRepoPath('scripts/addUser.php')).' --help 2>&1';
        $result = $this->pmssExecShellCommand($command, [], '');
        $this->assertSame(0, $result['rc']);
        $this->assertFalse(file_exists($marker));
        $this->assertTrue(strpos($result['output'], 'Usage') !== false);
    }

    /** Run the account creation script with every provisioning step recorded; returns the steps in the order they ran. */
    private function addUserFlow(bool $environmentConverges, string $trafficLimit): array
    {
        $path = $this->pmssRepoPath('scripts/addUser.php');
        $lockDir = $this->pmssMakeTempDir('pmss-adduser-flow-lock-', 0700);
        $stubs = <<<'STUBS'
namespace AddUserFlowFixture;
class users {}
function note(...$event) { $GLOBALS['events'][] = implode(':', $event); }
function pmssRequireHomeMounted(...$a) {}
function pmssStdoutHeartbeatStartForStdout(...$a) {}
function pmssAddUserRuntimeInit() {}
function file_exists($path) { return $path === '/etc/seedbox/modules/basic/addUser.php' ? false : \file_exists($path); }
function pmssAddUserEnsurePreflightState($db, $user, $home) { note('preflight'); }
function pmssAddUserFailureRollbackInit(...$a) { note('rollback-init'); }
function pmssAddUserSystemUserCreate($user, $home) { note('system-user'); }
function pmssAddUserUserConfigApply($db, $user, $home) { note('user-config'); }
function pmssUserAppProfileApply($user, $home, $options = null, $stage = 'early') { note('profile', $stage); return $stage === 'late' ? [] : [['Start rtorrent', '/scripts/startRtorrent']]; }
function pmssUpdateUserEnvironment($name) { note('environment'); return $GLOBALS['environmentConverges']; }
function logProvisionMessage($message) {}
function runProvisionStep($description, $command, ...$rest) { note('step', $description); return 0; }
function pmssAddUserRunRequiredProvisionStep($description, ...$rest) { note('required', $description); return 0; }
function pmssTrafficLimitCliTargetModes($name, $home) { note('traffic-targets'); return ['modes']; }
function pmssTrafficLimitCliPrepareTargetModes($modes) { return true; }
function pmssTrafficLimitPersistTargetModes($modes, $limit, &$error) { note('traffic-written', $limit); return true; }
function pmssAddUserPostProvision($user, $home) { note('post-provision'); }
function pmssAddUserVerifyArtifactsOrFail($name, $home) { note('verify'); }
function pmssAddUserFatalExit($status, $detail, $code) { note('fatal', $code); throw new \RuntimeException($code); }
function finalizeProvision($status, $message, $rc) { note('finalize', $status); }
STUBS;
        $arguments = ['addUser.php', '--user=fixtur01', '--password=dummy-secret', '--ram-mib=512', '--disk-quota-gib=10'];
        if ($trafficLimit !== '') $arguments[] = '--traffic-limit-gb='.$trafficLimit;
        $script = '$GLOBALS["events"] = []; $GLOBALS["environmentConverges"] = '.var_export($environmentConverges, true).'; $argv = '.var_export($arguments, true).';'
            .'eval('.var_export($stubs, true).');'
            .'try { eval("namespace AddUserFlowFixture;".str_replace("__DIR__", '.var_export(var_export(dirname($path), true), true)
            .', substr(\file_get_contents('.var_export($path, true).'), strpos(\file_get_contents('.var_export($path, true).'), "<?php") + 5))); } catch (\RuntimeException $stop) {}'
            .'echo "\n@@".json_encode($GLOBALS["events"]);';
        $result = $this->pmssExecInlinePhp($script, ['PMSS_RUNTIME_LOCK_DIR' => $lockDir]);
        return $this->pmssDecodeJsonArray(substr($result['output'], (int) strrpos($result['output'], '@@') + 2), $result['output']);
    }

    /** Provisioning order: the account exists before anything else, the web root converges before any service starts, apps start in profile order, and the traffic limit is written once. */
    public function testAddUserSourceContractsStayWired(): void
    {
        $this->assertTrue(function_exists('\pmssAddUserRuntimeInit'));
        $this->assertSame(['preflight', 'rollback-init', 'system-user', 'user-config', 'profile:early', 'environment',
            'step:Start rtorrent', 'step:Start lighttpd', 'required:Restart nginx', 'step:Refresh network rules',
            'traffic-targets', 'traffic-written:500', 'post-provision', 'profile:late', 'verify', 'finalize:SUCCESS'], $this->addUserFlow(true, '500'));
        $this->assertSame(['preflight', 'rollback-init', 'system-user', 'user-config', 'profile:early', 'environment', 'fatal:web_root_convergence_failed'],
            $this->addUserFlow(false, ''), 'no service starts while the web root has not converged');
        $this->pmssAssertRepoFileContractCases(['scripts/lib/user/add/provisioningRuntime.php' => ['required' => ['###ADDUSER:', '###ADDUSER_JSON:', 'function pmssAddUserRuntimeInit(']]]);
    }

    public function testCronSpoolPreflightRemovesOnlyUnclaimedRegularFile(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-cron-');
        $path = $dir.'/fixtur01';
        $orphan = self::pmssMakeCallbacks(['account' => false])['account'];
        $claimed = static function (int $uid): array {
            return array('uid' => $uid, 'name' => 'other');
        };

        $this->assertSame('absent', \pmssAddUserCronSpoolPreflight('fixtur01', $dir, $orphan));
        $this->pmssWriteFile($path, 'old cron');
        $this->assertSame('claimed', \pmssAddUserCronSpoolPreflight('fixtur01', $dir, $claimed));
        $this->assertSame('old cron', file_get_contents($path));
        $this->assertSame('removed', \pmssAddUserCronSpoolPreflight('fixtur01', $dir, $orphan));
        $this->assertFalse(file_exists($path));
    }

    public function testCronSpoolPreflightRefusesUnsafeEntries(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-cron-');
        $path = $dir.'/fixtur01';
        $orphan = self::pmssMakeCallbacks(['account' => false])['account'];

        $this->assertSame('unsafe', \pmssAddUserCronSpoolPreflight('../fixtur01', $dir, $orphan));
        $this->assertTrue(mkdir($path));
        $this->assertSame('unsafe', \pmssAddUserCronSpoolPreflight('fixtur01', $dir, $orphan));
        $this->assertTrue(rmdir($path));
        $target = $this->pmssWriteFile($dir.'/target', 'keep');
        $this->assertTrue(symlink($target, $path));
        $this->assertSame('unsafe', \pmssAddUserCronSpoolPreflight('fixtur01', $dir, $orphan));
        $this->assertSame('keep', file_get_contents($target));
    }

    public function testScreenSocketPreparePreservesAbsentAndCurrentOwnerTrees(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-screen-');
        $path = $dir.'/S-fixtur01';
        $this->assertSame('absent', \pmssAddUserScreenSocketPrepare('fixtur01', 1234, $dir));
        $this->screenDirectoryCreate($path);
        $this->pmssWriteFile($path.'/session', 'keep');
        $this->assertSame('ready', \pmssAddUserScreenSocketPrepare('fixtur01', fileowner($path), $dir));
        $this->assertSame('keep', file_get_contents($path.'/session'));
        $this->assertSame([], glob($dir.'/.pmss-remove-*'));
    }

    public function testScreenSocketPrepareRemovesStaleTreeWithoutFollowingInnerLinks(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-screen-');
        $path = $dir.'/S-fixtur01';
        $target = $this->pmssWriteFile($dir.'/outside', 'keep');
        $this->screenDirectoryCreate($path);
        $this->assertTrue(symlink($target, $path.'/socket'));
        $this->assertSame('removed', \pmssAddUserScreenSocketPrepare('fixtur01', fileowner($path) + 1, $dir));
        $this->assertFalse(file_exists($path));
        $this->assertSame('keep', file_get_contents($target));
        $this->assertSame([], glob($dir.'/.pmss-remove-*'));
        // Screen can create a fresh directory on its next account-owned launch.
        $this->screenDirectoryCreate($path);
        $this->assertSame('ready', \pmssAddUserScreenSocketPrepare('fixtur01', fileowner($path), $dir));
    }

    public function testScreenSocketRemovalFailureLeavesWholeTreeInPrivateStage(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-screen-');
        $path = $dir.'/S-fixtur01';
        $this->screenDirectoryCreate($path);
        $this->pmssWriteFile($path.'/session', 'stale');
        $uid = fileowner($path);
        $inode = fileinode($path);
        $args = $dir.'/rm-args';
        $bin = $this->pmssMakeExecutableStub('rm', "#!/bin/sh\nprintf '%s\\n' \"\$@\" >\"\$PMSS_TEST_SCREEN_RM_ARGS\"\nexit 1\n", 'pmss-screen-rm-');
        $this->pmssWithPathPrefixedEnv($bin, ['PMSS_TEST_SCREEN_RM_ARGS' => $args], function () use ($dir, $uid): void {
            $this->assertSame('remove_failed', \pmssAddUserScreenSocketPrepare('fixtur01', $uid + 1, $dir));
        });
        $stages = glob($dir.'/.pmss-remove-*');
        $this->assertSame(1, count($stages));
        $this->assertFalse(file_exists($path));
        $this->assertSame(0700, fileperms($stages[0]) & 07777);
        $this->assertSame(posix_geteuid(), fileowner($stages[0]));
        $this->assertSame($inode, fileinode($stages[0].'/tree'));
        $this->assertSame('stale', file_get_contents($stages[0].'/tree/session'));
        $this->assertSame(['-rf', '--one-file-system', '--', $stages[0]], file($args, FILE_IGNORE_NEW_LINES));
    }

    public function testScreenSocketPrepareRejectsInvalidScopeAndUnusualEntries(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-screen-');
        foreach (['', '../fixtur01', "fixtur01\0suffix", 'root'] as $name) {
            $this->assertSame('unsafe', \pmssAddUserScreenSocketPrepare($name, 1234, $dir));
        }
        foreach ([0, -1] as $uid) {
            $this->assertSame('unsafe', \pmssAddUserScreenSocketPrepare('fixtur01', $uid, $dir));
        }
        $this->assertSame('unsafe', \pmssAddUserScreenSocketPrepare('fixtur01', 1234, $dir."\0suffix"));
        $path = $this->pmssWriteFile($dir.'/S-fixtur01', 'keep');
        $this->assertSame('unsafe', \pmssAddUserScreenSocketPrepare('fixtur01', fileowner($path) + 1, $dir));
        $this->assertSame('keep', file_get_contents($path));
    }

    public function testScreenSocketPrepareRejectsSymlinkedLeafAndParent(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-screen-');
        $this->assertTrue(mkdir($dir.'/target'));
        $this->pmssWriteFile($dir.'/target/keep', 'keep');
        $this->assertTrue(symlink($dir.'/target', $dir.'/S-fixtur01'));
        $this->assertSame('unsafe', \pmssAddUserScreenSocketPrepare('fixtur01', 1234, $dir));
        $this->assertTrue(symlink($dir, $dir.'/redirect'));
        $this->assertSame('unsafe', \pmssAddUserScreenSocketPrepare('fixtur01', 1234, $dir.'/redirect'));
        $this->assertTrue(is_link($dir.'/S-fixtur01'));
        $this->assertSame('keep', file_get_contents($dir.'/target/keep'));
    }

    public function testScreenSocketPrepareReportsFailedOrIncompleteRemoval(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-adduser-screen-');
        $path = $dir.'/S-fixtur01';
        $this->screenDirectoryCreate($path);
        foreach ([false, true] as $result) {
            $this->assertSame('remove_failed', \pmssAddUserScreenSocketPrepare('fixtur01', fileowner($path) + 1, $dir,
                function (string $target) use ($path, $result): bool {
                    $this->assertSame($path, $target);
                    return $result;
                }
            ));
            $this->assertTrue(is_dir($path));
        }
    }

    /** Run the account creation step against a screen socket directory in the given state, every effect recorded. */
    private function systemUserCreateEvents(string $screenState): array
    {
        $home = $this->pmssMakeTempDir('pmss-add-screen-order-');
        $stubs = <<<'STUBS'
namespace ScreenOrderFixture;
function note(...$event) { $GLOBALS['events'][] = implode(':', $event); }
function runProvisionStep($description, ...$rest) { note('step', $description); return 0; }
function pmssAddUserRunRequiredProvisionStep($description, ...$rest) { note('step', $description); return 0; }
function pmssPathTargetIsSafe(...$a) { return true; }
function pmssUserAccountLookup($name) { return ['name' => $name, 'uid' => $GLOBALS['uid']]; }
function fileowner($path) { return $GLOBALS['uid']; }
function lstat($path)
{
    // The state of /run/screen/S-<account> as the account creation finds it.
    $state = $GLOBALS['screenState']; $GLOBALS['looks'] = ($GLOBALS['looks'] ?? 0) + 1; note('screen-looked');
    if ($state === 'absent' || ($state === 'removed' && $GLOBALS['looks'] > 1)) return false;
    if ($state === 'unsafe') return ['mode' => 0100600, 'uid' => $GLOBALS['uid']];
    return ['mode' => 040700, 'uid' => $state === 'ready' ? $GLOBALS['uid'] : $GLOBALS['uid'] + 1];
}
function pmssAddUserFatalExit($status, $detail, $code) { note('fatal', $code); throw new \RuntimeException($code); }
function pmssEnsureUserHomeDir(...$a) { return true; }
function pmssEnsureIntelRenderGroupMember(...$a) {}
function logProvisionMessage($message) {}
STUBS;
        $script = '$GLOBALS["events"] = []; $GLOBALS["screenState"] = '.var_export($screenState, true).'; $GLOBALS["uid"] = 4242;'
            .'eval(\'function pmssAddUserFailureRollbackMarkSystemUserCreated() { $GLOBALS["events"][] = "rollback-marked"; }\');'
            .'eval('.var_export($stubs, true).');'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/systemUserCreate.php', 'ScreenOrderFixture')
            .'try { \ScreenOrderFixture\pmssAddUserSystemUserCreate(["name" => "fixtur01", "password" => "dummy-secret"], '.var_export($home, true).'); } catch (\RuntimeException $stop) {}'
            .'echo json_encode($GLOBALS["events"]);';
        return $this->pmssRunInlinePhpJson($script, [], '2>&1');
    }

    /** The screen socket directory is settled right after the account exists and before its password or any service: a directory that cannot be cleared stops provisioning there. */
    public function testScreenSocketGuardRunsBeforeCredentialsAndServiceStarts(): void
    {
        foreach (['absent', 'ready', 'removed'] as $state) {
            $events = $this->systemUserCreateEvents($state);
            $expected = array_merge(['step:Create system user', 'rollback-marked'], array_fill(0, $state === 'removed' ? 2 : 1, 'screen-looked'), ['step:Set initial password']);
            $this->assertSame($expected, array_slice($events, 0, count($expected)), $state.' '.json_encode($events));
        }
        foreach (['remove_failed', 'unsafe'] as $state) {
            $this->assertSame(array_merge(['step:Create system user', 'rollback-marked'], array_fill(0, $state === 'remove_failed' ? 2 : 1, 'screen-looked'), ['fatal:screen_socket_'.$state]), $this->systemUserCreateEvents($state),
                'a screen socket directory in state '.$state.' stops provisioning before the password step');
        }
    }
    /** Model an ordinary account UID even when the suite runs as root. */
    private function screenDirectoryCreate(string $path): void
    {
        $this->assertTrue(mkdir($path, 0700));
        if (fileowner($path) === 0) {
            $this->assertTrue(chown($path, 1234));
            clearstatcache(true, $path);
        }
    }

    public function testAddUserRejectsReservedRuntimeAndDaemonNames(): void
    {
        $reservedNames = [
            'lxc', 'runc', 'crun', 'podman', 'qemu', 'dockerd', 'virsh', 'xen', 'vagrant',
            'cron', 'crond', 'anacron', 'systemd', 'journal', 'journald', 'init', 'udev', 'udevd', 'logind',
            'named', 'nscd', 'sssd', 'nslcd', 'samba', 'smbd', 'nmbd', 'monit', 'snmpd', 'rpcbind', 'fail2ban',
            // pmseedbox signup-layer baseline reconcile (2026-08-25). 'su' is also reserved-listed
            // but the min-length (>=3) check precedes the reserved check, so it returns too_short.
            'mrfarmer', 'wheel', 'slice', 'cgroup', 'user', 'exim',
        ];

        foreach ($reservedNames as $name) {
            $this->assertTrue(\pmssValidateUsername($name), 'Legacy validation must still accept '.$name);
            $error = \pmssUsernameCreateValidationError($name);
            $this->assertTrue(is_array($error), 'Expected create validation error for '.$name);
            $this->assertEquals('reserved', $error['code'], 'Unexpected create validation code for '.$name);
        }

        $this->assertEquals(null, \pmssUsernameCreateValidationError('abc123'));
    }
}
