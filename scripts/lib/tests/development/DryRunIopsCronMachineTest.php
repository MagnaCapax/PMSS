<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

/**
 * The IOPS cap cron (cgroupIopsLimitApply.php with its cycle in directIopsCycle.php) run for real with and without --dry-run on a machine
 * that has what it works on: an account with a read and a write cap in its user config, its block-I/O slice, and /home on a mount whose
 * source is a block device with known numbers. The dry run prints the plan and changes nothing; the same command without the flag writes
 * the caps. The machine's /home is replaced inside the run by a mount of a device name of its own (the cron resolves the device of /home),
 * and /sys/block holds that device's numbers.
 */
class DryRunIopsCronMachineTest extends TestCase
{
    use MiniMachineCaseTrait;

    const SLICE = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/';

    private function machine(): MiniMachine
    {
        $m = $this->miniMachine(false);
        $m->account('fixtur01', 1001);
        $m->put('/etc/seedbox/config/users/fixtur01.json', "{\"IOReadIOPS\": \"/home:500\", \"IOWriteIOPS\": \"/home:300\"}\n", 0600);
        $m->put('/etc/seedbox/config/cgroup.policy.php', "<?php return ['cgroup' => ['dynamicIops' => ['mode' => 'off']]];\n");
        $m->put('/sys/block/mini0/dev', "259:0\n");
        $m->put(self::SLICE.'blkio.throttle.read_iops_device', '');
        $m->put(self::SLICE.'blkio.throttle.write_iops_device', '');
        foreach (['/var/log/pmss', '/var/lib/pmss', '/run/mount'] as $directory) {
            $m->mkdir($directory);
        }
        $m->mkdir('/run/pmss/locks', 0700);
        return $m;
    }

    /** @return array{rc:int, output:string, calls:array<int, string[]>, changes:string[]} */
    private function cron(MiniMachine $m, string $flag): array
    {
        return $m->run(['sh', '-c', 'umount /home && mount -t tmpfs /dev/mini0 /home && php /scripts/cron/cgroupIopsLimitApply.php '.$flag]);
    }

    public function testIopsCronDryRunPrintsThePlanAndWritesNothingAndTheRealRunWritesTheCaps(): void
    {
        $dry = $this->machine();
        $run = $this->cron($dry, '--dry-run');
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('uid=1001 read: 259:0 500', $run['output'], 'the plan');
        $this->assertStringContainsString('uid=1001 write: 259:0 300', $run['output'], 'the plan');
        $this->assertStringContainsString('DRY-RUN cycle total=1 written=0 skipped_no_slice=0 errors=0', $run['output'], 'the dry run did not reach its end');
        $this->assertSame([[], '', ''], [$run['changes'], $dry->read(self::SLICE.'blkio.throttle.read_iops_device'), $dry->read(self::SLICE.'blkio.throttle.write_iops_device')],
            'what the dry run changed: '.json_encode($run['changes']));
        $real = $this->machine();
        $done = $this->cron($real, '');
        $this->assertSame(0, $done['rc'], 'the real run: '.$done['output']);
        $this->assertSame(['259:0 500', '259:0 300'], [trim((string) $real->read(self::SLICE.'blkio.throttle.read_iops_device')), trim((string) $real->read(self::SLICE.'blkio.throttle.write_iops_device'))],
            'the real run did not write the caps: '.json_encode($done['changes']));
    }
}
