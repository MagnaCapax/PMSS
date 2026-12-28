<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../cgroup/memswLimitRun.php';
require_once __DIR__.'/../../cgroup/policy.php';
require_once __DIR__.'/../../user/userConfigCli.php';
require_once __DIR__.'/../../user/userConfigRuntime.php';

/**
 * Hermetic tests for the per-account cgroup-v1 swap bound: sizing, the down-only ratchet, the guarded
 * cgroupfs writer, drift repair ordering, the policy overrides and the userConfig and cron wiring.
 * Every test runs against a temp cgroup tree and a fake systemd; no real cgroup is touched.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
class CgroupMemswLimitTest extends TestCase
{
    private const MIB = 1048576;
    private const POLICY = ['swapDivider' => 4, 'swapFloorMiB' => 500, 'swapCeilMiB' => 12288];

    /** @var array<int,array<string,mixed>> */
    private $events = [];
    /** @var array<int,string> */
    private $trace = [];
    /** @var array{configured:array<int,int>,high:array<int,mixed>,refuse:bool} fake systemd state shared with the closures */
    private $fake = ['configured' => [], 'high' => [], 'refuse' => false];
    /** @var array<string,int> */
    private $uids = [];

    public function testDefaultHeadroomFollowsTheOperatorSpec(): void
    {
        foreach ([
            [2000, 16384, 500], [3000, 16384, 750], [4000, 16384, 1000], [16000, 16384, 4000],
            [49152, 65536, 12288], [64000, 65536, 12288], [250, 16384, 500], // floor and ceiling
            [8000, 975, 975], [2000, 300, 300], [2000, 0, 0], [0, 16384, 500], // installed swap wins
        ] as [$ram, $swap, $expected]) {
            $this->assertSame($expected, \pmssMemswHeadroomMiB($ram, $swap, null, self::POLICY), "ram=$ram swap=$swap");
        }
        // Built-in defaults apply when the policy carries no swap keys: divider 8.
        $this->assertSame(1000, \pmssMemswHeadroomMiB(8000, 16384, null, []));
        foreach ([
            [8000, 16384, ['swapDivider' => 8], 1000],
            [2000, 16384, ['swapDivider' => 8], 500],
            [98304, 65536, ['swapDivider' => 8], 12288],
            [128000, 65536, ['swapDivider' => 8], 12288],
            [8000, 300, ['swapDivider' => 8], 300],
            [0, 0, ['swapDivider' => 8], 0],
        ] as [$ram, $swap, $policy, $expected]) {
            $this->assertSame($expected, \pmssMemswHeadroomMiB($ram, $swap, null, $policy + self::POLICY));
        }
    }

    public function testShippedPolicyCarriesTheOperatorSpecDefaults(): void
    {
        $shipped = include $this->pmssRepoPath('etc/seedbox/config/cgroup.policy.php');
        foreach (['swapEnabled' => true, 'swapDivider' => 8, 'swapFloorMiB' => 500, 'swapCeilMiB' => 12288] as $key => $value) {
            $this->assertSame($value, $shipped[$key], $key);
            $this->assertSame($value, \PMSS_MEMSW_POLICY_DEFAULTS[$key], $key.' built-in default equals the shipped one');
        }
        $this->assertSame([], \pmssMemswPolicyResolve($shipped)['invalid']);
    }

    public function testOverrideValues(): void
    {
        $this->assertSame(2048, \pmssMemswHeadroomMiB(2000, 16384, '2048', self::POLICY));
        $this->assertSame(1000, \pmssMemswHeadroomMiB(2000, 1000, 2048, self::POLICY), 'capped by installed swap');
        $this->assertSame(0, \pmssMemswHeadroomMiB(2000, 16384, '0', self::POLICY), '0 = RAM only');
        $this->assertSame(100, \pmssMemswHeadroomMiB(64000, 16384, '100', self::POLICY), 'explicit value ignores the floor');
        $this->assertSame(null, \pmssMemswHeadroomMiB(2000, 16384, 'infinity', self::POLICY));
        $this->assertSame(null, \pmssMemswHeadroomMiB(2000, 16384, ' Infinity ', self::POLICY));
        foreach ([null, '', 'auto', 'AUTO', '-5', -5, 'lots', '1e9', '12.5', true, [], '9999999999'] as $raw) {
            $this->assertSame(500, \pmssMemswHeadroomMiB(2000, 16384, $raw, self::POLICY), 'falls back to default: '.json_encode($raw));
        }
        $this->assertSame('invalid', \pmssMemswOverrideParse('-5')['kind']);
        $this->assertSame('auto', \pmssMemswOverrideParse('auto')['kind']);
    }

    public function testBrokenHostPolicyNeitherDisablesNorDividesByZero(): void
    {
        $this->assertSame(500, \pmssMemswHeadroomMiB(2000, 16384, null, ['swapDivider' => 0]));
        $this->assertSame(500, \pmssMemswHeadroomMiB(2000, 16384, null, ['swapFloorMiB' => 900, 'swapCeilMiB' => 100]));
        $this->assertSame(500, \pmssMemswHeadroomMiB(2000, 16384, null, ['swapFloorMiB' => -1]));
    }

    public function testTargetSitsAboveTheLargerRamLimit(): void
    {
        $this->assertSame(2500 * self::MIB + 500 * self::MIB, \pmssMemswTargetBytes(2500 * self::MIB, 0, 500));
        $this->assertSame(4000 * self::MIB + 500 * self::MIB, \pmssMemswTargetBytes(2500 * self::MIB, 4000 * self::MIB, 500));
        $this->assertSame(-1, \pmssMemswTargetBytes(2500 * self::MIB, 0, null));
        $this->assertSame(2500 * self::MIB, \pmssMemswTargetBytes(2500 * self::MIB, 0, 0));
        $this->assertSame(4096, \pmssMemswTargetBytes(4097, 0, 0), 'page aligned');
    }

    public function testRatchetOnlyMovesDown(): void
    {
        $target = 3000 * self::MIB;
        // Fresh slice: under the target writes the target, over it writes current usage.
        $this->assertSame($target, \pmssMemswNextBytes($target, -1, 1000 * self::MIB));
        $this->assertSame(5004 * self::MIB, \pmssMemswNextBytes($target, -1, 5000 * self::MIB));
        // Growing usage never lifts the written value.
        $prev = -1;
        foreach ([5000, 5200, 6000, 9000] as $usageMiB) {
            $prev = \pmssMemswNextBytes($target, $prev, min($usageMiB * self::MIB, $prev < 0 ? PHP_INT_MAX : $prev));
            $this->assertSame(5004 * self::MIB, $prev, "usage $usageMiB");
        }
        // Falling usage converges to the target and stays there.
        foreach ([4500 => 4504, 3500 => 3504, 2000 => 3000, 4000 => 3000] as $usageMiB => $expectedMiB) {
            $prev = \pmssMemswNextBytes($target, $prev, $usageMiB * self::MIB);
            $this->assertSame($expectedMiB * self::MIB, $prev, "usage $usageMiB");
        }
        // Only a higher target lifts the value; unlimited target is unlimited.
        $this->assertSame(4000 * self::MIB, \pmssMemswNextBytes(4000 * self::MIB, $target, 1000 * self::MIB));
        $this->assertSame(-1, \pmssMemswNextBytes(-1, $target, 1000 * self::MIB));
        $this->assertSame(8192 + 4 * self::MIB, \pmssMemswNextBytes(4096, -1, 4097), 'usage rounds up to a page, plus slack');
    }

    public function testCycleBoundsEveryAccountAndIsIdempotent(): void
    {
        $env = $this->makeEnv([['alice', 1001, 2000, 2500, 300, []], ['bob', 1002, 16000, 18048, 100, []]]);
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame((2500 + 500) * self::MIB, $this->memsw($env, 1001));
        $this->assertSame((18048 + 4000) * self::MIB, $this->memsw($env, 1002));
        $this->events = [];
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(0, end($this->events)['accounts']['written'], 'second pass writes nothing');
    }

    public function testOverBoundAccountIsHeldAtUsageNotKilledOrFlushed(): void
    {
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 5600, []]]);
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(5604 * self::MIB, $this->memsw($env, 1003), 'held at usage + 4 MiB slack');
        $this->assertSame('memsw.ratchet', $this->events[0]['event']);
        $this->setFile($env, 1003, 'memory.memsw.usage_in_bytes', 3100 * self::MIB);
        \pmssMemswRunAccounts([], $env['deps']);
        $this->assertSame(3104 * self::MIB, $this->memsw($env, 1003));
        $this->setFile($env, 1003, 'memory.memsw.usage_in_bytes', 1000 * self::MIB);
        \pmssMemswRunAccounts([], $env['deps']);
        $this->assertSame(3000 * self::MIB, $this->memsw($env, 1003), 'converged to RAM limit + bound');
    }

    /** A pin dep that stores the value in the account's record like UserConfigStore::setSwapMaxMiBIfAbsent does. */
    private function withPinStore(array $env, array &$pins, bool $stores = true): array
    {
        $deps = $env['deps'];
        $deps['pin'] = static function (string $user, int $mib) use ($env, &$pins, $stores): bool {
            $pins[] = [$user, $mib];
            if (!$stores) return false;
            $file = $env['users'].'/'.$user.'.json';
            $record = json_decode((string) file_get_contents($file), true);
            $record['swapMaxMiB'] = $mib;
            file_put_contents($file, json_encode($record));
            return true;
        };
        return $deps;
    }

    public function testFirstHoldIsStoredAsTheAccountsOwnOverrideSoARebootDoesNotSqueezeIt(): void
    {
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 4500, []]]);
        $pins = [];
        $deps = $this->withPinStore($env, $pins);
        $this->assertSame(0, \pmssMemswRunAccounts([], $deps));
        $this->assertSame([['carol', 2004]], $pins, 'the hold above the RAM limit, rounded up to a MiB');
        $this->assertSame(['memsw.ratchet', 'memsw.pin'], array_slice(array_column($this->events, 'event'), 0, 2));
        $this->assertSame(4504 * self::MIB, $this->memsw($env, 1003));
        // The slice is re-created by a reboot: unlimited again, and nearly empty.
        $this->setFileRaw($env['root'], 1003, 'memory.memsw.limit_in_bytes', "9223372036854771712\n");
        $this->setFile($env, 1003, 'memory.memsw.usage_in_bytes', 300 * self::MIB);
        $this->assertSame(0, \pmssMemswRunAccounts([], $deps));
        $this->assertSame((2500 + 2004) * self::MIB, $this->memsw($env, 1003), 'the account is bounded at what it held, not at the default 3000 MiB');
        $this->assertSame([['carol', 2004]], $pins, 'stored once');
        // A fall in usage no longer squeezes it.
        $this->setFile($env, 1003, 'memory.memsw.usage_in_bytes', 1000 * self::MIB);
        \pmssMemswRunAccounts([], $deps);
        $this->assertSame((2500 + 2004) * self::MIB, $this->memsw($env, 1003));
    }

    public function testPinNeverReplacesAnOverrideAndIsSkippedWhenNothingIsWritten(): void
    {
        foreach ([['swapMaxMiB' => 100], ['swapMaxMiB' => 'auto'], ['swapMaxMiB' => '-5'], ['swapMaxMiB' => 'infinity']] as $extra) {
            $env = $this->makeEnv([['carol', 1003, 2000, 2500, 5600, $extra]]);
            $pins = [];
            \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
            $this->assertSame([], $pins, 'stored value kept: '.json_encode($extra));
        }
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 4500, []]]);
        $pins = [];
        \pmssMemswRunAccounts(['dryRun' => true], $this->withPinStore($env, $pins));
        \pmssMemswRunAccounts(['unlimit' => true], $this->withPinStore($env, $pins));
        $this->assertSame([], $pins, 'a dry run and a rollback store nothing');
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 4500, []]]);
        $env['deps']['policy'] = ['swapEnabled' => false] + self::POLICY;
        \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
        $this->assertSame([], $pins, 'bound switched off');
        // Under the bound, or equal to what the default already gives: nothing to keep.
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 300, []]]);
        \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
        $this->assertSame([], $pins, 'under the bound');
    }

    public function testPinIsCappedByInstalledSwapAndAFailedStoreChangesNothingElse(): void
    {
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 4500, []]]);
        $env['deps']['swapTotalMiB'] = 1000;
        $pins = [];
        \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
        $this->assertSame([['carol', 1000]], $pins, 'capped by the installed swap, as every override is');
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 4500, []]]);
        $env['deps']['swapTotalMiB'] = 500;
        $pins = [];
        \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
        $this->assertSame([], $pins, 'no larger than the default headroom, nothing to keep');
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 4500, []]]);
        $pins = [];
        $this->assertSame(0, \pmssMemswRunAccounts([], $this->withPinStore($env, $pins, false)));
        $this->assertSame(4504 * self::MIB, $this->memsw($env, 1003), 'the hold is written either way');
        $this->assertSame(['memsw.ratchet', 'memsw.pin_failed'], array_slice(array_column($this->events, 'event'), 0, 2));
    }

    public function testPinIsCappedAtOneAndAHalfTimesTheSoldRamSoFillingSwapBeforeThePassBuysNoLargerBound(): void
    {
        $this->assertSame(150, \PMSS_MEMSW_PIN_MAX_PERCENT_OF_RAM);
        // A footprint 3104 MiB above the RAM limit of a 2000 MiB account: stored as 3000 MiB (150 percent), not as 3104.
        $env = $this->makeEnv([['carol', 1003, 2000, 2500, 5600, []]]);
        $pins = [];
        \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
        $this->assertSame([['carol', 3000]], $pins);
        // The hold itself is still written at the usage, so the account is not cut on the pass that finds it.
        $this->assertSame(5604 * self::MIB, $this->memsw($env, 1003));
        // After the next re-created slice the account is bounded at the cap, not at the default and not at the runaway.
        $this->setFileRaw($env['root'], 1003, 'memory.memsw.limit_in_bytes', "9223372036854771712\n");
        $this->setFile($env, 1003, 'memory.memsw.usage_in_bytes', 300 * self::MIB);
        \pmssMemswRunAccounts([], $this->withPinStore($env, $pins));
        $this->assertSame((2500 + 3000) * self::MIB, $this->memsw($env, 1003));
        // The three accounts that were killed in loops held 0.9 to 1.7 GiB above 1250 and 2500 MiB of RAM: all inside the cap.
        foreach ([[1250, 924], [2500, 1431], [1250, 1720]] as [$ram, $heldAbove]) {
            $this->assertTrue($heldAbove <= intdiv($ram * \PMSS_MEMSW_PIN_MAX_PERCENT_OF_RAM, 100), "ram=$ram");
        }
    }

    public function testStoreWritesTheSwapOverrideOnlyWhereNoneExists(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-memsw-store-');
        $store = new \UserConfigStore($dir.'/config');
        $this->assertFalse($store->setSwapMaxMiBIfAbsent('nobody', 500), 'no record, no write');
        $this->assertTrue($store->set('carol', ['ramMiB' => 2000, 'rtorrentPort' => 5000, 'quota' => 5, 'quotaBurst' => 6]));
        $this->assertFalse($store->setSwapMaxMiBIfAbsent('carol', 0));
        $this->assertFalse($store->setSwapMaxMiBIfAbsent('../carol', 500));
        $this->assertTrue($store->setSwapMaxMiBIfAbsent('carol', 2004));
        $this->assertSame(2004, $store->get('carol')['swapMaxMiB']);
        $this->assertFalse($store->setSwapMaxMiBIfAbsent('carol', 9999), 'a stored value is never replaced');
        $this->assertSame(2004, $store->get('carol')['swapMaxMiB']);
        $this->assertSame(2000, $store->get('carol')['ramMiB'], 'the rest of the record is kept');
    }

    public function testCronPassesTheStorePinToThePass(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/cron/cgroupAccountMemswApply.php', [
            "require_once __DIR__.'/../lib/user/userConfigStore.php';", "'pin' => static function (string \$user, int \$mib)", 'setSwapMaxMiBIfAbsent(',
        ]);
    }

    public function testRefusedRamRaiseIsRepairedMemswFirst(): void
    {
        $env = $this->makeEnv([['dave', 1004, 4000, 2500, 100, []]]);
        $this->setFile($env, 1004, 'memory.memsw.limit_in_bytes', 3000 * self::MIB);
        $this->fake['configured'][1004] = 5000 * self::MIB;
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(['memsw '.((5000 + 1000) * self::MIB), 'limit '.(5000 * self::MIB)], $this->trace, 'memsw raised before the RAM limit, so no EINVAL');
        $this->assertSame((5000 + 1000) * self::MIB, $this->memsw($env, 1004));
        $this->assertSame(5000 * self::MIB, $this->readFile($env, 1004, 'memory.limit_in_bytes'));
        $this->assertSame('memsw.repair', $this->events[0]['event']);
    }

    public function testSystemdInfinityLiftsBothLimits(): void
    {
        // userConfigCgroup --wipe on a bounded slice: the kernel refused MemoryMax=infinity.
        $env = $this->makeEnv([['lena', 1012, 2000, 2500, 100, []]]);
        $this->setFile($env, 1012, 'memory.memsw.limit_in_bytes', 3000 * self::MIB);
        $this->fake['configured'][1012] = -1;
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(['memsw -1', 'limit -1'], $this->trace, 'memsw lifted before MemoryMax=infinity, so no EINVAL');
        $this->assertSame(-1, $this->memsw($env, 1012));
        $this->assertTrue(\pmssMemswIsUnlimited((int) $this->readFile($env, 1012, 'memory.limit_in_bytes')));
        $this->events = [];
        \pmssMemswRunAccounts([], $env['deps']);
        $this->assertSame(0, end($this->events)['accounts']['written'], 'an unlimited slice is left alone');
    }

    public function testUnlimitWithoutUserLiftsEveryAccountForRollback(): void
    {
        $env = $this->makeEnv([['mona', 1013, 2000, 2500, 100, []], ['nils', 1014, 4000, 4000, 100, []]]);
        \pmssMemswRunAccounts([], $env['deps']);
        $this->assertSame(3000 * self::MIB, $this->memsw($env, 1013));
        $this->assertSame(0, \pmssMemswRunAccounts(['unlimit' => true], $env['deps']));
        $this->assertSame(-1, $this->memsw($env, 1013));
        $this->assertSame(-1, $this->memsw($env, 1014));
    }

    public function testSingleAccountRunAnswersOnlyForThatAccount(): void
    {
        $env = $this->makeEnv([['olga', 1015, 2000, 2500, 100, []], ['pete', 1016, 2000, 2500, 100, []]]);
        file_put_contents($env['users'].'/broken.json', '{not json');
        $this->assertSame(1, \pmssMemswRunAccounts([], $env['deps']), 'a full cycle reports the broken config');
        $this->assertSame(0, \pmssMemswRunAccounts(['user' => 'olga'], $env['deps']), 'olga is fine, so her run is fine');
        unlink($env['root'].'/user.slice/user-1016.slice/memory.memsw.usage_in_bytes');
        $this->assertSame(1, \pmssMemswRunAccounts(['user' => 'pete'], $env['deps']));
        $this->assertSame('memsw.error', $this->events[count($this->events) - 2]['event'], 'the unreadable file is logged with the account');
        $this->assertSame('pete', $this->events[count($this->events) - 2]['user']);
    }

    public function testFailedRepairIsAnError(): void
    {
        $env = $this->makeEnv([['erin', 1005, 4000, 2500, 100, []]]);
        $this->fake['configured'][1005] = 5000 * self::MIB;
        $this->fake['refuse'] = true;
        $this->assertSame(1, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame('memsw.error', $this->events[0]['event'], 'failure must replace the planned repair event');
    }

    public function testOverridesDryRunUnlimitAndFilters(): void
    {
        $env = $this->makeEnv([
            ['frank', 1006, 2000, 2500, 100, ['swapMaxMiB' => '2048']],
            ['gina', 1007, 2000, 2500, 100, ['swapMaxMiB' => 'infinity']],
            ['hank', 1008, 0, 2500, 100, []],             // no RAM setting: never touched
        ]);
        $this->assertSame(0, \pmssMemswRunAccounts(['dryRun' => true], $env['deps']));
        $this->assertSame(-1, $this->memsw($env, 1006), 'dry run writes nothing');
        $this->assertSame([], $this->trace);
        \pmssMemswRunAccounts([], $env['deps']);
        $this->assertSame((2500 + 2048) * self::MIB, $this->memsw($env, 1006));
        $this->assertSame(-1, $this->memsw($env, 1007));
        $this->assertSame(-1, $this->memsw($env, 1008));
        \pmssMemswRunAccounts(['user' => 'frank', 'unlimit' => true], $env['deps']);
        $this->assertSame(-1, $this->memsw($env, 1006), 'unlimit lifts the bound for one account');
    }

    public function testNoSwapAccountingOrNoSliceIsQuiet(): void
    {
        $env = $this->makeEnv([['ivan', 1009, 2000, 2500, 100, []]]);
        unlink($env['root'].'/user.slice/memory.memsw.limit_in_bytes');
        ob_start();
        try { $rc = \pmssMemswRunAccounts([], $env['deps']); } finally { $line = ob_get_clean(); }
        $this->assertSame(0, $rc);
        $this->assertTrue(strpos($line, 'INFO:') === 0);
        $this->assertSame([], $this->events);
        $this->assertSame(-1, $this->memsw($env, 1009));
        $env = $this->makeEnv([['judy', 1010, 2000, 2500, 100, []]]);
        $this->rmTree($env['root'].'/user.slice/user-1010.slice');
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(1, end($this->events)['accounts']['skipped_no_slice']);
    }

    public function testWriterRefusesLinksAndBadTargets(): void
    {
        $env = $this->makeEnv([['kate', 1011, 2000, 2500, 100, []]]);
        $file = $env['root'].'/user.slice/user-1011.slice/memory.memsw.limit_in_bytes';
        $decoy = $env['root'].'/decoy';
        file_put_contents($decoy, '-1');
        unlink($file);
        symlink($decoy, $file);
        $this->assertSame(1, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame('-1', file_get_contents($decoy), 'symlink target untouched');
        $this->assertSame('', \pmssMemswSliceFile($env['root'], 0, 'memory.memsw.limit_in_bytes'), 'uid 0 refused');
        $this->assertSame('', \pmssMemswSliceFile($env['root'], 1011, 'cgroup.procs'), 'unpinned file refused');
        $this->assertSame(null, \pmssMemswReadBytes($env['root'].'/missing'));
        $this->assertFalse(\pmssMemswWriteBytes($file, 4096), 'the writer itself refuses a link');
        $this->assertSame('-1', file_get_contents($decoy), 'symlink target still untouched');
    }

    public function testRealWriterConfirmsByReadBackAndUsesPageAlignedValues(): void
    {
        $env = $this->makeEnv([['kate', 1011, 2000, 2500, 100, []]]);
        $file = $env['root'].'/user.slice/user-1011.slice/memory.memsw.limit_in_bytes';
        $this->assertTrue(\pmssMemswWriteBytes($file, 5000 * self::MIB + 123));
        $this->assertSame(5000 * self::MIB, \pmssMemswReadBytes($file), 'rounded down to a whole page');
        $this->assertTrue(\pmssMemswWriteBytes($file, -1));
        $this->assertTrue(\pmssMemswIsUnlimited((int) \pmssMemswReadBytes($file)));
    }

    public function testKernelUnlimitedReadingsParse(): void
    {
        $env = $this->makeEnv([]);
        foreach (["9223372036854771712\n" => -1, "18446744073709551615\n" => -1, "-1\n" => -1, "4096\n" => 4096, "abc" => null, "12 34" => null] as $raw => $expected) {
            file_put_contents($env['root'].'/probe', (string) $raw);
            $value = \pmssMemswReadBytes($env['root'].'/probe');
            $this->assertSame($expected, $value === null ? null : (\pmssMemswIsUnlimited($value) ? -1 : $value), json_encode($raw));
        }
    }

    public function testSwapMaxOptionParsing(): void
    {
        foreach ([[null, null], ['2048', '2048'], [' 0 ', '0'], ['007', '7'], ['Infinity', 'infinity'], ['AUTO', 'auto']] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssUserConfigCliParseSwapMaxOption($raw), json_encode($raw));
        }
        foreach ([true, '', '-1', '12.5', 'lots', '1e3', '9999999999'] as $raw) {
            $threw = false;
            try { \pmssUserConfigCliParseSwapMaxOption($raw); } catch (\InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, 'rejects '.json_encode($raw));
        }
    }

    public function testStoredOverrideSurvivesPayloadNormalisation(): void
    {
        $this->assertSame(2048, \pmssUserConfigPayloadNormalise(['swapMaxMiB' => '2048'])['swapMaxMiB']);
        $this->assertSame(0, \pmssUserConfigPayloadNormalise(['swapMaxMiB' => 0])['swapMaxMiB']);
        $this->assertSame('infinity', \pmssUserConfigPayloadNormalise(['swapMaxMiB' => 'infinity'])['swapMaxMiB']);
        $this->assertFalse(array_key_exists('swapMaxMiB', \pmssUserConfigPayloadNormalise([])));
    }

    public function testUserConfigPersistsTheOverrideAndAppliesTheBoundAfterItsCgroupApply(): void
    {
        $this->pmssAssertRepoFileContract('scripts/lib/user/userConfigServices.php', ['ordered' => [[
            'needles' => ["runStep('Configuring cgroups', pmssBuildCommand('php', \$args));",
                "runStep('Applying per-account swap bound', pmssBuildCommand('php', ['/scripts/cron/cgroupAccountMemswApply.php', '--user='.\$user['name']]))"],
            'missingPrefix' => 'missing swap bound wiring: ', 'orderPrefix' => 'the swap bound must be applied after the cgroup apply: ',
        ]]]);
        $this->pmssAssertRepoFileContract('scripts/lib/user/userConfigPrepare.php', ['ordered' => [[
            'needles' => ["pmssUserConfigCliParseSwapMaxOption(pmssCliOption(\$parsed, 'swap-max-mib'))", "unset(\$payload['swapMaxMiB'])", "if (!\$store->persist(\$user['name'], \$payload)) {"],
            'missingPrefix' => 'missing swap override wiring: ', 'orderPrefix' => 'the override must be persisted before the cgroup apply: ',
        ]]]);
        $this->assertStringContainsString('--swap-max-mib=MIB|infinity|auto', \pmssUserConfigCliUsage());
    }

    public function testCronUpdateAndLogrotateWiring(): void
    {
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/root.cron',
            '/scripts/cron/cgroupAccountMemswApply.php >> /var/log/pmss/cgroupAccountMemswApply.log 2>&1');
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/template.logrotate.pmss', '/var/log/pmss/cgroupAccountMemswApply.log');
        $this->pmssAssertRepoFileContainsString('scripts/lib/update/step2Services.php',
            "runStep('Bounding per-account memory plus swap', '/scripts/cron/cgroupAccountMemswApply.php');");
        $cron = $this->pmssReadRepoFile('etc/seedbox/config/root.cron');
        $this->assertSame(1, preg_match('#^@reboot root +sleep [0-9]+; /scripts/cron/cgroupAccountMemswApply\.php#m', $cron), 'boot run');
        $this->assertSame(1, preg_match('#^\*/5 \* \* \* \* +root +sleep [0-9]+; /scripts/cron/cgroupAccountMemswApply\.php#m', $cron), 'five-minute self-heal');
        $this->pmssAssertRepoFileContainsAllStrings('scripts/cron/cgroupAccountMemswApply.php', [
            "pmssCronLockAcquire('cgroupAccountMemswApply')", "pmssRuntimeLockPath('pmss-cgroupAccountMemswApply.lock')",
            'pmssMemswRunAccounts($opts, $deps)', 'syslog(', 'FATAL: cannot read SwapTotal',
        ]);
        $this->assertTrue(is_executable($this->pmssRepoPath('scripts/cron/cgroupAccountMemswApply.php')), 'cron entrypoint is executable');
    }

    public function testSoldRamFallsBackToMemoryHighAndNeverMemoryMax(): void
    {
        foreach ([null, 0, -5] as $stored) {
            $env = $this->makeEnv([['testone', 1101, $stored, 5000, 100, []]]);
            if ($stored === null) file_put_contents($env['users'].'/testone.json', '{}');
            $this->fake['high'][1101] = 4000 * self::MIB;
            $this->fake['configured'][1101] = 5000 * self::MIB;
            $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
            $this->assertSame(6000 * self::MIB, $this->memsw($env, 1101), 'headroom uses MemoryHigh, not MemoryMax');
        }
        foreach (['', 'infinity', '4000M', '1e9', '-1', '0'] as $high) {
            $env = $this->makeEnv([['testone', 1101, 0, 5000, 100, []]]);
            $this->fake['high'][1101] = $high;
            $this->fake['configured'][1101] = 5000 * self::MIB;
            $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
            $this->assertSame(-1, $this->memsw($env, 1101));
            $this->assertSame(1, end($this->events)['accounts']['no_ram']);
        }
        $env = $this->makeEnv([['testone', 1101, 2000, 5000, 100, []]]);
        $this->fake['high'][1101] = 16000 * self::MIB;
        $env['deps']['configuredHighBytes'] = static function (string $slice): string { throw new \RuntimeException('stored RAM must win'); };
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(5500 * self::MIB, $this->memsw($env, 1101));
    }

    public function testInvalidOverrideEventAndPolicyDividerReachAccountPlanning(): void
    {
        $env = $this->makeEnv([['testone', 1101, 8000, 10000, 100, ['swapMaxMiB' => 'bad']]]);
        $env['deps']['policy']['swapDivider'] = 8;
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame('memsw.override_invalid', $this->events[0]['event']);
        $this->assertSame(11000 * self::MIB, $this->memsw($env, 1101));
    }

    public function testPolicyResolveDefaultsAndInvalidValues(): void
    {
        $this->assertSame(['policy' => \PMSS_MEMSW_POLICY_DEFAULTS, 'invalid' => []], \pmssMemswPolicyResolve([]));
        $ok = \pmssMemswPolicyResolve(['swapDivider' => 8, 'swapFloorMiB' => '250', 'swapCeilMiB' => 4096, 'swapEnabled' => false, 'ioWeight' => 100]);
        $this->assertSame([], $ok['invalid']);
        $this->assertSame(['swapEnabled' => false, 'swapDivider' => 8, 'swapFloorMiB' => 250, 'swapCeilMiB' => 4096, 'ioWeight' => 100], $ok['policy']);
        foreach ([['swapDivider', 0], ['swapDivider', -4], ['swapDivider', 'lots'], ['swapDivider', 4.5], ['swapFloorMiB', -1], ['swapCeilMiB', '1e9'], ['swapEnabled', 'false'], ['swapEnabled', 1], ['swapEnabled', null], ['swapDivider', [8]]] as [$key, $value]) {
            $r = \pmssMemswPolicyResolve([$key => $value]);
            $this->assertSame(\PMSS_MEMSW_POLICY_DEFAULTS[$key], $r['policy'][$key], "$key falls back to the shipped default");
            $this->assertSame($key, $r['invalid'][0]['key'], "$key is reported");
        }
        $r = \pmssMemswPolicyResolve(['swapFloorMiB' => 900, 'swapCeilMiB' => 100]);
        $this->assertSame([500, 12288], [$r['policy']['swapFloorMiB'], $r['policy']['swapCeilMiB']]);
        $this->assertSame('swapCeilMiB', $r['invalid'][0]['key']);
    }

    /** Policy as the cron builds it: shipped file, then the per-server key files of the config directory. */
    private function hostPolicy(string $dir): array
    {
        $host = \pmssMemswHostPolicyRead($dir, (int) posix_geteuid());
        return ['policy' => array_replace(\pmssCgroupPolicyLoad($dir), $host['values']), 'invalid' => $host['invalid']];
    }

    public function testHostFilesChangeCapsAndInvalidValuesAreLoggedWithDefaultsUsed(): void
    {
        $env = $this->makeEnv([['testone', 1101, 8000, 10000, 100, []]]);
        $dir = $this->pmssMakeTempDir('pmss-memsw-policy-');
        file_put_contents($dir.'/cgroup.policy.php', "<?php return ['swapEnabled' => true, 'swapDivider' => 4, 'swapFloorMiB' => 500, 'swapCeilMiB' => 12288];\n");
        // (a) no override: the shipped default, 8000 / 4 = 2000 MiB.
        $p = $this->hostPolicy($dir);
        $env['deps']['policy'] = $p['policy'];
        $env['deps']['hostPolicyInvalid'] = $p['invalid'];
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(12000 * self::MIB, $this->memsw($env, 1101));
        $this->assertSame([], $this->eventsNamed('memsw.policy_invalid'));
        // (b) a per-server key file changes the cap on the next run; other keys keep their shipped values.
        file_put_contents($dir.'/swapDivider', "8\n");
        $p = $this->hostPolicy($dir);
        $env['deps']['policy'] = $p['policy'];
        $env['deps']['hostPolicyInvalid'] = $p['invalid'];
        $this->events = [];
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(11000 * self::MIB, $this->memsw($env, 1101), 'divider 8: 1000 MiB headroom, above the 500 floor');
        $this->assertSame([], $this->eventsNamed('memsw.policy_invalid'));
        // (c) invalid values are refused and logged; the shipped value applies for those keys.
        file_put_contents($dir.'/swapDivider', "many\n");
        file_put_contents($dir.'/swapEnabled', "maybe\n");
        file_put_contents($dir.'/swapFloorMiB', str_repeat('9', 80));
        $p = $this->hostPolicy($dir);
        $env['deps']['policy'] = $p['policy'];
        $env['deps']['hostPolicyInvalid'] = $p['invalid'];
        $this->events = [];
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $bad = $this->eventsNamed('memsw.policy_invalid');
        $this->assertSame(['swapEnabled', 'swapDivider', 'swapFloorMiB'], array_map(static function (array $e): string { return $e['key']; }, $bad), 'every refused key is logged');
        $this->assertSame(['host file'], array_values(array_unique(array_map(static function (array $e): string { return $e['source']; }, $bad))));
        $this->assertSame([4, true, 500], [$env['deps']['policy']['swapDivider'], $env['deps']['policy']['swapEnabled'], $env['deps']['policy']['swapFloorMiB']]);
        $this->assertSame(12000 * self::MIB, $this->memsw($env, 1101), 'shipped divider 4 again');
    }

    public function testHostFileReaderAcceptsFlagsAndRefusesLinksAndWrongOwners(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-memsw-host-');
        $euid = (int) posix_geteuid();
        file_put_contents($dir.'/swapEnabled', " FALSE\n");
        file_put_contents($dir.'/swapCeilMiB', '4096');
        file_put_contents($dir.'/real', '7');
        symlink($dir.'/real', $dir.'/swapDivider');
        $r = \pmssMemswHostPolicyRead($dir, $euid);
        $this->assertSame(['swapEnabled' => false, 'swapCeilMiB' => 4096], $r['values']);
        $this->assertSame([['key' => 'swapDivider', 'value' => 'unreadable']], $r['invalid'], 'a symlink is refused');
        $other = \pmssMemswHostPolicyRead($dir, $euid + 1);
        $this->assertSame([], $other['values'], 'files not owned by the required uid are refused');
        $this->assertSame(3, count($other['invalid']));
        $this->assertSame(['values' => [], 'invalid' => []], \pmssMemswHostPolicyRead($dir.'/missing', $euid));
    }

    public function testShippedPolicyKeysAreOverriddenOnlyByValidHostValues(): void
    {
        $shipped = ['swapDivider' => 8, 'swapCeilMiB' => 100];
        $host = ['swapFloorMiB' => 900]; // host floor above the shipped ceiling: the pair reverts and is reported
        $r = \pmssMemswPolicyResolve(array_replace($shipped, $host));
        $this->assertSame([8, 500, 12288], [$r['policy']['swapDivider'], $r['policy']['swapFloorMiB'], $r['policy']['swapCeilMiB']]);
        $this->assertSame('swapCeilMiB', $r['invalid'][0]['key']);
    }

    public function testSwapEnabledOffLiftsEveryAccountBound(): void
    {
        $env = $this->makeEnv([['testone', 1101, 4000, 5000, 100, ['swapMaxMiB' => 100]]]);
        $this->setFile($env, 1101, 'memory.memsw.limit_in_bytes', 5100 * self::MIB);
        $env['deps']['policy'] = ['swapEnabled' => false] + self::POLICY;
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(-1, $this->memsw($env, 1101), 'host switch off wins over the account value');
        $this->assertSame(false, end($this->events)['swapEnabled']);
    }

    /** @return array<int,array<string,mixed>> */
    private function eventsNamed(string $name): array
    {
        return array_values(array_filter($this->events, static function (array $e) use ($name): bool { return $e['event'] === $name; }));
    }

    public function testRunSummaryIsOneJsonLineWithTheRequiredShape(): void
    {
        $env = $this->makeEnv([['testone', 1101, 2000, 2500, 100, []]]);
        $env['deps']['emit'] = static function (array $event): void { echo json_encode($event)."\n"; };
        ob_start();
        try { $rc = \pmssMemswRunAccounts(['dryRun' => true], $env['deps']); } finally { $output = ob_get_clean(); }
        $this->assertSame(0, $rc);
        $summaries = [];
        foreach (explode("\n", trim($output)) as $line) {
            $event = json_decode($line, true);
            $this->assertTrue(is_array($event), 'every event is a JSON line');
            if ($event['event'] === 'memsw.run') $summaries[] = $event;
        }
        $this->assertSame(1, count($summaries));
        $summary = $summaries[0];
        $this->assertSame(['event', 'swapMiB', 'swapEnabled', 'accounts', 'targets'], array_keys($summary));
        $this->assertSame(16384, $summary['swapMiB']);
        $this->assertSame(['total', 'written', 'ratchet', 'repaired', 'skipped_no_slice', 'no_ram', 'errors'], array_keys($summary['accounts']));
        $this->assertSame(['1101' => 3000], $summary['targets']);
        $this->assertSame([], $this->trace, 'dry run writes nothing');
    }

    public function testEmptyTargetsEncodeAsAnObject(): void
    {
        $env = $this->makeEnv([]);
        $this->assertSame(0, \pmssMemswRunAccounts(['dryRun' => true], $env['deps']));
        $this->assertTrue(strpos(json_encode(end($this->events)), '"targets":{}') !== false);
    }

    public function testTheUserSliceLimitIsNeverWrittenByTheAccountPass(): void
    {
        $env = $this->makeEnv([['testone', 1101, 2000, 2500, 100, []]]);
        file_put_contents($env['root'].'/user.slice/memory.limit_in_bytes', (string) (8192 * self::MIB));
        file_put_contents($env['root'].'/user.slice/memory.memsw.limit_in_bytes', '-1');
        $this->assertSame(0, \pmssMemswRunAccounts([], $env['deps']));
        $this->assertSame(-1, \pmssMemswReadBytes($env['root'].'/user.slice/memory.memsw.limit_in_bytes'), 'ADR 0373 owns the aggregate level');
        $this->assertSame(8192 * self::MIB, \pmssMemswReadBytes($env['root'].'/user.slice/memory.limit_in_bytes'));
        $this->assertSame(['memsw '.(3000 * self::MIB)], $this->trace);
    }

    /**
     * Build a temp cgroup tree plus users dir; rows are [user, uid, ramMiB, limitMiB, usageMiB, extra json].
     *
     * @return array<string,mixed>
     */
    private function makeEnv(array $rows): array
    {
        $this->events = [];
        $this->trace = [];
        $base = $this->pmssMakeTempDir('pmss-memsw-');
        $this->fake = ['configured' => [], 'high' => [], 'refuse' => false];
        $this->uids = [];
        $env = ['root' => $base.'/memory', 'users' => $base.'/users', 'uids' => []];
        mkdir($env['root'].'/user.slice', 0755, true);
        mkdir($env['users'], 0755, true);
        // The aggregate slice only has to look like a swap-accounting v1 tree.
        file_put_contents($env['root'].'/user.slice/memory.memsw.limit_in_bytes', (string) (24576 * self::MIB));
        foreach ($rows as [$user, $uid, $ram, $limitMiB, $usageMiB, $extra]) {
            $env['uids'][$user] = $uid;
            $this->uids[$user] = $uid;
            mkdir($env['root'].'/user.slice/user-'.$uid.'.slice', 0755, true);
            file_put_contents($env['users'].'/'.$user.'.json', json_encode(['ramMiB' => $ram] + $extra));
            $this->setFileRaw($env['root'], $uid, 'memory.limit_in_bytes', (string) ($limitMiB * self::MIB));
            $this->setFileRaw($env['root'], $uid, 'memory.memsw.limit_in_bytes', "9223372036854771712\n");
            $this->setFileRaw($env['root'], $uid, 'memory.memsw.usage_in_bytes', (string) ($usageMiB * self::MIB));
        }
        $self = $this;
        $env['deps'] = [
            'memoryRoot' => $env['root'], 'usersDir' => $env['users'], 'swapTotalMiB' => 16384, 'policy' => self::POLICY,
            'uidResolver' => static function (string $user, int &$errors) use ($self): ?int { return $self->uids[$user] ?? null; },
            'configuredMaxBytes' => static function (string $slice) use ($self): ?int {
                return (int) ($self->fake['configured'][(int) preg_replace('/\D/', '', $slice)] ?? 0);
            },
            'configuredHighBytes' => static function (string $slice) use ($self): string {
                return (string) ($self->fake['high'][(int) preg_replace('/\D/', '', $slice)] ?? '');
            },
            // Fake kernel: the real guarded writer, behind the memory.limit <= memsw.limit invariant (EINVAL).
            'writer' => static function (string $path, int $bytes) use ($self): bool {
                $dir = dirname($path);
                $isLimit = basename($path) === 'memory.limit_in_bytes';
                $self->trace[] = ($isLimit ? 'limit ' : 'memsw ').$bytes;
                $other = \pmssMemswReadBytes($dir.($isLimit ? '/memory.memsw.limit_in_bytes' : '/memory.limit_in_bytes'));
                $big = static function (int $v): int { return \pmssMemswIsUnlimited($v) ? PHP_INT_MAX : $v; };
                $invalid = $other === null || ($isLimit ? $big($bytes) > $big($other) : $big($bytes) < $big($other));
                if (($isLimit && $self->fake['refuse']) || $invalid) { $self->trace[] = 'EINVAL'; return false; }
                return \pmssMemswWriteBytes($path, $bytes);
            },
            'emit' => static function (array $event) use ($self): void { $self->events[] = $event; },
        ];
        return $env;
    }

    private function setFileRaw(string $root, int $uid, string $file, string $value): void { file_put_contents($root.'/user.slice/user-'.$uid.'.slice/'.$file, $value); }
    private function setFile(array $env, int $uid, string $file, int $bytes): void { $this->setFileRaw($env['root'], $uid, $file, (string) $bytes); }
    private function readFile(array $env, int $uid, string $file): ?int { return \pmssMemswReadBytes($env['root'].'/user.slice/user-'.$uid.'.slice/'.$file); }

    /** Current memsw limit, -1 for any unlimited reading. */
    private function memsw(array $env, int $uid): ?int
    {
        $value = $this->readFile($env, $uid, 'memory.memsw.limit_in_bytes');
        return $value !== null && \pmssMemswIsUnlimited($value) ? -1 : $value;
    }

    private function rmTree(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
        rmdir($dir);
    }
}
