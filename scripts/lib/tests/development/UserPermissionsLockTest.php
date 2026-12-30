<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

/**
 * Concurrent userPermissions passes on one account raced on the traffic files'
 * immutable flag (EPERM on chown); the per-account lock must be held before any change.
 */
class UserPermissionsLockTest extends EntrypointFixtureTestCase
{
    public function testPerAccountLockPrecedesEveryMutation(): void
    {
        $lockDir = $this->pmssMakeTempDir('pmss-permissions-lock-', 0700);
        $marker = $lockDir.'/steps';
        // Another pass holds the account's lock: this pass waits (the timeout ends it) and changes nothing.
        $holder = fopen($lockDir.'/pmss-userPermissions-fixtur01.lock', 'c');
        $this->assertTrue(flock($holder, LOCK_EX));
        $blocked = $this->runPermissionsPass($lockDir, $marker);
        $this->assertSame(124, $blocked['rc'], $blocked['output']);
        $this->assertFalse(file_exists($marker), 'no repair step may run while another pass holds the lock');
        flock($holder, LOCK_UN);
        fclose($holder);
        // With the lock free the pass runs, holding the lock for every step until it exits.
        $free = $this->runPermissionsPass($lockDir, $marker);
        $this->assertSame(0, $free['rc'], $free['output']);
        $this->assertSame("scan held\nconverge held\nresult held\n", (string) file_get_contents($marker));
    }

    public function testADetachedPassEndsTheLauncherBeforeTheLock(): void
    {
        $lockDir = $this->pmssMakeTempDir('pmss-permissions-detached-', 0700);
        $run = $this->runPermissionsPass($lockDir, $lockDir.'/steps', ['PMSS_TEST_DETACHED_RC' => '1']);
        $this->assertSame(1, $run['rc'], $run['output']);
        $this->assertSame(['.', '..'], scandir($lockDir), 'the launcher takes no lock and repairs nothing itself');
    }

    /** Run scripts/util/userPermissions.php for fixtur01 with the repair steps recorded; the lock helpers are real. */
    private function runPermissionsPass(string $lockDir, string $marker, array $env = []): array
    {
        $script = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';$marker = '.var_export($marker, true).';'.<<<'PHP'
class userFilesystem { public static function requireCliUserHome($user, ...$rest) { return ['username' => $user, 'homeDir' => '/fixture/home/'.$user]; } }
function pmssUserAccountLookup($user) { return ['uid' => 1001, 'gid' => 1001]; }
function pmssUserPermissionsDetachedRun($user, $home, $script) { return getenv('PMSS_TEST_DETACHED_RC') === false ? null : (int) getenv('PMSS_TEST_DETACHED_RC'); }
function lockStateOfFixture() {
    $probe = fopen(getenv('PMSS_RUNTIME_LOCK_DIR').'/pmss-userPermissions-fixtur01.lock', 'c');
    $held = !flock($probe, LOCK_EX | LOCK_NB);
    fclose($probe);
    return $held ? 'held' : 'free';
}
function pmssHomeOwnerScanBeforeRepair($user) { file_put_contents($GLOBALS['marker'], 'scan '.lockStateOfFixture()."\n", FILE_APPEND); }
function pmssUserPermissionsConverge($user, $home, $ids) { file_put_contents($GLOBALS['marker'], 'converge '.lockStateOfFixture()."\n", FILE_APPEND); }
function pmssUserPermissionsResult() { file_put_contents($GLOBALS['marker'], 'result '.lockStateOfFixture()."\n", FILE_APPEND); return 0; }
$argv = ['userPermissions.php', 'fixtur01'];
PHP;
        $script .= 'eval('.var_export($this->pmssEntrypointFileSource('scripts/util/userPermissions.php', [], '/^(if \(is_file[^\n]+\{\n)?\h*require_once [^\n]+;\n(\}\n)?/m'), true).');';
        return $this->pmssExecShellCommand('timeout --kill-after=5 1 '.$this->pmssBuildInlinePhpCommand($script), $env + ['PMSS_RUNTIME_LOCK_DIR' => $lockDir]);
    }
}
