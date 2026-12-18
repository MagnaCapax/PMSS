<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once __DIR__.'/../../user/qbittorrentThrottleWatchdog.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/qbittorrentStart.php';

/** Exercise the real customer reader under account permissions, without a reader stub. */
final class QbittorrentThrottleUnreadableTest extends TestCase
{
    use MiniMachineCaseTrait;

    public function testUnreadablePolicySurvivesCustomerStartAndTheNextWatchdogCycle(): void
    {
        // Root's policy is in the user config store; the copy in the home is root's file that the account cannot open. An unreadable
        // policy never means "remove the cap": the start goes ahead and the applied cap stays. Root's next watchdog cycle reads the
        // policy from the store and keeps the cap without stopping the client.
        $config = "[Meta]\nMigrationVersion=8\n[BitTorrent]\nSession\\GlobalUPSpeedLimit=500\n";
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        $m->put('/home/fixtur01/.config/qBittorrent/qBittorrent.conf', $config, 0600);
        $m->put('/home/fixtur01/.config/pmss/torrentClients/qbittorrent.throttleApplied', "500\n", 0600);
        $m->put('/home/fixtur01/.torrentThrottle', "500\n", 0000);
        $m->put('/etc/seedbox/config/users/fixtur01.json', "{\"uploadThrottleKib\": 500}\n", 0600);
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $m->owner('/home/fixtur01/.torrentThrottle', 0, 0);
        $run = $this->phpIn($m, <<<'CODE'
require_once "/etc/skel/www/qbittorrentStart.php";
$home = "/home/fixtur01"; $launches = 0;
$read = @file_get_contents($home."/.torrentThrottle");
$cap = pmssQbittorrentFrontendThrottleRead($home);
$ok = pmssQbittorrentFrontendStart($home, static function () use (&$launches): bool { $launches++; return true; }, [
    "build" => "5.2.4", "accountPids" => static function (): array { return []; },
    "restore" => static function (): bool { return true; }, "check" => static function (): bool { return true; },
]);
echo "RESULT ", json_encode([lstat($home."/.torrentThrottle") !== false, $read, $cap, $ok, $launches]), "\n";
CODE
            , 'fixtur01');
        $this->assertSame([true, false, null, true, 1], $this->resultOf($run), 'the policy is visible but unreadable to the account, and the start goes ahead once');
        $this->assertSame($config, $m->read('/home/fixtur01/.config/qBittorrent/qBittorrent.conf'), 'the start changed the settings file');
        $this->assertSame("500\n", $m->read('/home/fixtur01/.config/pmss/torrentClients/qbittorrent.throttleApplied'), 'the start changed the applied record');
        $cycle = $this->phpIn($m, <<<'CODE'
require_once "/scripts/lib/user/qbittorrentThrottleWatchdog.php"; require_once "/etc/skel/www/qbittorrentStart.php";
$ok = pmssQbittorrentThrottleWatchdog("fixtur01", "/home/fixtur01", true, [
    "account" => static function ($user, $home, $cap, $apply): ?bool {
        if ($cap !== 500 || $apply) throw new RuntimeException("unexpected throttle removal or stopped write: cap=".var_export($cap, true)." apply=".var_export($apply, true));
        return pmssQbittorrentThrottleAccount($home, $cap, false, ["build" => "5.2.4"]);
    },
    "stop" => static function (): void { throw new RuntimeException("the unreadable customer policy caused a restart"); },
]);
echo "RESULT ", json_encode([$ok]), "\n";
CODE
        );
        $this->assertSame([true], $this->resultOf($cycle), 'the watchdog cycle');
        $this->assertSame($config, $m->read('/home/fixtur01/.config/qBittorrent/qBittorrent.conf'), 'the watchdog changed the settings file');
        $this->assertSame("500\n", $m->read('/home/fixtur01/.config/pmss/torrentClients/qbittorrent.throttleApplied'), 'the watchdog changed the applied record');
    }

    public function testAbsentOrNonpositiveCustomerPolicyNeverRemovesAnAppliedCap(): void
    {
        $home = $this->pmssMakeTrackedHomeRoot('pmss-qbt-customer-cap-removal-').'/alice';
        $config = "[BitTorrent]\nSession\\GlobalUPSpeedLimit=500\n";
        $path = $this->pmssWriteFile($home.'/.config/qBittorrent/qBittorrent.conf', $config);
        $state = $this->pmssWriteFile($home.'/.config/pmss/torrentClients/qbittorrent.throttleApplied', "500\n");
        $unreachable = static function (): void { throw new \RuntimeException('Customer removal reached stopped configuration work'); };
        $this->assertTrue(\pmssQbittorrentFrontendThrottleStart($home, ['accountPids' => $unreachable, 'write' => $unreachable]));
        foreach ([null, 0, -1] as $cap) foreach ([false, true] as $apply) {
            $this->assertFalse(\pmssQbittorrentFrontendThrottleAccount($home, $cap, $apply,
                ['accountPids' => $unreachable, 'restore' => $unreachable, 'write' => $unreachable]));
        }
        $this->assertSame($config, file_get_contents($path));
        $this->assertSame("500\n", file_get_contents($state));
    }
}
