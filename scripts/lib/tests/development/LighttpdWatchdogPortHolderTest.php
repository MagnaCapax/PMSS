<?php
/** Cover log-only lighttpd port-holder diagnosis with injected kernel observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../lighttpd/watchdogPortHolder.php';

final class LighttpdWatchdogPortHolderTest extends TestCase
{
    private function row(string $address = '0100007F', int $uid = 1002, int $port = 23456): string
    {
        return '0: '.$address.':'.sprintf('%04X', $port)." 00000000:0000 0A 0 0 0 {$uid} 0 123\n";
    }

    private function report(array $changes = [], bool $running = false, string $reason = 'restarting'): array
    {
        $pages = $logs = $output = $trace = [];
        $ops = $changes + [
            'portRead' => static function ($path) use (&$trace): int { $trace[] = $path; return 23456; },
            'account' => static function (): array { return ['uid' => 1001]; },
            'probe' => static function ($port) use (&$trace): bool { $trace[] = $port; return false; },
            'read' => function ($family) use (&$trace): string { $trace[] = $family; return $this->row(); },
            'page' => static function ($user, $key, $root) use (&$pages): void { $pages[] = [$user, $key, $root]; },
            'log' => static function ($user, $line) use (&$logs): void { $logs[] = [$user, $line]; },
            'output' => static function ($line) use (&$output): void { $output[] = $line; },
        ];
        \pmssLighttpdWatchdogUnhealthyReport('fixtur01', '/fixture/ports', $running, $reason, '/fixture/web', $ops);
        return [$pages, $logs, $output, $trace];
    }

    public function testForeignIpv4HoldersProduceOneDetailedLineAndABarePageKey(): void
    {
        foreach (['0100007F', '00000000'] as $address) {
            foreach ([0, 1002] as $uid) {
                $result = $this->report(['read' => function () use ($address, $uid) { return $this->row($address, $uid); }]);
                $line = 'lighttpd watchdog: foreign_port_holder port=23456 uid='.$uid;
                $this->assertSame([[['fixtur01', 'foreign_port_holder', '/fixture/web']], [['fixtur01', $line]],
                    [$line], ['/fixture/ports/lighttpd-fixtur01', 23456]], $result);
            }
        }
    }

    public function testDerivedTcp6HoldersRequireFailedProbeAndNoIpv4Holder(): void
    {
        // Derived proc encodings pending capture on a dual-stack testing VM.
        foreach (['00000000000000000000000000000000', '0000000000000000FFFF000000000000',
            '0000000000000000FFFF00000100007F'] as $address) {
            $ops = ['read' => function ($family) use ($address) { return $family === 'tcp' ? '' : $this->row($address); }];
            $this->assertSame(['lighttpd watchdog: foreign_port_holder port=23456 uid=1002'], $this->report($ops)[2]);
            $this->assertSame([], $this->report(self::pmssMakeCallbacks(['probe' => true]) + $ops)[2]);
        }
        $ops = ['read' => function ($family) {
            if ($family === 'tcp6') throw new \RuntimeException('Own IPv4 holder must stop tcp6 lookup');
            return $this->row('0100007F', 1001);
        }];
        $this->assertSame([], $this->report($ops)[2]);
    }

    public function testFreeOwnUnreadableAndUnsupportedTablesRetainExistingDiagnosis(): void
    {
        foreach ([null, false, '', $this->row('0100007F', 1001),
            $this->row('00000000000000000000000001000000'), $this->row('0100000A')] as $table) {
            $result = $this->report(self::pmssMakeCallbacks(['read' => $table]), false, 'php');
            $this->assertSame([['fixtur01', 'php', '/fixture/web']], $result[0]);
            $this->assertSame([['fixtur01', 'lighttpd watchdog: php']], $result[1]);
            $this->assertSame([], $result[2]);
        }
        $this->assertSame(['/fixture/ports/lighttpd-fixtur01', 23456],
            $this->report(self::pmssMakeCallbacks(['read' => null]))[3]);
    }

    public function testRunningAndHigherPriorityReasonsNeverProbe(): void
    {
        foreach (['config', 'quota', 'quota_descriptors', 'inode', 'suspended'] as $reason) {
            $result = $this->report([], false, $reason);
            $this->assertSame([], $result[3]);
            $this->assertSame([['fixtur01', 'lighttpd watchdog: '.$reason]], $result[1]);
        }
        $this->assertSame([], $this->report([], true)[3]);
    }

    public function testReservationAndAccountGuardsPrecedeTheProbe(): void
    {
        foreach ([null, false, '23456', 0, 80, 1023, 65536] as $port)
            $this->assertSame([], $this->report(self::pmssMakeCallbacks(['portRead' => $port]))[3]);
        foreach ([false, [], ['uid' => 0], ['uid' => '1001']] as $account)
            $this->assertSame(['/fixture/ports/lighttpd-fixtur01'],
                $this->report(self::pmssMakeCallbacks(['account' => $account]))[3]);
        // Legacy reservations outside 2000-38000 still reach the injected kernel probe.
        foreach ([1024, 1999, 45678, 65535] as $port) {
            $result = $this->report(self::pmssMakeCallbacks(['portRead' => $port,
                'read' => $this->row('0100007F', 1002, $port)]));
            $this->assertSame([$port], $result[3]);
            $this->assertSame(['lighttpd watchdog: foreign_port_holder port='.$port.' uid=1002'], $result[2]);
        }
    }

    public function testSingleAccountCronHasRegistryPathAndPassesOriginalLadderResult(): void
    {
        $source = $this->pmssReadRepoFile('scripts/cron/checkLighttpdInstances.php');
        $start = strpos($source, '$nginxRecoveryActions = array();');
        $setup = substr($source, $start, strpos($source, "if (\$argUserRaw === '') {", $start) - $start);
        $start = strpos($source, '    if ($socketError || !$lighttpdRunningBeforeRestart || $nginxRecoveryRequired) {');
        $block = substr($source, $start, strpos($source, '    $restartRequired =', $start) - $start);
        $script = <<<'PHP'
namespace PortHolderCronFixture;
function pmssResolvePathFromEnv($key, $default) { return '/fixture/ports'; }
function pmssLighttpdWatchdogDetectReason(...$args) { return 'config'; }
function pmssLighttpdWatchdogUnhealthyReport(...$args) { $GLOBALS['report'] = $args; }
$argUserRaw = $thisUser = 'fixtur01';
$homeDir = '/fixture/fixtur01'; $configPath = $homeDir.'/.lighttpd.conf';
$socketError = true; $lighttpdRunningBeforeRestart = $nginxRecoveryRequired = false;
$watchdogWebRoot = '/fixture/web';
PHP;
        $this->assertSame(['fixtur01', '/fixture/ports', false, 'config', '/fixture/web'],
            $this->pmssRunInlinePhpJson($script.$setup.$block.'echo json_encode($GLOBALS["report"]);'));
    }
}
