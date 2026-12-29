<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** Ownership convergence for scripts/lib/update/users/webRootReconcile.php. */
class UserWebRootReconcilePermissionsTest extends FunctionObservationTestCase
{
    use MiniMachineCaseTrait;

    public function testFullAndPartialRecoveryPreserveClassesForRealNonRootAccount(): void
    {
        foreach (['full', 'empty', 'partial'] as $mode) {
            $result = $this->reconcileFixture($mode, 0, true);
            $this->assertTrue($result['ok'], implode('|', $result['messages']));
            $this->assertTrue($result['account']['uid'] > 0);
            foreach (['index.php', 'rutorrent/index.html'] as $path) {
                $this->assertSame([$result['account']['uid'], $result['account']['gid'], 0640], $result['metadata'][$path]);
            }
            foreach (['', 'rutorrent', 'rutorrent/conf'] as $path) {
                $this->assertSame([$result['account']['uid'], $result['account']['gid']], array_slice($result['metadata'][$path], 0, 2));
            }
            $this->assertSame([0, 0, 0754], $result['metadata']['rutorrent/conf/config.php']);
            $this->assertSame(1, count($result['steps']));
            $this->pmssAssertArraySubsetSame(['command' => $result['expectedCommand'],
                'config' => $mode === 'partial' ? 'skeleton-config' : 'generated-config'], $result['steps'][0]);
            $this->pmssAssertArraySubsetSame(['customer' => 'customer-data',
                'panelHash' => hash('sha256', "panel\0\xff\n"), 'emptySize' => 0], $result);
        }
    }

    public function testHealthyAndLockedRootsDoNotRunPermissionRepair(): void
    {
        foreach (['healthy', 'locked'] as $mode) {
            $result = $this->reconcileFixture($mode);
            $this->pmssAssertArraySubsetSame(['ok' => $mode === 'healthy', 'steps' => []], $result);
        }
    }

    public function testNonzeroAndTimeoutRepairsFailWithVisibleReason(): void
    {
        foreach (['full', 'partial'] as $mode) foreach ([1, 23, 124] as $rc) {
            $result = $this->reconcileFixture($mode, $rc);
            $this->assertFalse($result['ok']);
            $this->assertTrue($result['lockReleased']);
            $this->assertSame(1, count($result['steps']));
            $this->assertStringContainsAllStrings(['permission repair failed rc='.$rc,
                'reason=permissions-failed'], implode('|', $result['messages']));
        }
    }

    /** The pass after a restore is the same walk as the account refresh: it runs under the deadline sized from the account's entry count. */
    public function testRestoredWebRootPassRunsUnderTheScaledDeadline(): void
    {
        $account = posix_getpwuid(posix_geteuid());
        // A host deadline of 0 (an old migration left PMSS_COMMAND_TIMEOUT=0) is the 1200 s command default in the update, never unbounded. The last two cases are the cron GUI watchdog: it shares the reconciler, but holds no root cron off and keeps the plain deadline, 0 included.
        foreach ([[1000000, '1200', '6200', '1'], [null, '1200', '1200', '1'], [1000000, '2000', '7000', '1'],
            [1000000, '0', '6200', '1'], [null, '0', '1200', '1'], [1000000, '1200', '1200', '0'], [1000000, '0', '0', '0']] as [$entries, $commandTimeout, $expected, $updateFlow]) {
            $bin = $this->pmssMakeTempDir('pmss-reconcile-bin-');
            $this->pmssWriteFile($bin.'/repquota', "#!/bin/sh\n".($entries === null ? 'exit 2'
                : 'echo "*** Report for user quotas on device /dev/mock"; echo "#'.$account['uid'].' -- 100 200 300 '.$entries.' 0 0"')."\n");
            chmod($bin.'/repquota', 0755);
            $result = $this->reconcileFixture('partial', 0, false, ['PATH' => $bin.':'.getenv('PATH'), 'PMSS_COMMAND_TIMEOUT' => $commandTimeout, 'PMSS_TEST_UPDATE_FLOW' => $updateFlow]);
            $this->assertTrue($result['ok'], implode('|', $result['messages']));
            $this->assertSame(1, count($result['steps']));
            $this->assertSame($expected, $result['steps'][0]['deadline'], var_export($entries, true).' entries, host deadline '.$commandTimeout.', update flow '.$updateFlow);
        }
    }

    public function testSecondReconcileDoesNotRepeatPermissionRepair(): void
    {
        $result = $this->reconcileFixture('repeat');
        $this->assertTrue($result['ok']);
        $this->assertTrue($result['second']);
        $this->assertSame(1, count($result['steps']));
    }

    public function testUnsafeSkeletonDoesNotRunPermissionRepair(): void
    {
        $result = $this->reconcileFixture('unsafe');
        $this->assertFalse($result['ok']);
        $this->pmssAssertArraySubsetSame(['steps' => [], 'customer' => 'customer-data'], $result);
        $this->assertTrue($result['lockReleased']);
    }

    /**
     * The reconciler run as root next to a real account (uid 1001) of a mini machine, with the skeleton, the ruTorrent templates and the
     * account's home in places of the machine. Only the modes that need a root run are offered: full, empty and partial recovery.
     */
    private function reconcileInMachine(string $mode, int $rc): array
    {
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        foreach (['index.php' => "panel\0\xff\n", 'empty.php' => '', 'rutorrent/index.html' => 'rutorrent', 'rutorrent/conf/config.php' => 'skeleton-config'] as $name => $content) {
            $m->put('/srv/skel/www/'.$name, $content, 0640);
        }
        $m->put('/srv/config/template.rutorrent.config', 'generated-config', 0640);
        $m->put('/srv/config/template.rutorrent.access', 'access', 0640);
        $m->mkdir('/srv/locks');
        if ($mode === 'empty') {
            $m->mkdir('/home/fixtur01/www');
        }
        if ($mode === 'partial') {
            $m->put('/home/fixtur01/www/customer.txt', 'customer-data', 0640);
        }
        $m->put('/home/fixtur01/data/customer.txt', 'customer-data', 0640);
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $this->assertSame(0, $m->run(['chmod', '0770', '/srv/skel'])['rc']);
        $account = ['name' => 'fixtur01', 'passwd' => 'x', 'uid' => 1001, 'gid' => 1001, 'gecos' => '', 'dir' => '/home/fixtur01', 'shell' => '/bin/bash'];
        return $this->resultOf($this->phpIn($m, $this->webRootProgram('/scripts/lib', '/home/fixtur01', $account, $mode, $rc, 'RESULT '), null,
            ['PMSS_HOME_DIR' => '/home', 'PMSS_SKEL_DIR' => '/srv/skel', 'PMSS_CONFIG_DIR' => '/srv/config', 'PMSS_USER_WEB_ROOT_LOCK_DIR' => '/srv/locks', 'PMSS_LOG_DIR' => '/srv/logs']));
    }

    /** Redirect only the CLI boundary; apply its real web-root policy in a disposable home. */
    private function reconcileFixture(string $mode, int $rc = 0, bool $nonRoot = false, array $extraEnv = []): array
    {
        if ($nonRoot) {
            return $this->reconcileInMachine($mode, $rc);
        }
        $account = posix_getpwnam($nonRoot ? 'nobody' : posix_getpwuid(posix_geteuid())['name']);
        if (!is_array($account)) throw new SkipTest('Fixture account unavailable');
        $root = $this->pmssMakeTempDir('pmss-web-permissions-');
        $homeRoot = $this->pmssEnsureDir($root.'/homes');
        $home = $this->pmssEnsureDir($homeRoot.'/'.$account['name']);
        $skel = $this->pmssEnsureDir($root.'/skel');
        $config = $this->pmssEnsureDir($root.'/config');
        $locks = $this->pmssEnsureDir($root.'/locks');
        $this->pmssWriteFiles($skel.'/www', ['index.php' => "panel\0\xff\n", 'empty.php' => '',
            'rutorrent/index.html' => 'rutorrent', 'rutorrent/conf/config.php' => 'skeleton-config']);
        $this->pmssWriteFiles($config, ['template.rutorrent.config' => 'generated-config', 'template.rutorrent.access' => 'access']);
        if ($mode === 'healthy') $this->assertTrue(\pmssTestingCopyTree($skel.'/www', $home.'/www', 0755));
        if ($mode === 'empty') $this->pmssEnsureDir($home.'/www');
        if (in_array($mode, ['partial', 'repeat'], true)) $this->pmssWriteFile($home.'/www/customer.txt', 'customer-data');
        $this->pmssWriteFile($home.'/data/customer.txt', 'customer-data');
        if ($mode === 'unsafe') $this->pmssCreateSymlinkOrSkip($home.'/data/customer.txt', $skel.'/www/unsafe.php');
        // Match production: the skeleton stays root-only while home entries belong to the account.
        foreach ([$home, $skel] as $tree) {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach (array_merge([$tree], array_keys(iterator_to_array($entries))) as $path) {
                if (is_link($path)) continue;
                if ($tree === $home && posix_geteuid() === 0) { chown($path, $account['uid']); chgrp($path, $account['gid']); }
                if (is_file($path)) chmod($path, 0640);
            }
        }
        chmod($skel, 0770);
        $env = $extraEnv + ['PMSS_HOME_DIR' => $homeRoot, 'PMSS_SKEL_DIR' => $skel,
            'PMSS_CONFIG_DIR' => $config, 'PMSS_USER_WEB_ROOT_LOCK_DIR' => $locks, 'PMSS_LOG_DIR' => $root.'/logs'];
        return $this->pmssRunInlinePhpJson($this->webRootProgram(dirname(__DIR__, 2), $home, $account, $mode, $rc, ''), $env);
    }

    /** The code that runs the web-root reconciler for one fixture, with the library at $lib; it prints $resultPrefix and the result as JSON. */
    private function webRootProgram(string $lib, string $home, array $account, string $mode, int $rc, string $resultPrefix): string
    {
        return ($this->pmssObservationFunctionsFixture('WebRootPermissionsFixture', ['pmssUserReconcileWebRoot'], ' require '.var_export($lib.'/update/users.php', true).';'
            .'require_once '.var_export($lib.'/testing/outputFixture.php', true).';'
            .'require '.var_export($lib.'/user/permissionsApply.php', true).';'
            .'require '.var_export($lib.'/user/permissionsPolicy.php', true).';'
            .'require_once '.var_export($lib.'/shell.php', true).';'
            .'$home='.var_export($home, true).';$account='.var_export($account, true).';'
            .'$mode='.var_export($mode, true).';$rc='.$rc.';$resultPrefix='.var_export($resultPrefix, true).';', []).<<<'PHP'
function runUserStep($user, $description, $command) {
    global $home, $account, $rc, $steps;
    $steps[] = ['command' => $command, 'deadline' => getenv('PMSS_COMMAND_TIMEOUT'), 'config' => file_get_contents($home.'/www/rutorrent/conf/config.php')];
    if ($rc !== 0 || posix_geteuid() !== 0) return $rc;
    $paths = array_fill_keys(['normal', 'local', 'ingress', 'ingressLocal'], $home.'/absent');
    [$modes, $owners] = \pmssUserPermissionsPolicy($user, $paths);
    // Keep the CLI's policy and inode-safe operations, bounded to fixture www entries.
    foreach ([$owners, $modes] as $phase => $items) foreach ($items as $item) {
        $prefix = '/home/'.$user.'/www/';
        if (strpos($item[0], $prefix) !== 0) continue;
        $path = $home.'/www/'.substr($item[0], strlen($prefix));
        if (!file_exists($path) || is_link($path)) continue;
        if ($phase === 0) \pmssUserPermissionsOwnerApply($home, $path, $item[1]);
        else \pmssUserPermissionsModeApply($user, $home, $account['uid'], $path, $item[1]);
    }
    return $GLOBALS['PMSS_USER_PERMISSIONS_FAILED_COUNT'] ?? 0;
}
$steps = $messages = [];
$ctx = ['user' => $account['name'], 'home' => $home];
$logger = static function ($message) use (&$messages) { $messages[] = $message; };
$lock = $mode === 'locked' ? \pmssLockFileAcquire(getenv('PMSS_USER_WEB_ROOT_LOCK_DIR').'/pmss-user-web-root-'.$account['name'].'.lock', true) : false;
$updateFlow = getenv('PMSS_TEST_UPDATE_FLOW') === '1';
[$ok] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUserReconcileWebRoot', [$ctx, $logger, $updateFlow]);
if (is_resource($lock)) \pmssLockHandleRelease($lock);
$second = $mode === 'repeat' ? \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUserReconcileWebRoot', [$ctx, $logger])[0] : null;
clearstatcache();
$metadata = [];
foreach (['', 'rutorrent', 'rutorrent/conf', 'index.php', 'rutorrent/index.html', 'rutorrent/conf/config.php'] as $relative) {
    $stat = @lstat($home.'/www/'.$relative);
    $metadata[$relative] = is_array($stat) ? [$stat['uid'], $stat['gid'], $stat['mode'] & 07777] : null;
}
$released = \pmssLockFileAcquire(getenv('PMSS_USER_WEB_ROOT_LOCK_DIR').'/pmss-user-web-root-'.$account['name'].'.lock', true);
$lockReleased = is_resource($released);
if ($lockReleased) \pmssLockHandleRelease($released);
echo $resultPrefix, json_encode(['ok' => $ok, 'second' => $second, 'steps' => $steps, 'messages' => $messages,
    'metadata' => $metadata, 'account' => $account, 'lockReleased' => $lockReleased, 'customer' => file_get_contents($home.'/data/customer.txt'),
    'panelHash' => @hash_file('sha256', $home.'/www/index.php'), 'emptySize' => @filesize($home.'/www/empty.php'),
    'expectedCommand' => \pmssBuildCommand('/scripts/util/userPermissions.php', [$account['name']])]);
PHP);
    }
}
