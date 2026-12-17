<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The updater checks that the top-level system directories are owned by root:root and puts that back if they drift.
 * Run on a fixture: a root-owned path passes silently, a missing path is skipped, a path owned by the test user is
 * reported as drift and fails the check, and a dry run says what it would restore without trying to. A successful
 * restore needs root to chown, so it is not shown here: an unprivileged run ends at "still failing after the restore
 * attempt", which is what the drift case below sees.
 */
final class TopLevelRootOwnershipTest extends TestCase
{
    public function testDriftIsReportedAndFailsTheCheckAndADryRunOnlyAnnouncesTheRestore(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new SkipTest('as root the restore would succeed on the fixture; this check needs a path root does not own');
        }
        $drift = $this->pmssMakeTempDir('pmss-top-level-owner-');
        $missing = $drift.'/does-not-exist';
        $script = '$run = function (array $paths, string $dry) { \putenv("PMSS_DRY_RUN=".$dry); $logs = []; '
            .'$ok = pmssEnsureTopLevelRootOwnership(function ($message) use (&$logs) { $logs[] = $message; }, $paths); return [$ok, $logs]; }; '
            .'echo json_encode(["root" => $run(["/", "/etc"], "0"), "missing" => $run(['.var_export($missing, true).'], "0"), '
            .'"drift" => $run([$missing, '.var_export($drift, true).', "/etc"], "0"), "dry" => $run(['.var_export($drift, true).'], "1")]);';
        $result = $this->pmssRunInlinePhpJson('require '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).'; '.$script,
            ['PMSS_JSON_LOG' => $this->pmssMakeTempDir('pmss-top-level-log-').'/events.jsonl']);

        $drifted = '[ERROR] Top-level ownership invariant drift: '.$drift.' is uid='.fileowner($drift).' gid='.filegroup($drift).'; restoring root:root';
        $this->assertSame([true, []], $result['root'], 'root-owned paths pass without a word');
        $this->assertSame([true, []], $result['missing'], 'a path that does not exist is skipped');
        $this->assertSame([false, [$drifted, '[ERROR] Top-level ownership invariant still failing after restore attempt: '.$drift]], $result['drift'],
            'only the drifted path is named, and the check fails when it cannot be restored');
        $this->assertSame([false, [$drifted, '[WARN] Dry-run would restore top-level ownership invariant: '.$drift]], $result['dry'],
            'a dry run says what it would restore and makes no restore attempt');
    }
}
