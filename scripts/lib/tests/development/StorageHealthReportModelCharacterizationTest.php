<?php
/** Characterize storage report selection and shared finding status without host probes.
 * Covers scripts/lib/storageHealth/reportModel.php, deviceProbe.php and raidParse.php.
 */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth.php';
require_once dirname(__DIR__, 2).'/storageHealth/reportModel.php';

final class StorageHealthReportModelCharacterizationTest extends TestCase
{
    public function testRecordModelLoadsWithoutAcquisitionAndPreservesOrderedStatusFields(): void
    {
        $base = ['timestamp' => 'fixture', 'kind' => 'smart', 'device' => '/fixture/device',
            'kname' => '', 'model' => '', 'serial' => '', 'rota' => 1, 'size' => ''];
        $this->assertSame([[
            $base + ['flags' => [], 'severity' => 'ok', 'ok' => true],
            $base + ['flags' => ['standby'], 'severity' => 'ok', 'ok' => true],
            $base + ['flags' => ['health_not_ok'], 'severity' => 'fail', 'ok' => false],
            $base + ['flags' => ['new_finding'], 'severity' => 'warn', 'ok' => false],
            $base + ['flags' => ['degraded', 'standby'], 'severity' => 'fail', 'ok' => false],
        ], false, false], json_decode($this->pmssRunRepoInlinePhpRequire('scripts/lib/storageHealth/reportModel.php', \pmssTestingJsonReportSource(<<<'PHP'
foreach ([[], ['standby', 'standby'], ['health_not_ok'], ['new_finding'], ['degraded', 'standby']] as $flags) {
    $rows[] = pmssStorageHealthEntryFinalize(
        pmssStorageHealthDeviceEntryBuild('smart', ['path' => '/fixture/device'], 'fixture', 1), $flags);
}
PHP, '[$rows, function_exists(\'pmssCommandCapture\'), function_exists(\'pmssStorageHealthSnapshotSmart\')]')
        ), true));
    }

    public function testMetadataClassificationLeavesTheInputUntouched(): void
    {
        foreach ([
            [[], ['path']],
            [['path' => null], ['path']],
            [['path' => '/fixture/device', 'model' => null, 'rota' => false], []],
            [['path' => [], 'kname' => [], 'model' => new \stdClass()], ['path', 'kname', 'model']],
            [['path' => 0, 'serial' => [], 'size' => [], 'extra' => new \stdClass()], ['serial', 'size']],
        ] as [$disk, $invalid]) {
            $original = $disk;
            $this->assertSame($invalid, \pmssStorageHealthDiskInvalidFields($disk));
            $this->assertSame($original, $disk);
        }
    }

    public function testGroupingFiltersAndTimestampKeepTheirIndependentScopes(): void
    {
        $entries = [
            ['kind' => 'raid', 'array' => 'md0', 'timestamp' => '2025-01-02', 'severity' => 'warn'],
            ['kind' => 'nvme', 'device' => '/dev/nvme0n1', 'timestamp' => '2025-01-03', 'severity' => 'fail'],
            ['kind' => 'fs', 'device' => '/home', 'timestamp' => '2025-02-01', 'severity' => 'warn'],
            ['kind' => 'smart', 'device' => '/dev/sda', 'timestamp' => '2025-01-04', 'severity' => 'ok'],
            ['kind' => 'future', 'timestamp' => '2025-01-05'],
        ];
        foreach ([null, 'nvme0n1', '/dev/nvme0n1', 'missing', ''] as $filter) {
            foreach ([false, true] as $onlyProblems) {
                $disks = $filter === 'missing' ? [] : [$entries[1]];
                if (($filter === null || $filter === '') && !$onlyProblems) $disks[] = $entries[3];
                $this->assertSame(['groups' => ['smart' => $disks, 'raid' => [$entries[0]], 'fs' => [$entries[2]]],
                    'timestamp' => '2025-01-05'], \pmssStorageHealthReportModelBuild($entries, $filter, $onlyProblems));
            }
        }
        $this->assertSame(['groups' => ['smart' => [], 'raid' => [], 'fs' => [$entries[2]]], 'timestamp' => ''],
            \pmssStorageHealthReportModelBuild([$entries[2]], null, false));
        $this->assertSame(['groups' => ['smart' => [], 'raid' => [], 'fs' => []], 'timestamp' => ''],
            \pmssStorageHealthReportModelBuild([], null, true));
    }

    public function testFilterRetainsUnfilteredKeysAndLegacyWhitespaceRules(): void
    {
        $entries = [4 => ['kname' => 'sda', 'severity' => 'ok'], 9 => ['device' => '/dev/sdb']];
        $this->assertSame($entries, \pmssStorageHealthReportFilter($entries, null, false));
        $this->assertSame([$entries[9]], \pmssStorageHealthReportFilter($entries, null, true));
        $this->assertSame([$entries[4]], \pmssStorageHealthReportFilter($entries, " \t/dev/sda", false));
        $this->assertSame([], \pmssStorageHealthReportFilter($entries, '/dev/sda ', false));
        $this->assertSame([], \pmssStorageHealthReportFilter($entries, ' ', false));
    }

    public function testDeviceStatusDeduplicatesWhileRaidRetainsActivityMultiplicity(): void
    {
        foreach ([[], ['standby'], ['health_not_ok'], ['new_finding'],
            ['rebuild_in_progress', 'rebuild_in_progress'], ['degraded', 'degraded']] as $flags) {
            $severity = $flags === [] || $flags === ['standby'] ? 'ok'
                : (in_array('health_not_ok', $flags, true) || in_array('degraded', $flags, true) ? 'fail' : 'warn');
            $this->assertSame(['timestamp' => 'fixture', 'flags' => array_values(array_unique($flags)),
                'severity' => $severity, 'ok' => $severity === 'ok'],
                \pmssStorageHealthEntryFinalize(['timestamp' => 'fixture'], $flags));
            $this->assertSame(['flags' => $flags, 'write_intent_bitmap' => true,
                'severity' => $severity, 'ok' => $severity === 'ok'],
                \pmssStorageHealthRaidBitmapApply(['flags' => $flags], true));
        }
        $this->assertSame(['timestamp', 'error', 'flags', 'severity', 'ok'], array_keys(
            \pmssStorageHealthEntryFinalize(['timestamp' => 'fixture'], ['standby'], 'fixture error')));
        $this->assertSame(['flags', 'severity', 'ok', 'write_intent_bitmap'], array_keys(
            \pmssStorageHealthRaidBitmapApply(['flags' => [], 'severity' => 'warn', 'ok' => false], true)));
    }

    public function testBitmapOnlyWarningsDoNotMaskLaterPerformanceFindings(): void
    {
        $bitmap = ['array' => 'md0', 'severity' => 'warn', 'flags' => ['no_write_intent_bitmap', 'write_intent_bitmap_unknown']];
        $this->assertSame(null, \pmssStorageHealthPerformanceStatus([$bitmap]));
        foreach ([['degraded'], ['rebuild_in_progress'], ['other']] as $flags) {
            $this->assertSame(['status' => 'performance_limited',
                'reason' => $flags === ['rebuild_in_progress'] ? 'RAID md1 resync in progress' : 'RAID md1 degraded',
                'array' => 'md1'], \pmssStorageHealthPerformanceStatus([
                    $bitmap, ['array' => 'md1', 'severity' => 'warn', 'flags' => $flags]]));
        }
    }
}
