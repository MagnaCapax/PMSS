<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

/** Keep cron setup's systemd reload ahead of the final direct BFQ restore. */
class cgroupBfqUpdateFinalRestoreTest extends TestCase
{
    use UpdateStep2FlowTrait;
    /** The final BFQ restore runs after the root cron refresh, whose reload can overwrite it, and before the update is marked complete. */
    public function testFinalRestoreFollowsRootCronSetupBeforeCompletion(): void
    {
        $flow = $this->pmssRunUpdateStep2Flow();
        $labels = ['Ensuring cron service is active before root cron restore', 'Ensuring weekly TRIM timer',
            'Restoring direct BFQ weights before root cron restore', 'Refreshing root cron configuration',
            'Restoring direct BFQ weights after root cron restore', '/var/run/pmss/updated', '/etc/seedbox/config/version'];
        $events = array_values(array_filter($flow['events'], static function (array $event) use ($labels): bool {
            return in_array($event[1] ?? null, $labels, true);
        }));
        $this->assertSame($labels, array_column($events, 1));
        $this->assertSame([false, true], [$events[3][3], $events[4][3]], 'Cron is restored before the final direct-weight write');
        $this->assertSame(true, $flow['completed']);
    }
}
