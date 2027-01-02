<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/AddUserFixture.php';
require_once __DIR__.'/RecreateUserFixture.php';
require_once dirname(__DIR__, 2).'/testing/lockJobFixture.php';

/** A lock is free once its script has ended, although a job the script started is still running. */
class AccountLockReleaseTest extends TestCase
{
    use AddUserFixture, RecreateUserFixture;

    public function testCreationLockIsFreeWhileAStartedJobRuns(): void
    {
        $this->assertSame([true, true], $this->afterwards(function (string $lock): void { $this->observeAddUser(['lock' => $lock]); }));
    }

    public function testRebuildLockIsFreeWhileAStartedJobRuns(): void
    {
        $this->assertSame([true, true], $this->afterwards(function (string $lock): void { $this->observeRecreate(['lock' => $lock]); }));
    }

    public function testWatchdogLockIsFreeWhileAStartedJobRuns(): void
    {
        $this->assertSame([true, true], $this->afterwards(function (string $lock): void {
            $library = dirname(__DIR__, 2);
            $this->pmssExecInlinePhp('require_once '.var_export($library.'/testing/lockJobFixture.php', true).';'
                .'require_once '.var_export($library.'/user/watchdog.php', true).';'
                .'$GLOBALS["case"] = '.var_export(['lock' => $lock], true).';'
                .'$held = pmssUserWatchdogLockAcquire($GLOBALS["case"]["lock"]); if ($held !== false) pmssTestingLockJobStart();');
        }));
    }

    /** The lock still does its work: a second run is refused while the first one holds it. */
    public function testHeldLockRefusesASecondRun(): void
    {
        $lock = $this->pmssMakeTempDir('pmss-account-lock-', 0700).'/held.lock';
        $held = \pmssLockFileAcquire($lock, true, 'ce');
        $this->assertTrue(is_resource($held));
        $this->assertFalse(\pmssLockFileAcquire($lock, true, 'ce', false, true, $busy));
        $this->assertTrue($busy);
        fclose($held);
    }

    /** @return array{0:bool,1:bool} the started job still runs; the lock can be taken */
    private function afterwards(callable $run): array
    {
        $lock = $this->pmssMakeTempDir('pmss-account-lock-', 0700).'/run.lock';
        $run($lock);
        $pid = (int) trim($this->pmssReadFileOrEmpty($lock.'.pid'));
        try {
            $free = \pmssLockFileAcquire($lock, true);
            return [$pid > 1 && posix_kill($pid, 0), is_resource($free)];
        } finally {
            if ($pid > 1) posix_kill($pid, SIGKILL);
        }
    }
}
