<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../common/updateBootstrapShim.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapMainTrait.php';

/**
 * Unpinned update targets must not silently move a host to an older snapshot.
 * Emergency rollback remains available by naming a pinned target explicitly.
 */
class UpdateBackwardsVersionGuardTest extends TestCase
{
    use UpdateBootstrapMainTrait;

    public function testUnpinnedBackwardsMoveIsRefused(): void
    {
        $decision = \pmssVersionMoveDecision('git/main@2026-07-19 12:34', 'release:2026-01-21', false);

        $this->assertFalse($decision['allowed'], 'unpinned backwards move should be refused');
        $this->assertSame('backward', $decision['ordering']);
    }

    public function testFallbackInstalledMarkerAllowsUnpinnedBackwardOrderedFetch(): void
    {
        $metadata = $this->pmssWriteTempFile('version-meta', json_encode([
            'recorded_spec' => 'git/main',
        ]));
        $installedVersion = 'git/main@2026-09-10 03:04';
        $installedVersion = \pmssInstalledVersionForOrdering($installedVersion, $metadata);

        $decision = \pmssVersionMoveDecision(
            $installedVersion,
            'git/main@2026-09-09 06:33',
            false
        );

        $this->assertTrue($decision['allowed'], 'fallback marker date should not brick the unpinned update path');
        $this->assertSame('indeterminate', $decision['ordering']);
    }

    public function testRealContentDateInstalledMarkerStillRefusesBackwardFetch(): void
    {
        $metadata = $this->pmssWriteTempFile('version-meta', json_encode([
            'fetched_version' => 'git/main@2026-09-10 03:04',
            'recorded_spec' => 'git/main',
        ]));
        $installedVersion = 'git/main@2026-09-10 03:04';
        $installedVersion = \pmssInstalledVersionForOrdering($installedVersion, $metadata);

        $decision = \pmssVersionMoveDecision(
            $installedVersion,
            'git/main@2026-09-09 06:33',
            false
        );

        $this->assertFalse($decision['allowed'], 'real content-date marker must still refuse a genuine backward move');
        $this->assertSame('backward', $decision['ordering']);
    }

    public function testPinnedBackwardsMoveIsAllowed(): void
    {
        $decision = \pmssVersionMoveDecision('git/main@2026-07-19 12:34', 'release:2026-01-21', true);

        $this->assertTrue($decision['allowed'], 'explicit pinned rollback should remain available');
        $this->assertSame('backward', $decision['ordering']);
    }

    public function testForwardsMoveIsAllowed(): void
    {
        $decision = \pmssVersionMoveDecision('release:2026-01-21', 'git/main@2026-07-19 12:34', false);

        $this->assertTrue($decision['allowed'], 'forwards move should proceed');
        $this->assertSame('forward', $decision['ordering']);
    }

    public function testIndeterminateOrderingProceeds(): void
    {
        $decision = \pmssVersionMoveDecision('git/main@not-a-date', 'release:not-a-date', false);

        $this->assertTrue($decision['allowed'], 'unparseable ordering should fail open');
        $this->assertSame('indeterminate', $decision['ordering']);
    }

    public function testSameDayOrderingDoesNotRefuse(): void
    {
        $decision = \pmssVersionMoveDecision('git/main@2026-07-19 12:34', 'git/main@2026-07-19 10:00', false);

        $this->assertTrue($decision['allowed'], 'same-day movement is not a proven backwards move');
        $this->assertSame('same', $decision['ordering']);
    }

    public function testVersionFactSnapshotLocksAcceptedLabelShapes(): void
    {
        $labels = [
            ' git/main@2026-07-19T12:34 ',
            'release:2026-01-21',
            'git/main:2025-12-31 09:00',
            '2024-02-29 23:59',
            'release:2026-02-31@2026-03-01 08:00',
            '',
        ];
        // spec, the timestamp recorded after '@', and the date that orders it (empty when there is none or it is not a real day)
        $expected = [
            ['git/main', '2026-07-19 12:34', '2026-07-19'],
            ['release:2026-01-21', '', '2026-01-21'],
            ['git/main:2025-12-31 09:00', '', '2025-12-31'],
            ['2024-02-29 23:59', '', '2024-02-29'],
            ['release:2026-02-31', '2026-03-01 08:00', ''],
            ['', '', ''],
        ];

        $this->assertSame($expected, array_map(static function (string $label): array {
            $facts = \pmssVersionFacts($label);
            return [$facts['spec'], $facts['recorded_timestamp'], $facts['order_date']];
        }, $labels));
    }

    /** An unpinned update to an older snapshot stops after the fetch: nothing is staged, recorded or run. */
    public function testGuardRunsAfterFetchAndBeforeStaging(): void
    {
        $installed = 'git/main@2026-07-19 12:34';
        $ran = function (array $events): array {
            return array_values(array_filter($events, static function (string $event): bool { return in_array($event, ['fetch', 'stage', 'record', 'step2'], true); }));
        };

        $older = $this->pmssRunBootstrapMain(['git/main'], ['installed' => $installed, 'fetched' => 'git/main@2026-07-18 09:00']);
        $this->assertTrue($older['rc'] !== 0, $older['output']);
        $this->assertSame(['fetch'], $ran($older['events']), 'the older snapshot is fetched, then refused before staging');

        $newer = $this->pmssRunBootstrapMain(['git/main'], ['installed' => $installed, 'fetched' => 'git/main@2026-07-20 09:00']);
        $this->assertSame([0, ['fetch', 'stage', 'record', 'step2']], [$newer['rc'], $ran($newer['events'])], $newer['output']);

        // Naming the older target is the rollback path.
        $pinned = $this->pmssRunBootstrapMain(['git/main:2026-07-18'], ['installed' => $installed, 'fetched' => 'git/main@2026-07-18 09:00']);
        $this->assertSame([0, ['fetch', 'stage', 'record', 'step2']], [$pinned['rc'], $ran($pinned['events'])], $pinned['output']);
    }

    public function testRecordedMarkerUsesContentDateNotInstallTime(): void
    {
        // Fetched HEAD content dated 2026-09-06 15:06; install wall-clock 2026-09-07 09:08.
        // The marker MUST carry the CONTENT date, so a follow-up fetch of the same HEAD
        // orders as "same", not a phantom backwards move (a back-to-back
        // update.php git/main then --dist-upgrade on one host tripped the guard).
        $line = \pmssRecordedVersionLine('git/main', 'git/main@2026-09-06 15:06');
        $this->assertSame('git/main@2026-09-06 15:06', $line, 'marker must carry the content commit date');

        $decision = \pmssVersionMoveDecision($line, 'git/main@2026-09-06 15:06', false);
        $this->assertTrue($decision['allowed'], 're-fetching the same HEAD must not be a backwards move');
        $this->assertSame('same', $decision['ordering']);
    }

    public function testRecordedMarkerKeepsDatelessLabelsIndeterminate(): void
    {
        foreach (['git/main', '', 'git/main@not-a-date', 'release', 'release:stable'] as $fetched) {
            $spec = strpos($fetched, 'release') === 0 ? $fetched : 'git/main';
            $line = \pmssRecordedVersionLine($spec, $fetched);
            $this->assertSame($spec, $line);

            $decision = \pmssVersionMoveDecision($line, 'git/main@2026-09-09 06:33', false);
            $this->assertTrue($decision['allowed'], 'dateless marker should keep the next guard fail-open');
            $this->assertSame('indeterminate', $decision['ordering']);
        }
    }

    public function testRecordedMarkerUsesOrderableFetchedSpecDate(): void
    {
        $this->assertSame(
            'release@2026-01-21 00:00',
            \pmssRecordedVersionLine('release', 'release:2026-01-21')
        );

        $this->assertSame(
            'git/main:2026-01-21@2026-01-21 00:00',
            \pmssRecordedVersionLine('git/main:2026-01-21', 'git/main:2026-01-21')
        );
    }
}
