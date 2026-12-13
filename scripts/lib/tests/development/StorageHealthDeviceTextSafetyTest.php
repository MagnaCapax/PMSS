<?php
/** Guard direct SMART/NVMe text parsing against corrupt observations without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/storageHealth/deviceParse.php';

class StorageHealthDeviceTextSafetyTest extends TestCase
{
    /** A corrupt observation uses the whole empty record, even beside intact repeated lines. */
    public function testCorruptSmartTextCannotSupplyHealthStandbyOrCounters(): void
    {
        $previous = ['pending' => 0, 'reallocated' => 0, 'link_errors' => 0];
        $empty = \pmssStorageHealthParseSmartctlOutput('', [], $previous, 'fixture');
        foreach (["SMART Health Status: PASSED\n", "SMART Health Status: FAILED\n",
            "Device is in STANDBY\n", "Device is in SLEEP\n",
            "SMART Health Status: OK\nReallocated_Sector_Ct 2\nCurrent_Pending_Sector 3\n".
                "UDMA_CRC_Error_Count 4\nTemperature_Celsius 70\nPower_On_Hours 5\n",
            "SMART Health Status: OK\nCurrent Drive Temperature: 70 C\n".
                "Elements in grown defect list: 2\nNon-medium error count: 4\n"] as $text) {
            // Every byte boundary includes corruption in labels, values, units and ignored rows.
            foreach (\pmssTestingNulInsertions($text) as $raw) {
                $this->assertSame($empty, \pmssStorageHealthParseSmartctlOutput($raw, [], $previous, 'fixture'));
                $this->assertSame($empty, \pmssStorageHealthParseSmartctlOutput(
                    $text.$raw.$text, [], $previous, 'fixture'));
            }
        }
    }

    /** Previous counters must not turn a partial corrupt capture into a growth finding. */
    public function testCorruptNvmeTextCannotSupplyMetricsOrGrowthFindings(): void
    {
        $previous = ['media_errors' => 0, 'num_err_log_entries' => 0];
        $empty = \pmssStorageHealthParseNvmeOutput('', [], $previous, 'fixture');
        foreach (["critical_warning : 0\ntemperature : 42 C\n", "temperature : 343 K\n",
            "critical_warning : 1\nmedia_errors : 5\nnum_err_log_entries : 7\npercentage_used : 95\n",
            "temperature : 42 C\ntemperature : 99 C\n", "ignored text\n"] as $text) {
            foreach (\pmssTestingNulInsertions($text) as $raw) {
                $this->assertSame($empty, \pmssStorageHealthParseNvmeOutput($raw, [], $previous, 'fixture'));
                $this->assertSame($empty, \pmssStorageHealthParseNvmeOutput(
                    $text.$raw.$text, [], $previous, 'fixture'));
            }
        }
    }

    /** Pin each empty-input policy independently, including NVMe's existing finding-free status. */
    public function testEmptyAndUnknownTextKeepExistingUnavailableMetricShapes(): void
    {
        foreach (['', " \t\r\n", 'unrecognized output', "\0", " \0\t"] as $text) {
            $smart = \pmssStorageHealthParseSmartctlOutput($text, [], null, 'fixture');
            $nvme = \pmssStorageHealthParseNvmeOutput($text, [], null, 'fixture');
            $this->assertSame(['health' => 'UNKNOWN'] + array_fill_keys(
                ['reallocated', 'pending', 'udma_crc', 'temp_c', 'power_on_hours', 'link_errors'], null), $smart['metrics']);
            $this->assertSame([['health_unknown'], 'warn', false], [$smart['flags'], $smart['severity'], $smart['ok']]);
            $this->assertSame(array_fill_keys(
                ['critical_warnings', 'temperature', 'media_errors', 'num_err_log_entries', 'percentage_used'], null), $nvme['metrics']);
            $this->assertSame([[], 'ok', true], [$nvme['flags'], $nvme['severity'], $nvme['ok']]);
        }
    }

    /** Explicit clean expectations prevent the empty-record comparisons from hiding regressions. */
    public function testCleanSmartTextKeepsHealthPrecedenceAndFindings(): void
    {
        foreach ([
            ["SMART Health Status: PASSED\n", 'PASSED', null, [], 'ok'],
            ["SMART Health Status: FAILED\n", 'FAILED', null, ['health_not_ok'], 'fail'],
            ["Device is in STANDBY\n", 'STANDBY', null, ['standby'], 'ok'],
            ["Device is in SLEEP\n", 'STANDBY', null, ['standby'], 'ok'],
            ["SMART Health Status: OK\nCurrent_Pending_Sector 0\nCurrent_Pending_Sector 2\n",
                'OK', 2, ['pending_sectors', 'pending_increase'], 'warn'],
            ["SMART Health Status: OK\nCurrent_Pending_Sector 2\nCurrent_Pending_Sector 0\n",
                'OK', 0, [], 'ok'],
        ] as [$text, $health, $pending, $flags, $severity]) {
            // Preserve both line-ending formats, exact metadata and serialized field order.
            foreach ([$text, str_replace("\n", "\r\n", $text)] as $raw) {
                $disk = ['path' => '/dev/fixture-disk', 'model' => 'Fixture', 'rota' => 1];
                $metrics = ['health' => $health, 'reallocated' => null, 'pending' => $pending,
                    'udma_crc' => null, 'temp_c' => null, 'power_on_hours' => null, 'link_errors' => null];
                $expected = \pmssStorageHealthDeviceEntryBuild('smart', $disk, 'fixture', 1)
                    + ['metrics' => $metrics, 'flags' => $flags, 'severity' => $severity, 'ok' => $severity === 'ok'];
                $actual = \pmssStorageHealthParseSmartctlOutput($raw, $disk, ['pending' => 0], 'fixture');
                $this->assertSame($expected, $actual);
                $this->assertSame(json_encode($expected), json_encode($actual));
            }
        }
    }

    /** Keep nullable fields and ordered severity/growth findings in the complete clean payload. */
    public function testCleanNvmeTextKeepsFirstMatchUnitsAndFindingOrder(): void
    {
        foreach ([
            ['temperature : 42 C', [null, 42, null, null, null], [], 'ok'],
            ['temperature : 343 K', [null, 70, null, null, null], ['hot_nvme'], 'warn'],
            ["temperature : 42 C\ntemperature : 99 C", [null, 42, null, null, null], [], 'ok'],
            ["temperature : 343 K\ncritical_warning : 1\nmedia_errors : 5\nnum_err_log_entries : 7\npercentage_used : 95",
                [1, 70, 5, 7, 95], ['nvme_critical_warning', 'hot_nvme', 'wearout_critical',
                    'media_errors_increase', 'err_log_increase'], 'fail'],
            ['percentage_used : 80', [null, null, null, null, 80], ['wearout_high'], 'warn'],
        ] as [$text, $values, $flags, $severity]) {
            foreach ([$text, str_replace("\n", "\r\n", $text)] as $raw) {
                $disk = ['path' => '/dev/fixture-nvme', 'model' => 'Fixture'];
                $metrics = array_combine(
                    ['critical_warnings', 'temperature', 'media_errors', 'num_err_log_entries', 'percentage_used'], $values);
                $expected = \pmssStorageHealthDeviceEntryBuild('nvme', $disk, 'fixture', 0)
                    + ['metrics' => $metrics, 'flags' => $flags, 'severity' => $severity, 'ok' => $severity === 'ok'];
                $actual = \pmssStorageHealthParseNvmeOutput($raw, $disk,
                    ['media_errors' => 0, 'num_err_log_entries' => 0], 'fixture');
                $this->assertSame($expected, $actual);
                $this->assertSame(json_encode($expected), json_encode($actual));
            }
        }
    }
}
