<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ResourceSnapshotTest extends TestCase
{
    public function testSnapshotCronDelegatesToSharedResourceReaders(): void
    {
        $runtime = $this->pmssMakeTempDir('pmss-resource-snapshot-');
        $day = static function (string $value): array { return ['raw' => ['day' => $value]]; };
        // fixtur01 has a stored payload; fixtur02 only raw log lines; fixtur03 neither.
        $this->pmssWriteSerializedFixture($runtime.'/resourceStats/fixtur01', ['memory' => $day('1024'), 'tasks' => $day('3'), 'io_read' => $day('1'),
            'io_write' => $day('2'), 'io_read_ops' => $day('3'), 'io_write_ops' => $day('4'), 'cpu' => $day('5'), 'ram_hours' => $day('6.5')]);
        $this->pmssWriteFile($runtime.'/resources/fixtur02', date('Y-m-d H:i:s', time() - 600)." 1000 2000 3000 4096 3\n".date('Y-m-d H:i:s', time() - 300)." 1100 2100 3100 4096 3\n");
        $source = $this->pmssReadRepoFile('scripts/cron/resourceSnapshot.php');
        $source = preg_replace('/^require_once [^\n]+;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $script = 'namespace ResourceSnapshotFixture;'
            .'foreach (array("resources.php", "resources/log.php", "runtime/snapshot.php") as $lib) require_once '.var_export($this->pmssRepoPath('scripts/lib/'), true).'.$lib;'
            .'function pmssRunCliEntrypoint($file, $main) {}'
            .'function pmssResourceLogManagedUserUids() { return array("fixtur01" => 1001, "fixtur02" => 1002, "fixtur03" => 1003); }'
            .'function pmssRunSnapshotLogTask($file, $envKey, $defaultLog, $callback) {'
            .' $handle = fopen("php://temp", "w+"); $callback($handle, "T"); rewind($handle); echo stream_get_contents($handle); fclose($handle); return 0; }'
            .'eval('.var_export('namespace ResourceSnapshotFixture; use resourceStatistics;'.$source, true).'); pmssResourceSnapshotRun();';
        $run = $this->pmssExecInlinePhp($script, ['PMSS_RUNTIME_DIR' => $runtime, 'PMSS_RESOURCE_DIR' => $runtime.'/resources']);
        $lines = $run['lines'];
        $this->assertSame(3, count($lines), $run['output']);
        $this->assertSame('T 1001 1 2 5 1024 6.5000 3.00 3 4', $lines[0]);
        $this->assertMatches('/^T 1002 \d+ \d+ \d+ \d+ [\d.]+ [\d.]+ \d+ \d+$/', $lines[1]);
        $this->assertSame('T WARN resource_missing user=fixtur03', $lines[2]);
    }
    public function testRootCronSchedulesResourceJobs(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings(
            'etc/seedbox/config/root.cron',
            [
                '*/5 * * * *   root    /scripts/cron/resourceLog.php >> /var/log/pmss/resourceLog.log 2>&1',
                '0 0 * * *   root    /scripts/cron/resourceSnapshot.php >/dev/null 2>&1',
                '25,55 * * * *   root    /bin/sleep 30; /scripts/cron/resourceStats.php >> /var/log/pmss/resourceStats.log 2>&1',
            ]
        );
    }

    public function testLogrotateKeepsResourceDailyRootOnly(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings(
            'etc/seedbox/config/template.logrotate.pmss',
            ['/var/log/pmss/resource-daily.log', 'rotate 120', 'compress', 'delaycompress', 'create 0600 root root']
        );
    }
}
