<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/**
 * Deadline of the per-account permission pass (ADR 0405): sized from the account's entry count,
 * so a large account is not killed by the flat 900 s that a small one never reaches.
 */
class UserPermissionsDeadlineTest extends TestCase
{
    /** Expected seconds come from the rule: base + 5 ms per entry, at least the base, at most 24 h, unless the base itself is higher. */
    public function testBudgetFollowsEntryCountWithinBaseAndCeiling(): void
    {
        foreach ([
            [900, null, 900], [900, 0, 900], [900, -5, 900],
            [900, 1000000, 5900], [900, 4156941, 21684], [900, 7000000, 35900], [900, 7044602, 36123], [900, 10000000, 50900],
            [900, 17100000, 86400], [900, 20000000, 86400], [900, PHP_INT_MAX, 86400],
            [1200, 1000000, 6200], [1200, 100, 1200],
            [30000, 1000000, 35000], [100000, 1000000, 100000],
        ] as [$base, $entries, $expected]) {
            $this->assertSame($expected, \pmssUserPermissionsBudgetSeconds($base, $entries), $base.' base, '.var_export($entries, true).' entries');
        }
    }

    public function testRefreshStepRunsUnderTheScaledDeadlineAndRestoresTheEnvironment(): void
    {
        foreach ([[1000000, '5900'], [7000000, '35900'], [100, '900']] as [$entries, $expected]) {
            $result = $this->runRefresh($entries, 0);
            $this->assertSame([$expected], $result['deadlines'], $entries.' entries');
            $this->assertSame('', $result['exception']);
            $this->assertSame('777', $result['after'], 'the caller deadline is restored');
        }
    }

    public function testRefreshStepKeepsTheBaseWhenTheQuotaReportGivesNoCount(): void
    {
        $this->assertSame(['900'], $this->runRefresh(null, 0)['deadlines']);
        $this->assertSame(['900'], $this->runRefresh(null, 0, '')['deadlines']);
    }

    public function testOperatorOverrideIsTheBaseAndNeverLowered(): void
    {
        $this->assertSame(['6200'], $this->runRefresh(1000000, 0, '1200')['deadlines']);
        $this->assertSame(['100000'], $this->runRefresh(1000000, 0, '100000')['deadlines']);
        // 0 is not a way to run the refresh without a deadline: it is the 900 s default.
        $this->assertSame(['900'], $this->runRefresh(null, 0, '0')['deadlines']);
    }

    public function testTimeoutAfterTheScaledDeadlineStillRaisesAndNamesTheSeconds(): void
    {
        $result = $this->runRefresh(1000000, 124);
        $this->assertStringContainsString('RuntimeException: userPermissions timeout after 5900s', $result['exception']);
        $this->assertSame('777', $result['after']);
    }

    /**
     * Run pmssUserRefreshPermissions() with a stand-in step that reports the deadline it ran under.
     *
     * The count comes from a repquota stand-in on PATH (one row for the account running the test), so the
     * real report parsing and entry lookup run; null means no repquota output at all.
     */
    private function runRefresh(?int $entries, int $stepRc, ?string $override = null): array
    {
        $account = posix_getpwuid(posix_geteuid());
        $bin = $this->pmssMakeTempDir('pmss-deadline-bin-');
        $report = $entries === null ? 'echo "repquota: quota is off" >&2; exit 2'
            : 'echo "*** Report for user quotas on device /dev/mock"; echo "#'.$account['uid'].' -- 100 200 300 '.$entries.' 0 0"';
        $this->pmssWriteFile($bin.'/repquota', "#!/bin/sh\n".$report."\n");
        chmod($bin.'/repquota', 0755);
        $script = <<<'PHP'
$repoRoot = __REPO_ROOT__;
$home = sys_get_temp_dir().'/pmss-deadline-'.bin2hex(random_bytes(4));
@mkdir($home, 0755, true);
putenv('PMSS_SKEL_DIR='.$repoRoot.'/etc/skel');
putenv('PMSS_DRY_RUN=1');
putenv('PMSS_COMMAND_TIMEOUT=777');
$GLOBALS['deadlines'] = [];
function runUserStep(string $user, string $description, string $command, array $skipExitCodes = []): int
{
    $GLOBALS['deadlines'][] = getenv('PMSS_COMMAND_TIMEOUT');
    return __STEP_RC__;
}
require $repoRoot.'/scripts/lib/update/users.php';
require $repoRoot.'/scripts/lib/testing/filesystem.php';
$account = posix_getpwuid(posix_geteuid());
[, $throwable] = pmssTestingOperationCapture(static function () use ($account, $home): void {
    pmssUserRefreshPermissions(['user' => $account['name'], 'home' => $home, 'user_esc' => escapeshellarg($account['name'])]);
});
echo json_encode(['deadlines' => $GLOBALS['deadlines'], 'after' => getenv('PMSS_COMMAND_TIMEOUT'),
    'exception' => $throwable === null ? '' : get_class($throwable).': '.$throwable->getMessage()]);
@rmdir($home);
PHP;
        $env = $this->pmssTestModeEnv(['PATH' => $bin.':'.getenv('PATH')]);
        if ($override !== null) {
            $env['PMSS_USER_PERMISSIONS_TIMEOUT'] = $override;
        }
        return $this->pmssRunInlinePhpJson(str_replace(
            ['__REPO_ROOT__', '__STEP_RC__'], [var_export($this->pmssRepoRoot(), true), (string) $stepRc], $script
        ), $env);
    }
}
