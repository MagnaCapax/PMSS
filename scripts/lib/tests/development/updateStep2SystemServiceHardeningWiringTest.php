<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

class UpdateStep2SystemServiceHardeningWiringTest extends TestCase
{
    use UpdateStep2FlowTrait;
    public function testUpdateStep2WiresSystemdHardeningHelpers(): void
    {
        $flow = $this->pmssRunUpdateStep2Flow(['apps' => ['/scripts/lib/update/apps/fixtureInstall.php']]);
        $labels = ['Applying system service disable/mask policy (pre-app)', 'Ensuring systemd service guard boot unit',
            'Hardening legacy Apache systemd unit (post-purge)', 'Loading app installer fixtureInstall.php',
            'Applying system service disable/mask policy (post-app)'];
        $events = array_values(array_filter($flow['events'], static function (array $event) use ($labels): bool {
            return in_array($event[1] ?? null, $labels, true);
        }));
        $this->assertSame($labels, array_column($events, 1));
        $this->assertSame(['pmssStopDisableMaskSeedboxSystemServices', 'pmssEnsureSystemdServicesGuardBootUnit',
            'pmssStopDisableMaskSystemdUnit', null, 'pmssStopDisableMaskSeedboxSystemServices'],
            array_map(static function (array $event) { return $event[2] ?? null; }, $events));
    }
}
