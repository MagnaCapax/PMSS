<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/userSliceMemsw.php';
require_once __DIR__.'/../../cgroup/userSliceSwapHeadroom.php';

/**
 * Hermetic tests for the swap headroom on top of the user.slice RAM bound (ADR 0373).
 * Expected values are worked out by hand from the rule (headroom = percent of SwapTotal, whole MiB;
 * memsw limit = bound + headroom) and from the kernel's one ordering rule (the memory limit may never
 * exceed the memsw limit), not from the helpers' own output.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
class UserSliceSwapHeadroomTest extends TestCase
{
    private const L = 6715080704;                   // 6404 MiB, the ADR 0296 bound on a 7940 MiB guest
    private const A = 1073741824;                   // 1 GiB of headroom
    private const UNLIMITED = 9223372036854771712;  // what the kernel prints for "no limit"
    private const MIB = 1048576;
    private const DEFAULT_NOTE = 'userSliceSwapPercent is not one whole number; using the default 50';

    public function testPercentDefaultsWhenTheFileIsAbsentOrBlank(): void
    {
        foreach ([null, '', "\n", "  \t\r\n"] as $raw) {
            $this->assertSame(['percent' => 50, 'note' => null], \pmssUserSliceSwapPercentParse($raw), json_encode($raw));
        }
    }

    public function testPercentAcceptsWholeNumbersFromZeroToOneHundred(): void
    {
        foreach ([['0', 0], ["0\n", 0], ['00', 0], ['1', 1], ['50', 50], [" 25\n", 25], ["\t75 \r\n", 75], ['007', 7], ['100', 100], ["100\n", 100]] as [$raw, $expected]) {
            $this->assertSame(['percent' => $expected, 'note' => null], \pmssUserSliceSwapPercentParse($raw), $raw);
        }
    }

    public function testPercentAboveOneHundredIsClampedWithANote(): void
    {
        foreach (['101' => 101, '250' => 250, '1000000' => 1000000] as $raw => $shown) {
            $this->assertSame(['percent' => 100, 'note' => 'userSliceSwapPercent '.$shown.' is above 100; using 100'], \pmssUserSliceSwapPercentParse((string) $raw), $raw);
        }
    }

    public function testMalformedPercentUsesTheDefaultAndNeverEchoesTheText(): void
    {
        foreach (['abc', '-5', '+5', '5.5', '50%', '5 0', "5\n0", '1e2', '0x32', '99999999999999999999', "\0", "50\0", "\0".'50', 'five'] as $raw) {
            $result = \pmssUserSliceSwapPercentParse($raw);
            $this->assertSame(['percent' => 50, 'note' => self::DEFAULT_NOTE], $result, bin2hex($raw));
        }
    }

    public function testHeadroomIsThePercentOfTheSwapTotalInWholeMiB(): void
    {
        foreach ([
            // 975 MiB of swap: 50% is 487.5 MiB, rounded down to 487 MiB.
            [975 * self::MIB, 50, 487 * self::MIB],
            [4 * 1024 * self::MIB, 25, self::A],
            [4 * 1024 * self::MIB, 100, 4 * 1024 * self::MIB],
            [4 * 1024 * self::MIB, 0, 0],
            [0, 50, 0], [0, 100, 0],
            // Below one MiB nothing is left after the rounding.
            [99, 1, 0], [self::MIB - 1, 100, 0], [2 * self::MIB - 1, 100, self::MIB],
        ] as [$total, $percent, $expected]) {
            $this->assertSame($expected, \pmssUserSliceSwapHeadroomBytes($total, $percent), "total $total percent $percent");
        }
    }

    public function testHeadroomNeverExceedsTheSwapTotalAndIsWholeMiBForEveryInput(): void
    {
        foreach ([1, 4096, 1023999999, 1024000000, 8589934592, 54 * 1024 * 1024 * 1024 + 777, PHP_INT_MAX - 1, PHP_INT_MAX] as $total) {
            $previous = 0;
            foreach ([0, 1, 10, 33, 50, 51, 99, 100] as $percent) {
                $bytes = \pmssUserSliceSwapHeadroomBytes($total, $percent);
                $this->assertTrue($bytes >= 0 && $bytes <= $total, "total $total percent $percent");
                $this->assertSame(0, $bytes % self::MIB, "total $total percent $percent");
                $this->assertTrue($bytes >= $previous, "monotonic at total $total percent $percent");
                $previous = $bytes;
            }
        }
    }

    public function testHeadroomClampsPercentAndSurvivesTheLargestTotal(): void
    {
        $this->assertSame(\pmssUserSliceSwapHeadroomBytes(8589934592, 100), \pmssUserSliceSwapHeadroomBytes(8589934592, 101));
        $this->assertSame(\pmssUserSliceSwapHeadroomBytes(8589934592, 100), \pmssUserSliceSwapHeadroomBytes(8589934592, PHP_INT_MAX));
        $this->assertSame(0, \pmssUserSliceSwapHeadroomBytes(8589934592, -1));
        $this->assertSame(0, \pmssUserSliceSwapHeadroomBytes(-5, 50));
        // 2^63 - 1 rounded down to a whole MiB is 2^63 - 2^20.
        $this->assertSame(9223372036853727232, \pmssUserSliceSwapHeadroomBytes(PHP_INT_MAX, 100));
    }

    private function fixtureFiles(?string $percent, ?string $meminfo): array
    {
        $dir = $this->pmssMakeTempDir('pmss-swap-headroom-');
        $paths = [$dir.'/userSliceSwapPercent', $dir.'/meminfo'];
        if ($percent !== null) $this->pmssWriteFile($paths[0], $percent);
        if ($meminfo !== null) $this->pmssWriteFile($paths[1], $meminfo);
        return $paths;
    }

    private function meminfo(?int $swapKiB): string
    {
        return "MemTotal:        8130560 kB\nMemFree:         1000000 kB\n".($swapKiB === null ? '' : "SwapTotal:       $swapKiB kB\nSwapFree:        $swapKiB kB\n")."Dirty:                 0 kB\n";
    }

    public function testReadAppliesTheShippedDefaultWhenNoHostFileExists(): void
    {
        [$percent, $meminfo] = $this->fixtureFiles(null, $this->meminfo(1000000));
        // 1,000,000 KiB = 1,024,000,000 bytes; half is 512,000,000 = 488.28 MiB, so 488 MiB.
        $this->assertSame(['bytes' => 488 * self::MIB, 'percent' => 50, 'swapTotal' => 1024000000, 'note' => null],
            \pmssUserSliceSwapHeadroomRead($percent, $meminfo));
    }

    public function testReadFollowsThePerHostFile(): void
    {
        foreach ([['100', 976 * self::MIB, 100], ["0\n", 0, 0], ['25', 244 * self::MIB, 25]] as [$text, $bytes, $percent]) {
            [$file, $meminfo] = $this->fixtureFiles($text, $this->meminfo(1000000));
            $this->assertSame(['bytes' => $bytes, 'percent' => $percent, 'swapTotal' => 1024000000, 'note' => null],
                \pmssUserSliceSwapHeadroomRead($file, $meminfo), $text);
        }
    }

    public function testReadReportsAMalformedOrOversizedValueWithoutFollowingIt(): void
    {
        [$file, $meminfo] = $this->fixtureFiles('abc', $this->meminfo(1000000));
        $this->assertSame(['bytes' => 488 * self::MIB, 'percent' => 50, 'swapTotal' => 1024000000, 'note' => self::DEFAULT_NOTE],
            \pmssUserSliceSwapHeadroomRead($file, $meminfo));
        [$file, $meminfo] = $this->fixtureFiles('250', $this->meminfo(1000000));
        $read = \pmssUserSliceSwapHeadroomRead($file, $meminfo);
        $this->assertSame([976 * self::MIB, 100, 'userSliceSwapPercent 250 is above 100; using 100'], [$read['bytes'], $read['percent'], $read['note']]);
    }

    public function testReadIgnoresAnOversizedOrLinkedFileWithANote(): void
    {
        $note = 'userSliceSwapPercent exists but is not a plain file of at most 64 bytes; using the default 50';
        // A file longer than the setting can be is not the setting: the default applies and the note says why.
        [$file, $meminfo] = $this->fixtureFiles(str_repeat('1', 200), $this->meminfo(1000000));
        $this->assertSame([488 * self::MIB, 50, $note], array_values(array_intersect_key(\pmssUserSliceSwapHeadroomRead($file, $meminfo), array_flip(['bytes', 'percent', 'note']))));
        // A symlink is not followed, and a link to a valid value does not count as that value.
        [$file, $meminfo] = $this->fixtureFiles(null, $this->meminfo(1000000));
        $target = $this->pmssWriteFile(dirname($file).'/elsewhere', '0');
        $this->assertTrue(symlink($target, $file));
        $read = \pmssUserSliceSwapHeadroomRead($file, $meminfo);
        $this->assertSame([488 * self::MIB, 50, $note], [$read['bytes'], $read['percent'], $read['note']]);
        // A directory in its place is refused the same way; an absent file stays silent.
        [$file, $meminfo] = $this->fixtureFiles(null, $this->meminfo(1000000));
        $this->assertTrue(mkdir($file));
        $this->assertSame($note, \pmssUserSliceSwapHeadroomRead($file, $meminfo)['note']);
        $this->assertSame(null, \pmssUserSliceSwapHeadroomRead(dirname($file).'/absent', $meminfo)['note']);
    }

    public function testReadWithoutSwapReadsNoHeadroom(): void
    {
        foreach ([$this->meminfo(0), $this->meminfo(null), '', "SwapTotal: abc kB\n"] as $text) {
            [$file, $meminfo] = $this->fixtureFiles('100', $text);
            $this->assertSame(0, \pmssUserSliceSwapHeadroomRead($file, $meminfo)['bytes'], $text);
        }
        [$file] = $this->fixtureFiles('100', null);
        $this->assertSame(['bytes' => 0, 'percent' => 100, 'swapTotal' => 0, 'note' => null], \pmssUserSliceSwapHeadroomRead($file, dirname($file).'/absent'));
    }

    public function testReadHonoursTheEnvironmentPathsAndSaturatesAnOversizedTotal(): void
    {
        [$file, $meminfo] = $this->fixtureFiles('100', $this->meminfo(PHP_INT_MAX));
        $this->pmssWithEnv(['PMSS_USER_SLICE_SWAP_PERCENT_PATH' => $file, 'PMSS_USER_SLICE_SWAP_MEMINFO_PATH' => $meminfo], function (): void {
            $read = \pmssUserSliceSwapHeadroomRead();
            $this->assertSame(PHP_INT_MAX, $read['swapTotal']);
            $this->assertSame(9223372036853727232, $read['bytes']);
        });
    }

    public function testHeadroomZeroKeepsEveryEarlierPlanUnchanged(): void
    {
        foreach ($this->stateGrid() as [$target, $memory, $memsw]) {
            foreach ([0, 1, self::L, PHP_INT_MAX] as $anon) {
                $this->assertSame(\pmssUserSliceMemswPlan($target, $memory, $memsw, $anon), \pmssUserSliceMemswPlan($target, $memory, $memsw, $anon, 0), "$target/$memory/$memsw/$anon");
            }
        }
        // A negative headroom is no headroom.
        $this->assertSame(\pmssUserSliceMemswPlan(self::L, self::L, self::UNLIMITED, 0), \pmssUserSliceMemswPlan(self::L, self::L, self::UNLIMITED, 0, -5));
    }

    public function testMovingFromTheEqualLimitRuleRaisesOnlyTheMemswLimit(): void
    {
        $this->assertSame([['memory.memsw.limit_in_bytes', '7788822528']], \pmssUserSliceMemswPlan(self::L, self::L, self::L, 0, self::A)['writes']);
        $this->assertSame([['memory.memsw.limit_in_bytes', '7788822528']], \pmssUserSliceMemswPlan(self::L, self::L, self::UNLIMITED, 0, self::A)['writes']);
    }

    public function testConvergedLimitsAndAnUnlimitedBoundWriteNothing(): void
    {
        $this->assertSame([], \pmssUserSliceMemswPlan(self::L, self::L, self::L + self::A, 0, self::A)['writes']);
        // An unlimited bound stays unlimited whatever the headroom is.
        $this->assertSame([], \pmssUserSliceMemswPlan(-1, self::UNLIMITED, self::UNLIMITED, 0, self::A)['writes']);
        $this->assertSame([['memory.memsw.limit_in_bytes', '-1'], ['memory.limit_in_bytes', '-1']], \pmssUserSliceMemswPlan(-1, self::L, self::L + self::A, 0, self::A)['writes']);
    }

    public function testRaisingTheBoundWritesMemswBeforeMemoryAndLoweringTheOtherWay(): void
    {
        $this->assertSame([['memory.memsw.limit_in_bytes', '14503903232'], ['memory.limit_in_bytes', '13430161408']],
            \pmssUserSliceMemswPlan(2 * self::L, self::L, self::L + self::A, 0, self::A)['writes']);
        $this->assertSame([['memory.limit_in_bytes', '6715080704'], ['memory.memsw.limit_in_bytes', '7788822528']],
            \pmssUserSliceMemswPlan(self::L, 2 * self::L, 2 * self::L + self::A, 0, self::A)['writes']);
    }

    /** @return array<int, array{0: int, 1: int, 2: int}> Target, memory limit and memsw limit with memory not above memsw. */
    private function stateGrid(): array
    {
        $values = [self::L / 2, self::L, 2 * self::L, self::L + self::A, 2 * self::L + self::A, self::UNLIMITED];
        $grid = [];
        foreach ([-1, (int) (self::L / 2), self::L, 2 * self::L] as $target) {
            foreach ($values as $memory) {
                foreach ($values as $memsw) {
                    if ($memory <= $memsw) $grid[] = [$target, (int) $memory, (int) $memsw];
                }
            }
        }
        return $grid;
    }

    public function testNoWriteOrderEverLetsTheMemoryLimitPassTheMemswLimit(): void
    {
        $max = static function ($v): int { return $v >= 4611686018427387904 ? PHP_INT_MAX : (int) $v; };
        foreach ($this->stateGrid() as [$target, $memory, $memsw]) {
            foreach ([0, self::A, 7 * self::MIB] as $headroom) {
                $plan = \pmssUserSliceMemswPlan($target, $memory, $memsw, 0, $headroom);
                [$m, $s] = [$max($memory), $max($memsw)];
                foreach ($plan['writes'] as [$file, $value]) {
                    $v = $value === '-1' ? PHP_INT_MAX : (int) $value;
                    if ($file === 'memory.limit_in_bytes') $m = $v; else $s = $v;
                    // The kernel's own refusal (EINVAL): the memory limit above the memsw limit.
                    $this->assertTrue($m <= $s, "kernel refuses $file=$value at $target/$memory/$memsw+$headroom");
                }
                $wantM = $target < 0 ? PHP_INT_MAX : $target;
                $wantS = $target < 0 ? PHP_INT_MAX : $target + $headroom;
                $this->assertSame([$wantM, $wantS], [$m, $s], "final state at $target/$memory/$memsw+$headroom");
            }
        }
    }

    public function testTenantsAboveTheNewMemswLimitBlockOnlyALowering(): void
    {
        $limit = self::L + self::A;
        $held = \pmssUserSliceMemswPlan(self::L, self::L, self::UNLIMITED, $limit + 1, self::A);
        $this->assertSame([], $held['writes']);
        $this->assertSame("tenants hold ".($limit + 1)." bytes of anonymous memory plus swap, above the bound $limit: memsw limit not written", $held['note']);
        // At the new limit the write goes through, and above-the-bound-but-below-the-limit usage is allowed now.
        $this->assertSame(1, count(\pmssUserSliceMemswPlan(self::L, self::L, self::UNLIMITED, $limit, self::A)['writes']));
        $this->assertSame(1, count(\pmssUserSliceMemswPlan(self::L, self::L, self::UNLIMITED, self::L + 1, self::A)['writes']));
        // Raising from the equal-limit rule is never blocked.
        $this->assertSame(1, count(\pmssUserSliceMemswPlan(self::L, self::L, self::L, PHP_INT_MAX, self::A)['writes']));
    }

    public function testASumPastTheKernelNoLimitValueIsNoLimit(): void
    {
        // Unreachable with real inputs (an 18-digit bound plus a swap total); kept so overflow cannot wrap.
        $this->assertSame([['memory.memsw.limit_in_bytes', '-1']], \pmssUserSliceMemswPlan(999999999999999999, 999999999999999999, 999999999999999999, 0, PHP_INT_MAX)['writes']);
        $this->assertSame([['memory.memsw.limit_in_bytes', '-1']], \pmssUserSliceMemswPlan(4000000000000000000, 4000000000000000000, 4000000000000000000, 0, 700000000000000000)['writes']);
    }

    /** Run the cron's body with the host reads replaced by fixtures; returns [events, output]. */
    private function cronRun(string $dryRun, ?string $percent, int $swapKiB, int $memory, int $memsw): array
    {
        [$percentFile, $meminfoFile] = $this->fixtureFiles($percent, $this->meminfo($swapKiB));
        $source = $this->pmssReadRepoFile('scripts/cron/cgroupUserSliceMemswApply.php');
        $start = strpos($source, '$DRY_RUN =');
        $this->assertTrue($start !== false);
        $script = \PMSS\Testing\ProcessFixture\source('MemswHeadroomFixture', ['observe']).'require_once '.
            var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
// No host account, systemd, sysfs or process operation may escape this fixture.
function posix_geteuid() { return 0; }
function is_file($path) { return true; }
function pmssReadSystemdProperties($unit, $names) { return ['MemoryMax' => (string) $GLOBALS['bound']]; }
function date($format) { return 'fixture-time'; }
function file_get_contents($path) {
    $name = basename($path);
    return observe(['read', $name], $name === 'memory.stat' ? '' : (string) $GLOBALS['limits'][$name], 'read');
}
function pmssUserSliceMemswWrite($file, $value) { return observe(['write', basename($file), $value], true, 'write'); }
function pmssCliReturnWithStderr($message, $code) { throw new \LogicException('Unexpected refusal'); }
$GLOBALS['events'] = [];
\pmssTestingStdoutShutdownCapture(static function ($output) { return json_encode([$GLOBALS['events'], $output]); });
PHP;
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/cgroup/userSliceMemsw.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/cgroup/userSliceSwapHeadroom.php'), true).';'
            .'$GLOBALS["bound"] = '.self::L.'; $GLOBALS["limits"] = '.var_export(['memory.limit_in_bytes' => $memory, 'memory.memsw.limit_in_bytes' => $memsw], true).';'
            .'$argv = '.($dryRun === '1' ? '["--dry-run"]' : '[]').'; eval('.var_export('declare(strict_types=1); namespace MemswHeadroomFixture;'.substr($source, $start), true).');';
        $result = $this->pmssExecInlinePhp($script, ['PMSS_USER_SLICE_SWAP_PERCENT_PATH' => $percentFile, 'PMSS_USER_SLICE_SWAP_MEMINFO_PATH' => $meminfoFile]);
        $this->assertSame(0, $result['rc'], $result['output']);
        return json_decode($result['output'], true);
    }

    public function testCronWritesTheBoundPlusAQuarterOfTheSwapWhenTheHostFileSaysSo(): void
    {
        $reads = [['read', 'memory.limit_in_bytes'], ['read', 'memory.memsw.limit_in_bytes'], ['read', 'memory.stat']];
        $header = "fixture-time swap headroom 1073741824 bytes = 25% of 4294967296 bytes of swap\n";
        // 4,194,304 KiB of swap = 4 GiB; a quarter is exactly 1 GiB.
        $this->assertSame([array_merge($reads, [['write', 'memory.memsw.limit_in_bytes', '7788822528']]),
            $header."fixture-time user.slice memory.memsw.limit_in_bytes: 6715080704 -> 7788822528\n"],
            $this->cronRun('0', '25', 4194304, self::L, self::L));
        $this->assertSame([$reads, $header."[DRY-RUN] user.slice memory.memsw.limit_in_bytes: 6715080704 -> 7788822528\n"],
            $this->cronRun('1', '25', 4194304, self::L, self::L));
    }

    public function testCronUsesTheDefaultAndReportsAMalformedFile(): void
    {
        $reads = [['read', 'memory.limit_in_bytes'], ['read', 'memory.memsw.limit_in_bytes'], ['read', 'memory.stat']];
        // Half of 4 GiB is 2 GiB: 6715080704 + 2147483648 = 8862564352.
        $this->assertSame([array_merge($reads, [['write', 'memory.memsw.limit_in_bytes', '8862564352']]),
            "fixture-time ".self::DEFAULT_NOTE."\nfixture-time swap headroom 2147483648 bytes = 50% of 4294967296 bytes of swap\n"
            ."fixture-time user.slice memory.memsw.limit_in_bytes: 6715080704 -> 8862564352\n"],
            $this->cronRun('0', 'many', 4194304, self::L, self::L));
        $this->assertSame([array_merge($reads, [['write', 'memory.memsw.limit_in_bytes', '8862564352']]),
            "fixture-time swap headroom 2147483648 bytes = 50% of 4294967296 bytes of swap\n"
            ."fixture-time user.slice memory.memsw.limit_in_bytes: ".self::UNLIMITED." -> 8862564352\n"],
            $this->cronRun('0', null, 4194304, self::L, self::UNLIMITED));
    }

    public function testCronWithZeroPercentOrNoSwapKeepsTheEqualLimitRuleAndIsQuietWhenConverged(): void
    {
        $reads = [['read', 'memory.limit_in_bytes'], ['read', 'memory.memsw.limit_in_bytes'], ['read', 'memory.stat']];
        $this->assertSame([$reads, ''], $this->cronRun('0', '0', 4194304, self::L, self::L));
        $this->assertSame([$reads, ''], $this->cronRun('0', '100', 0, self::L, self::L));
        // From no memsw limit at all, zero percent writes the bound itself (ADR 0298), with no headroom line.
        $this->assertSame([array_merge($reads, [['write', 'memory.memsw.limit_in_bytes', (string) self::L]]),
            "fixture-time user.slice memory.memsw.limit_in_bytes: ".self::UNLIMITED." -> ".self::L."\n"],
            $this->cronRun('0', '0', 4194304, self::L, self::UNLIMITED));
    }

    public function testWiringContracts(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/cron/cgroupUserSliceMemswApply.php',
            "require_once __DIR__.'/../lib/cgroup/userSliceSwapHeadroom.php';");
        $this->pmssAssertRepoFileContainsString('scripts/lib/cgroup/userSliceSwapHeadroom.php', '/etc/seedbox/config/userSliceSwapPercent');
        $this->pmssAssertRepoFileContainsString('docs/cgroup.md', 'userSliceSwapPercent');
    }
}
