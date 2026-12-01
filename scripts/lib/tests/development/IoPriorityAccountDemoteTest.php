<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/ioPriorityAccountDemote.php';

/** The realtime-class pass runs against a fake /proc and recorded readers; nothing real is touched. */
final class IoPriorityAccountDemoteTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-io-priority-']; }

    private const REALTIME = "realtime: prio 2\n";
    private const BEST_EFFORT = "best-effort: prio 4\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->pmssEnsureDir($this->tempDir.'/state');
        $this->pmssTrackEnvOverrides(['PMSS_STATE_DIR' => $this->tempDir.'/state', 'PMSS_DRY_RUN' => ''], true);
    }

    /** One /proc/<pid>/task/<tid>/status text. */
    private static function status(int $uid, int $ppid = 1000, ?array $uids = null): string
    {
        $uids = $uids ?? [$uid, $uid, $uid, $uid];
        return "Name:\tfixture\nPPid:\t".$ppid."\nUid:\t".implode("\t", $uids)."\nGid:\t".$uids[0]."\t".$uids[0]."\t".$uids[0]."\t".$uids[0]."\n";
    }

    private function task(int $pid, int $tid, string $status): void
    {
        $this->pmssWriteFile($this->tempDir.'/proc/'.$pid.'/task/'.$tid.'/status', $status);
    }

    /** A clock that moves one second per reading. */
    private static function ticking(): callable
    {
        $now = 1000.0;
        return static function () use (&$now): float { return $now++; };
    }

    /**
     * Run the pass. $classes maps task id => the class text its reader returns (null = unreadable).
     * A successful set moves the task to best-effort, as ionice would.
     *
     * @return array{0:array,1:int[],2:int[]} result, the task ids the setter received, the task ids the reader received
     */
    private function sweep(array $classes, bool $dryRun = false, int $max = 100, ?callable $onRead = null, int $after = 0, float $seconds = 120.0, ?callable $clock = null): array
    {
        $set = [];
        $read = [];
        $result = \pmssIoPriorityAccountDemoteRun(
            $this->tempDir.'/proc',
            function (int $tid) use (&$classes, &$read, $onRead) {
                $read[] = $tid;
                if ($onRead !== null) {
                    $onRead($tid);
                }
                return $classes[$tid] ?? null;
            },
            function (int $tid) use (&$classes, &$set): bool {
                $set[] = $tid;
                $classes[$tid] = self::BEST_EFFORT;
                return true;
            },
            $dryRun,
            $max,
            $seconds,
            $after,
            $clock
        );
        return [$result, $set, $read];
    }

    /**
     * Run the update step with the readers and setter recorded; returns [rc, log lines, task ids read, task ids set].
     *
     * @return array{0:int,1:string[],2:int[],3:int[]}
     */
    private function step(array &$classes, int $max = 100, float $seconds = 120.0, ?callable $clock = null, ?callable $readOverride = null): array
    {
        $log = [];
        $read = [];
        $set = [];
        $rc = \pmssIoPriorityAccountDemoteUpdateStep(
            $readOverride ?? function (int $tid) use (&$classes, &$read) { $read[] = $tid; return $classes[$tid] ?? null; },
            function (int $tid) use (&$classes, &$set): bool { $set[] = $tid; $classes[$tid] = self::BEST_EFFORT; return true; },
            $this->tempDir.'/proc',
            function (string $line) use (&$log): void { $log[] = $line; },
            $max,
            $seconds,
            $clock ?? self::ticking()
        );
        return [$rc, $log, $read, $set];
    }

    private function record(): string
    {
        return trim((string) @file_get_contents($this->tempDir.'/state/ioPriorityAccountDemote'));
    }

    public function testRealtimeAccountTaskIsDemotedAndASecondRunFindsNothing(): void
    {
        $this->task(4000, 4000, self::status(1000));

        [$result, $set] = $this->sweep([4000 => self::REALTIME]);
        $this->assertSame([4000], $set);
        $this->assertSame(['checked' => 1, 'realtime' => 1, 'demoted' => 1, 'failed' => 0, 'unread' => 0, 'truncated' => '', 'lastPid' => 4000], array_diff_key($result, ['lines' => 1]));
        $this->assertSame(['demoted task 4000 of process 4000'], $result['lines']);

        // Same fake host, class now best-effort: nothing to do.
        [$second, $setAgain] = $this->sweep([4000 => self::BEST_EFFORT]);
        $this->assertSame([], $setAgain);
        $this->assertSame(0, $second['realtime']);
    }

    public function testOnlyTasksWithAnAccountUidAreTouched(): void
    {
        $this->task(1, 1, self::status(0, 0));
        $this->task(2, 2, self::status(0, 0));
        $this->task(3, 3, self::status(0, 2));                        // kernel thread
        $this->task(4, 4, self::status(1001, 2));                     // child of pid 2, even with an account uid
        $this->task(500, 500, self::status(0));                       // root
        $this->task(501, 501, self::status(33));                      // system account
        $this->task(502, 502, self::status(999));                     // last uid below the floor
        $this->task(503, 503, self::status(1000, 1000, [1000, 0, 1000, 1000]));   // effective uid root
        $this->task(504, 504, self::status(1000, 1000, [0, 1000, 1000, 1000]));   // real uid root
        $this->task(505, 505, self::status(1000));                    // first account uid
        $this->task(506, 506, self::status(100999));                  // a later account uid
        $classes = [];
        foreach ([1, 2, 3, 4, 500, 501, 502, 503, 504, 505, 506] as $tid) {
            $classes[$tid] = self::REALTIME;
        }

        [$result, $set, $read] = $this->sweep($classes);
        $this->assertSame([505, 506], $set);
        $this->assertSame([505, 506], array_values(array_unique($read)), 'No fork is spent on a task the pass will never change');
        $this->assertSame(2, $result['demoted']);
    }

    public function testEveryThreadOfAProcessIsHandled(): void
    {
        $this->task(6000, 6000, self::status(1500));
        $this->task(6000, 6001, self::status(1500));
        $this->task(6000, 6002, self::status(1500));

        [$result, $set] = $this->sweep([6000 => self::REALTIME, 6001 => self::BEST_EFFORT, 6002 => self::REALTIME]);
        $this->assertSame([6000, 6002], $set);
        $this->assertSame(3, $result['checked']);
    }

    public function testOtherClassesAndUnreadableTasksAreLeftAlone(): void
    {
        $classes = [7000 => "best-effort: prio 0\n", 7001 => "idle\n", 7002 => "none: prio 4\n", 7003 => null, 7004 => "realtime-ish\n", 7005 => ''];
        foreach (array_keys($classes) as $tid) {
            $this->task($tid, $tid, self::status(2000));
        }

        [$result, $set] = $this->sweep($classes);
        $this->assertSame([], $set);
        $this->assertSame(0, $result['realtime']);
        $this->assertSame(6, $result['checked']);
    }

    public function testATaskWhoseClassCannotBeReadIsCountedUnlessItEnded(): void
    {
        $this->task(7100, 7100, self::status(2000));
        $this->task(7101, 7101, self::status(2000));
        $gone = $this->tempDir.'/proc/7101/task/7101/status';

        // 7100 exists but ionice could not read it; 7101 ended while it was being read.
        $result = \pmssIoPriorityAccountDemoteRun(
            $this->tempDir.'/proc',
            static function (int $tid) use ($gone) {
                if ($tid === 7101) {
                    @unlink($gone);
                }
                return null;
            },
            static function (int $tid): bool { return true; },
            false
        );
        $this->assertSame(1, $result['unread']);
        $this->assertSame(0, $result['realtime']);
    }

    public function testDryRunListsAndChangesNothing(): void
    {
        $this->task(8000, 8000, self::status(3000));

        [$result, $set] = $this->sweep([8000 => self::REALTIME], true);
        $this->assertSame([], $set);
        $this->assertSame(['would demote task 8000 of process 8000'], $result['lines']);
        $this->assertSame(1, $result['realtime']);
        $this->assertSame(0, $result['demoted']);
    }

    public function testThePassIsBoundedByTaskCountAndResumesAfterTheLastFinishedProcess(): void
    {
        for ($tid = 9000; $tid < 9005; $tid++) {
            $this->task($tid, $tid, self::status(4000));
        }
        $classes = [9000 => self::REALTIME, 9001 => self::REALTIME, 9002 => self::REALTIME, 9003 => self::REALTIME, 9004 => self::REALTIME];

        [$result, $set] = $this->sweep($classes, false, 2);
        $this->assertSame([9000, 9001], $set);
        $this->assertSame('tasks', $result['truncated']);
        $this->assertSame(2, $result['checked']);
        $this->assertSame(9001, $result['lastPid']);

        [$next, $setNext] = $this->sweep($classes, false, 100, null, 9001);
        $this->assertSame([9002, 9003, 9004], $setNext);
        $this->assertSame('', $next['truncated']);
    }

    public function testThePassIsBoundedByWallTime(): void
    {
        for ($tid = 9500; $tid < 9510; $tid++) {
            $this->task($tid, $tid, self::status(4000));
        }
        $classes = array_fill_keys(range(9500, 9509), self::REALTIME);

        // The clock moves one second per reading: the start reading and the first task's check fit in 3 seconds, the rest do not.
        [$result, $set] = $this->sweep($classes, false, 100, null, 0, 3.0, self::ticking());
        $this->assertSame('time', $result['truncated']);
        $this->assertSame([9500, 9501], $set);
        $this->assertSame(9501, $result['lastPid']);
    }

    public function testATaskWhoseUidNoLongerQualifiesAtTheSecondReadIsSkipped(): void
    {
        $this->task(9100, 9100, self::status(5000));
        $path = $this->tempDir.'/proc/9100/task/9100/status';

        // The uid of the task changes between the class read and the change.
        [$result, $set] = $this->sweep([9100 => self::REALTIME], false, 100, function (int $tid) use ($path): void {
            file_put_contents($path, self::status(0, 0));
        });
        $this->assertSame([], $set);
        $this->assertSame(1, $result['realtime']);
        $this->assertSame(0, $result['demoted']);
    }

    public function testAFailedChangeIsCountedAndATaskThatEndedIsNot(): void
    {
        $this->task(9200, 9200, self::status(6000));
        $this->task(9201, 9201, self::status(6000));
        $this->task(9202, 9202, self::status(6000));
        $gone = $this->tempDir.'/proc/9202/task/9202/status';

        // 9200: the setter reports failure. 9201: it reports success but the class is still realtime.
        // 9202: the setter fails because the task ended.
        $result = \pmssIoPriorityAccountDemoteRun(
            $this->tempDir.'/proc',
            static function (int $tid) { return self::REALTIME; },
            static function (int $tid) use ($gone): bool {
                if ($tid === 9202) {
                    @unlink($gone);
                }
                return $tid === 9201;
            },
            false
        );
        $this->assertSame(2, $result['failed']);
        $this->assertSame(0, $result['demoted']);
        $this->assertSame(3, $result['realtime']);
    }

    public function testMalformedAndMissingStatusFilesAreSkipped(): void
    {
        $this->task(9300, 9300, "Name:\tx\nPPid:\t1\n");
        $this->task(9301, 9301, "Name:\tx\nPPid:\t1\nUid:\t1000\t1000\n");
        $this->task(9302, 9302, 'garbage');
        @mkdir($this->tempDir.'/proc/9303/task/9303', 0755, true);
        @mkdir($this->tempDir.'/proc/self', 0755, true);

        [$result, $set] = $this->sweep([9300 => self::REALTIME, 9301 => self::REALTIME, 9302 => self::REALTIME, 9303 => self::REALTIME]);
        $this->assertSame([], $set);
        $this->assertSame(0, $result['checked']);
    }

    public function testClassOutputParser(): void
    {
        $this->assertTrue(\pmssIoPriorityOutputIsRealtime("realtime: prio 2\n"));
        $this->assertTrue(\pmssIoPriorityOutputIsRealtime("  realtime: prio 0"));
        $this->assertTrue(\pmssIoPriorityOutputIsRealtime('realtime'));
        foreach (["best-effort: prio 4", 'idle', 'none: prio 4', '', 'unrealtime: prio 1', "x\nrealtime: prio 2"] as $other) {
            $this->assertFalse(\pmssIoPriorityOutputIsRealtime($other), $other);
        }
    }

    public function testTheStepDemotesOnceRecordsItAndLaterUpdatesDoNotWalk(): void
    {
        $this->task(4100, 4100, self::status(1000));
        $this->task(4101, 4101, self::status(1001));
        $classes = [4100 => self::REALTIME, 4101 => self::BEST_EFFORT];

        [$rc, $log, , $set] = $this->step($classes);
        $this->assertSame(0, $rc);
        $this->assertSame([4100], $set);
        $this->assertSame('done', $this->record());
        $this->assertTrue(in_array('demoted task 4100 of process 4100', $log, true));

        // A task promoted afterwards is not looked at: the host has had its one pass.
        $classes[4100] = self::REALTIME;
        [$rcAgain, $logAgain, $readAgain, $setAgain] = $this->step($classes);
        $this->assertSame(0, $rcAgain);
        $this->assertSame([], $readAgain);
        $this->assertSame([], $setAgain);
        $this->assertSame([], $logAgain);
    }

    public function testAPassThatStoppedEarlyContinuesAfterTheLastFinishedProcessAndThenRecordsDone(): void
    {
        for ($tid = 4200; $tid < 4205; $tid++) {
            $this->task($tid, $tid, self::status(2000));
        }
        $classes = array_fill_keys(range(4200, 4204), self::REALTIME);

        [$rc, $log, , $set] = $this->step($classes, 2);
        $this->assertSame(0, $rc);
        $this->assertSame([4200, 4201], $set);
        $this->assertSame('resume 4201', $this->record());
        $this->assertTrue(in_array('[WARN] I/O class pass truncated (tasks limit); the next update continues after process 4201', $log, true));

        [, , , $setSecond] = $this->step($classes, 2);
        $this->assertSame([4202, 4203], $setSecond);
        $this->assertSame('resume 4203', $this->record());

        [, , , $setThird] = $this->step($classes, 2);
        $this->assertSame([4204], $setThird);
        $this->assertSame('done', $this->record());
    }

    public function testAFailedChangeRecordsNothingSoTheNextUpdateRepeatsThePass(): void
    {
        $this->task(4300, 4300, self::status(2000));
        $log = [];
        $rc = \pmssIoPriorityAccountDemoteUpdateStep(
            static function (int $tid) { return self::REALTIME; },
            static function (int $tid): bool { return false; },
            $this->tempDir.'/proc',
            function (string $line) use (&$log): void { $log[] = $line; },
            100,
            120.0
        );
        $this->assertSame(0, $rc);
        $this->assertSame('', $this->record());
        $this->assertTrue(in_array('could not demote task 4300 of process 4300', $log, true));
        $this->assertTrue(in_array('[WARN] I/O class pass not recorded: 1 task(s) could not be changed and 0 could not be read; the next update repeats it', $log, true));
    }

    public function testAnUnreadableTaskRecordsNothingSoTheNextUpdateRepeatsThePass(): void
    {
        $this->task(4350, 4350, self::status(2000));
        $log = [];
        $rc = \pmssIoPriorityAccountDemoteUpdateStep(
            static function (int $tid) { return null; },
            static function (int $tid): bool { return true; },
            $this->tempDir.'/proc',
            function (string $line) use (&$log): void { $log[] = $line; },
            100,
            120.0
        );
        $this->assertSame(0, $rc);
        $this->assertSame('', $this->record());
        $this->assertTrue(in_array('[WARN] I/O class pass not recorded: 0 task(s) could not be changed and 1 could not be read; the next update repeats it', $log, true));
    }

    public function testAnErrorInThePassIsLoggedAndNeverFailsTheUpdate(): void
    {
        $this->task(4400, 4400, self::status(2000));
        $classes = [];
        [$rc, $log] = $this->step($classes, 100, 120.0, null, static function (int $tid) {
            throw new \RuntimeException('probe failed');
        });
        $this->assertSame(0, $rc);
        $this->assertSame('', $this->record());
        $this->assertTrue(in_array('[WARN] I/O class pass failed: RuntimeException: probe failed', $log, true));
    }

    public function testDryRunRecordsNothing(): void
    {
        $this->task(4500, 4500, self::status(2000));
        $this->pmssTrackEnvOverrides(['PMSS_DRY_RUN' => '1'], true);
        $classes = [4500 => self::REALTIME];

        [$rc, $log, , $set] = $this->step($classes);
        $this->assertSame(0, $rc);
        $this->assertSame([], $set);
        $this->assertSame('', $this->record());
        $this->assertTrue(in_array('would demote task 4500 of process 4500', $log, true));
    }

    public function testLogCarriesAtMostFiftyTaskLinesAndTheTotals(): void
    {
        $classes = [];
        for ($tid = 5000; $tid < 5060; $tid++) {
            $this->task($tid, $tid, self::status(3000));
            $classes[$tid] = self::REALTIME;
        }

        [, $log] = $this->step($classes);
        $this->assertSame(52, count($log));
        $this->assertSame('... and 10 more', $log[50]);
        $this->assertSame('I/O class pass: checked=60 realtime=60 demoted=60 failed=0 unread=0', $log[51]);
    }

    public function testWiringInTheUpdateRunAndNoCronOrLogrotateEntry(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/util/update-step2.php', [
            "runStep('Refreshing root cron configuration', '/scripts/util/setupRootCron.php');",
            "pmssWriteCompletedVersionMarker('/etc/seedbox/config/version', '/etc/seedbox/config/version.completed', 'logmsg');",
            "pmssRunProfiledCallable('Returning account tasks to best-effort I/O', 'pmssIoPriorityAccountDemoteUpdateStep', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);",
            "pmssRunProfiledCallable('Refreshing MOTD'",
        ]);
        $this->pmssAssertRepoFileContainsString('scripts/util/update-step2.php', "'update/ioPriorityAccountDemote.php'");
        $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/seedbox/config/root.cron', ['ionice'], ['ioPriorityAccountDemote' => 'No cron line runs the pass: it is an update step']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/seedbox/config/template.logrotate.pmss', ['/var/log/pmss/'], ['ioPriorityAccountDemote' => 'The pass logs through the update log']);
        $this->assertFalse(file_exists($this->pmssRepoPath('scripts/cron/ioPriorityAccountDemote.php')));
        $this->pmssAssertRepoFileContainsString('docs/adr/0352-account-tasks-leave-the-realtime-io-class.md', '# ADR 0352');
    }
}
