<?php
/** Lock resource-list property types, field order and observation order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class ResourceListPropertyProjectionCharacterizationTest extends TestCase
{
    /** Replace host observations while executing the complete resourcesListModel.php projection. */
    private function entry(array $properties): array
    {
        $script = <<<'PHP'
namespace ResourcePropertyFixture;
function is_dir($path) { $GLOBALS['calls'][] = ['directory', $path]; return false; }
function pmssQuotaFilesLimit($quota) { $GLOBALS['calls'][] = ['quota', $quota]; return ['soft' => 15000, 'hard' => 18750]; }
function pmssIntegerSettingRuntimeUserPath($key, $user) { return $key.'/'.$user; }
function pmssTrafficLimitReadGiBFile($path) { $GLOBALS['calls'][] = ['limit', $path]; return 50; }
function pmssTrafficStatsPath($user) { return 'traffic/'.$user; }
function pmssReadUserTrafficMonth($path) { $GLOBALS['calls'][] = ['traffic', $path]; return 12800; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/resourcesListModel.php', 'ResourcePropertyFixture');
        $script .= '$GLOBALS["calls"] = []; $props = '.var_export($properties, true).';';
        $script .= <<<'PHP'
$entry = pmssUserResourcesListEntryBuild('fixtur01', ['uid' => 1001], $props,
    ['quota' => 20, 'quotaBurst' => 0, 'suspended' => true]);
echo json_encode([$entry, $GLOBALS['calls']]);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Different decoders deliberately retain different numeric acceptance rules. */
    private function properties(): array
    {
        return ['MemoryHigh' => '1073741824', 'MemoryMax' => 'infinity', 'CPUWeight' => '2.9',
            'CPUQuota' => '250%', 'CPUQuotaPerSecUSec' => '600ms', 'CPUQuotaPeriodUSec' => '5s',
            'IOWeight' => 0, 'IOReadBandwidthMax' => '8:0 1048576', 'IOWriteBandwidthMax' => '-12',
            'IOReadIOPSMax' => '0', 'IOWriteIOPSMax' => '1e3', 'TasksMax' => 'infinity'];
    }

    public function testFullRowRetainsFieldTypesOrderAndHostObservationSequence(): void
    {
        $this->assertSame([
            ['user' => 'fixtur01', 'uid' => 1001, 'memory_high' => 1073741824, 'memory_max' => null,
                'cpu_weight' => 2, 'cpu_quota_percent' => 250, 'io_weight' => 0,
                'io_read_bandwidth' => 1048576, 'io_write_bandwidth' => 12, 'io_read_iops' => null, 'io_write_iops' => 3,
                'disk_quota_gib' => 20, 'disk_burst_gib' => 0, 'inode_quota' => 15000, 'inode_burst' => 18750,
                'network_limit_gib' => 50, 'network_used_gib' => 12.5, 'process_max' => null, 'suspended' => true],
            [['directory', '/home/fixtur01/www-disabled'], ['quota', 20],
                ['limit', 'trafficLimits/fixtur01'], ['traffic', 'traffic/fixtur01']],
        ], $this->entry($this->properties()));
    }

    public function testOrderedProjectionKeepsNullsZerosAndQuotaFallbackPolicy(): void
    {
        foreach ([
            ['', 'infinity', '1s', null, 100],
            [null, '0', '1500ms', null, 150],
            [[], [], '1500ms', null, null],
            ["12\0", "250%\0", '1500ms', null, null],
            ['8:0 42', '0%', '1500ms', 42, null],
            ['9999999999999999', '85%', '1500ms', null, 85],
        ] as [$memory, $quota, $perSecond, $expectedMemory, $expectedQuota]) {
            [$entry] = $this->entry(array_replace($this->properties(), [
                'MemoryHigh' => $memory, 'CPUQuota' => $quota, 'CPUQuotaPerSecUSec' => $perSecond,
            ]));
            $this->assertSame($expectedMemory, $entry['memory_high']);
            $this->assertSame($expectedQuota, $entry['cpu_quota_percent']);
            $this->assertSame(0, $entry['io_weight']);
            $this->assertSame(0, $entry['disk_burst_gib']);
        }
    }
}
