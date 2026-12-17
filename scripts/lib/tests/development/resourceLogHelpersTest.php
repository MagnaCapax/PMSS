<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/log.php';
require_once dirname(__DIR__, 2).'/traffic.php';
require_once dirname(__DIR__, 2).'/userLifecycle.php';
require_once __DIR__.'/../fixtures/TrafficCronFlowTrait.php';

class ResourceLogHelpersTest extends TestCase
{
    use TrafficCronFlowTrait;

    public function testCounterStateReleasesLockWhenReadOrPersistenceThrows(): void
    {
        $path = $this->makeStatePath(['io_read' => 4]);
        $load = $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources/counterState.php', 'CounterLifecycleFixture');
        $results = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace CounterLifecycleFixture;
function pmssLockFileAcquire($path, $nonBlocking, $mode) {
    return $GLOBALS['counterHandle'] = \pmssLockFileAcquire($path, $nonBlocking, $mode);
}
function stream_get_contents($handle) {
    if ($GLOBALS['counterPhase'] === 'read') throw $GLOBALS['counterFailure'];
    return \stream_get_contents($handle);
}
function pmssJsonDecodeAssoc($raw) {
    if ($GLOBALS['counterPhase'] === 'decode') throw $GLOBALS['counterFailure'];
    return \pmssJsonDecodeAssoc($raw);
}
function pmssJsonEncodeSafe($state) {
    if ($GLOBALS['counterPhase'] === 'encode') throw $GLOBALS['counterFailure'];
    return \pmssJsonEncodeSafe($state);
}
function pmssLockHandleWritePayload($handle, $payload) {
    if ($GLOBALS['counterPhase'] === 'write') throw $GLOBALS['counterFailure'];
    return \pmssLockHandleWritePayload($handle, $payload);
}
PHP
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'
            .$load.'$path = '.var_export($path, true).';'.<<<'PHP'
$results = [];
foreach (['read', 'decode', 'encode', 'write', 'success'] as $phase) {
    foreach ([new \RuntimeException('counter failure'), new \Error('counter failure')] as $failure) {
        \file_put_contents($path, '{"io_read":4}');
        $GLOBALS['counterPhase'] = $phase;
        $GLOBALS['counterFailure'] = $failure;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCounterStateUpdate',
            [$path, ['io_read' => 9], ['io_read']]);
        // Inspect before fixture cleanup; retaining the handle exposes leaks.
        $closed = !is_resource($GLOBALS['counterHandle']);
        $probe = \pmssLockFileAcquire($path, true, 'c+');
        $available = is_resource($probe);
        \pmssLockHandleRelease($probe);
        $results[] = [$phase, $closed, $available, $caught === ($phase === 'success' ? null : $failure),
            $result, \file_get_contents($path)];
        \pmssLockHandleRelease($GLOBALS['counterHandle']);
    }
}
echo json_encode($results);
PHP
        );
        $this->assertSame(10, count($results));
        foreach ($results as [$phase, $closed, $available, $sameThrowable, $result, $contents]) {
            $this->assertTrue($closed, $phase.' must close the stream');
            $this->assertTrue($available, $phase.' must release the lock');
            $this->assertTrue($sameThrowable, $phase.' must preserve the original throwable');
            if ($phase === 'success') {
                $this->assertSame(['delta' => ['io_read' => 5], 'previous_state' => ['io_read' => 4], 'state' => ['io_read' => 9]], $result);
                $this->assertSame('{"io_read":9}', $contents);
            } elseif ($phase !== 'write') {
                $this->assertSame('{"io_read":4}', $contents);
            }
        }
    }

    public function testMemoryStatBatchPreservesFirstNumericRowAndSingleFieldContract(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-resource-', 0700).'/memory.stat', "rss invalid\nrss 00012\nrss 34\ncache 9223372036854775807\ncache 5\nswap 0\nhuge ".PHP_INT_MAX."0\nhuge 7\n");
        $this->assertSame(['rss' => 12, 'swap' => 0], \pmssResourceLogReadMemoryStatFields($path, ['rss', 'cache', 'swap', 'huge']));
        $this->assertSame(12, \pmssResourceLogReadMemoryStatField($path, 'rss'));
        $this->assertSame(null, \pmssResourceLogReadMemoryStatField($path, 'cache'));
        $this->assertSame(['swap' => 0], \pmssResourceLogReadMemoryStatFields($path, ['swap', 'swap', 'missing']));
        $this->assertSame([], \pmssResourceLogReadMemoryStatFields($path, []));
    }

    private function makeCounters(int $ioRead, int $ioWrite, int $cpuNsec, int $memory, int $tasks, int $ioReadOps = 0, int $ioWriteOps = 0): array
    {
        return [
            'io_read' => $ioRead,
            'io_write' => $ioWrite,
            'io_read_ops' => $ioReadOps,
            'io_write_ops' => $ioWriteOps,
            'cpu_nsec' => $cpuNsec,
            'memory' => $memory,
            'tasks' => $tasks,
        ];
    }

    private function assertDeltaFields(array $result, array $expected): void
    {
        foreach ($expected as $field => $value) {
            $this->assertEquals($value, $result['delta'][$field]);
        }
    }

    public function testReadCountersV1ReadsRealCountersFromSysfs(): void
    {
        $slice = 'user.slice/user-1000.slice';
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), [
            'cpuacct/'.$slice.'/cpuacct.usage' => "550000\n",
            'memory/'.$slice.'/memory.usage_in_bytes' => "66000\n",
            'pids/'.$slice.'/pids.current' => "77\n",
            // Two device rows must sum; Total/Sync/Async rows must be ignored.
            'blkio/'.$slice.'/blkio.throttle.io_service_bytes_recursive' =>
                "8:0 Read 1000\n8:0 Write 2000\n8:16 Read 500\n8:16 Write 250\nTotal 3750\n",
            'blkio/'.$slice.'/blkio.throttle.io_serviced_recursive' =>
                "8:0 Read 10\n8:0 Write 20\n8:16 Read 5\n8:16 Write 2\nTotal 37\n",
            // User processes live below user-<uid>.slice; local counters may therefore be zero.
            'memory/'.$slice.'/memory.stat' => "cache 0\nrss 0\ntotal_cache 4444\ntotal_rss 3333\nrss_huge 0\n",
        ]);

        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $counters = \pmssResourceLogReadCounters(1000, $root);
            $this->assertEquals([
                'cpu_nsec' => 550000,
                'memory' => 66000,
                'tasks' => 77,
                'io_read' => 1500,
                'io_write' => 2250,
                'io_source' => 'throttle',
                'io_scope' => 'recursive',
                'io_read_ops' => 15,
                'io_write_ops' => 22,
                'memory_anon' => 3333,
                'memory_file' => 4444,
            ], $counters);
        });
    }

    public function testReadCountersV1FallsBackToLocalMemoryStatFields(): void
    {
        $slice = 'user.slice/user-1000.slice';
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), [
            'memory/'.$slice.'/memory.stat' => "cache\ncache 999 extra\ncache\t4444\nrss 888\t999\nrss 3333\n",
        ]);

        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $this->assertSame([
                'memory_anon' => 3333,
                'memory_file' => 4444,
            ], \pmssResourceLogReadCounters(1000, $root));
        });
    }

    public function testReadCountersV1PrefersBfqOverZeroThrottle(): void
    {
        // #707: under the BFQ scheduler the real per-cgroup I/O is in blkio.bfq.*, while
        // blkio.throttle.* exists but reads all-zero. The selector MUST take bfq, not the
        // present-but-zero throttle file (the bug where throttle-zero won).
        $slice = 'user.slice/user-1000.slice';
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), [
            'cpuacct/'.$slice.'/cpuacct.usage' => "550000\n",
            'blkio/'.$slice.'/blkio.throttle.io_service_bytes_recursive' => "8:0 Read 0\n8:0 Write 0\nTotal 0\n",
            'blkio/'.$slice.'/blkio.throttle.io_serviced_recursive' => "8:0 Read 0\n8:0 Write 0\nTotal 0\n",
            'blkio/'.$slice.'/blkio.bfq.io_service_bytes_recursive' => "8:0 Read 9000\n8:0 Write 8000\nTotal 17000\n",
            'blkio/'.$slice.'/blkio.bfq.io_serviced_recursive' => "8:0 Read 90\n8:0 Write 80\nTotal 170\n",
        ]);

        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $counters = \pmssResourceLogReadCounters(1000, $root);
            $this->pmssAssertArraySubsetSame(['io_source' => 'bfq', 'io_read' => 9000,
                'io_write' => 8000, 'io_read_ops' => 90, 'io_write_ops' => 80], $counters);
        });
    }

    public function testReadCountersV1OmitsIoGroupWhenOpsCounterMissing(): void
    {
        // #707 §0 completeness: if the bytes file reads but the ops (io_serviced_recursive) file is ABSENT,
        // the whole io group (bytes + ops + io_source) must be OMITTED — never a partial baseline.
        // A partial baseline (io_source set, io_*_ops=0) would let the ops cumulative phantom-delta
        // through the source-keyed reseed guard on recovery, risking a spurious IOPS throttle.
        $slice = 'user.slice/user-1000.slice';
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), [
            'cpuacct/'.$slice.'/cpuacct.usage' => "42\n",
            'blkio/'.$slice.'/blkio.bfq.io_service_bytes_recursive' => "8:0 Read 9000\n8:0 Write 8000\nTotal 17000\n",
            // NO blkio.bfq.io_serviced_recursive -> ops read fails -> whole io group omitted.
        ]);
        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $counters = \pmssResourceLogReadCounters(1000, $root);
            $this->assertSame(['cpu_nsec' => 42], $counters);
            $this->assertTrue(!array_key_exists('io_read', $counters));
            $this->assertTrue(!array_key_exists('io_source', $counters));
        });
    }

    public function testReadCountersV1UsesSubtreeTotalsForBytesAndOps(): void
    {
        $slice = 'blkio/user.slice/user-1000.slice/';
        foreach (['bfq', 'throttle'] as $source) {
            $files = [];
            foreach (['io_service_bytes' => [100, 200], 'io_serviced' => [10, 20]] as $counter => $totals) {
                // Parent-only values stay static while a nested service does the real IO.
                $file = 'blkio.'.$source.'.'.$counter;
                $files[$slice.$file] = "8:0 Read 1\n8:0 Write 2\n";
                $files[$slice.'user@1000.service/'.$file] = '8:0 Read '.($totals[0] - 1)."\n8:0 Write ".($totals[1] - 2)."\n";
                $files[$slice.$file.'_recursive'] = "8:0 Read {$totals[0]}\n8:0 Write {$totals[1]}\n";
            }
            $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), $files);
            $this->assertSame([
                'io_read' => 100, 'io_write' => 200, 'io_read_ops' => 10, 'io_write_ops' => 20,
                'io_source' => $source, 'io_scope' => 'recursive',
            ], \pmssResourceLogReadCountersV1(1000, $root));
            // Missing recursive ops must not silently fall back to a parent-only baseline.
            unlink($root.'/'.$slice.'blkio.'.$source.'.io_serviced_recursive');
            $this->assertSame(null, \pmssResourceLogReadCountersV1(1000, $root));
            unlink($root.'/'.$slice.'blkio.'.$source.'.io_service_bytes_recursive');
            $this->assertSame(null, \pmssResourceLogReadCountersV1(1000, $root));
        }
    }

    public function testReadCountersV1OmitsMissingFieldsWithoutGarbage(): void
    {
        $slice = 'user.slice/user-1000.slice';
        // Only CPU present; every other source absent.
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), [
            'cpuacct/'.$slice.'/cpuacct.usage' => "42\n",
        ]);

        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $counters = \pmssResourceLogReadCounters(1000, $root);
            $this->assertEquals(['cpu_nsec' => 42], $counters);
            // Missing keys must be ABSENT, not zero-sentinel garbage.
            $this->assertTrue(!array_key_exists('io_read', $counters));
            $this->assertTrue(!array_key_exists('memory', $counters));
        });
    }

    public function testReadCountersV1ReturnsNullForUnreadableSlice(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700); // empty tree, no slice files at all
        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $this->assertSame(null, \pmssResourceLogReadCounters(1000, $root));
        });
    }

    public function testReadCountersV1RejectsUint64Sentinel(): void
    {
        $slice = 'user.slice/user-1000.slice';
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), [
            'memory/'.$slice.'/memory.usage_in_bytes' => "9223372036854775807\n", // PHP_INT_MAX sentinel
            'pids/'.$slice.'/pids.current' => "5\n",
        ]);
        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
            $counters = \pmssResourceLogReadCounters(1000, $root);
            $this->assertEquals(['tasks' => 5], $counters);
            $this->assertTrue(!array_key_exists('memory', $counters));
        });
    }

    public function testReadBlkioReadWritePreservesValidTotalsAndIgnoredRows(): void
    {
        $path = $this->pmssMakeTempDir('pmss-resource-', 0700).'/blkio';
        $max = PHP_INT_MAX - 1;
        foreach ([
            ['', null],
            ["Total 100\n8:0 Sync 10\n", null],
            ["8:0 Read 0\n8:0 Write 0\n", ['read' => 0, 'write' => 0]],
            [" \t\r\n\t8:0 Read 10 \r\n8:16 Read 20\r\n8:0 Write 7\r\nTotal 37\r\n", ['read' => 30, 'write' => 7]],
            ["8:0 Read -1\n8:0 Write invalid\n8:16 Read 2\n", ['read' => 2, 'write' => 0]],
            ["8:0 Read ".PHP_INT_MAX."\n8:16 Write 3\n", ['read' => 0, 'write' => 3]],
            ["8:0 Read ".($max - 1)."\n8:16 Read 1\n", ['read' => $max, 'write' => 0]],
            ["8:0 Read {$max}\n8:0 Write {$max}\n", ['read' => $max, 'write' => $max]],
        ] as [$contents, $expected]) {
            $this->pmssWriteFile($path, $contents);
            $this->assertSame($expected, \pmssResourceLogReadBlkioReadWrite($path));
        }
    }

    public function testReadBlkioReadWriteRejectsSentinelAndOverflowingTotals(): void
    {
        $path = $this->pmssMakeTempDir('pmss-resource-', 0700).'/blkio';
        $max = PHP_INT_MAX - 1;
        foreach (['Read', 'Write'] as $direction) {
            // Cover the sentinel, overflow, order reversal, and a multi-row boundary crossing.
            foreach ([[$max, 1], [1, $max], [$max, 2], [$max, $max], [$max - 1, 1, 1]] as $values) {
                $rows = [];
                foreach ($values as $device => $value) {
                    $rows[] = "8:{$device} {$direction} {$value}";
                }
                $this->pmssWriteFile($path, implode("\n", $rows));
                $this->pmssAssertNoPhpWarnings(function () use ($path): void {
                    $this->assertSame(null, \pmssResourceLogReadBlkioReadWrite($path));
                });
            }
        }
    }

    public function testReadCountersV1OmitsIoGroupWithUnrepresentableTotals(): void
    {
        $slice = 'user.slice/user-1000.slice';
        foreach (['bfq', 'throttle'] as $source) {
            foreach (['io_service_bytes_recursive', 'io_serviced_recursive'] as $counter) {
                $files = [
                    'cpuacct/'.$slice.'/cpuacct.usage' => "42\n",
                    'blkio/'.$slice.'/blkio.'.$source.'.io_service_bytes_recursive' => "8:0 Read 100\n8:0 Write 200\n",
                    'blkio/'.$slice.'/blkio.'.$source.'.io_serviced_recursive' => "8:0 Read 10\n8:0 Write 20\n",
                ];
                $files['blkio/'.$slice.'/blkio.'.$source.'.'.$counter] = "8:0 Read ".(PHP_INT_MAX - 1)."\n8:16 Read 2\n";
                $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-resource-', 0700), $files);
                $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($root): void {
                    $this->assertSame(['cpu_nsec' => 42], \pmssResourceLogReadCounters(1000, $root));
                });
            }
        }
    }

    public function testReadBlkioBytesFallsBackWhenBfqTotalIsUnrepresentable(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700).'/';
        $this->pmssWriteFile($root.'blkio.bfq.io_service_bytes_recursive', "8:0 Read ".(PHP_INT_MAX - 1)."\n8:16 Read 2\n");
        $this->pmssWriteFile($root.'blkio.throttle.io_service_bytes_recursive', "8:0 Read 12\n8:0 Write 34\n");

        $this->assertSame(
            ['read' => 12, 'write' => 34, 'source' => 'throttle'],
            \pmssResourceLogReadBlkioBytesWithSource($root, 'blkio.bfq.io_service_bytes_recursive', 'blkio.throttle.io_service_bytes_recursive')
        );
        $this->assertSame(\pmssResourceLogReadBlkioBytesWithSource($root, 'blkio.bfq.io_service_bytes_recursive', 'blkio.throttle.io_service_bytes_recursive'), \pmssResourceLogReadBlkioBytesWithSource($root));
        // Explicit filenames remain supported for callers supplying their own sources.
        $this->pmssWriteFile($root.'blkio.bfq.io_service_bytes', "8:0 Read 7\n8:0 Write 8\n");
        $this->assertSame(['read' => 7, 'write' => 8, 'source' => 'bfq'],
            \pmssResourceLogReadBlkioBytesWithSource($root, 'blkio.bfq.io_service_bytes', 'blkio.throttle.io_service_bytes'));
    }

    private function makeStatePath($previousPayload = null): string
    {
        $statePath = $this->pmssMakeTempDir('pmss-resource-', 0700).'/state.json';
        if ($previousPayload !== null) {
            $this->pmssWriteFile($statePath, is_array($previousPayload) ? (string) json_encode($previousPayload) : (string) $previousPayload);
        }

        return $statePath;
    }

    public function testEnsureDirRejectsRelative(): void
    {
        $this->assertTrue(!\pmssEnsureSafeDir('relative/path', 0700));
    }

    public function testEnsureDirCreatesDirectory(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $path = $root.'/state';
        $this->assertTrue(\pmssEnsureSafeDir($path, 0700));
        $this->assertTrue(is_dir($path));
    }

    public function testEnsureDirRejectsSymlink(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $link = $this->pmssCreateSymlinkedDirectoryOrSkip($root.'/target', $root.'/link', 0700)[1];
        $this->assertTrue(!\pmssEnsureSafeDir($link, 0700));
    }

    public function testEnsureDirRejectsSymlinkedParentDirectory(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        [$target, $symlinkedParent] = $this->pmssCreateSymlinkedDirectoryOrSkip($root.'/target', $root.'/state', 0700);

        $this->assertTrue(!\pmssEnsureSafeDir($symlinkedParent.'/daily', 0700));
        $this->assertTrue(!is_dir($target.'/daily'), 'must not create directories via symlinked parent');
    }

    public function testTimestampedAppendHelperAndCronConsumers(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $path = $root.'/resource.log';
        $this->assertTrue(\pmssAppendRootTimestampedLogEntry($path, ": 123\n"));
        $this->assertMatches('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}: 123\n$/', (string) file_get_contents($path));
    }

    public function testFiveMinuteLinkBudgetThresholdChecks(): void
    {
        $this->assertTrue(!\pmssResourceLogExceedsFiveMinuteLinkBudget(100, null));
        $this->assertTrue(!\pmssResourceLogExceedsFiveMinuteLinkBudget(200000000, 100.0));
        $this->assertTrue(\pmssResourceLogExceedsFiveMinuteLinkBudget(30000000000, 100.0));
    }

    public function testParseTrafficRuleReadsAcceptOwnerMatchLines(): void
    {
        $rule = \pmssTrafficParseOutputRule(
            '5 2048 ACCEPT all -- * * 0.0.0.0/0 185.148.0.0/22 owner UID match 1001'
        );

        $this->assertEquals(
            ['bytes' => 2048, 'destination' => '185.148.0.0/22', 'uid' => 1001],
            $rule
        );
    }

    public function testParseTrafficRuleRejectsHeadersAndMalformedOwnerMatches(): void
    {
        $cases = [
            'Chain OUTPUT (policy ACCEPT 2 packets, 512 bytes)',
            'pkts bytes target prot opt in out source destination',
            '5 2048 ACCEPT all -- * * 0.0.0.0/0 185.148.0.0/22 owner GID match 1001',
            '5 nope ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1001',
        ];

        foreach ($cases as $line) {
            $this->assertSame(null, \pmssTrafficParseOutputRule($line));
        }
    }

    public function testParseTrafficUsageAggregatesTrafficLocalnetsAndUnmatchedBytes(): void
    {
        $usage = implode("\n", [
            'Chain OUTPUT (policy ACCEPT 3 packets, 512 bytes)',
            'pkts bytes target prot opt in out source destination',
            '1 100 ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1000',
            '2 250 ACCEPT all -- * * 0.0.0.0/0 185.148.0.0/22 owner UID match 1000',
            '3 400 ACCEPT all -- * * 0.0.0.0/0 185.148.0.0/22 owner UID match 1001',
            '4 300 ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1001',
            '5 999 ACCEPT all -- * * 0.0.0.0/0 10.0.0.0/8 owner UID match 1001',
        ]);

        $parsed = \pmssTrafficParseOutputUsage($usage, ['185.148.0.0/22']);

        $this->assertEquals([1000 => 100, 1001 => 300], $parsed['traffic']);
        $this->assertEquals([1000 => 250, 1001 => 400], $parsed['local']);
        $this->assertEquals(512, $parsed['unmatched']);
    }

    public function testTrafficLogUsesSharedUsageParserInsteadOfTempFileGreps(): void
    {
        $listing = ['Chain OUTPUT (policy ACCEPT 3 packets, 512 bytes)', 'pkts bytes target prot opt in out source destination',
            '1 100 ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1001',
            '2 250 ACCEPT all -- * * 0.0.0.0/0 192.0.2.0/24 owner UID match 1001',
            '3 400 ACCEPT all -- * * 0.0.0.0/0 192.0.2.0/24 owner UID match 1002'];
        // The counters are listed, parsed by the shared parser and booked per account; no shell pipeline is involved.
        $run = $this->pmssRunTrafficCron('trafficLog', ['helper' => [], 'listing' => $listing, 'linkSpeed' => null]);
        $this->assertSame(0, $run['rc']);
        $this->assertSame(['traffic/fixtur01' => "T: 100\n", 'traffic/fixtur01-localnet' => "T: 250\n",
            'traffic/fixtur02-localnet' => "T: 400\n", 'traffic/unmatched-traffic' => "T: 512\n"], $run['logs']);
        $this->assertSame([['iptables-command', '/sbin/iptables -nvx -L OUTPUT'], ['iptables-command', '/sbin/iptables -Z OUTPUT']],
            array_values(array_filter($run['events'], static function (array $event): bool { return $event[0] === 'iptables-command' || $event[0] === 'shell'; })));

        // A sample above the five-minute link budget is reported and not booked; other accounts are unaffected.
        $listing[2] = '1 300000000 ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1001';
        $run = $this->pmssRunTrafficCron('trafficLog', ['helper' => [], 'listing' => $listing, 'linkSpeed' => 1.0]);
        $this->assertFalse(isset($run['logs']['traffic/fixtur01']));
        $this->assertSame("T: 400\n", $run['logs']['traffic/fixtur02-localnet']);
        $this->assertStringContainsString('User fixtur01 traffic exceeds 90% link max: 300000000', $run['logs']['traffic/error.log']);

        // The ingress log applies the same budget.
        $ingress = [1001 => ['ingress' => 5000, 'delta' => 100], 1002 => ['ingress' => 9, 'delta' => 300000000]];
        $run = $this->pmssRunTrafficCron('trafficIngressLog', ['ingress' => $ingress, 'linkSpeed' => 1.0]);
        $this->assertSame("T: 100\n", $run['logs']['ingress/fixtur01']);
        $this->assertFalse(isset($run['logs']['ingress/fixtur02']));
        $this->assertStringContainsString('User fixtur02 ingress exceeds 90% link max: 300000000', $run['logs']['ingress/error.log']);
    }

    public function testTrafficOutputUsageCollectorListsBeforeReset(): void
    {
        $commands = [];
        $usage = \pmssTrafficCollectOutputUsage(
            static function (string $command, array &$output, int &$rc) use (&$commands): void {
                $commands[] = $command;
                if ($command === '/sbin/iptables -nvx -L OUTPUT') {
                    $output = [
                        'Chain OUTPUT (policy ACCEPT 1 packets, 123 bytes)',
                        '1 111 MARK all -- * * 0.0.0.0/0 0.0.0.0/0 MARK set 0x1',
                        '1 100 ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1000',
                    ];
                    $rc = 0;
                    return;
                }

                $output = [];
                $rc = $command === '/sbin/iptables -Z OUTPUT' ? 0 : 127;
            }
        );

        $this->assertSame(['/sbin/iptables -nvx -L OUTPUT', '/sbin/iptables -Z OUTPUT'], $commands);
        $this->assertTrue(is_string($usage));
        $this->assertStringContainsAndOmitsStrings(['Chain OUTPUT (policy ACCEPT 1 packets, 123 bytes)',
            'owner UID match 1000'], [' MARK '], $usage);
    }

    public function testTrafficOutputUsageCollectorDoesNotResetAfterListFailure(): void
    {
        $commands = [];
        $warnings = [];
        $usage = \pmssTrafficCollectOutputUsage(
            static function (string $command, array &$output, int &$rc) use (&$commands): void {
                $commands[] = $command;
                $output = [];
                $rc = 4;
            },
            $this->pmssMakeArrayLogger($warnings)
        );

        $this->assertSame(null, $usage);
        $this->assertSame(['/sbin/iptables -nvx -L OUTPUT'], $commands);
        $this->assertSame(['Failed to list iptables OUTPUT counters before reset (rc=4).'], $warnings);
    }

    public function testTrafficOutputUsageCollectorDoesNotResetEmptyListings(): void
    {
        $commands = [];
        $warnings = [];
        $usage = \pmssTrafficCollectOutputUsage(
            static function (string $command, array &$output, int &$rc) use (&$commands): void {
                $commands[] = $command;
                $output = ['  ', '1 111 MARK all -- * * 0.0.0.0/0 0.0.0.0/0 MARK set 0x1'];
                $rc = 0;
            },
            $this->pmssMakeArrayLogger($warnings)
        );

        $this->assertSame(null, $usage);
        $this->assertSame(['/sbin/iptables -nvx -L OUTPUT'], $commands);
        $this->assertSame(['iptables OUTPUT counter listing returned no usable rows; counters were not reset.'], $warnings);
    }

    public function testTrafficOutputUsageCollectorWarnsButReturnsUsageWhenResetFails(): void
    {
        $warnings = [];
        $usage = \pmssTrafficCollectOutputUsage(
            static function (string $command, array &$output, int &$rc): void {
                if ($command === '/sbin/iptables -nvx -L OUTPUT') {
                    $output = ['Chain OUTPUT (policy ACCEPT 1 packets, 222 bytes)'];
                    $rc = 0;
                    return;
                }

                $output = [];
                $rc = 7;
            },
            $this->pmssMakeArrayLogger($warnings)
        );

        $this->assertSame('Chain OUTPUT (policy ACCEPT 1 packets, 222 bytes)', $usage);
        $this->assertSame(['Failed to zero iptables OUTPUT counters after collection (rc=7).'], $warnings);
    }

    public function testUserValidationRejectsUppercase(): void
    {
        $this->assertTrue(!\pmssResourceUserIsValid('Fixtur01'));
    }

    public function testManagedUidLookupRejectsInvalidUser(): void
    {
        $this->assertSame(null, \pmssResourceLogLookupManagedUid('Fixtur01'));
    }

    public function testManagedUserUidsRejectsMalformedNamesAndNonpositiveResolverResults(): void
    {
        $resolved = [];
        $users = ['fixtur01', 'www-data', '', 'Fixtur01', '../etc', "bad\nname", "bad\0name", 'fixtur02', 'fixtur03'];
        $uids = ['fixtur01' => 1001, 'www-data' => 33, 'fixtur02' => 0, 'fixtur03' => -1];
        $result = \pmssResourceLogManagedUserUids(
            ['www-data'],
            static function (array $additional) use ($users): array { return $users; },
            static function (string $user) use (&$resolved, $uids): int {
                $resolved[] = $user;
                return $uids[$user];
            }
        );

        $this->assertSame(['fixtur01' => 1001, 'www-data' => 33], $result);
        $this->assertSame(['fixtur01', 'www-data', 'fixtur02', 'fixtur03'], $resolved);
    }

    public function testReadCountersHandlesSystemctlOutputScenarios(): void
    {
        foreach ([
            [
                [
                    'IOReadBytes=11', 'IOWriteBytes=22',
                    'IOReadOperations=33', 'IOWriteOperations=44',
                    'CPUUsageNSec=55', 'MemoryCurrent=66', 'TasksCurrent=77',
                ],
                ['io_read' => 11, 'io_write' => 22, 'io_read_ops' => 33, 'io_write_ops' => 44, 'cpu_nsec' => 55, 'memory' => 66, 'tasks' => 77],
            ],
            [
                ['IOReadBytes=11', 'IOWriteBytes=22', 'CPUUsageNSec=55', 'MemoryCurrent=66'],
                null,
            ],
            [
                [
                    'IOReadBytes=11', 'IOWriteBytes=22',
                    'CPUUsageNSec=55', 'MemoryCurrent=66', 'TasksCurrent=77',
                ],
                ['io_read_ops' => 0, 'io_write_ops' => 0],
            ],
            [
                ['IOReadBytes=11', 'IOWriteBytes=22', 'CPUUsageNSec=55', 'MemoryCurrent=oops', 'TasksCurrent=77'],
                null,
            ],
        ] as [$outputLines, $expected]) {
            // Pin v2 so the systemd-property path is exercised regardless of the host's real hierarchy.
            $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v2'], function () use ($outputLines, $expected): void {
                $this->pmssWithPathPrefix(
                    $this->pmssMakeLineOutputStub('systemctl', $outputLines, 'pmss-resource-systemctl-'),
                    function () use ($expected): void {
                        $counters = \pmssResourceLogReadCounters(1000);
                        if ($expected === null) {
                            $this->assertSame(null, $counters);
                            return;
                        }

                        $this->assertTrue(is_array($counters));
                        foreach ($expected as $field => $value) {
                            $this->assertEquals($value, $counters[$field]);
                        }
                    }
                );
            });
        }
    }

    public function testReadMemoryBreakdownParsesMemoryStat(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $path = $root.'/user.slice/user-1000.slice';
        $this->pmssWriteFiles($path, ['memory.stat' => "anon\t123\nslab 999\nfile 456\nanon 777 extra\nfile 888\t999\nfile\n"]);

        $breakdown = \pmssResourceLogReadMemoryBreakdown(1000, $root);

        $this->assertEquals(['memory_anon' => 123, 'memory_file' => 456], $breakdown);
    }

    public function testReadMemoryBreakdownReturnsNullWhenFieldsMissing(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $path = $root.'/user.slice/user-1000.slice';
        $this->pmssWriteFiles($path, ['memory.stat' => "anon 123\nslab 456\n"]);

        $this->assertTrue(\pmssResourceLogReadMemoryBreakdown(1000, $root) === null);
    }

    public function testUpdateStateCreatesStateWhenMissing(): void
    {
        $statePath = $this->makeStatePath();
        $counters = $this->makeCounters(10, 20, 30, 4096, 7);

        $result = \pmssResourceLogUpdateState($statePath, $counters);

        $this->assertDeltaFields($result, ['io_read' => 10, 'io_write' => 20, 'io_read_ops' => 0, 'io_write_ops' => 0, 'cpu_nsec' => 30]);
        $this->assertEquals(4096, $result['state']['memory']);
        $this->assertEquals(7, $result['state']['tasks']);
        $this->assertTrue($result['state']['ts'] > 0);
        $this->assertTrue(is_file($statePath));
    }

    public function testUpdateStatePersistsMemoryBreakdownWhenAvailable(): void
    {
        $statePath = $this->makeStatePath();
        $counters = $this->makeCounters(10, 20, 30, 4096, 7) + ['memory_anon' => 1024, 'memory_file' => 2048];

        $result = \pmssResourceLogUpdateState($statePath, $counters);

        $this->assertEquals(1024, $result['state']['memory_anon']);
        $this->assertEquals(2048, $result['state']['memory_file']);
    }

    public function testUpdateStateComputesDeltaFromPrevious(): void
    {
        $statePath = $this->makeStatePath([
            'io_read' => 5,
            'io_write' => 2,
            'io_read_ops' => 10,
            'io_write_ops' => 20,
            'cpu_nsec' => 100,
            'memory' => 1,
            'tasks' => 1,
            'ts' => 123,
        ]);

        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(8, 12, 150, 2048, 3, 16, 29));

        $this->assertDeltaFields($result, ['io_read' => 3, 'io_write' => 10, 'io_read_ops' => 6, 'io_write_ops' => 9, 'cpu_nsec' => 50]);
        $state = $this->pmssReadJsonArrayFile($statePath, []);
        $this->assertEquals(8, $state['io_read']);
        $this->assertEquals(12, $state['io_write']);
        $this->assertEquals(16, $state['io_read_ops']);
        $this->assertEquals(29, $state['io_write_ops']);
        $this->assertEquals(150, $state['cpu_nsec']);
        $this->assertEquals(2048, $state['memory']);
        $this->assertEquals(3, $state['tasks']);
    }

    public function testUpdateStateHandlesCounterReset(): void
    {
        $statePath = $this->makeStatePath([
            'io_read' => 100,
            'io_write' => 200,
            'cpu_nsec' => 300,
            'memory' => 1,
            'tasks' => 1,
            'ts' => 1,
        ]);

        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(10, 20, 30, 1024, 2));

        $this->assertDeltaFields($result, ['io_read' => 10, 'io_write' => 20, 'cpu_nsec' => 30]);
    }

    public function testUpdateStateSuppressesImplausibleIoDeltas(): void
    {
        $statePath = $this->makeStatePath([
            'io_read' => 10,
            'io_write' => 20,
            'io_read_ops' => 30,
            'io_write_ops' => 40,
            'cpu_nsec' => 50,
            'ts' => 1,
        ]);

        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(
            PHP_INT_MAX,
            PHP_INT_MAX,
            60,
            1024,
            2,
            PHP_INT_MAX,
            PHP_INT_MAX
        ));

        $this->assertDeltaFields($result, ['io_read' => 0, 'io_write' => 0, 'io_read_ops' => 0, 'io_write_ops' => 0, 'cpu_nsec' => 10]);
    }

    public function testUpdateStateTreatsResetAsDeltaOnlyWhenPlausible(): void
    {
        $statePath = $this->makeStatePath([
            'io_read_ops' => PMSS_RESOURCE_LOG_MAX_INTERVAL_IO_OPS + 2000,
            'io_write_ops' => 2000,
            'ts' => 1,
        ]);

        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(
            1,
            1,
            1,
            1024,
            2,
            PMSS_RESOURCE_LOG_MAX_INTERVAL_IO_OPS + 1,
            20
        ));

        $this->assertDeltaFields($result, ['io_read_ops' => 0, 'io_write_ops' => 20]);
    }

    public function testUpdateStateHandlesInvalidJson(): void
    {
        $statePath = $this->makeStatePath('{invalid json}');

        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(4, 5, 6, 2048, 1));

        $this->assertDeltaFields($result, ['io_read' => 4, 'io_write' => 5, 'cpu_nsec' => 6]);
    }

    public function testUpdateStateIgnoresMalformedPreviousCounterFields(): void
    {
        $statePath = $this->makeStatePath([
            'io_read' => ['bad'],
            'io_write' => true,
            'cpu_nsec' => '12ns',
            'memory' => 1,
            'tasks' => 1,
            'ts' => 1,
        ]);
        $result = null;

        $this->pmssAssertNoPhpWarnings(function () use (&$result, $statePath): void {
            $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(10, 20, 30, 1024, 2));
        });

        $this->assertDeltaFields($result, ['io_read' => 10, 'io_write' => 20, 'cpu_nsec' => 30]);
    }

    public function testUpdateStateDefaultsMissingCountersWithoutWarnings(): void
    {
        $statePath = $this->makeStatePath();
        $result = null;

        $this->pmssAssertNoPhpWarnings(function () use (&$result, $statePath): void {
            $result = \pmssResourceLogUpdateState($statePath, ['memory' => 2048, 'tasks' => 3]);
        });

        $this->assertDeltaFields($result, ['io_read' => 0, 'io_write' => 0, 'cpu_nsec' => 0]);
        $this->assertEquals(2048, $result['state']['memory']);
        $this->assertEquals(3, $result['state']['tasks']);
    }

    public function testCounterStateUpdateDefaultsMissingDeltaFieldsWithoutWarnings(): void
    {
        $statePath = $this->makeStatePath();
        $result = null;

        $this->pmssAssertNoPhpWarnings(function () use (&$result, $statePath): void {
            $result = \pmssCounterStateUpdate($statePath, ['io_read' => 9], ['io_read', 'io_write']);
        });

        $this->assertDeltaFields($result, ['io_read' => 9, 'io_write' => 0]);
    }

    public function testUpdateStateRejectsUnwritableStatePaths(): void
    {
        foreach ([$this->pmssMakeTempDir('pmss-resource-', 0700).'/missing/state.json', 'relative/state.json'] as $statePath) {
            $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(9, 8, 7, 512, 1));

            $this->assertDeltaFields($result, ['io_read' => 9, 'io_write' => 8, 'cpu_nsec' => 7]);
            $this->assertTrue(!is_file($statePath));
        }
    }

    public function testUpdateStateRejectsSymlinkStatePath(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $target = $this->pmssWriteFile($root.'/target.json', json_encode(['io_read' => 1]));
        $statePath = $root.'/state.json';
        $this->pmssCreateSymlinkOrSkip($target, $statePath);

        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(9, 8, 7, 512, 1));

        $this->assertDeltaFields($result, ['io_read' => 9, 'io_write' => 8, 'cpu_nsec' => 7]);
        $this->assertEquals(['io_read' => 1], $this->pmssReadJsonArrayFile($target, []));
    }

    public function testUpdateStateRejectsSymlinkedParentDirectory(): void
    {
        $root = $this->pmssMakeTempDir('pmss-resource-', 0700);
        $targetDir = $root.'/target';
        $this->pmssEnsureDir($targetDir, 0700);

        $stateDir = $root.'/state';
        $this->pmssCreateSymlinkOrSkip($targetDir, $stateDir);

        $statePath = $stateDir.'/user.json';
        $result = \pmssResourceLogUpdateState($statePath, $this->makeCounters(9, 8, 7, 512, 1));

        $this->assertDeltaFields($result, ['io_read' => 9, 'io_write' => 8, 'cpu_nsec' => 7]);
        $this->assertTrue(!is_file($targetDir.'/user.json'), 'must not write state via symlinked parent');
    }
}
