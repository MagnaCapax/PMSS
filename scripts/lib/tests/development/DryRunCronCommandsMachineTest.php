<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

/**
 * The root cron and operator commands that take --dry-run, each run for real on a machine that has what it works on: it must
 * reach its end, change nothing but the files it names (its lock), and the same command without --dry-run on the same machine
 * must change something. The kernel files these commands write live in the machine's own /sys directory, so a write shows up
 * in the list of changes. The spool case gives its files two owners (MiniMachine::owner) and skips where that is not possible.
 */
class DryRunCronCommandsMachineTest extends TestCase
{
    use MiniMachineCaseTrait;

    const SLICE = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.bfq.weight';
    const MEMORY = '/sys/fs/cgroup/memory/user.slice/memory.limit_in_bytes';
    const MEMSW = '/sys/fs/cgroup/memory/user.slice/memory.memsw.limit_in_bytes';
    const LOCKS = '/run/pmss/locks';

    private function host(): MiniMachine
    {
        $m = $this->miniMachine(false);
        foreach (['/var/log/pmss', '/var/lib/pmss'] as $directory) {
            $m->mkdir($directory);
        }
        $m->mkdir(self::LOCKS, 0700);
        $m->put('/etc/passwd', (string) $m->read('/etc/passwd')."fixtur01:x:1001:1001::/home/fixtur01:/bin/bash\n");
        $m->put('/etc/seedbox/config/users/fixtur01.json', "{\"RAM\": 1024, \"IOWeight\": 400, \"CPUWeight\": 200, \"bonusPercent\": 50}\n");
        $m->put('/home/fixtur01/.rtorrent.rc', "x\n");
        $m->put(self::SLICE, "100\n");
        $m->put('/sys/block/sda/queue/scheduler', "mq-deadline [bfq] none\n");
        $m->put(self::MEMORY, "1073741824\n");
        $m->put(self::MEMSW, "1073741824\n");
        $m->standIn('systemctl', 0, "ActiveState=active\nCPUWeight=100\nMemoryMax=4294967296\nMemoryHigh=infinity");
        return $m;
    }

    /**
     * The machine's /proc is a fresh mount of the host's own, so a command that reads the host's io pressure there reads the
     * machine that runs the test. The home owner scan starts no home while that pressure is at 15 or more and waits 300 s between
     * looks, so a busy runner held it until the run's 120 s timeout. This machine reads a quiet pressure instead; a host with no
     * pressure file has none in the machine either, and the scan then does not wait.
     */
    private function quietIoPressure(MiniMachine $m): MiniMachine
    {
        if (is_file('/proc/pressure/io')) {
            $m->procFile('/proc/pressure/io', "some avg10=0.00 avg60=0.00 avg300=0.00 total=0\nfull avg10=0.00 avg60=0.00 avg300=0.00 total=0\n");
        }
        return $m;
    }

    /** @return array<int,array{rc:int, output:string, calls:array<int, string[]>, changes:string[]}> */
    private function dryAndReal(array $argv, MiniMachine $dry, MiniMachine $real): array
    {
        return [$dry->run(array_merge($argv, ['--dry-run'])), $real->run($argv)];
    }

    /** A spool of an account the machine knows (owner 1001) and a spool whose owner (1500) has no account. */
    private function spoolHost(): MiniMachine
    {
        $m = $this->miniMachine();
        $m->mkdir(self::LOCKS, 0700);
        $m->put('/etc/passwd', (string) $m->read('/etc/passwd')."fixtur01:x:1001:1001::/home/fixtur01:/bin/bash\n");
        $m->put('/var/spool/cron/crontabs/fixtur01', "# crontab of an account\n", 0600);
        $m->put('/var/spool/cron/crontabs/ghost', "# crontab of nobody\n", 0600);
        $m->owner('/var/spool/cron/crontabs/fixtur01', 1001, 1001);
        $m->owner('/var/spool/cron/crontabs/ghost', 1500, 1500);
        return $m;
    }

    public function testCronSpoolCleanupDryRunNamesTheOrphanSpoolAndRemovesNothing(): void
    {
        $dry = $this->spoolHost();
        $run = $dry->run(['php', '/scripts/cron/cronSpoolCleanup.php', '--dry-run']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('"user":"ghost"', $run['output'], 'the dry run did not name the orphan spool');
        $this->assertStringContainsString('"status":"would_remove"', $run['output'], 'the dry run did not reach its end: '.$run['output']);
        $this->assertSame(['added '.self::LOCKS.'/pmss-cronSpoolCleanup.lock'], $run['changes'], 'what the dry run changed: '.json_encode($run['changes']));
        $real = $this->spoolHost();
        $done = $real->run(['php', '/scripts/cron/cronSpoolCleanup.php']);
        $this->assertSame(0, $done['rc'], 'the real run: '.$done['output']);
        $this->assertTrue(in_array('removed /var/spool/cron/crontabs/ghost 1500:1500', $done['changes'], true), 'the real run keeps the orphan spool: '.json_encode($done['changes']));
        $this->assertTrue($real->read('/var/spool/cron/crontabs/fixtur01') !== null, 'the spool of the account with an owner is kept');
    }

    public function testHomeOwnerScanDryRunWritesNoStateAndTheRealRunDoes(): void
    {
        $argv = ['php', '/scripts/util/homeOwnerScan.php'];
        [$dry, $real] = $this->dryAndReal($argv, $this->quietIoPressure($this->host()), $this->quietIoPressure($this->host()));
        $this->assertSame(0, $dry['rc'], 'exit code '.$dry['rc'].' (124 is the run timeout): '.$dry['output']);
        $this->assertStringContainsString('"scanned":1', $dry['output'], 'the dry run did not reach its end');
        $this->assertSame(['added '.self::LOCKS.'/pmss-homeOwnerScan.lock'], $dry['changes'], 'what the dry run changed: '.json_encode($dry['changes']));
        $this->assertSame(0, $real['rc'], 'exit code '.$real['rc'].' of the real run (124 is the run timeout): '.$real['output']);
        $this->assertTrue(in_array('added /var/lib/pmss/ownership-scan/state.json', $real['changes'], true), 'the real run writes no state: '.implode(' | ', $real['changes']));
    }

    public function testTheScanMachineReadsAQuietIoPressureAndNotTheHostsOwn(): void
    {
        if (!is_file('/proc/pressure/io')) {
            throw new SkipTest('the host has no io pressure file, so the machine has none to isolate from');
        }
        $run = $this->quietIoPressure($this->host())->run(['cat', '/proc/pressure/io']);
        $this->assertSame(0, $run['rc'], 'exit code '.$run['rc'].': '.$run['output']);
        $this->assertStringContainsString('full avg10=0.00 avg60=0.00 avg300=0.00 total=0', $run['output'], 'the machine still reads the host\'s own pressure: '.$run['output']);
    }

    public function testDirectBfqWeightDryRunPlansAndWritesNothing(): void
    {
        $dry = $this->host();
        $real = $this->host();
        $run = $dry->run(['php', '/scripts/cron/cgroupBfqWeightApply.php', '--dry-run']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('fixtur01             uid=1001 100 -> 600', $run['output'], 'the plan');
        $this->assertStringContainsString('DRY-RUN cycle total=1 written=1', $run['output'], 'the dry run did not reach its end');
        $this->assertSame([[], "100\n"], [$run['changes'], $dry->read(self::SLICE)], 'what the dry run changed: '.json_encode($run['changes']));
        $done = $real->run(['php', '/scripts/cron/cgroupBfqWeightApply.php']);
        $this->assertSame([0, '600'], [$done['rc'], trim((string) $real->read(self::SLICE))], 'the real run: '.$done['output'].json_encode($done['changes']));
        $this->assertSame(['content '.self::SLICE, 'added /var/log/pmss/cgroup-apply.jsonl'], $done['changes']);
    }

    public function testBonusCpuWeightDryRunOnlyAsksTheSliceAndTheRealRunSetsIt(): void
    {
        $argv = ['php', '/scripts/cron/cgroupBonusCpuWeightApply.php'];
        [$dry, $real] = $this->dryAndReal($argv, $this->host(), $this->host());
        $show = ['systemctl', 'show', 'user-1001.slice', '-p', 'ActiveState', '-p', 'CPUWeight'];
        $this->assertSame(0, $dry['rc'], 'exit code: '.$dry['output']);
        $this->assertStringContainsString('DRY-RUN cycle total=1 written=1', $dry['output'], 'the dry run did not reach its end');
        $this->assertSame([$show], $dry['calls'], 'a dry run only reads the slice');
        $this->assertSame(['added '.self::LOCKS.'/pmss-cgroupBonusCpuWeightApply.lock'], $dry['changes'], 'what the dry run changed: '.json_encode($dry['changes']));
        $this->assertSame([$show, ['systemctl', 'set-property', 'user-1001.slice', 'CPUWeight=300']], $real['calls'], 'the real run sets the weight');
    }

    public function testUserSliceMemswDryRunPlansTheLimitsAndWritesNothing(): void
    {
        $dry = $this->host();
        $real = $this->host();
        $run = $dry->run(['php', '/scripts/cron/cgroupUserSliceMemswApply.php', '--dry-run']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertMatches('/\[DRY-RUN\] user\.slice memory\.memsw\.limit_in_bytes: 1073741824 -> \d+\n/', $run['output'], 'the plan');
        $this->assertSame([[], "1073741824\n", "1073741824\n"], [$run['changes'], $dry->read(self::MEMORY), $dry->read(self::MEMSW)], 'what the dry run changed: '.json_encode($run['changes']));
        $done = $real->run(['php', '/scripts/cron/cgroupUserSliceMemswApply.php']);
        $this->assertSame(0, $done['rc'], 'the real run: '.$done['output']);
        $this->assertSame(['content '.self::MEMORY, 'content '.self::MEMSW], $done['changes']);
        $this->assertTrue((int) $real->read(self::MEMSW) >= 4294967296 && (int) $real->read(self::MEMORY) === 4294967296, 'limits after the real run');
    }

    public function testAccountMemswDryRunPlansTheBoundAndWritesNothing(): void
    {
        $account = '/sys/fs/cgroup/memory/user.slice/user-1001.slice/';
        $host = function () use ($account): MiniMachine {
            $m = $this->host();
            $m->put('/etc/seedbox/config/users/fixtur01.json', "{\"ramMiB\": 1024}\n");
            $m->put($account.'memory.limit_in_bytes', "4294967296\n");
            $m->put($account.'memory.memsw.limit_in_bytes', "9223372036854771712\n");
            $m->put($account.'memory.memsw.usage_in_bytes', "104857600\n");
            return $m;
        };
        $dry = $host();
        $real = $host();
        $run = $dry->run(['php', '/scripts/cron/cgroupAccountMemswApply.php', '--dry-run']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('"event":"memsw.bound"', $run['output'], 'the plan');
        $this->assertStringContainsString('"dryRun":true', $run['output'], 'the dry run did not reach its end');
        $this->assertSame(['added '.self::LOCKS.'/pmss-cgroupAccountMemswApply.lock'], $run['changes'], 'what the dry run changed: '.json_encode($run['changes']));
        $this->assertSame("9223372036854771712\n", $dry->read($account.'memory.memsw.limit_in_bytes'));
        $done = $real->run(['php', '/scripts/cron/cgroupAccountMemswApply.php']);
        $this->assertSame(0, $done['rc'], 'the real run: '.$done['output']);
        $this->assertTrue(in_array('content '.$account.'memory.memsw.limit_in_bytes', $done['changes'], true), 'the real run bounds the account: '.json_encode($done['changes']));
        $this->assertTrue((int) $real->read($account.'memory.memsw.limit_in_bytes') >= 4294967296, 'memory plus swap is never below the RAM limit');
        $this->assertSame("4294967296\n", $real->read($account.'memory.limit_in_bytes'), 'the RAM limit is not touched');
    }

    public function testAccountMemswAsksSystemdOnceWhenTheManagerDoesNotAnswer(): void
    {
        $m = $this->host();
        $m->put('/etc/passwd', (string) $m->read('/etc/passwd')."fixtur02:x:1002:1002::/home/fixtur02:/bin/bash\n");
        foreach ([['fixtur01', 1001], ['fixtur02', 1002]] as [$user, $uid]) {
            $slice = '/sys/fs/cgroup/memory/user.slice/user-'.$uid.'.slice/';
            $m->put('/etc/seedbox/config/users/'.$user.'.json', "{\"ramMiB\": 1024}\n");
            $m->put($slice.'memory.limit_in_bytes', "1073741824\n");
            $m->put($slice.'memory.memsw.limit_in_bytes', "9223372036854771712\n");
            $m->put($slice.'memory.memsw.usage_in_bytes', "104857600\n");
        }
        // Exit code 124 is what a systemctl call ends with when its deadline passes.
        $m->standIn('systemctl', 124, '');
        $run = $m->run(['php', '/scripts/cron/cgroupAccountMemswApply.php']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $asked = array_values(array_filter($run['calls'], static function (array $call): bool { return ($call[0] ?? '') === 'systemctl'; }));
        $this->assertSame(1, count($asked), 'one deadline ends every later systemd read of the run: '.json_encode($run['calls']));
        $this->assertStringContainsString('"event":"memsw.run"', $run['output']);
        foreach ([1001, 1002] as $uid) {
            $this->assertTrue((int) $m->read('/sys/fs/cgroup/memory/user.slice/user-'.$uid.'.slice/memory.memsw.limit_in_bytes') >= 1073741824, 'sized from the live limit');
        }
    }

    public function testUserConfigCgroupDryRunPrintsThePlanAndSetsNothing(): void
    {
        $argv = ['php', '/scripts/util/userConfigCgroup.php', 'fixtur01', '--apply', '--cpu-weight=320'];
        [$dry, $real] = $this->dryAndReal($argv, $this->host(), $this->host());
        $this->assertSame(0, $dry['rc'], 'exit code: '.$dry['output']);
        $this->assertStringContainsString("[Planned properties]\nCPUWeight=320\n(dry-run or no --apply; not changing system)", $dry['output'], 'the plan');
        $this->assertSame([[], []], [$dry['calls'], $dry['changes']], 'what the dry run did');
        $this->assertSame([['systemctl', 'set-property', 'user-1001.slice', 'CPUWeight=320']], $real['calls'], 'the real run sets the property');
    }
}
