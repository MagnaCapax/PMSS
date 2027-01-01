<?php
/** Shared in-memory fio boundary fixtures, report execution and fixed success observations. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/CaseRowsTestCase.php';
require_once __DIR__.'/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/inputFixture.php';

abstract class StorageBenchmarkFioTestCase extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;
    /** Expected command bytes; callers supply already-quoted text and independently expected numbers. */
    protected const FIO_COMMAND = "fio --output-format=json --output '/fixture/fio.json' --name=%s"
        ." --filename='/fixture/data' --size=%d --time_based=1 --runtime=%d --rw=%s"
        .' --ioengine=libaio --iodepth=%d --numjobs=%d --direct=%d --group_reporting=1';

    /** Keep quoting policy local while sharing the output acquisition and baseline job. */
    protected function pmssFioFixture(string $namespace, string $setup, array $job = [
        'name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1,
    ]): string {
        return $this->pmssObservationLibraryFixture($namespace, 'scripts/lib/storageBenchmark.php', $setup
            .'require_once '.var_export(__DIR__.'/inputFixture.php', true).';'.<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { $GLOBALS['events'][] = 'allocate'; return '/fixture/fio.json'; }
function runCommand($command, $verbose) { $GLOBALS['events'][] = ['execute', $command, $verbose]; return 0; }
function file_get_contents($path) { $GLOBALS['events'][] = 'read'; return '{"jobs":[{"read":{"iops":2}}]}'; }
function unlink($path) { $GLOBALS['events'][] = 'unlink'; return true; }
/** Observe each invocation independently; callers retain inputs, quoting probes and assertions. */
function fioObserve($file, $size, $runtime, $job) { return operationObserve(__NAMESPACE__.'\\fioRun', [$file, $size, $runtime, $job]); }
PHP
        , ['operationObserve'], ['storageBenchmark/fio.php']).'$job = '.var_export($job, true).';';
    }

    /** Fix the fake measurement shape; callers independently specify command bytes and events. */
    protected function pmssFioSuccess(array $events): array
    {
        return [['ok' => true, 'result' => ['read_bw_MBps' => 0, 'write_bw_MBps' => 0,
            'read_iops' => 2, 'write_iops' => 0, 'read_p95_ms' => 0, 'write_p95_ms' => 0,
            'raw' => ['jobs' => [['read' => ['iops' => 2]]]]]], $events];
    }
}
