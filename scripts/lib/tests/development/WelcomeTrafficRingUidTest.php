<?php
/** Render Welcome throttle status as separate accounts of a mini machine, each reading only its own ring at the fixed ring path. */
namespace PMSS\Tests;

require_once __DIR__.'/WelcomeViewFixture.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once dirname(__DIR__, 2).'/liveStats.php';

class WelcomeTrafficRingUidTest extends TestCase
{
    use WelcomeViewFixture;
    use MiniMachineCaseTrait;

    public function testOwnUidRendersItsThrottleAndCannotReadAnotherAccountsRing(): void
    {
        $m = $this->miniMachine();
        $m->mkdir('/var/lib/pmss/live', 0711);
        $now = time();
        $uids = ['fixtur01' => 1001, 'fixtur02' => 1002];
        foreach ($uids as $name => $uid) {
            $m->account($name, $uid);
            $fact = $name === 'fixtur01' ? ['thr' => 25, 'thr_mtime' => $now - 3600] : [];
            $sample = \pmssLiveStatsUserSample($name, $now, '/nonexistent-log-root') + $fact;
            $m->put('/var/lib/pmss/live/'.$name.'.json', \pmssLiveStatsRingEncode([], $sample), 0640);
            $m->owner('/var/lib/pmss/live/'.$name.'.json', 0, $uid);
        }
        foreach ($uids as $name => $uid) {
            $code = $this->welcomeTrafficFixtureSource().<<<'CODE'
function pmssWelcomeTrafficDefaultCapMbitRead() { return 100; }
function pmssCustomerPositiveIntegerFileRead($path) { return 999; }
function pmssCustomerHtmlAttr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
// Request and environment claims must never select another account's ring.
$_GET['user'] = 'fixtur01';
putenv('USER=fixtur01');
$state = pmssWelcomeTrafficBandwidthStateBuild('/home/fixtur01/.throttle');
echo "RESULT ", json_encode([posix_geteuid(), pmssWelcomeTrafficEffectiveHtmlBuild($state, 0),
    @file_get_contents('/var/lib/pmss/live/fixtur01.json') !== false, @file_get_contents('/var/lib/pmss/live/fixtur02.json') !== false]), "\n";
CODE;
            $result = $this->resultOf($this->phpIn($m, $code, $name));
            $this->assertSame($uid, $result[0], $name.' ran as its own uid');
            $this->assertStringContainsString($uid === 1001 ? '25 Mbps (reduced)' : 'full plan port speed', $result[1], $name.' renders its own throttle');
            $this->assertSame([$uid === 1001, $uid === 1002], [$result[2], $result[3]], $name.' can read exactly its own ring');
        }
    }
}
