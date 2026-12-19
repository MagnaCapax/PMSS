<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/AddUserFixture.php';
require_once __DIR__.'/../fixtures/TerminateUserFlowTrait.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';
require_once dirname(__DIR__, 2).'/update/systemPrep/renderNodeAccess.php';

/** Account lifecycle hooks must respect the operator's GPU policy before group changes. */
class GpuEnabledLifecycleTest extends LibraryFixtureTestCase
{
    use AddUserFixture;
    use TerminateUserFlowTrait;
    use UpdateStep2FlowTrait;

    public function testDisabledAccountsAreSkippedEvenWhenAlreadyRenderMembers(): void
    {
        $commands = $messages = [];
        $ops = self::pmssMakeCallbacks(['intel' => true, 'group' => ['members' => ['fixtur01']],
            'users' => ['fixtur01', 'fixtur02', 'fixtur03'], 'off' => false, 'path' => '/usr/bin/gpasswd']);
        $runner = $this->pmssMakeStepRunner($commands);
        $logger = $this->pmssMakeArrayLogger($messages);
        $this->assertSame('skipped', \pmssEnsureIntelRenderGroupMember('fixtur01', $logger, $ops['intel'], $ops['group'], $runner, $ops['path'], $ops['off']));
        $this->assertSame('skipped', \pmssEnsureIntelRenderGroupMember('fixtur02', $logger, $ops['intel'], $ops['group'], $runner, $ops['path'], $ops['off']));
        $this->assertSame([], $commands);
        $enabled = static function ($user): bool { return $user === 'fixtur03'; };
        \pmssEnsureIntelRenderGroupMembers($logger, $ops['intel'], $ops['group'], $ops['users'], $runner, $ops['path'], $enabled);
        $this->assertSame([['Adding account to render group', "'/usr/bin/gpasswd' -a 'fixtur03' render"]], $commands);
        $this->assertTrue(in_array('Intel render group: 1 added, 0 already members', $messages, true));
    }

    public function testCreationUsesParsedGpuPolicyBeforeTheStoreExists(): void
    {
        // Stop at the next account observation, before any home, password or service work.
        $this->assertSame([
            ['Create system user', 'render'], ['Create system user', 'render'],
            ['Create system user'], ['Create system user'], ['Create system user', 'render'],
        ], $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('GpuCreationFixture', 'scripts/lib/user/add/systemUserCreate.php',
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function runProvisionStep($label, $command) { $GLOBALS['steps'][] = $label; return 0; }
function pmssEnsureIntelRenderGroupMember($name, $logger) { $GLOBALS['steps'][] = 'render'; }
function pmssUserAccountLookup($name) { throw new \RuntimeException('account boundary'); }
PHP).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['gpuEnabled' => true], ['gpuEnabled' => false], ['gpuEnabled' => 'false'], ['gpuEnabled' => 'true']] as $policy) {
    $GLOBALS['steps'] = [];
    [, $error] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssAddUserSystemUserCreate',
        [array_merge(['name' => 'fixtur01'], $policy), '/fixture/home']);
    if ($error !== null && !($error instanceof \RuntimeException && $error->getMessage() === 'account boundary')) throw $error;
    $rows[] = $GLOBALS['steps'];
}
PHP)));
    }

    public function testCreationConvergesRenderNodeDeniesAfterTheStoreAndBeforeServices(): void
    {
        $events = $this->observeUserConfigApply(['present' => ['/etc/nginx/users/fixtur01'], 'user' => ['gpuEnabled' => true]]);
        $names = array_map(static function (array $event): string { return $event[0] === 'step' ? $event[1] : $event[0]; }, $events);
        $store = array_search('store', $names, true);
        $deny = array_search('deny', $names, true);
        $port = array_search('Assign lighttpd port', $names, true);
        $this->assertTrue($store !== false && $store < $deny && $deny < $port, implode(' | ', $names));
        $this->assertSame(1, count(array_keys($names, 'deny', true)));
        $this->assertSame(true, $events[$store][1]['gpuEnabled'], 'the stored policy is what the deny step reads');
    }

    public function testTransferSkipsRenderForTheDisabledLocalAccount(): void
    {
        // Stop before password resolution or scratch creation; intercept even log-directory probes.
        $this->assertSame([[1, []], [1, ['fixtur01']]], $this->pmssRunInlinePhpJson(
            $this->pmssLibraryFixture('GpuTransferFixture', 'scripts/lib/userTransfer.php',
                str_replace('REPO_PATH', var_export($this->pmssRepoPath(''), true), <<<'PHP'
require_once REPO_PATH.'/scripts/lib/user/userConfigStore.php';
class UserConfigStore extends \UserConfigStore {
    public function __construct() {}
    public function get(string $name): ?array { return ['gpuEnabled' => $GLOBALS['enabled']]; }
}
class RuntimeException extends \RuntimeException {}
function posix_geteuid() { return 0; }
function is_dir($path) { return true; }
function putenv($entry) { return true; }
function logMessage($message) {}
function pmssUserTransferParseCli($argv) { return ['localUser' => 'fixtur01', 'remoteUser' => 'fixtur02',
    'hostname' => 'fixture.invalid', 'dryRun' => false, 'suffixAppended' => false,
    'mainPasses' => 1, 'finalPasses' => 1, 'sleepMin' => 0, 'sleepMax' => 0, 'verifyThreshold' => 99]; }
function pmssUserTransferAssertSafeLocalHome($name) { return '/fixture/home'; }
function pmssUserTransferAssertNotRepeated($cfg, $store) {}
function pmssEnsureIntelRenderGroupMember($name, $logger) { $GLOBALS['members'][] = $name; }
function pmssUserTransferResolvePassword() { throw new RuntimeException('password boundary', 1); }
function pmssCliReturnWithStderr($message, $rc) { return $rc; }
PHP
                )).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $enabled) {
    $GLOBALS['enabled'] = $enabled;
    $GLOBALS['members'] = [];
    $rc = pmssUserTransferMain(['userTransfer.php']);
    $rows[] = [$rc, $GLOBALS['members']];
}
PHP)));
    }

    public function testTerminationAndUpdateConvergeInTheRequiredOrder(): void
    {
        // Termination converges the denies once, after the account is gone and its record is removed; an account that cannot be removed keeps both.
        $gone = $this->pmssRunTerminateFlow(['--confirm', 'fixtur01']);
        $this->assertSame(1, count(array_keys(array_column($gone['events'], 0), 'render_node_denies', true)));
        $this->assertTrue($this->pmssTerminateFlowPosition($gone, 'userdel_initial') < $this->pmssTerminateFlowPosition($gone, 'db_removed')
            && $this->pmssTerminateFlowPosition($gone, 'db_removed') < $this->pmssTerminateFlowPosition($gone, 'render_node_denies'));
        $kept = $this->pmssRunTerminateFlow(['--confirm', 'fixtur01'], 'userdel_fails');
        $this->assertSame([], array_values(array_filter(array_column($kept['events'], 0), static function (string $kind): bool { return $kind === 'db_removed' || $kind === 'render_node_denies'; })));
        // The update applies the render-node rules, then the group memberships, then the denies.
        $flow = $this->pmssRunUpdateStep2Flow();
        $order = [$this->updateStep2Position($flow, 'callable', 'Ensuring Intel render-node access'), $this->updateStep2Position($flow, 'callable', 'Ensuring Intel render-group membership'),
            $this->updateStep2Position($flow, 'callable', 'Ensuring Intel render-node denies')];
        $this->assertTrue($order[0] >= 0 && $order[0] < $order[1] && $order[1] < $order[2], json_encode($order));
        $this->assertSame(['pmssEnsureIntelRenderNodeAccess', 'pmssEnsureIntelRenderGroupMembers', 'pmssEnsureIntelRenderNodeDenies'],
            array_map(static function (int $at) use ($flow): string { return $flow['events'][$at][2]; }, $order));
    }
}
