<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep/systemdSlicesEnsure.php';

class SystemdSlicesCharacterizationTest extends FunctionObservationTestCase
{
    /** Snapshot complete setup traces, including bytes, diagnostics and failure boundaries. */
    public function testSetupPreservesPolicyAndOperationOrder(): void
    {
        $cases = [
            'defaults' => [],
            'test-mode' => ['testMode' => true],
            'small-host' => ['memory' => 512, 'cpu' => 1],
            'undetected-host' => ['memory' => 0, 'cpu' => 0],
            'numeric-policy' => ['policy' => ['memoryHighMiB' => '900', 'memoryMaxMiB' => 999999,
                'cpuWeight' => 300, 'ioWeight' => '400', 'tasksMax' => 8000, 'cpuQuotaPercent' => 125,
                'limitNoFileSoft' => 8192, 'limitNoFileHard' => 4096]],
            'invalid-policy' => ['policy' => ['memoryHighMiB' => 'bad', 'memoryMaxMiB' => 'bad',
                'cpuWeight' => [], 'tasksMax' => 'bad', 'cpuQuotaPercent' => 'bad', 'limitNoFileHard' => -1]],
            'infinity' => ['policy' => ['cpuQuotaPercent' => 'INFINITY', 'limitNoFileHard' => 4096]],
            'missing-template' => ['missingTemplate' => true, 'legacy' => true],
            'unreadable-template' => ['unreadableTemplate' => true, 'policy' => ['ioLatencyMs' => 5]],
            'slice-write-failure' => ['failedWrite' => '/15-pmss.conf'],
            'root-write-failure' => ['failedWrite' => '/99-zz-pmss-unlimited.conf'],
            'legacy-shadow' => ['legacy' => true, 'unlinkFailure' => true],
            'unchanged-shadow' => ['shadow' => true,
                'shadowContent' => "# PMSS: override legacy TasksMax cap (shadow 99-pmss.conf)\n[Slice]\nTasksMax=16384\n"],
            'list-failure' => ['commandRc' => 1],
            'empty-list' => ['units' => ''],
            'v1-io' => ['policy' => ['ioLatencyMs' => 5, 'mounts' => ['/home' => ['ioWeight' => 200, 'readBw' => '5 M', 'readIops' => 9], '/absent' => []]],
                'devices' => ['/home' => '/dev/md0']],
            // Existing defensive v2 behavior is characterized without adding v2 functionality.
            'v2-io' => ['mode' => 'v2', 'policy' => ['ioLatencyMs' => 5, 'mounts' => ['/home' => ['ioWeight' => 200, 'writeBw' => '5M']]],
                'devices' => ['/home' => '/dev/md0']],
            'unsafe-device' => ['mode' => 'v2', 'policy' => ['ioLatencyMs' => 5, 'mounts' => ['/home' => ['ioWeight' => 200]]],
                'devices' => ['/home' => "/dev/bad\npath"]],
            'missing-device' => ['mode' => 'v2', 'policy' => ['ioLatencyMs' => 5]],
        ];
        $traces = [];
        foreach ($cases as $caseName => $options) {
            // Reflect the actual production helpers with in-memory dependencies.
            $functions = ['pmssNumericInt', 'pmssIntAdd', 'pmssCgroupPolicyPositiveIntSetting', 'pmssCgroupPolicyIoPairs', 'pmssCgroupPolicyIoPairSpecs', 'pmssCgroupPolicyPositiveValue',
                'pmssConfigTextRows', 'pmssConfigRows', 'pmssConfigLineColumns', 'pmssConfigLineTrimmed', 'pmssTextLines'];
            foreach (get_defined_functions()['user'] as $name) {
                $function = new \ReflectionFunction($name);
                if (strpos(basename($function->getFileName()), 'systemdSlice') === 0) $functions[] = $name;
            }
            $traces[$caseName] = $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('SystemdSlicesCharacterization', $functions,
                'require '.var_export($this->pmssRepoPath('scripts/lib/tests/fixtures/systemdSlicesCharacterization.php'), true).';', [])
                .'$GLOBALS["sliceCase"] = '.var_export($options, true).'; $GLOBALS["sliceTrace"] = [];'
                .'pmssEnsureSystemdSlices(static function ($message) { record(["log", $message]); });'
                .'echo json_encode($GLOBALS["sliceTrace"]);');
        }
        $of = static function (string $case, string $kind) use ($traces): array {
            return array_values(array_filter($traces[$case], static function (array $event) use ($kind): bool { return $event[0] === $kind; }));
        };
        $writes = static function (string $case) use ($of): array { return array_column($of($case, 'write'), 2, 1); };
        $logs = static function (string $case) use ($of): array { return array_column($of($case, 'log'), 1); };
        $userSlice = '/systemd/user-.slice.d/15-pmss.conf';
        $aggregate = '/systemd/user.slice.d/15-pmss-aggregate.conf';
        $nofile = '/systemd/user@.service.d/20-pmss-limits.conf';
        $drop = static function (string $high, string $max, string $weights, string $tasks, string $cpu): string {
            return "[Slice]\nMemoryHigh=".$high."M\nMemoryMax=".$max."M\n".$weights."\nTasksMax=".$tasks."\nCPUQuota=".$cpu."\n\n";
        };
        $defaults = $drop('6553', '8191', "CPUWeight=200\nIOWeight=200", '16384', '1360%');

        // Defaults for a 64 GiB, 16 CPU host: the per-account caps, a user.slice total that leaves the system headroom, and the root slice uncapped.
        $this->assertSame($defaults, $writes('defaults')[$userSlice]);
        $this->assertTrue(in_array('user.slice aggregate MemoryMax=63744M (MemTotal=65536M, balloon=0M, min_free=1024M, mode=v1, ready=yes)', $logs('defaults'), true));
        $this->assertSame("[Slice]\nMemoryHigh=infinity\nMemoryMax=infinity\nTasksMax=infinity\n", $writes('defaults')['/systemd/user-0.slice.d/99-zz-pmss-unlimited.conf']);
        $steps = array_column($of('defaults', 'step'), 2, 1);
        $this->assertSame("systemctl set-property --runtime 'user-0.slice' MemoryHigh=infinity MemoryMax=infinity TasksMax=infinity", $steps['Unlimiting root user slice runtime TasksMax']);
        $this->assertSame("systemctl set-property --runtime 'user-1001.slice' TasksMax=16384", $steps['Refreshing user slice runtime TasksMax :: user-1001.slice']);
        $order = array_map(static function (array $event): string { return $event[0] === 'write' ? $event[1] : $event[0].':'.$event[1]; }, $traces['defaults']);
        $this->assertTrue(array_search($userSlice, $order, true) < array_search('step:Reloading systemd manager configuration', $order, true), 'the caps are loaded after they are written');
        $this->assertSame([], $of('test-mode', 'step'), 'test mode runs no systemctl command');
        // Small and undetected hosts: floors, and no aggregate bound where no useful tenant bound exists.
        $this->assertSame($drop('250', '312', "CPUWeight=200\nIOWeight=200", '2048', '85%'), $writes('small-host')[$userSlice]);
        $this->assertTrue(in_array('[WARN] Skipping user.slice aggregate memory bound: MemTotal 512M leaves no useful tenant bound', $logs('small-host'), true));
        $this->assertFalse(isset($writes('small-host')[$aggregate]));
        $this->assertStringContainsString("MemoryHigh=250M\nMemoryMax=312M\n", $writes('undetected-host')[$userSlice], 'memory that could not be read must not become a limit of zero');
        $this->assertStringContainsString("TasksMax=2048\nCPUQuota=600%\n", $writes('undetected-host')[$userSlice]);
        $this->assertFalse(isset($writes('undetected-host')[$aggregate]));
        // Operator policy: numbers are taken and capped to the host, junk falls back to the defaults, infinity lifts only the CPU quota.
        $this->assertSame($drop('900', '62259', "CPUWeight=300\nIOWeight=400", '8000', '125%'), $writes('numeric-policy')[$userSlice]);
        $this->assertStringContainsString("LimitNOFILE=8192:8192\n", $writes('numeric-policy')[$nofile]);
        $this->assertSame($defaults, $writes('invalid-policy')[$userSlice]);
        $this->assertFalse(isset($writes('invalid-policy')[$nofile]));
        $this->assertTrue(in_array('[SKIP] No LimitNOFILE values found in cgroup policy', $logs('invalid-policy'), true));
        $this->assertSame(str_replace('CPUQuota=1360%', 'CPUQuota=infinity', $defaults), $writes('infinity')[$userSlice]);
        $this->assertStringContainsString("LimitNOFILE=4096:4096\n", $writes('infinity')[$nofile]);
        // Failure boundaries: a missing or unreadable template writes nothing, a failed first write stops the run,
        // a failed root-slice write leaves the old root drop-in in place.
        foreach (['missing-template' => 'Slice template missing: /config/template.cgroup.user-slice.v1.conf',
            'unreadable-template' => 'Unable to read slice template: /config/template.cgroup.user-slice.v1.conf'] as $case => $warning) {
            $this->assertSame([], $of($case, 'write'), $case);
            $this->assertTrue(in_array('[WARN] '.$warning, $logs($case), true), $case);
        }
        $this->assertSame(1, count($of('slice-write-failure', 'write')), 'the run stops after the failed per-account write');
        $this->assertSame(['Reloading systemd after legacy user slice repair'], array_column($of('slice-write-failure', 'step'), 1), 'nothing is reloaded after it');
        $this->assertSame([], $of('root-write-failure', 'unlink'), 'the old root drop-in stays when the new one could not be written');
        // The legacy vendor drop-ins are retired with a warning when they cannot be removed; the shadow is installed once and not rewritten.
        $this->assertTrue(in_array('[WARN] Unable to remove legacy vendor systemd drop-in /lib/systemd/system/user-.slice.d/99-pmss.conf', $logs('legacy-shadow'), true));
        $this->assertSame("# PMSS: override legacy TasksMax cap (shadow 99-pmss.conf)\n[Slice]\nTasksMax=16384\n", $writes('legacy-shadow')['/systemd/user-.slice.d/99-pmss.conf']);
        $this->assertFalse(isset($writes('unchanged-shadow')['/systemd/user-.slice.d/99-pmss.conf']), 'an identical shadow is left alone');
        foreach (['list-failure', 'empty-list'] as $case) {
            $this->assertSame([], array_filter(array_column($of($case, 'step'), 1), static function (string $name): bool { return strpos($name, 'Refreshing user slice') === 0; }), $case);
        }
        // IO limits: only safe values and devices reach the drop-in; v1 has no per-device weights or latency targets.
        $this->assertStringContainsString("IOReadIOPSMax=/dev/md0 9\n", $writes('v1-io')[$userSlice]);
        $this->assertTrue(in_array('[WARN] Unsafe readBw value for cgroup policy mount /home, skipping', $logs('v1-io'), true));
        $this->assertStringNotContainsString('IODeviceWeight', $writes('v1-io')[$userSlice]);
        $this->assertStringContainsAllStrings(["IODeviceLatencyTargetSec=/dev/md0 5ms\n", "IODeviceWeight=/dev/md0 200\n", "IOWriteBandwidthMax=/dev/md0 5M\n"], $writes('v2-io')[$userSlice]);
        foreach (['unsafe-device', 'missing-device'] as $case) {
            $this->assertSame($defaults, $writes($case)[$userSlice], $case.' writes no IO line');
        }
        $this->assertTrue(in_array('[WARN] Unsafe backing device for cgroup policy mount /home: /dev/bad\npath', $logs('unsafe-device'), true));
    }
}
