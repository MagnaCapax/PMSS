<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/user/cgroupPolicyRefresh.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

class cgroupPolicyRefreshTest extends LibraryFixtureTestCase
{
    use UpdateStep2FlowTrait;

    public function testHasExplicitIoPolicyRequiresLatencyOrCostKnobs(): void
    {
        $this->assertFalse(\pmssCgroupRefreshHasExplicitIoPolicy(['ramMiB' => 512]));
        $this->assertTrue(\pmssCgroupRefreshHasExplicitIoPolicy(['ioLatencyMs' => 50]));
        $this->assertTrue(\pmssCgroupRefreshHasExplicitIoPolicy(['ioCostQos' => 'enable=1 ctrl=user']));
        $this->assertTrue(\pmssCgroupRefreshHasExplicitIoPolicy(['ioCostModel' => 'ctrl=user model=linear']));
    }

    public function testHasExplicitIoPolicyMatchesIopsMaxKnobs(): void
    {
        $this->assertTrue(\pmssCgroupRefreshHasExplicitIoPolicy(['IOReadIOPS' => '/home:200']));
        $this->assertTrue(\pmssCgroupRefreshHasExplicitIoPolicy(['IOWriteIOPS' => '/home:100']));
        $this->assertFalse(\pmssCgroupRefreshHasExplicitIoPolicy(['IOReadIOPS' => '']));
        $this->assertFalse(\pmssCgroupRefreshHasExplicitIoPolicy(['IOWriteIOPS' => '']));
    }

    public function testBuildCommandCarriesIoCostAndLatencyFlags(): void
    {
        $command = \pmssUserConfigCliBuildStoredCgroupApplyCommand('fixtur01', [
            'ramMiB' => 1024,
            'CPUWeight' => 200,
            'ioLatencyMs' => 50,
            'ioCostQos' => 'enable=1 ctrl=user',
            'ioCostModel' => 'ctrl=user model=linear',
        ]);

        $this->assertTrue(is_string($command));
        $this->assertStringContainsAllStrings([
            "'/scripts/util/userConfigCgroup.php' 'fixtur01' '--apply' '--memory-high=1024'",
            "'--cpu-weight=200'",
            "'--io-latency-ms=50'",
            "'--io-cost-qos=enable=1 ctrl=user'",
            "'--io-cost-model=ctrl=user model=linear'",
        ], $command);
    }

    public function testBuildCommandReturnsNullWithoutMemoryBaseline(): void
    {
        $this->assertSame(null, \pmssUserConfigCliBuildStoredCgroupApplyCommand('fixtur01', ['ioLatencyMs' => 50]));
    }

    public function testRefreshRestoresBfqOnceAfterAllPolicyAttempts(): void
    {
        $payload = ['ramMiB' => 1024, 'ioLatencyMs' => 50];
        $writer = '/scripts/cron/cgroupBfqWeightApply.php';
        foreach ([
            [['fixtur01' => $payload, 'fixtur02' => $payload], []],
            [['fixtur01' => $payload, 'fixtur02' => $payload], ['fixtur01' => 3]],
            [['fixtur01' => ['ioLatencyMs' => 50], 'fixtur02' => $payload], []],
            [['fixtur01' => ['ramMiB' => 1024]], []],
            [[], []],
            [['fixtur01' => $payload], [$writer => 2]],
        ] as $case) {
            list($payloads, $failures) = $case;
            $expected = [];
            foreach ($payloads as $user => $stored) {
                if (\pmssCgroupRefreshHasExplicitIoPolicy($stored)
                    && ($command = \pmssUserConfigCliBuildStoredCgroupApplyCommand($user, $stored)) !== null) {
                    $expected[] = $command;
                }
            }
            $expected[] = $writer;
            // Keep account discovery, cache publication, and commands inside the fixture.
            $this->assertSame([0, $expected], $this->pmssRunInlinePhpJson(
                $this->pmssLibraryFixture('PmssCgroupRefreshFixture', 'scripts/lib/user/cgroupPolicyRefresh.php', <<<'PHP'
class UserConfigStore {
    public function get($user) { return $GLOBALS['payloads'][$user]; }
    public function applyFallbacks($user, $payload) { return $payload; }
}
function pmssListManagedUsers($path) { return array_keys($GLOBALS['payloads']); }
function pmssCgroupPolicyLoad() { return []; }
function pmssIoCeilingRefresh($policy) { return true; }
function pmssUserLog($user, $message) {}
function logmsg($message) {}
function runStep($description, $command) {
    $GLOBALS['commands'][] = $command;
    foreach ($GLOBALS['failures'] as $needle => $rc) {
        if (strpos($command, $needle) !== false) return $rc;
    }
    return 0;
}
PHP
                .'$GLOBALS["payloads"] = '.var_export($payloads, true).';'
                .'$GLOBALS["failures"] = '.var_export($failures, true).'; $GLOBALS["commands"] = [];')
                .'$rc = pmssCgroupPolicyRefreshRun(); echo json_encode([$rc, $GLOBALS["commands"]]);'));
        }
    }

    public function testUpdaterRestoresBfqAfterUserBatchBeforeSummaryHandling(): void
    {
        // User maintenance can overwrite the direct BFQ weights: they are restored right after the user batch, again before the root cron
        // returns, and the summary of the batch is handled only after the first restore.
        $flow = $this->pmssRunUpdateStep2Flow();
        $order = [$this->updateStep2Position($flow, 'callable', 'Updating all user environments'),
            $this->updateStep2Position($flow, 'step', 'Restoring direct BFQ weights after user maintenance'), $this->updateStep2Position($flow, 'summary'),
            $this->updateStep2Position($flow, 'step', 'Refreshing FTP configuration'), $this->updateStep2Position($flow, 'callable', 'Ensuring weekly TRIM timer'),
            $this->updateStep2Position($flow, 'step', 'Restoring direct BFQ weights before root cron restore'),
            $this->updateStep2Position($flow, 'step', 'Refreshing root cron configuration')];
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, json_encode($order));
        $this->assertTrue(min($order) >= 0, json_encode($order));
        foreach ([1, 5] as $at) $this->assertSame('/scripts/cron/cgroupBfqWeightApply.php', $flow['events'][$order[$at]][2]);
    }

    public function testRootCronSchedulesCgroupPolicyRefresh(): void
    {
        $this->pmssAssertRepoFileContainsString(
            'etc/seedbox/config/root.cron',
            '/scripts/cron/cgroupPolicyRefresh.php',
            'root.cron should schedule cgroupPolicyRefresh.php'
        );
        $this->pmssAssertRepoFileSubstringCount(
            'etc/seedbox/config/root.cron',
            '/scripts/cron/cgroupPolicyRefresh.php',
            2,
            'Expected cgroupPolicyRefresh.php to run at reboot and periodically'
        );
    }
}
