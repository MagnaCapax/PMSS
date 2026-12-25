<?php
/** Kernel image retention (ADR 0392): which images the update purges, what apt is asked, and what is left alone. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep/kernelRetention.php';

class KernelRetentionTest extends TestCase
{
    /** An image row as the observation reports it: installed, with both boot files unless said otherwise. */
    private function image(string $version, bool $files = true): array
    {
        return ['version' => $version, 'files' => $files];
    }

    /** A host observation; the images are keyed by release. */
    private function state(string $running, array $images, array $overrides = []): array
    {
        return array_replace(['distro' => ['name' => 'debian', 'version' => 12], 'hold' => null, 'running' => $running,
            'images' => $images, 'grubDefault' => '0', 'menu' => true], $overrides);
    }

    public function testStaffordShapedHostPurgesTheOldPinAndKeepsRunningPinAndStockFallback(): void
    {
        $plan = \pmssKernelRetentionPlan($this->state(PMSS_KERNEL_PIN_RELEASE, [
            '6.1.0-59-amd64' => $this->image('6.1.195-1'), '7.3.4-zabbly+' => $this->image('7.3.4-amd64-202611110309-debian12'),
            PMSS_KERNEL_PIN_RELEASE => $this->image(PMSS_KERNEL_PIN_VERSION),
        ]));
        $this->assertSame(['purge', ['7.3.4-zabbly+'], [PMSS_KERNEL_PIN_RELEASE, '6.1.0-59-amd64']], [$plan['action'], $plan['purge'], $plan['keep']]);
    }

    public function testNikabrikShapedHostFreesTheStockKernelAndOldPinBeforeTheNewPinIsInstalled(): void
    {
        // Running the previous pin, the current pin not installed yet: four images, two go, the newest stock image stays as the fallback.
        $plan = \pmssKernelRetentionPlan($this->state('7.3.9-zabbly+', [
            '6.1.0-54-amd64' => $this->image('6.1.190-1'), '6.1.0-59-amd64' => $this->image('6.1.195-1'),
            '7.3.4-zabbly+' => $this->image('7.3.4-amd64-202611110309-debian12'), '7.3.9-zabbly+' => $this->image('7.3.9-amd64-202612141742-debian12'),
        ]));
        $this->assertSame(['6.1.0-54-amd64', '7.3.4-zabbly+'], $plan['purge']);
        $this->assertSame(['7.3.9-zabbly+', '6.1.0-59-amd64'], $plan['keep']);
    }

    public function testRunningStockKernelIsKeptAndTheNewestOtherStockImageIsTheFallback(): void
    {
        // Running the stock 6.1.0-54; 6.1.0-9 and 6.1.0-10 are older (by release number: 10 is above 9, though not as a string).
        $plan = \pmssKernelRetentionPlan($this->state('6.1.0-54-amd64', [
            '6.1.0-9-amd64' => $this->image('6.1.38-1'), '6.1.0-10-amd64' => $this->image('6.1.99-1'), '6.1.0-54-amd64' => $this->image('6.1.190-1'),
            PMSS_KERNEL_PIN_RELEASE => $this->image(PMSS_KERNEL_PIN_VERSION),
        ]));
        $this->assertSame(['6.1.0-9-amd64'], $plan['purge'], 'the fallback is 6.1.0-10, the higher release, not the higher string 6.1.0-9');
        $this->assertSame(['6.1.0-54-amd64', PMSS_KERNEL_PIN_RELEASE, '6.1.0-10-amd64'], $plan['keep']);
    }

    public function testNothingSupersededMeansNothingIsPurged(): void
    {
        foreach ([
            [PMSS_KERNEL_PIN_RELEASE, [PMSS_KERNEL_PIN_RELEASE => $this->image('v')]],
            ['6.1.0-59-amd64', ['6.1.0-59-amd64' => $this->image('6.1.195-1'), PMSS_KERNEL_PIN_RELEASE => $this->image('v')]],
            [PMSS_KERNEL_PIN_RELEASE, ['6.1.0-59-amd64' => $this->image('6.1.195-1'), PMSS_KERNEL_PIN_RELEASE => $this->image('v')]],
        ] as $index => [$running, $images]) {
            $plan = \pmssKernelRetentionPlan($this->state($running, $images));
            $this->assertSame(['skip', 'nothing superseded to purge', []], [$plan['action'], $plan['reason'], $plan['purge']], 'case '.$index);
        }
    }

    public function testEverySafetyConditionStopsThePlanWithItsReason(): void
    {
        $images = ['6.1.0-54-amd64' => $this->image('6.1.190-1'), '6.1.0-59-amd64' => $this->image('6.1.195-1'), '7.3.4-zabbly+' => $this->image('x'),
            PMSS_KERNEL_PIN_RELEASE => $this->image('y')];
        $cases = [
            [['distro' => ['name' => 'debian', 'version' => 11]], 'requires Debian 12'],
            [['distro' => ['name' => 'ubuntu', 'version' => 12]], 'requires Debian 12'],
            [['hold' => 'trial stopped'], 'kernel-pin-hold: trial stopped'],
            [['hold' => ''], 'safety hold (no readable reason)'],
            [['grubDefault' => 'saved'], 'GRUB_DEFAULT=saved'],
            [['grubDefault' => '1>2'], 'GRUB_DEFAULT=1>2'],
            [['grubDefault' => 'unreadable'], 'GRUB_DEFAULT=unreadable'],
            [['menu' => false], 'grub.cfg is not readable'],
            [['running' => '6.1.0-60-amd64'], 'the running kernel 6.1.0-60-amd64 is not an installed Debian or Zabbly image'],
            [['running' => '5.10.0-custom'], 'the running kernel 5.10.0-custom is not an installed'],
        ];
        foreach ($cases as $index => [$overrides, $reason]) {
            $plan = \pmssKernelRetentionPlan($this->state(PMSS_KERNEL_PIN_RELEASE, $images, $overrides));
            $this->assertSame('skip', $plan['action'], 'case '.$index);
            $this->assertSame([], $plan['purge'], 'case '.$index);
            $this->assertStringContainsString($reason, $plan['reason'], 'case '.$index);
        }
    }

    public function testEveryImageAboveTheRunningKernelStaysSoTheNextBootIsNeverChanged(): void
    {
        // A host still on the old pin with the fixed image already installed but not booted, and the new pin not delivered yet: the
        // purge must not take the image GRUB would boot, or a reboot would land on the older kernel again.
        $plan = \pmssKernelRetentionPlan($this->state('7.3.4-zabbly+', [
            '6.1.0-54-amd64' => $this->image('6.1.190-1'), '6.1.0-59-amd64' => $this->image('6.1.195-1'),
            '7.3.4-zabbly+' => $this->image('a'), '7.3.9-zabbly+' => $this->image('b'),
        ]));
        $this->assertSame(['6.1.0-54-amd64'], $plan['purge'], 'the unbooted 7.3.9 stays above the running 7.3.4');
        $this->assertSame(['7.3.4-zabbly+', '7.3.9-zabbly+', '6.1.0-59-amd64'], $plan['keep']);
        // An image the planner does not recognise, incomplete or a trial, is above the running kernel too: it stays and the rest is pruned around it.
        foreach (['99.1.0-zabbly+', '99.0.0-custom', '7.99.1-zabbly+', '10.0.0-zabbly+'] as $newer) {
            $plan = \pmssKernelRetentionPlan($this->state(PMSS_KERNEL_PIN_RELEASE, [
                '6.1.0-54-amd64' => $this->image('6.1.190-1'), '6.1.0-59-amd64' => $this->image('6.1.195-1'),
                PMSS_KERNEL_PIN_RELEASE => $this->image('y'), $newer => $this->image('t', false),
            ]));
            $this->assertSame(['purge', []], [$plan['action'], array_values(array_intersect($plan['purge'], [$newer]))], $newer.' is never purged');
            $this->assertSame(['6.1.0-54-amd64'], array_values(array_diff($plan['purge'], [$newer])), $newer);
        }
    }

    public function testNoPlanEverPurgesTheRunningPinnedFallbackOrHighestImageNorAnythingAboveRunning(): void
    {
        // Every running kernel against every subset of a mixed set of images (stock, old and new zabbly, one above the pin).
        $all = ['6.1.0-9-amd64' => '6.1.38-1', '6.1.0-10-amd64' => '6.1.99-1', '6.1.0-54-amd64' => '6.1.190-1', '6.1.0-59-amd64' => '6.1.195-1',
            '7.3.4-zabbly+' => 'a', '7.3.9-zabbly+' => 'b', PMSS_KERNEL_PIN_RELEASE => 'c', '7.4.1-zabbly+' => 'd'];
        $names = array_keys($all);
        $checked = 0;
        for ($mask = 1; $mask < (1 << count($names)); $mask++) {
            $images = [];
            foreach ($names as $bit => $name) {
                if ($mask & (1 << $bit)) $images[$name] = $this->image($all[$name]);
            }
            foreach (array_keys($images) as $running) {
                $plan = \pmssKernelRetentionPlan($this->state($running, $images));
                $checked++;
                $purge = $plan['purge'];
                $highest = array_keys($images);
                usort($highest, 'version_compare');
                $label = $running.' of '.implode(' ', array_keys($images));
                $this->assertFalse(in_array($running, $purge, true), 'running kept: '.$label);
                $this->assertFalse(in_array(end($highest), $purge, true), 'highest image kept: '.$label);
                $this->assertFalse(in_array(PMSS_KERNEL_PIN_RELEASE, $purge, true), 'pin kept: '.$label);
                foreach ($purge as $release) {
                    $this->assertTrue(version_compare($release, $running) <= 0, $release.' is not above the running kernel: '.$label);
                    $this->assertSame(1, preg_match('/^(\d+\.\d+\.\d+-\d+-amd64|\d+\.\d+\.\d+-zabbly\+)$/D', $release), 'a counted name: '.$label);
                }
                $remaining = array_diff(array_keys($images), $purge);
                $stock = array_filter(array_keys($images), static function (string $release): bool { return strpos($release, 'zabbly') === false; });
                $others = array_diff($stock, [$running, PMSS_KERNEL_PIN_RELEASE]);
                $this->assertSame($others === [], array_intersect($remaining, $others) === [], 'one stock fallback stays when there is one: '.$label);
            }
        }
        $this->assertSame(array_sum(array_map(static function (int $mask): int { return substr_count(decbin($mask), '1'); }, range(1, (1 << count($names)) - 1))), $checked);
    }

    public function testImagesWithoutBootFilesAndUnknownNamesAreNeitherKeptNorPurged(): void
    {
        $plan = \pmssKernelRetentionPlan($this->state(PMSS_KERNEL_PIN_RELEASE, [
            '6.1.0-54-amd64' => $this->image('6.1.190-1', false), '6.1.0-59-amd64' => $this->image('6.1.195-1'), '6.1.0-60-amd64' => $this->image('6.1.196-1', false),
            '6.1.0-58-amd64-dbg' => $this->image('6.1.192-1'), '6.2.16-pve' => $this->image('6.2.16'), '6.1.0-57-amd64-unsigned' => $this->image('1'),
            '7.0.1-zabbly+custom' => $this->image('1'), PMSS_KERNEL_PIN_RELEASE => $this->image('y'), '7.3.4-zabbly+' => $this->image('x'),
        ]));
        $this->assertSame(['7.3.4-zabbly+'], $plan['purge'], 'only the complete Debian and Zabbly images that are not kept');
        $this->assertSame([PMSS_KERNEL_PIN_RELEASE, '6.1.0-59-amd64'], $plan['keep'], 'the incomplete 54 and 60 are not a fallback; the dbg and unsigned names are not kernels');
    }

    public function testGrubDefaultIsReadTheWayGrubReadsIt(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kernel-retention-');
        $cases = ["GRUB_TIMEOUT=2\n" => '0', "GRUB_DEFAULT=0\n" => '0', "GRUB_DEFAULT=\"0\"\n" => '0', "GRUB_DEFAULT='0'\n" => '0',
            "GRUB_DEFAULT=saved\n" => 'saved', "# GRUB_DEFAULT=2\n" => '0', "  GRUB_DEFAULT = 3\n" => '3', "GRUB_DEFAULT=0\nGRUB_DEFAULT=\"gnulinux-advanced-x>gnulinux-7.3\"\n" => 'gnulinux-advanced-x>gnulinux-7.3'];
        foreach (array_keys($cases) as $index => $text) {
            $path = $this->pmssWriteFile($dir.'/grub'.$index, (string) $text);
            $this->assertSame($cases[$text], \pmssKernelRetentionGrubDefault($path), json_encode($text));
        }
        $this->assertSame('unreadable', \pmssKernelRetentionGrubDefault($dir.'/missing'));
    }

    /** Run the update step against a fixture host and return array(log lines, commands run, commands asked of apt). Options: dry, purgeRc. */
    private function apply(array $state, array $simulation, array $options = []): array
    {
        $options += ['dry' => false, 'purgeRc' => 0];
        $logs = $ran = $asked = [];
        $this->pmssWithEnv(['PMSS_DRY_RUN' => $options['dry'] ? '1' : null], function () use ($state, $simulation, $options, &$logs, &$ran, &$asked): void {
            \pmssKernelRetentionApply(static function (string $message) use (&$logs): void { $logs[] = $message; },
                static function () use ($state): array { return $state; },
                static function (string $command) use ($simulation, &$asked): array { $asked[] = $command; return [$simulation['rc'] ?? 0, $simulation['lines']]; },
                static function (string $label, string $command) use ($options, &$ran): int {
                    $ran[] = $command;
                    return strpos($command, ' purge ') !== false ? $options['purgeRc'] : 0;
                });
        });
        return [$logs, $ran, $asked];
    }

    private function staffordState(): array
    {
        return $this->state(PMSS_KERNEL_PIN_RELEASE, ['6.1.0-59-amd64' => $this->image('6.1.195-1'), '7.3.4-zabbly+' => $this->image('x'),
            PMSS_KERNEL_PIN_RELEASE => $this->image('y')]);
    }

    public function testPurgeAsksAptToSimulateFirstThenPurgesOnlyThePlannedPackages(): void
    {
        $lines = ['Reading package lists...', 'Purg linux-image-7.3.4-zabbly+ [7.3.4-amd64-202611110309-debian12]', 'Conf something'];
        list($logs, $ran, $asked) = $this->apply($this->staffordState(), ['lines' => $lines]);
        $this->assertSame(1, count($asked));
        $this->assertMatches("~apt-get .* -s purge 'linux-image-7\\.3\\.4-zabbly\\+'$~", $asked[0]);
        $this->assertSame(1, count($ran));
        $this->assertMatches("~apt-get .* purge -y 'linux-image-7\\.3\\.4-zabbly\\+'$~", $ran[0]);
        $this->assertSame(['[INFO] Kernel images: purging 7.3.4-zabbly+; keeping '.PMSS_KERNEL_PIN_RELEASE.' 6.1.0-59-amd64'], $logs);
    }

    public function testApplyDoesNothingWhenAptWouldRemoveAnythingElseOrFails(): void
    {
        foreach ([
            ['lines' => ['Remv linux-image-7.3.4-zabbly+ [x]', 'Remv linux-headers-7.3.4-zabbly+ [x]']],
            ['lines' => ['Remv linux-image-7.3.4-zabbly+ [x]', 'Remv linux-image-amd64 [x]']],
            ['lines' => []],
            ['lines' => ['Remv linux-image-6.1.0-59-amd64 [x]']],
            ['lines' => ['Remv linux-image-7.3.4-zabbly+ [x]'], 'rc' => 100],
        ] as $index => $simulation) {
            list($logs, $ran) = $this->apply($this->staffordState(), $simulation);
            $this->assertSame([], $ran, 'case '.$index.': no purge ran');
            $this->assertSame(1, count($logs));
            $this->assertStringContainsString('nothing purged', $logs[0]);
        }
    }

    public function testDryRunSimulatesButNeverPurges(): void
    {
        list($logs, $ran, $asked) = $this->apply($this->staffordState(), ['lines' => ['Purg linux-image-7.3.4-zabbly+ [x]']], ['dry' => true]);
        $this->assertSame([], $ran);
        $this->assertSame(1, count($asked));
        $this->assertSame(['[DRY-RUN] Kernel images: would purge 7.3.4-zabbly+; keeping '.PMSS_KERNEL_PIN_RELEASE.' 6.1.0-59-amd64'], $logs);
    }

    public function testSkippedPlanLogsItsReasonAndAsksAptNothing(): void
    {
        list($logs, $ran, $asked) = $this->apply($this->state(PMSS_KERNEL_PIN_RELEASE, [], ['grubDefault' => 'saved']), ['lines' => []]);
        $this->assertSame(['[SKIP] Kernel images: GRUB_DEFAULT=saved selects the boot entry; images stay as they are'], $logs);
        $this->assertSame([[], []], [$ran, $asked]);
    }

    public function testFailedPurgeWarnsAndTheUpdateGoesOn(): void
    {
        list($logs, $ran) = $this->apply($this->staffordState(), ['lines' => ['Purg linux-image-7.3.4-zabbly+ [x]']], ['purgeRc' => 100]);
        $this->assertSame(1, count($ran));
        $this->assertSame(2, count($logs));
        $this->assertStringContainsString('apt purge failed', $logs[1]);
    }

    public function testObservationReadsRealDpkgAndKeepsItsShape(): void
    {
        // The real dpkg-query format and glob, run read-only on the testing machine: names, versions and the status filter must still parse.
        $out = [];
        exec('dpkg-query -W -f='.escapeshellarg('${Package}\n').' 2>/dev/null', $out, $rc);
        if ($rc !== 0) throw new SkipTest('no dpkg-query on this machine');
        $state = \pmssKernelRetentionState();
        $this->assertSame(php_uname('r'), $state['running']);
        foreach (['distro', 'hold', 'running', 'images', 'grubDefault', 'menu'] as $key) $this->assertTrue(array_key_exists($key, $state), $key);
        foreach ($state['images'] as $release => $row) {
            $this->assertSame(1, preg_match('/^[0-9]\S*$/D', (string) $release), 'a release name: '.$release);
            $this->assertSame($row['version'], trim(shell_exec('dpkg-query -W -f='.escapeshellarg('${Version}').' '.escapeshellarg('linux-image-'.$release).' 2>/dev/null')));
            $this->assertSame(true, is_bool($row['files']));
        }
        $installed = array_filter($out, static function (string $name): bool { return preg_match('/^linux-image-[0-9]/', $name) === 1; });
        foreach ($installed as $name) {
            $status = trim((string) shell_exec('dpkg-query -W -f='.escapeshellarg('${Status}').' '.escapeshellarg($name).' 2>/dev/null'));
            $this->assertSame(in_array($status, ['install ok installed', 'hold ok installed'], true), isset($state['images'][substr($name, 12)]), $name.' ('.$status.')');
        }
    }

    public function testAptSimulationNamesAPackageEndingInPlusByItsWholeName(): void
    {
        // The Zabbly image names end in +, which apt also reads as its install modifier: for a real installed package the whole name wins.
        // Real dpkg and apt, simulation only (apt-get -s changes nothing); the step relies on the Purg lines parsed here.
        $names = [];
        exec('dpkg-query -W -f='.escapeshellarg('${Package}\n').' 2>/dev/null', $names);
        $plus = array_values(array_filter($names, static function (string $name): bool { return preg_match('/^[a-z0-9][a-z0-9.+-]*\+$/', $name) === 1; }));
        if ($plus === [] || !is_executable('/usr/bin/apt-get')) throw new SkipTest('no installed package whose name ends in + on this machine');
        list($rc, $lines) = \pmssKernelRetentionCapture('apt-get -s purge '.escapeshellarg($plus[0]));
        $this->assertSame(0, $rc, implode("\n", $lines));
        $named = array_filter($lines, static function (string $line) use ($plus): bool { return preg_match('/^Purg '.preg_quote($plus[0], '/').' /', $line) === 1; });
        $this->assertSame(1, count($named), 'one Purg line names '.$plus[0].': '.implode("\n", $lines));
    }
}
