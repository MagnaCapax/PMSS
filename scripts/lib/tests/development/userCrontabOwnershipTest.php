<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** A customer's own crontab is theirs: neither the update nor account creation runs `crontab` for them. */
class UserCrontabOwnershipTest extends LibraryFixtureTestCase
{
    /** @return array{0:array,1:string} the recorded actions and what the stand-in `crontab` was asked to do */
    private function pmssRunWithCrontabStub(string $namespace, string $library, string $setup, string $call, array $modules = []): array
    {
        $log = $this->pmssMakeTempFile('pmss-crontab-calls');
        $customer = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-crontab-customer-', 0700).'/crontab', "0 5 * * * /home/fixtur01/own-job\n");
        $bin = $this->pmssMakeExecutableStub('crontab', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($log)."\nprintf 'replaced\\n' > ".escapeshellarg($customer)."\nexit 0\n", 'pmss-crontab-stub-');
        $events = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture($namespace, $library, $setup, $modules)
            .$call.'echo json_encode($GLOBALS["events"]);', $this->pmssPathPrefixedEnvironment($bin));
        $this->assertSame("0 5 * * * /home/fixtur01/own-job\n", (string) file_get_contents($customer));

        return [$events, (string) file_get_contents($log)];
    }

    public function testUpdateStep2DoesNotOverwriteUserCrontab(): void
    {
        [$events, $calls] = $this->pmssRunWithCrontabStub('UserCrontabUpdateFixture', 'scripts/lib/update/userMaintenance.php', <<<'PHP'
\putenv('PMSS_TEST_MODE=1');
const PMSS_CRON_LOCK_BUSY_EXIT = 75;
class UserConfigStore {}
class users { public static function listHomeUsers() { return ['fixtur01', 'fixtur02']; } }
function pmssEnvFlagEnabled($key) { return true; }
function pmssUserRefreshSignature($sha) { return 'signature'; }
function pmssValidateUsername($user) { return true; }
function pmssUserRefreshAlreadyDone($user, $signature) { return false; }
function pmssUserCgroupSliceSelfHeal($user, $store) { return true; }
function pmssUserMaintenanceRepairLegacyCpuQuota($user) {}
function pmssUserLighttpdRefreshFailed($user, $value = null) { return false; }
function pmssUpdateUserEnvironment($user, $sha, &$reason) { $GLOBALS['events'][] = ['environment', $user]; return true; }
function pmssEnsureLingerAndDocker($user) {}
function pmssBuildCommand($path, $args) { return $path.' '.implode(' ', array_map('escapeshellarg', $args)); }
function runUserStep($user, $label, $command, $skip) { $GLOBALS['events'][] = ['step', $user, $label, $command]; return 0; }
function runStep($label, $command, $skip = []) { $GLOBALS['events'][] = ['step', '', $label, $command]; return 0; }
function pmssUserLog($user, $message) {}
function logMessage($message) {}
function pmssLogJson($payload) {}
function pmssCommandProfileRecord(...$args) {}
function pmssUserRefreshMarkDone($user, $signature) {}
function pmssUserRefreshStateRestrict() {}
function pmssStreamIsTty($stream) { return false; }
function is_file($path) { return $path === '/scripts/util/checkUserHtpasswd.php'; }
$GLOBALS['events'] = [];
PHP
            , 'pmssUpdateAllUsers("index-sha");', ['users/maintenanceAccount.php']);
        $this->assertSame(['environment', 'fixtur01'], $events[0], 'the run reached the per-account work');
        $this->assertTrue(count($events) > 2, 'every account was processed');
        $this->assertSame('', $calls, '`crontab` is never run');
        $this->assertSame([], preg_grep('/crontab/', array_map('json_encode', $events)), 'no recorded step touches a crontab');
    }

    public function testAddUserDoesNotSeedUserCrontab(): void
    {
        $root = $this->pmssMakeTempDir('pmss-crontab-provision-', 0755);
        $home = $this->pmssEnsureDir($root.'/fixtur01');
        [$events, $calls] = $this->pmssRunWithCrontabStub('UserCrontabProvisionFixture', 'scripts/lib/user/add/postProvision.php', <<<'PHP'
eval('function runProvisionStep($d, $c, $l = null, $i = null) { $GLOBALS["events"][] = [$d, $c]; return 0; }
function logProvisionMessage($m) { return true; }');
$GLOBALS['events'] = [];
PHP
            , 'pmssAddUserPostProvision(["name" => "fixtur01", "trafficLimit" => 0, "iopsLimit" => 0], '.var_export($home, true).');');
        $this->assertTrue(count($events) >= 2, 'the post-provision steps ran');
        $this->assertSame('', $calls, '`crontab` is never run');
        $this->assertSame([], preg_grep('/crontab/', array_map('json_encode', $events)), 'no provisioning step touches a crontab');
    }
}
