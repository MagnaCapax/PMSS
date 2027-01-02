<?php
/** Lock account-integrity schema bytes, placeholder numbering and partial-source order with private fixtures.
 * Covers scripts/lib/accountIntegrity/passwd.php through the report's existing include.
 */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/accountIntegrity/report.php';

final class AccountIntegrityReportCharacterizationTest extends TestCase
{
    /** scripts/lib/accountIntegrity/report.php owns the ordered schema, not the injected data sources. */
    public function testSchemaSnapshotRetainsCrossSourceRejectionOrder(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-integrity-schema-');
        $this->pmssWriteFiles($root, [
            'passwd' => "root:x:0:0::/root:/bin/bash\nbad name:x:0:2::/home/unused:/bin/false\n"
                ."bad!name:x:999:2::/home/unused:/bin/false\nfixtur01:x:998:2::/home/fixtur01:/bin/false\n",
            'users/fixtur02.log' => '[2020-01-02 12:00:00] checkRtorrent: rTorrent still missing after start attempt'."\n",
            'users/bad name.log' => '[2020-01-02 12:00:00] checkRtorrent: rTorrent still missing after start attempt'."\n",
            'shared/checkGui.log' => "Unable to resolve uid for user service launch: fixtur02\n",
            'auth.log' => "2020-01-02T12:00:00+00:00 fixture su[1]: FAILED SU (to bad;name) root on none\n"
                ."2020-01-02T12:00:00+00:00 fixture su[2]: FAILED SU (to fixtur03) root on none\n",
            'ownership.json' => '{"checked":2}',
        ]);
        touch($root.'/ownership.json', 123);
        $zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $report = \pmssAccountIntegrityReport([
                'passwd_path' => $root.'/passwd', 'user_log_dir' => $root.'/users',
                'shared_logs' => ['checkGui'], 'shared_log_dir' => $root.'/shared',
                'auth_logs' => [$root.'/auth.log'], 'ownership_path' => $root.'/ownership.json',
                'file_watch_path' => $root.'/file-watch.json',
                'now' => 1578009600,
            ] + self::pmssMakeCallbacks(['clock' => 0.0, 'consistency' => [
                'passwd_only' => ['bad name', 'fixtur04', 'fixtur04'], 'home_only' => ['fixtur05', 'bad!name'],
            ]]));
        } finally {
            date_default_timezone_set($zone);
        }
        $this->assertSame('{"schema":1,"generated_at":1578009600,"window_seconds":86400,'
            .'"uid0_nonroot":["invalid-name-1"],"low_uid_home":["invalid-name-2","fixtur01"],'
            .'"passwd_only":["fixtur04"],"home_only":["fixtur05"],'
            .'"start_failures":{"fixtur02":{"restart_failed":0,"rtorrent_missing":1,"uid_unresolved":1,"home_unsafe":0}},'
            .'"failed_su":{"fixtur03":1},"ownership_scan":{"mtime":123,"summary":{"checked":2}},'
            .'"file_watch":null,"partial":[],"rejected_names":6}', json_encode($report, JSON_UNESCAPED_SLASHES));
    }

    public function testMissingSourcesAndThrownConsistencyRetainNullsAndPartialOrder(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-integrity-partial-');
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            $calls = 0;
            $report = \pmssAccountIntegrityReport([
                'passwd_path' => $root.'/absent', 'user_log_dir' => $root.'/absent-users',
                'shared_log_dir' => $root.'/absent-shared', 'shared_logs' => ['checkGui'],
                'auth_logs' => [$root.'/absent-auth'], 'ownership_path' => $root.'/absent-summary',
                'file_watch_path' => $root.'/absent-file-watch',
                'consistency' => static function () use ($kind, &$calls): array { $calls++; throw new $kind('fixture'); },
            ] + self::pmssMakeCallbacks(['clock' => 0.0]));
            $this->assertSame(1, $calls);
            $this->pmssAssertArraySubsetSame(['uid0_nonroot' => null, 'low_uid_home' => null,
                'passwd_only' => null, 'home_only' => null, 'ownership_scan' => null, 'file_watch' => null,
                'partial' => ['passwd', 'consistency', 'users-logs', 'shared-logs', 'auth.log'], 'rejected_names' => 0], $report);
            $this->assertSame(['{}', '{}'], [json_encode($report['start_failures']), json_encode($report['failed_su'])]);
        }
    }
}
