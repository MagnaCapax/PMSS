<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 3).'/util/safeRootCleanup.php';

class RootCleanupCharacterizationTest extends FunctionObservationTestCase
{
    /** Pin discovery order independently of cleanup results and apply-mode actions. */
    private const DISCOVERY_TRACE = [['scan', '/var/log', \FilesystemIterator::SKIP_DOTS],
        ['walk', \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD],
        ['glob', '/var/log/atop/atop_*'], ['glob', '/var/tmp/mkinitramfs_*'],
        ['command', "du -sb '/var/tmp/mkinitramfs_fixture' 2>/dev/null"],
        ['command', "du -sb '/var/cache/apt/archives' 2>/dev/null"],
        ['command', "du -sb '/var/log/journal' 2>/dev/null"]];

    /** Default discovery keeps its estimates and never reaches deletion or auditing. */
    public function testDefaultDryRunAndQuietOutput(): void
    {
        $result = $this->cleanupRun([]);
        $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => "DRY-RUN — root use 95% (500B free). Freeable estimate:\n"
            .$this->byteTable(['apt_cache' => '1.0K', 'journald' => '100.0M', 'rotated_logs' => '20B',
                'atop_logs' => '30B', 'distupgrade_tmp' => '50B', 'TOTAL' => '100.0M'])
            ."Run with --apply to reclaim (whitelist-only).\n", 'trace' => self::DISCOVERY_TRACE], $result);
        $quiet = $this->cleanupRun(['--quiet']);
        $this->pmssAssertArraySubsetSame(['output' => '', 'trace' => $result['trace']], $quiet);
    }

    /** The journald estimate sizes the default namespace only: per-user namespaces are never vacuumed. */
    public function testJournaldEstimateExcludesPerUserNamespaces(): void
    {
        $id = str_repeat('ab', 16);
        $result = $this->cleanupRun([], ['machineId' => $id, 'defaultJournalBytes' => 262144000]);
        $this->assertSame(0, $result['rc']);
        $this->assertTrue(strpos($result['output'], $this->byteTable(['apt_cache' => '1.0K', 'journald' => '50.0M'])) !== false,
            $result['output']);
        $this->assertTrue(in_array(['command', "du -sb '/var/log/journal/{$id}' 2>/dev/null"], $result['trace'], true));
        $this->assertTrue(!in_array(['command', "du -sb '/var/log/journal' 2>/dev/null"], $result['trace'], true));
    }

    /** Apply preserves command bytes/order, audit key order, measured totals and human output. */
    public function testApplyTraceAndAuditPayload(): void
    {
        $result = $this->cleanupRun(['--apply']);
        $this->assertSame(0, $result['rc']);
        $freed = ['apt_cache' => 1024, 'journald' => 104857600, 'rotated_logs' => 20,
            'atop_logs' => 30, 'distupgrade_tmp' => 50];
        $this->assertSame("Reclaimed 100.0M — root 95% -> 80%.\n"
            .$this->byteTable(['apt_cache' => '1.0K', 'journald' => '100.0M', 'rotated_logs' => '20B',
                'atop_logs' => '30B', 'distupgrade_tmp' => '50B']), $result['output']);
        $entry = ['ts' => '2026-01-01T00:00:00+00:00', 'tool' => 'safeRootCleanup', 'host' => 'fixture.example',
            'root_use_pct_before' => 95, 'root_use_pct_after' => 80, 'freed_bytes' => $freed,
            'freed_total' => array_sum($freed), 'rotated_files_removed' => 1, 'atop_files_removed' => 1,
            'log_days' => 3, 'journal_mb' => 200];
        $this->assertSame(array_merge(self::DISCOVERY_TRACE, [
            ['command', "du -sb '/var/cache/apt/archives' 2>/dev/null"],
            ['command', 'apt-get clean 2>/dev/null'],
            ['command', "du -sb '/var/cache/apt/archives' 2>/dev/null"],
            ['command', "du -sb '/var/log/journal' 2>/dev/null"],
            ['command', "journalctl --vacuum-size='200M' 2>/dev/null"],
            ['command', "du -sb '/var/log/journal' 2>/dev/null"],
            ['unlink', '/var/log/syslog.1'], ['unlink', '/var/log/atop/atop_20260101'],
            ['command', "rm -rf '/var/tmp/mkinitramfs_fixture' 2>/dev/null"],
            ['exists', '/var/tmp/mkinitramfs_fixture'],
            ['audit-directory', '/var/log/pmss', 0755],
            ['audit-path', '/var/log/pmss/safe-root-cleanup.jsonl'],
            ['json', '/var/log/pmss/safe-root-cleanup.jsonl', $entry],
        ]), $result['trace']);
        $quiet = $this->cleanupRun(['--apply', '--quiet']);
        $this->pmssAssertArraySubsetSame(['output' => '', 'trace' => $result['trace']], $quiet);
    }

    /** A low-use refusal happens before scans; force and unknown capacity retain their gates. */
    public function testRootUseGateAndForce(): void
    {
        foreach ([[], ['--quiet']] as $args) {
            $result = $this->cleanupRun(array_merge(['--apply'], $args), ['free' => 5000]);
            $this->pmssAssertArraySubsetSame([
                'trace' => [], 'output' => $args === [] ? "Root use 50% < --min-pct 90%: nothing to do (use --force to override).\n" : '',
            ], $result);
        }
        $forced = $this->cleanupRun(['--apply', '--force', '--quiet'], ['free' => 5000]);
        $this->assertSame(50, $this->jsonEntry($forced)['root_use_pct_before']);
        $unknown = $this->cleanupRun(['--apply'], ['total' => 0]);
        $this->pmssAssertArraySubsetSame(['trace' => [], 'output' => "Root use 0% < --min-pct 90%: nothing to do (use --force to override).\n"], $unknown);
    }

    /** Failed removals and post-scan redirects earn no bytes; candidate counts remain legacy counts. */
    public function testRemovalFailuresAndChangedPaths(): void
    {
        $paths = ['/var/log/syslog.1', '/var/log/atop/atop_20260101', '/var/tmp/mkinitramfs_fixture'];
        foreach ([
            ['unlinkFailures' => array_slice($paths, 0, 2), 'scratchRemains' => true],
            ['redirectAfterScan' => array_fill_keys($paths, '/home/fixtur01/data')],
            ['redirectAfterScan' => array_fill_keys($paths, false)],
        ] as $options) {
            $result = $this->cleanupRun(['--apply', '--quiet'], $options);
            $entry = $this->jsonEntry($result);
            $this->pmssAssertArraySubsetSame(['freed_bytes' => ['apt_cache' => 1024, 'journald' => 104857600, 'rotated_logs' => 0,
                'atop_logs' => 0, 'distupgrade_tmp' => 0], 'rotated_files_removed' => 1, 'atop_files_removed' => 1], $entry);
            if (isset($options['redirectAfterScan'])) {
                $this->assertSame([], array_values(array_filter($result['trace'], static function ($event): bool {
                    return $event[0] === 'unlink' || ($event[0] === 'command' && strpos($event[1], 'rm -rf ') === 0);
                })));
            }
        }
        $growth = $this->jsonEntry($this->cleanupRun(['--apply', '--quiet'], ['aptAfter' => 2048, 'journalAfter' => 419430400]));
        $this->pmssAssertArraySubsetSame(['apt_cache' => 0, 'journald' => 0], $growth['freed_bytes']);
    }

    /** Audit guards short-circuit only JSONL; the guard that refused is the last audit step recorded. */
    public function testAuditFailuresAndOptionMinimums(): void
    {
        foreach (['auditDirectoryFailure', 'auditUnsafe', 'auditWriteFailure'] as $failure) {
            $result = $this->cleanupRun(['--apply', '--quiet'], [$failure => true]);
            $kinds = array_column($result['trace'], 0);
            $this->assertSame(['auditDirectoryFailure' => 'audit-directory', 'auditUnsafe' => 'audit-path',
                'auditWriteFailure' => 'json'][$failure], end($kinds));
            $this->assertSame($failure === 'auditWriteFailure', in_array('json', $kinds, true));
            $this->assertSame($failure !== 'auditDirectoryFailure', in_array('audit-path', $kinds, true));
        }
        $result = $this->cleanupRun(['--apply', '--quiet', '--log-days=0', '--journal-mb=0', '--json=/fixture/audit.jsonl']);
        $entry = $this->jsonEntry($result);
        $this->pmssAssertArraySubsetSame(['log_days' => 1, 'journal_mb' => 50], $entry);
        $this->assertTrue(in_array(['command', "journalctl --vacuum-size='50M' 2>/dev/null"], $result['trace'], true));
        $this->assertTrue(in_array(['audit-path', '/fixture/audit.jsonl'], $result['trace'], true));
    }

    /** Empty glob scans, a missing log root and fresh atop samples keep their discovery results. */
    public function testDiscoveryFallbacks(): void
    {
        foreach ([['empty' => true], ['missingLogs' => true, 'mtime' => 1000000, 'missingFiles' => true],
            ['redirects' => array_fill_keys(['/var/log/syslog.1', '/var/log/atop/atop_20260101',
                '/var/tmp/mkinitramfs_fixture'], '/home/fixtur01/data')],
        ] as $options) {
            $entry = $this->jsonEntry($this->cleanupRun(['--apply', '--quiet'], $options));
            $this->pmssAssertArraySubsetSame(['rotated_files_removed' => 0, 'atop_files_removed' => 0], $entry);
        }
        foreach ([740800 => 1, 740801 => 0] as $mtime => $count) {
            $entry = $this->jsonEntry($this->cleanupRun(['--apply', '--quiet'], ['mtime' => $mtime, 'rotatedMtime' => $mtime]));
            $this->pmssAssertArraySubsetSame(['rotated_files_removed' => $count, 'atop_files_removed' => $count], $entry);
        }
    }

    /** Security logs files for the last-tier tests: path => size, and path => mtime (oldest first by mtime). */
    private const SECURITY_FIXTURE = [
        'files' => ['/var/log/auth.log.92.gz' => 300, '/var/log/auth.log.50.gz' => 300, '/var/log/wtmp.1' => 300,
            '/var/log/auth.log.1' => 300, '/var/log/daemon.log.1' => 20],
        'mtimes' => ['/var/log/auth.log.92.gz' => 100, '/var/log/auth.log.50.gz' => 200, '/var/log/wtmp.1' => 250,
            '/var/log/auth.log.1' => 300],
    ];

    private function unlinked(array $result): array
    {
        return array_column(array_filter($result['trace'], static function ($event): bool {
            return $event[0] === 'unlink';
        }), 1);
    }

    /** Root stays under the floor after the other classes: security logs are not touched, only previewed. */
    public function testSecurityLogsSurviveWhenOtherClassesFreeEnough(): void
    {
        $fixture = self::SECURITY_FIXTURE;
        $options = ['extraFiles' => $fixture['files'], 'mtimes' => $fixture['mtimes']];
        $result = $this->cleanupRun(['--apply', '--quiet'], $options);
        $this->assertSame(['/var/log/syslog.1', '/var/log/daemon.log.1', '/var/log/atop/atop_20260101'], $this->unlinked($result));
        $entry = $this->jsonEntry($result);
        $this->assertFalse(array_key_exists('security_logs_removed', $entry));
        $this->assertFalse(array_key_exists('security_logs', $entry['freed_bytes']));
        $this->pmssAssertArraySubsetSame(['rotated_files_removed' => 2, 'atop_files_removed' => 1], $entry);
        $this->assertSame([], array_values(array_filter($result['trace'], static function ($event): bool {
            return $event[0] === 'stderr';
        })));
        // Dry run: the security files are named as last resort, outside the table and TOTAL.
        $dry = $this->cleanupRun([], $options);
        $this->assertSame("DRY-RUN — root use 95% (500B free). Freeable estimate:\n"
            .$this->byteTable(['apt_cache' => '1.0K', 'journald' => '100.0M', 'rotated_logs' => '40B',
                'atop_logs' => '30B', 'distupgrade_tmp' => '50B', 'TOTAL' => '100.0M'])
            ."Last resort only, oldest first, while root use stays >= 90% after the above: security_logs 1.2K\n"
            ."Run with --apply to reclaim (whitelist-only).\n", $dry['output']);
    }

    /** Still above the floor after every other class: security logs go oldest first and stop once below it. */
    public function testSecurityLogsGoLastOldestFirstAndStopBelowTheFloor(): void
    {
        $fixture = self::SECURITY_FIXTURE;
        $result = $this->cleanupRun(['--apply', '--quiet'], ['extraFiles' => $fixture['files'], 'mtimes' => $fixture['mtimes'], 'freeAfter' => 500]);
        // Tier one in discovery order first, then the two oldest security logs; the two newest survive.
        $this->assertSame(['/var/log/syslog.1', '/var/log/daemon.log.1', '/var/log/atop/atop_20260101',
            '/var/log/auth.log.92.gz', '/var/log/auth.log.50.gz'], $this->unlinked($result));
        $kinds = array_column($result['trace'], 0);
        $this->assertTrue(array_search('exists', $kinds, true) < array_search('stderr', $kinds, true), 'security logs only after the scratch removal');
        $stderr = array_column(array_filter($result['trace'], static function ($event): bool {
            return $event[0] === 'stderr';
        }), 1);
        $this->assertSame(2, count($stderr));
        $this->assertStringContainsString('removed security log /var/log/auth.log.92.gz (300 bytes', $stderr[0]);
        $this->assertStringContainsString('removed security log /var/log/auth.log.50.gz (300 bytes', $stderr[1]);
        $this->assertStringContainsString('root use 95% >= 90%', $stderr[0]);
        $entry = $this->jsonEntry($result);
        $this->assertSame([['/var/log/auth.log.92.gz' => [300, 100], '/var/log/auth.log.50.gz' => [300, 200]], 600, 89],
            [$entry['security_logs_removed'], $entry['freed_bytes']['security_logs'], $entry['root_use_pct_after']]);
        $this->assertSame('security_logs_removed', array_keys($entry)[count($entry) - 1], 'additive key comes last');
    }

    /** Emergency that nothing else relieves: every rotated security log goes, live ones never. */
    public function testEmergencyRemovesAllRotatedSecurityLogsButNeverLiveOnes(): void
    {
        // ADR 0390: the kernel log is a security log too, so its rotated generation is last tier and the live file is kept.
        $files = ['/var/log/auth.log' => 5000, '/var/log/wtmp' => 5000, '/var/log/btmp' => 5000, '/var/log/lastlog' => 5000, '/var/log/kern.log' => 5000,
            '/var/log/auth.log.1' => 11, '/var/log/btmp.1' => 12, '/var/log/users.jsonl.1.gz' => 13, '/var/log/pmss/users.log.2.gz' => 14,
            '/var/log/kern.log.1' => 15];
        $result = $this->cleanupRun(['--apply', '--quiet'], ['extraFiles' => $files, 'freeAfter' => 500]);
        $unlinked = $this->unlinked($result);
        sort($unlinked);
        $this->assertSame(['/var/log/atop/atop_20260101', '/var/log/auth.log.1', '/var/log/btmp.1', '/var/log/kern.log.1',
            '/var/log/pmss/users.log.2.gz', '/var/log/syslog.1', '/var/log/users.jsonl.1.gz'], $unlinked);
        $this->assertSame(5, count($this->jsonEntry($result)['security_logs_removed']));
        $this->assertSame(11 + 12 + 13 + 14 + 15, $this->jsonEntry($result)['freed_bytes']['security_logs']);
    }

    /** The floor never drops below 90 whatever --min-pct says, and a below-floor root never reaches the last tier. */
    public function testLowMinPctCannotPullSecurityLogsIntoTheFirstTier(): void
    {
        $fixture = self::SECURITY_FIXTURE;
        $result = $this->cleanupRun(['--apply', '--force', '--quiet', '--min-pct=0'],
            ['extraFiles' => $fixture['files'], 'mtimes' => $fixture['mtimes'], 'free' => 5000, 'freeAfter' => 5000]);
        $this->assertSame(['/var/log/syslog.1', '/var/log/daemon.log.1', '/var/log/atop/atop_20260101'], $this->unlinked($result));
        $this->assertSame(50, $this->jsonEntry($result)['root_use_pct_after']);
    }

    /** The per-file gate still holds in the last tier: a path redirected after discovery is not unlinked. */
    public function testSecurityLogRedirectedAfterScanIsNotRemoved(): void
    {
        $fixture = self::SECURITY_FIXTURE;
        $redirect = array_fill_keys(array_keys($fixture['mtimes']), '/home/fixtur01/data');
        $result = $this->cleanupRun(['--apply', '--quiet'], ['extraFiles' => $fixture['files'], 'mtimes' => $fixture['mtimes'],
            'freeAfter' => 500, 'redirectAfterScan' => $redirect]);
        $entry = $this->jsonEntry($result);
        $this->assertFalse(array_key_exists('security_logs_removed', $entry));
        foreach (array_keys($fixture['mtimes']) as $path) {
            $this->assertFalse(in_array($path, $this->unlinked($result), true), $path);
        }
    }

    /** Preserve unit boundaries, rounding and the legacy signed-byte representation. */
    public function testHumanByteBoundaries(): void
    {
        foreach ([0 => '0B', -1 => '-1B', 1023 => '1023B', 1024 => '1.0K',
            1048575 => '1024.0K', 1048576 => '1.0M',
        ] as $bytes => $expected) {
            $this->assertSame($expected, pmssSafeRootCleanupHuman($bytes));
        }
    }

    private function byteTable(array $values): string
    {
        $text = '';
        foreach ($values as $name => $value) $text .= sprintf("  %-16s %10s\n", $name, $value);
        return $text;
    }

    private function jsonEntry(array $result): array
    {
        foreach ($result['trace'] as $event) if ($event[0] === 'json') return $event[2];
        throw new \RuntimeException('Expected cleanup audit was not emitted');
    }

    /** Reflect the actual helpers into an isolated process with every host operation stubbed. */
    private function cleanupRun(array $args, array $options = []): array
    {
        $script = $this->pmssObservationFunctionsFixture('RootCleanupCharacterization', array_filter(get_defined_functions()['user'], static function ($name): bool {
            return strpos($name, 'pmsssaferootcleanup') === 0;
        }), 'require '.var_export($this->pmssRepoPath('scripts/lib/tests/fixtures/rootCleanupCharacterization.php'), true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/rootCleanup/cli.php'), true).';', []);
        $script .= '$GLOBALS["cleanupOptions"] = '.var_export($options, true).';'
            .'$GLOBALS["cleanupTrace"] = []; $GLOBALS["cleanupApplying"] = false; $GLOBALS["cleanupFreedBytes"] = 0;'
            .'$GLOBALS["cleanupFiles"] = '.var_export(["/var/log/syslog.1" => 20, "/var/log/atop/atop_20260101" => 30]
                + ($options['extraFiles'] ?? []), true).';'
            .'$GLOBALS["cleanupSizes"] = ["apt" => 1024, "journal" => 314572800];'
            .'[$rc, $output] = pmssTestingStdoutCapture(__NAMESPACE__."\\\\pmssSafeRootCleanupMain", ['.var_export(array_merge(['safeRootCleanup.php'], $args), true).']);'
            .'echo json_encode(["rc" => $rc, "output" => $output, "trace" => $GLOBALS["cleanupTrace"]]);';
        return $this->pmssRunInlinePhpJson($script);
    }
}
