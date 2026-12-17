<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

/**
 * Characterize the abnormal-exit nginx refresh guard in update-step2.
 */
class UpdateStep2WebRefreshGuardTest extends TestCase
{
    use UpdateStep2FlowTrait;

    public function testUpdateStep2RegistersShutdownGuardForWebRefresh(): void
    {
        // The guard is registered before any work, so a stop at any later step is rescued.
        $done = $this->pmssRunUpdateStep2Flow();
        $this->assertSame('guard', $done['events'][0][0], 'the rescue guard is the first thing phase two sets up');
        $this->assertSame(1, count(array_keys(array_column($done['events'], 0), 'guard', true)));
        // A finished run tells the guard it has nothing to rescue; the refresh it needed is done.
        $this->assertSame([true, false, null], [$done['completed'], $done['pending'], $done['stopped']]);
        // A refresh that failed leaves the refresh pending for the guard, and the web stack set-up marks it pending before anything can stop.
        $failed = $this->pmssRunUpdateStep2Flow(['refreshRc' => 1]);
        $this->assertSame([true, true], [$failed['completed'], $failed['pending']]);
        // A stop after the web stack is configured and before the refresh leaves the guard with completed=false and the refresh pending.
        $stopped = $this->pmssRunUpdateStep2Flow(['stopAt' => 'Updating all user environments']);
        $this->assertSame([null, true, 'Updating all user environments'], [$stopped['completed'], $stopped['pending'], $stopped['stopped']]);
        $this->assertSame(-1, $this->updateStep2Position($stopped, 'step', 'Post-update nginx configuration refresh'));
        // The root cron restore keeps its own hook beside it, and both are in place before the first step runs.
        $kinds = array_column($done['events'], 0);
        $this->assertTrue(array_search('shutdown-hook', $kinds, true) !== false && array_search('shutdown-hook', $kinds, true) < array_search('step', $kinds, true));
    }

    public function testWebStackRegeneratesAllNginxConfigsFromStagedTemplate(): void
    {
        // The configs are regenerated inside the web stack step, before the user loop and the final refresh.
        $flow = $this->pmssRunUpdateStep2Flow();
        $regenerate = $this->updateStep2Position($flow, 'step', 'Regenerating nginx configs from staged templates');
        $users = $this->updateStep2Position($flow, 'callable', 'Updating all user environments');
        $refresh = $this->updateStep2Position($flow, 'step', 'Post-update nginx configuration refresh');
        $this->assertTrue($regenerate > $this->updateStep2Position($flow, 'callable', 'Configuring web stack') && $regenerate < $users && $users < $refresh, json_encode(array_column($flow['events'], 1)));
        $this->assertSame('/scripts/util/createNginxConfig.php', $flow['events'][$regenerate][2]);
        // A failed regeneration stops the web stack step and so phase two.
        $failed = $this->pmssRunUpdateStep2Flow(['regenRc' => 1]);
        $this->assertSame(-1, $this->updateStep2Position($failed, 'callable', 'Updating all user environments'));
        $this->assertSame([null, true, 'nginx_config_regeneration_failed'], [$failed['completed'], $failed['pending'], $failed['stopped']]);
    }

    public function testAccountRecoveryRunsAfterUserLoopBeforeRemainingPhase2Work(): void
    {
        // Retry every managed account, including resume skips, through the existing watchdogs while root cron is still deliberately disabled.
        $flow = $this->pmssRunUpdateStep2Flow();
        $order = [$this->updateStep2Position($flow, 'callable', 'Updating all user environments'), $this->updateStep2Position($flow, 'summary'),
            $this->updateStep2Position($flow, 'step', 'Recovering lighttpd instances after user maintenance'),
            $this->updateStep2Position($flow, 'step', 'Recovering qBittorrent instances after user maintenance'),
            $this->updateStep2Position($flow, 'step', 'Post-update nginx configuration refresh'),
            $this->updateStep2Position($flow, 'step', 'Refreshing system permissions'),
            $this->updateStep2Position($flow, 'step', 'Refreshing root cron configuration')];
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, json_encode($order));
        $this->assertSame(0, count(array_filter($order, static function (int $position): bool { return $position < 0; })), json_encode($order));
    }
}
