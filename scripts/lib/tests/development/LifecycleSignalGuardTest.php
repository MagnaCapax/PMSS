<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/terminationCleanup.php';

/**
 * A name that is not a customer account never reaches killall, pkill, userdel or usermod (ADR 0358).
 * The decision runs against stubbed passwd records; the callers are checked for the guard
 * ahead of their first change, and one real lookup (root, daemon) drives the orphan cleanup.
 */
class LifecycleSignalGuardTest extends TestCase
{
    private function guardScript(): string
    {
        $script = 'namespace SignalGuardFixture; require_once '.var_export($this->pmssRepoPath('scripts/lib/user/identity.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/cli.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/userFilesystem.php'), true).';';
        $script .= <<<'PHP'
function pmssUserAccountLookup($name) { return $GLOBALS['accounts'][$name] ?? null; }
function pmssPasswdEntryLookup($name) { return $GLOBALS['files'][$name] ?? null; }
// Class names do not fall back to the global namespace; hand the real filter list to the namespaced guard.
class userFilesystem { public static function homeFilterList(): array { return \userFilesystem::homeFilterList(); } }
// The owner of a uid is the first passwd entry carrying it: the name itself unless the case says otherwise.
function posix_getpwuid($uid) {
    $owners = $GLOBALS['owners'];
    $owner = array_key_exists($GLOBALS['current'], $owners) ? $owners[$GLOBALS['current']] : $GLOBALS['current'];
    return $owner === false ? false : ['name' => $owner, 'uid' => $uid];
}
function pmssUserLifecycleContextLogStatusMessage($action, $phase, $user, $status, $message, $extra = []) {
    $GLOBALS['logs'][] = [$action, $phase, $user, $status, $message, $extra];
}
$GLOBALS['logs'] = $GLOBALS['accounts'] = $GLOBALS['files'] = $GLOBALS['owners'] = []; $GLOBALS['current'] = '';
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/lifecycleSignalGuard.php', 'SignalGuardFixture');
    }

    /**
     * Case name is the account name. nss: the system lookup record, file: the local passwd file record,
     * missing: allowMissing, owner: who posix_getpwuid names for the uid (null = the case name, false = no answer).
     *
     * @return array<string,array{nss:?array,file?:?array,missing:bool,owner?:string|false|null,want:string}>
     */
    private function decisionCases(): array
    {
        return [
            'cust' => ['nss' => ['uid' => 1000, 'dir' => '/home/cust'], 'missing' => false, 'want' => ''],
            'slash' => ['nss' => ['uid' => 1000, 'dir' => '/home/slash/'], 'missing' => false, 'want' => ''],
            'highuid' => ['nss' => ['uid' => 65533, 'dir' => '/home/highuid'], 'missing' => false, 'want' => ''],
            'digits' => ['nss' => ['uid' => '1001', 'dir' => '/home/digits'], 'missing' => false, 'want' => ''],
            'alias0' => ['nss' => ['uid' => 0, 'dir' => '/home/alias0'], 'missing' => false, 'owner' => 'root', 'want' => 'uid_out_of_range'],
            'alias0m' => ['nss' => ['uid' => 0, 'dir' => '/home/alias0m'], 'missing' => true, 'want' => 'uid_out_of_range'],
            'root' => ['nss' => ['uid' => 0, 'dir' => '/root'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'daemon' => ['nss' => ['uid' => 1, 'dir' => '/usr/sbin'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'sys999' => ['nss' => ['uid' => 999, 'dir' => '/home/sys999'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'strzero' => ['nss' => ['uid' => '0', 'dir' => '/home/strzero'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'negative' => ['nss' => ['uid' => -5, 'dir' => '/home/negative'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'negstr' => ['nss' => ['uid' => '-5', 'dir' => '/home/negstr'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'expo' => ['nss' => ['uid' => '1e3', 'dir' => '/home/expo'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'text' => ['nss' => ['uid' => 'abc', 'dir' => '/home/text'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'nouid' => ['nss' => ['dir' => '/home/nouid'], 'missing' => false, 'want' => 'uid_out_of_range'],
            'other' => ['nss' => ['uid' => 1000, 'dir' => '/home/elsewhere'], 'missing' => false, 'want' => 'home_mismatch'],
            'sub' => ['nss' => ['uid' => 1000, 'dir' => '/home/sub/data'], 'missing' => false, 'want' => 'home_mismatch'],
            'prefix' => ['nss' => ['uid' => 1000, 'dir' => '/home/prefixlong'], 'missing' => false, 'want' => 'home_mismatch'],
            'nodir' => ['nss' => ['uid' => 1000], 'missing' => false, 'want' => 'home_mismatch'],
            'emptydir' => ['nss' => ['uid' => 1000, 'dir' => ''], 'missing' => false, 'want' => 'home_mismatch'],
            // PM's own service accounts sit under /home with ordinary uids; the tenant listing's filter list names them.
            'srvadmin' => ['nss' => ['uid' => 1500, 'dir' => '/home/srvadmin'], 'missing' => false, 'want' => 'service_account'],
            'pmcseed' => ['nss' => ['uid' => 1501, 'dir' => '/home/pmcseed'], 'missing' => true, 'want' => 'service_account'],
            'ftp' => ['nss' => ['uid' => 1502, 'dir' => '/home/ftp'], 'missing' => false, 'want' => 'service_account'],
            // A second passwd entry sharing a customer uid: killall -u would take the owner's processes too.
            'shared' => ['nss' => ['uid' => 1000, 'dir' => '/home/shared'], 'missing' => false, 'owner' => 'victim', 'want' => 'uid_not_exclusive'],
            'noowner' => ['nss' => ['uid' => 1000, 'dir' => '/home/noowner'], 'missing' => false, 'owner' => false, 'want' => 'uid_not_exclusive'],
            // The system lookup does not answer; the local passwd file does, so the name is not "missing".
            'filed' => ['nss' => null, 'file' => ['uid' => 0, 'dir' => '/home/filed'], 'missing' => true, 'want' => 'uid_out_of_range'],
            'filedok' => ['nss' => null, 'file' => ['uid' => 1000, 'dir' => '/home/filedok'], 'missing' => true, 'want' => ''],
            'gone' => ['nss' => null, 'missing' => false, 'want' => 'no_account'],
            'gonem' => ['nss' => null, 'missing' => true, 'want' => ''],
            '' => ['nss' => null, 'missing' => true, 'want' => 'no_account'],
        ];
    }

    public function testDecisionMatrixFollowsUidFloorHomeAndUidOwnerOfThePasswdRecord(): void
    {
        $cases = $this->decisionCases();
        $accounts = $files = $owners = $missing = [];
        foreach ($cases as $name => $case) {
            if ($case['nss'] !== null) $accounts[$name] = $case['nss'];
            if (isset($case['file'])) $files[$name] = $case['file'];
            if (array_key_exists('owner', $case)) $owners[$name] = $case['owner'];
            $missing[$name] = $case['missing'];
        }
        $script = $this->guardScript().'$GLOBALS["accounts"] = '.var_export($accounts, true).'; $GLOBALS["files"] = '.var_export($files, true).';'
            .'$GLOBALS["owners"] = '.var_export($owners, true).'; $results = [];'
            .'foreach ('.var_export($missing, true).' as $name => $allowMissing) {'
            .' $GLOBALS["current"] = (string) $name; $results[$name] = pmssUserLifecycleSignalRefusal((string) $name, $allowMissing); }'
            // An allowed name returns without exit, log or output.
            .'$GLOBALS["current"] = "cust"; pmssUserLifecycleRequireSignalSafe("terminate", "cust"); $results["logs"] = $GLOBALS["logs"]; echo json_encode($results);';
        $expected = array_map(static function (array $case): string { return $case['want']; }, $cases);
        $expected['logs'] = [];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
        $this->assertSame(1000, $this->pmssRunInlinePhpJson('require_once '.var_export($this->pmssRepoPath('scripts/lib/user/identity.php'), true).'; echo json_encode([PMSS_ACCOUNT_UID_FLOOR]);')[0]);
    }

    public function testRefusalExitsOneWithLogAndStderrBeforeAnyCaller(): void
    {
        $script = $this->guardScript().'$GLOBALS["accounts"] = ["alias0" => ["uid" => 0, "dir" => "/home/alias0"]];'
            .'register_shutdown_function(static function () { echo json_encode($GLOBALS["logs"]); });'
            .'pmssUserLifecycleRequireSignalSafe("suspend", "alias0"); echo "reached";';
        $result = $this->pmssExecInlinePhpWithTempStderr($script);
        $message = 'Refusing to suspend alias0: not a customer account (uid_out_of_range)';
        $this->assertSame(1, $result['result']['rc']);
        $this->assertSame($message."\n", file_get_contents($result['stderrPath']));
        $this->assertSame([['suspend', 'signal_guard', 'alias0', 'ERR', $message, ['reason' => 'uid_out_of_range']]], json_decode($result['result']['output'], true));
    }

    public function testResumeMayPassANameWithoutPasswdEntryButNeverAFailingOne(): void
    {
        $script = $this->guardScript().'$GLOBALS["accounts"] = ["alias0" => ["uid" => 0, "dir" => "/home/alias0"]];'
            .'pmssUserLifecycleRequireSignalSafe("terminate", "gone", true); echo "passed";'
            .'pmssUserLifecycleRequireSignalSafe("terminate", "alias0", true); echo "reached";';
        $result = $this->pmssExecInlinePhpWithTempStderr($script);
        $this->assertSame(1, $result['result']['rc']);
        $this->assertSame('passed', $result['result']['output']);
        $this->assertStringContainsString('alias0: not a customer account (uid_out_of_range)', file_get_contents($result['stderrPath']));
    }

    public function testEveryCallerAsksBeforeItsFirstChange(): void
    {
        $guard = 'pmssUserLifecycleRequireSignalSafe(';
        $terminate = $this->pmssReadRepoExecutableSource('scripts/terminateUser.php');
        $this->assertOrderedStrings([
            '$knownUsers =',
            "pmssUserLifecycleRequireSignalSafe('terminate', \$username, \$resume);",
            "if (\$continue == 'N')",
            "'expire_account_before_kill'",
            "'kill_processes_initial'",
            "'kill_processes_retry'",
            'pmssTerminateUserInitialRemovalSteps($username, $uid)',
        ], $terminate);
        $suspend = $this->pmssReadRepoExecutableSource('scripts/suspend.php');
        $this->assertOrderedStrings([
            'pmssUserLifecycleRequireUserRoots(',
            "pmssUserLifecycleRequireSignalSafe('suspend', \$username);",
            'pmssUserLifecycleSetSuspendedState(',
            "'lock_account'",
            "'set_expiry'",
            "'kill_processes'",
            'function pmssSuspendExpireAndKill(',
            "'kill_processes_after_expiry'",
        ], $suspend);
        $recreate = $this->pmssReadRepoExecutableSource('scripts/recreateUser.php');
        $this->assertOrderedStrings([
            '$passwd = pmssUserAccountLookup($userName);',
            "pmssUserLifecycleRequireSignalSafe('recreate', \$userName);",
            'pmssLockFileAcquire(',
            'pmssRecreateMoveTopDirectory($backupDir, $supersededBackup)',
            "'pkill -9 -u '",
        ], $recreate);
        $orphan = $this->pmssReadRepoExecutableSource('scripts/lib/user/add/orphanCleanup.php');
        $this->assertOrderedStrings([
            'pmssUserLifecycleSignalRefusal($userName, true)',
            "'killall -9 -u '",
            "'userdel -r '",
        ], $orphan);
        // One decision per run, never a second spelling of it in a caller.
        foreach (['scripts/terminateUser.php', 'scripts/suspend.php', 'scripts/recreateUser.php'] as $path) {
            $this->assertSame(1, substr_count($this->pmssReadRepoExecutableSource($path), $guard), $path);
        }
        $this->assertSame(1, substr_count($orphan, 'pmssUserLifecycleSignalRefusal('));
    }

    public function testFacadeLoadsTheGuardAndTheTerminateBuildersUseTheSameFloor(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/lib/userLifecycle.php', "'user/lifecycleSignalGuard.php'");
        $this->assertSame(1000, PMSS_ACCOUNT_UID_FLOOR);
        // A system uid fails the step builders too, not only the guard (they ran after the first kills before).
        foreach ([1, 999, 0] as $uid) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($uid): void {
                \pmssTerminateUserInitialRemovalSteps('user1234', $uid);
            });
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($uid): void {
                \pmssTerminateUserResetFailedCommand($uid);
            });
        }
        $this->assertSame(5, count(\pmssTerminateUserInitialRemovalSteps('user1234', 1000)));
        $this->assertStringContainsString("'user@1000.service'", \pmssTerminateUserResetFailedCommand(1000));
    }

    /** Every script that spells a name-keyed kill or userdel is a known caller; a new one must join the guard. */
    public function testNoUnguardedNameKeyedKillOrUserdelExists(): void
    {
        $known = [
            'scripts/lib/user/add/orphanCleanup.php' => 'pmssUserLifecycleSignalRefusal(',
            'scripts/lib/user/termination/commands.php' => null,
            'scripts/recreateUser.php' => 'pmssUserLifecycleRequireSignalSafe(',
            'scripts/suspend.php' => 'pmssUserLifecycleRequireSignalSafe(',
            'scripts/terminateUser.php' => 'pmssUserLifecycleRequireSignalSafe(',
        ];
        $found = [];
        $root = $this->pmssRepoPath('scripts');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = 'scripts/'.substr($file->getPathname(), strlen($root) + 1);
            if (substr($relative, -4) !== '.php' || strpos($relative, 'scripts/lib/tests/') === 0) continue;
            if (preg_match('/killall|pkill|userdel/', (string) file_get_contents($file->getPathname())) !== 1) continue;
            // Comments describe the commands; only code that spells one is a caller.
            if (preg_match("/(?:killall|pkill) -[0-9A-Za-z]+ -u\\b|'userdel |userdel -r|'userdel'/", $this->pmssReadRepoExecutableSource($relative)) === 1) {
                $found[] = $relative;
            }
        }
        sort($found);
        $expected = array_keys($known);
        sort($expected);
        $this->assertSame($expected, $found);
        foreach ($known as $path => $call) {
            if ($call !== null) $this->pmssAssertRepoFileContainsString($path, $call);
        }
        // commands.php only builds steps; its caller is the guarded script above.
        $this->pmssAssertRepoFileContainsString('scripts/lib/user/termination/commands.php', 'PMSS_ACCOUNT_UID_FLOOR');
    }

    public function testPasswdListingSkipsUidZeroAliasesAndSystemUids(): void
    {
        $records = [
            'root:x:0:0:root:/root:/bin/bash',
            'alias0:x:0:0::/home/alias0:/bin/bash',
            'daemon:x:1:1:daemon:/usr/sbin:/usr/sbin/nologin',
            'sys999:x:999:999::/home/sys999:/bin/false',
            'cust1000:x:1000:1000::/home/cust1000:/bin/bash',
            'cust1002:x:1002:1002::/home/cust1002:/bin/bash',
            'cust1001:x:1001:1001::/home/cust1001:/bin/bash',
            'garbage:x:abc:1::/home/garbage:/bin/bash',
            'blank:x::1::/home/blank:/bin/bash',
            'srvadmin:x:1100:1100::/home/srvadmin:/bin/bash',
            'nobody:x:65534:65534:nobody:/nonexistent:/usr/sbin/nologin',
            'short:x:1:2',
        ];
        $script = 'namespace PasswdListFixture; $records = '.var_export($records, true).';'
            .'function file($path, $flags = 0) { return $path === "/etc/passwd" ? $GLOBALS["records"] : \file($path, $flags); }';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/userFilesystem.php', 'PasswdListFixture');
        $script .= 'echo json_encode(userFilesystem::listPasswdUsers());';
        $this->assertSame(['cust1000', 'cust1001', 'cust1002'], $this->pmssRunInlinePhpJson($script));
    }

    /** Real passwd lookups for root and daemon; the recorded runner shows no step is ever started. */
    public function testOrphanCleanupRefusesSystemAccountsAndStillCleansANameWithoutEntry(): void
    {
        if (posix_getpwnam('qatstnoe') !== false || posix_getpwnam('root') === false || posix_getpwnam('daemon') === false) {
            throw new SkipTest('Fixture names do not match this host passwd database');
        }
        $lib = $this->pmssRepoPath('scripts/lib');
        $script = 'require_once '.var_export($lib.'/users.php', true).'; require_once '.var_export($lib.'/user/add/orphanCleanup.php', true).';';
        $script .= <<<'PHP'
function logProvisionMessage(string $message): void { $GLOBALS['logs'][] = $message; }
function runProvisionStep(string $label, string $command): int { $GLOBALS['steps'][] = $label; return 0; }
class FakeUsers extends users {
    public function __construct() {}
    public function removeUser(string $username): void { $GLOBALS['removed'][] = $username; }
}
$results = [];
foreach (['root', 'daemon', 'qatstnoe'] as $name) {
    $GLOBALS['logs'] = $GLOBALS['steps'] = $GLOBALS['removed'] = [];
    $results[$name] = [pmssAddUserCleanupFailedProvision(new FakeUsers(), $name, '/home/'.$name),
        count($GLOBALS['steps']), $GLOBALS['steps'][0] ?? '', $GLOBALS['removed'], $GLOBALS['logs'][0] ?? ''];
}
echo json_encode($results);
PHP;
        $this->assertSame([
            'root' => [false, 0, '', [], 'Refusing failed provisioning cleanup: root is not a customer account (uid_out_of_range)'],
            'daemon' => [false, 0, '', [], 'Refusing failed provisioning cleanup: daemon is not a customer account (uid_out_of_range)'],
            'qatstnoe' => [true, 11, 'Kill lingering user processes', ['qatstnoe'], 'Removed stale user database entry'],
        ], $this->pmssRunInlinePhpJson($script));
    }
}
