<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/systemStats.php';
require_once dirname(__DIR__, 2).'/systemStats/hostPressure.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class SystemStatsCollectTest extends TestCase
{
    public function testCounterValidationPreservesExactIntegerBoundaries(): void
    {
        foreach (['0', '000', '00123', (string) PHP_INT_MAX, '000'.PHP_INT_MAX] as $value) {
            $this->assertTrue(\pmssUnsignedDecimalIntParse($value) !== null, $value);
        }
        foreach (['', '-1', '+1', '1.0', '1e3', "1\0", ' 1', PHP_INT_MAX.'0', str_repeat('9', 100)] as $value) {
            $this->assertFalse(\pmssUnsignedDecimalIntParse($value) !== null, $value);
        }
    }

    public function testCounterParsersPreserveRepresentableValuesAndRejectOverflow(): void
    {
        foreach (['0', '000', '00123', (string) PHP_INT_MAX, '000'.PHP_INT_MAX] as $value) {
            $this->assertSame([(int) $value, 2, 3, 4, 5], \pmssSystemStatsCpuCountersFromRaw('cpu '.$value.' 2 3 4 5'));
            $this->assertSame(['sda' => (int) $value], \pmssSystemStatsDiskIoTimeFromRaw('8 0 sda 0 0 0 0 0 0 0 0 0 '.$value));
            $this->assertSame('cron:'.\pmssSystemStatsKbToHuman((int) $value), \pmssSystemStatsTopMemoryFromPsRows(['cron '.$value]));
        }

        foreach ([PHP_INT_MAX.'0', '000'.PHP_INT_MAX.'0', str_repeat('9', 100)] as $value) {
            // A CPU sample is indivisible; row-based summaries retain their valid siblings.
            foreach (\pmssTestingFieldMutations(['1', '2', '3', '4', '5'], range(0, 4), [$value]) as [, $counters]) {
                $this->assertSame([], \pmssSystemStatsCpuCountersFromRaw('cpu '.implode(' ', $counters)));
            }
            $this->assertSame(['sdb' => 123], \pmssSystemStatsDiskIoTimeFromRaw(
                '8 0 sda 0 0 0 0 0 0 0 0 0 '.$value."\n8 16 sdb 0 0 0 0 0 0 0 0 0 123\n"
            ));
            $this->assertSame('cron:123K', \pmssSystemStatsTopMemoryFromPsRows(['oversized '.$value, 'cron 123']));
            $this->assertSame('na', \pmssSystemStatsTopMemoryFromPsRows(['oversized '.$value]));
        }
    }

    public function testLoadAndCpuParsersRejectNulsBeforeWhitespaceNormalization(): void
    {
        $load = '0.00 0.11 1.25';
        $cpu = 'cpu 1 2 3 4 5';
        foreach ([["\0", ''], ['', "\0"], [" \0", " \t"], ["\t", "\0\r\n"], ['', " \0 \n"]] as [$prefix, $suffix]) {
            $this->assertSame('na,na,na', \pmssSystemStatsLoadAverageFromRaw($prefix.$load.$suffix));
            $this->assertSame([], \pmssSystemStatsCpuCountersFromRaw($prefix.$cpu.$suffix));
        }
        $this->assertSame('na,na,na', \pmssSystemStatsLoadAverageFromRaw("0.00 0.\0"."11 1.25"));
        $this->assertSame([], \pmssSystemStatsCpuCountersFromRaw("cpu 1 2\0 3 4 5"));
        // Ordinary whitespace and ignored per-core rows keep their old behavior.
        $this->assertSame('0.00,0.11,1.25', \pmssSystemStatsLoadAverageFromRaw(" \t".$load." \r\n"));
        $this->assertSame([1, 2, 3, 4, 5], \pmssSystemStatsCpuCountersFromRaw(" \t".$cpu." \r\ncpu0 9\0\n"));
    }

    public function testMemoryAndDiskParsersSkipNulRowsWithoutLosingValidSiblings(): void
    {
        $memory = 'bad 123';
        $disk = '8 0 sda 0 0 0 0 0 0 0 0 0 123';
        foreach ([["\0", ''], ['', "\0"], [" \0", " \t"], ["\t", "\0\r\n"], ['', " \0 "]] as [$prefix, $suffix]) {
            $memoryRow = $prefix.$memory.$suffix;
            $diskRow = $prefix.$disk.$suffix;
            $this->assertSame('na', \pmssSystemStatsTopMemoryFromPsRows([$memoryRow]));
            $this->assertSame('cron:0K', \pmssSystemStatsTopMemoryFromPsRows([$memoryRow, " \tcron 000 \r\n"]));
            $this->assertSame([], \pmssSystemStatsDiskIoTimeFromRaw($diskRow));
            $this->assertSame(['sdb' => 0], \pmssSystemStatsDiskIoTimeFromRaw(
                $diskRow."\n \t8 16 sdb 0 0 0 0 0 0 0 0 0 000 \r\n"
            ));
        }
        $this->assertSame('cron:1K', \pmssSystemStatsTopMemoryFromPsRows(["ba\0d 123", 'cron 1']));
        $this->assertSame([], \pmssSystemStatsDiskIoTimeFromRaw(str_replace('sda', "sd\0a", $disk)));
        $this->assertSame('bad:123K', \pmssSystemStatsTopMemoryFromPsRows([" \t".$memory." \r\n"]));
        $this->assertSame(['sda' => 123], \pmssSystemStatsDiskIoTimeFromRaw(" \t".$disk." \r\n"));
    }

    public function testCollectReturnsExpectedMetricKeys(): void
    {
        $stats = \pmssSystemStatsCollect();

        $this->assertEquals(
            [
                'load',
                'cpuIowait',
                'memTotal',
                'memFree',
                'memCache',
                'memBuffers',
                'swapTotal',
                'swapFree',
                'diskBusy',
                'iopingRoot',
                'iopingHome',
                'topMem',
                'psiIo',
                'psiMem',
                'jbd2Home',
            ],
            array_keys($stats)
        );
    }

    public function testLogLineSnapshotKeepsLegacyFieldOrder(): void
    {
        $stats = array_fill_keys(array_keys(\pmssSystemStatsCollect()), 'value');
        $this->assertSame(
            '20250613 09:10:11 | load:value | cpu_iowait:value | mem_total:value | mem_free:value'
            .' | mem_cache:value | mem_buffers:value | swap_total:value | swap_free:value | disk_busy:value'
            .' | ioping_root:value | ioping_home:value | top_mem:value | psi_io:value | psi_mem:value'
            .' | jbd2_home:value',
            \pmssSystemStatsLogLine($stats, '20250613 09:10:11')
        );
    }

    public function testCollectValuesRemainStringFormatted(): void
    {
        // Whatever the host, every collected field is a non-empty string (unreadable sources degrade to 'na').
        foreach (\pmssSystemStatsCollect() as $key => $value) {
            $this->assertTrue(is_string($value), $key.' should stay string formatted');
            $this->assertTrue($value !== '', $key.' should not be empty');
        }

        // The formats come from the parsers; they are checked on fixed readings so no host's /proc decides them.
        $this->assertMatches('/^(?:na|[0-9.]+),(?:na|[0-9.]+),(?:na|[0-9.]+)$/', \pmssSystemStatsLoadAverageFromRaw("0.00 0.11 1.25 3/212 12345\n"));
        $this->assertSame('27.8', \pmssSystemStatsCpuIowaitPercent(
            \pmssSystemStatsCpuCountersFromRaw('cpu 100 0 50 800 10'), \pmssSystemStatsCpuCountersFromRaw('cpu 110 0 55 850 35')));
        $this->assertSame('60.0', \pmssSystemStatsDiskBusyPercent(['sda' => 1000], ['sda' => 1030], 0.05));

        foreach ([512, 4096, 1048576, 8388608] as $kb) {
            $this->assertMatches('/^(?:[0-9]+\.[0-9][GM]|[0-9]+K)$/', \pmssSystemStatsKbToHuman($kb), $kb.' kB should keep compact memory units');
        }

        // psiIo / psiMem expose an append-only slash-joined field set. The first
        // three (some_avg10/some_avg60/full_avg10) are the legacy node-collect
        // parser contract, kept byte-identical; appended after them:
        // some_avg300/full_avg60/full_avg300 (one-decimal floats) and
        // some_total/full_total (integer microseconds since boot). Whole field
        // still degrades to 'na' if /proc/pressure/* is unreadable.
        $psiPattern = '#^(?:na|(?:na|[0-9]+\.[0-9])(?:/(?:na|[0-9]+\.[0-9])){5}/(?:na|[0-9]+)/(?:na|[0-9]+))$#';
        $psi = \pmssSystemStatsPsiFromRaw("some avg10=0.52 avg60=1.10 avg300=0.40 total=123456\nfull avg10=0.10 avg60=0.20 avg300=0.30 total=7890\n");
        $this->assertMatches($psiPattern, $psi, 'PSI should be 8 slash-joined fields (6 avg + 2 total)');
        $this->assertSame('0.5/1.1/0.1/0.4/0.2/0.3/123456/7890', $psi);
        $this->assertSame('na', \pmssSystemStatsPsiFromRaw(null));
    }

    public function testCollectUsesShortSamplingWindowInTestMode(): void
    {
        // The pause is injected, so the test reads the sampling window the collector asks for instead of timing it.
        $this->assertTrue(\pmssTestModeEnabled(), 'The development runner must run in PMSS_TEST_MODE');
        $pauses = [];
        \pmssSystemStatsCollect(static function (int $microseconds) use (&$pauses): void {
            $pauses[] = $microseconds;
        });

        $this->assertSame(1, count($pauses), 'One sampling pause per collection');
        $this->assertTrue($pauses[0] > 0 && $pauses[0] <= 100000, 'Test mode must sample for at most 100 ms, asked for '.$pauses[0].' us');
    }

    public function testLoadAverageParserKeepsValidKernelFields(): void
    {
        $this->assertEquals(
            '0.00,0.11,1.25',
            \pmssSystemStatsLoadAverageFromRaw("0.00 0.11 1.25 3/212 12345\n")
        );
    }

    public function testLoadAverageParserRejectsMalformedBoundaryInput(): void
    {
        $malformedRows = [
            null,
            '',
            '0.01 0.02',
            '0.01 stack 0.03',
            '0.01 0.02 -0.03',
            '0.01 0.02 12345678901234567',
        ];

        foreach ($malformedRows as $raw) {
            $this->assertEquals('na,na,na', \pmssSystemStatsLoadAverageFromRaw($raw));
        }
    }

    public function testPsiParserSnapshotKeepsAppendOnlyFieldOrder(): void
    {
        $raw = "some avg10=1.23 avg60=4.56 avg300=7.89 total=123\nfull avg10=0.12 avg60=0.34 avg300=0.56 total=456\n";
        $this->assertSame('1.2/4.6/0.1/7.9/0.3/0.6/123/456', \pmssSystemStatsPsiFromRaw($raw));
        foreach ([null, "full avg10=1.0 total=1\n"] as $invalid) {
            $this->assertSame('na', \pmssSystemStatsPsiFromRaw($invalid));
        }
    }

    public function testPsiParserRejectsMalformedAndUnrepresentableFields(): void
    {
        $raw = "some avg10=1.23 avg60=4.56 avg300=7.89 total=123\nfull avg10=0.12 avg60=0.34 avg300=0.56 total=456\n";
        foreach (['.', '1..2', '1e2', '101', str_repeat('9', 400)] as $invalid) {
            $this->assertSame('na', \pmssSystemStatsPsiFromRaw(str_replace('avg10=1.23', 'avg10='.$invalid, $raw)));
        }
        foreach (['.', '1.5', PHP_INT_MAX.'0'] as $invalid) {
            $result = \pmssSystemStatsPsiFromRaw(str_replace('total=456', 'total='.$invalid, $raw));
            $this->assertSame('1.2/4.6/0.1/7.9/0.3/0.6/123/na', $result);
        }
        $this->assertSame('1.2/4.6/0.1/7.9/0.3/0.6/123/456', \pmssSystemStatsPsiFromRaw($raw));
    }

    public function testTopMemoryRowsRenderValidatedCompactValues(): void
    {
        $this->assertEquals(
            'mysqld:2.0G,php-fpm:1.5M,cron:512K',
            \pmssSystemStatsTopMemoryFromPsRows([
                'mysqld 2097152',
                'php-fpm 1536',
                'cron 512',
            ])
        );
    }

    public function testTopMemoryRowsSkipMalformedBoundaryInput(): void
    {
        $this->assertEquals(
            'nginx:2.0M',
            \pmssSystemStatsTopMemoryFromPsRows([
                '',
                'php-fpm not-a-number',
                'bad:name 1024',
                'bad,name 1024',
                "bad\tname 1024",
                'nginx 2048',
            ])
        );
    }

    public function testTopMemoryRowsReturnNaWhenNoValidRowsRemain(): void
    {
        $this->assertEquals('na', \pmssSystemStatsTopMemoryFromPsRows([
            'only-command',
            'bad:name 1024',
            'php-fpm -1',
        ]));
    }

    public function testTopMemoryProcessesSummarizeRunnerStatus(): void
    {
        foreach ([1 => 'na', 0 => 'php-fpm:2.0M'] as $rc => $expected) {
            $summary = \pmssSystemStatsTopMemoryProcesses(static function (array &$output, int &$commandRc) use ($rc): void {
                $output = ['php-fpm 2048'];
                $commandRc = $rc;
            });

            $this->assertEquals($expected, $summary);
        }
    }

    public function testCpuCountersParserRejectsMalformedBoundaryInput(): void
    {
        $this->assertSame([1, 2, 3, 4, 5], \pmssSystemStatsCpuCountersFromRaw("cpu 1 2 3 4 5\n"));

        foreach ([null, '', "intr 1 2 3 4 5\n", "cpu 1 2 x 4 5\n", "cpu 1 2 3 4\n", "cpu -1 2 3 4 5\n"] as $raw) {
            $this->assertSame([], \pmssSystemStatsCpuCountersFromRaw($raw));
        }
    }

    public function testDiskIoTimeParserRejectsMalformedBoundaryInput(): void
    {
        $raw = "8 0 sda 0 0 0 0 0 0 0 0 0 123\n"
            ."259 0 nvme0n1 0 0 0 0 0 0 0 0 0 456\n"
            ."7 0 loop0 0 0 0 0 0 0 0 0 0 789\n"
            ."8 16 sdb 0 0 0 0 0 0 0 0 0 not-a-number\n";

        $this->assertSame(['sda' => 123, 'nvme0n1' => 456], \pmssSystemStatsDiskIoTimeFromRaw($raw));
        $this->assertSame([], \pmssSystemStatsDiskIoTimeFromRaw(null));
    }

    public function testAppendLogLineChecksTargetPath(): void
    {
        $dir = $this->pmssMakeTempDir('system-stats-log-');
        $path = $dir.'/system-stats.log';

        $this->assertTrue(\pmssSystemStatsAppendLogLine($path, "first\n"));
        $this->assertTrue(\pmssSystemStatsAppendLogLine($path, 'second'));
        $this->assertSame("first\nsecond\n", (string) file_get_contents($path));

        $this->assertFalse(\pmssSystemStatsAppendLogLine($dir, 'blocked'));
        $this->assertFalse(\pmssSystemStatsAppendLogLine('relative.log', 'blocked'));
        $this->assertFalse(\pmssSystemStatsAppendLogLine($dir."/bad\0path", 'blocked'));
    }

    public function testAppendLogLineReportsIncompleteWrites(): void
    {
        // Inject only the write result; keep path checks and append bytes real.
        $script = 'namespace SystemStatsAppendFixture;'.$this->pmssInlinePhpLimitedWriteShims().$this->pmssInlinePhpFileWriteCompleteShim();
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/systemStats/log.php', 'SystemStatsAppendFixture');
        $observe = <<<'PHP'
$result = pmssSystemStatsAppendLogLine($path, "ready\r\n");
echo json_encode([$result, file_get_contents($path)]);
PHP;
        $path = $this->pmssMakeTempDir('pmss-stats-short-write-').'/stats.log';
        foreach ([false, 0, 1, 5, 6, null] as $limit) {
            $this->pmssWriteFile($path, "prior\n");
            $record = $limit === false ? '' : substr("ready\n", 0, $limit === null ? 6 : $limit);
            $this->assertSame([$limit === null || $limit === 6, "prior\n".$record],
                $this->pmssRunInlinePhpJson($script.'[$path, $GLOBALS["limit"]] = '.var_export([$path, $limit], true).';'.$observe));
        }
    }

    public function testAppendLogLineRejectsRedirectedPathsBeforeCreatingParents(): void
    {
        $root = $this->pmssMakeTempDir('pmss-stats-path-');
        $target = $root.'/target';
        $victim = $this->pmssWriteFile($target.'/stats.log', "prior\n");
        $this->assertTrue(symlink($target, $root.'/redirect'));
        $this->assertTrue(symlink($victim, $root.'/leaf'));
        $this->assertTrue(symlink($root.'/missing', $root.'/dangling'));
        foreach ([$root.'/redirect/stats.log', $root.'/redirect/new/stats.log',
            $root.'/leaf', $root.'/dangling', $root.'/new/../stats.log',
            $root.'/new/./stats.log', $victim.'/new/stats.log', $target] as $path) {
            $this->pmssAssertNoPhpWarnings(function () use ($path): void {
                $this->assertFalse(\pmssSystemStatsAppendLogLine($path, 'blocked'));
            });
        }
        $this->assertSame("prior\n", file_get_contents($victim));
        $this->assertFalse(file_exists($target.'/new'));
        $this->assertFalse(file_exists($root.'/new'));
        $this->assertFalse(file_exists($root.'/missing'));
    }

    public function testAppendLogLineCreatesParentsAndPreservesRecordBytes(): void
    {
        $path = $this->pmssMakeTempDir('pmss-stats-nested-').'/new/nested/stats.log';
        foreach (["first\r\n", '', "third\n\n", "internal\nline"] as $line) {
            $this->assertTrue(\pmssSystemStatsAppendLogLine($path, $line));
        }
        $this->assertSame("first\n\nthird\ninternal\nline\n", file_get_contents($path));
    }

    public function testAppendLogLineRechecksParentsAfterDirectoryCreation(): void
    {
        // Substitute an ancestor at the mkdir boundary; the append must never follow it.
        $script = <<<'PHP'
namespace SystemStatsParentSwapFixture;
function pmssDirEnsureExists($path, $mode) {
    return rename($path, $path.'-old') && symlink($GLOBALS['redirect'], $path);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/systemStats/log.php', 'SystemStatsParentSwapFixture');
        $observe = <<<'PHP'
echo json_encode([pmssSystemStatsAppendLogLine($path, 'blocked'), file_get_contents($GLOBALS['redirect'].'/stats.log')]);
PHP;
        $root = $this->pmssMakeTempDir('pmss-stats-parent-swap-');
        $this->pmssEnsureDir($root.'/parent', 0755);
        $this->pmssWriteFile($root.'/redirect/stats.log', "prior\n");
        $this->assertSame([false, "prior\n"], $this->pmssRunInlinePhpJson($script
            .'[$path, $GLOBALS["redirect"]] = '.var_export([$root.'/parent/stats.log', $root.'/redirect'], true).';'.$observe));
        $this->assertFalse(file_exists($root.'/parent-old/stats.log'));
    }

    public function testHostPressurePayloadKeepsOnlyCustomerSafeMetrics(): void
    {
        $payload = \pmssSystemStatsHostPressurePayloadBuild([
            'psiIo' => '1.0/2.0/3.0/4.0/5.0/6.5/7/8',
            'iopingHome' => '123.4ms',
            'topMem' => 'private-process:1.0G',
        ], 1234567890);

        $this->assertSame([
            'timestamp' => 1234567890,
            'psi_io_full_avg300' => 6.5,
            'ioping_home_ms' => 123.4,
        ], $payload);
    }

    public function testHostPressurePayloadRejectsMalformedMetrics(): void
    {
        foreach ([
            ['psiIo' => 'na', 'iopingHome' => 'na'],
            ['psiIo' => '1/2/3/4/5/not-a-number/7/8', 'iopingHome' => '-1ms'],
            ['psiIo' => '1/2/3/4/5/INF/7/8', 'iopingHome' => '10'],
        ] as $stats) {
            $payload = \pmssSystemStatsHostPressurePayloadBuild($stats, 1);
            $this->pmssAssertArraySubsetSame(['psi_io_full_avg300' => null, 'ioping_home_ms' => null], $payload);
        }
    }

    public function testHostPressureMetricsRejectNulsBeforeNormalization(): void
    {
        foreach ([["\0", ''], ['', "\0"], [" \0", "\t"], ["\t", "\0\r\n"], ['', " \0 \n"]] as [$prefix, $suffix]) {
            $psi = $prefix.'6.5'.$suffix;
            $latency = $prefix.'123.4ms'.$suffix;
            $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse($psi));
            $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse($latency, 'ms'));

            // Only the corrupt metric is unavailable; its valid sibling still projects.
            $this->assertSame([
                'timestamp' => 1, 'psi_io_full_avg300' => null, 'ioping_home_ms' => 123.4,
            ], \pmssSystemStatsHostPressurePayloadBuild(['psiIo' => '1/2/3/4/5/'.$psi.'/7/8', 'iopingHome' => '123.4ms'], 1));
            $this->assertSame([
                'timestamp' => 1, 'psi_io_full_avg300' => 6.5, 'ioping_home_ms' => null,
            ], \pmssSystemStatsHostPressurePayloadBuild(['psiIo' => '1/2/3/4/5/6.5/7/8', 'iopingHome' => $latency], 1));
        }
        $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse("6.\0".'5'));
        $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse("123.4\0ms", 'ms'));
        $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse("123.4m\0s", 'ms'));
    }

    public function testHostPressureMetricsPreserveScalarAndWhitespaceConversions(): void
    {
        foreach ([
            [0, '', 0.0], [1.25, '', 1.25], [true, '', 1.0],
            [" \t6.5 \r\n", '', 6.5], [" \t123.4ms \r\n", 'ms', 123.4],
            ['0ms', 'ms', 0.0], ['1e2', '', 100.0], ['+1', '', 1.0],
        ] as [$value, $suffix, $expected]) {
            $this->assertSame($expected, \pmssSystemStatsHostPressureMetricParse($value, $suffix));
        }
        // Existing type, range, finiteness and suffix refusals remain in place.
        foreach ([null, [], new \stdClass(), false, '', '-1', 'INF', '1e999'] as $value) {
            $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse($value));
        }
        foreach (['ms', '123.4', '123.4MS', '-1ms', 'INFms'] as $value) {
            $this->assertSame(null, \pmssSystemStatsHostPressureMetricParse($value, 'ms'));
        }
    }

    public function testHostPressureSnapshotUsesSafeWorldReadableFile(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-host-pressure-');
        $path = $dir.'/host-pressure.json';
        $stats = ['psiIo' => '1/2/3/4/5/6/7/8', 'iopingHome' => '100.0ms'];

        $this->assertTrue(\pmssSystemStatsHostPressureSnapshotWrite($path, $stats, 100, posix_geteuid(), posix_getegid()));
        $this->pmssAssertArraySubsetSame([
            'timestamp' => 100,
            'psi_io_full_avg300' => 6,
            'ioping_home_ms' => 100,
        ], $this->pmssReadJsonArrayFile($path));
        clearstatcache(true, $path);
        $this->assertSame(0644, fileperms($path) & 0777);

        [$target, $link] = $this->pmssCreateSymlinkedFileOrSkip($dir.'/target', $dir.'/link', "unchanged\n");
        $this->assertFalse(\pmssSystemStatsHostPressureSnapshotWrite($link, $stats, 101, posix_geteuid(), posix_getegid()));
        $this->assertSame("unchanged\n", file_get_contents($target));
    }

    public function testHostPressureSnapshotRejectsMalformedPathBeforeChangingParent(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-host-pressure-invalid-', 0700);
        $stats = ['psiIo' => '1/2/3/4/5/6/7/8', 'iopingHome' => '100.0ms'];

        foreach (['', 'relative.json', $dir."/bad\0path"] as $path) {
            $this->assertFalse(\pmssSystemStatsHostPressureSnapshotWrite($path, $stats, 100, posix_geteuid(), posix_getegid()));
        }
        clearstatcache(true, $dir);
        $this->assertSame(0700, fileperms($dir) & 0777);
        $this->assertFalse(file_exists($dir.'/bad'));
    }
}
