<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapFixtureTrait.php';

class UpdateBootstrapStep2FailureRecoveryTest extends TestCase
{
    use UpdateBootstrapFixtureTrait;

    public function testSnapshotPermissionsRestoreAfterSelfUpdateBeforeUpgradeAndPhase2(): void
    {
        $source = $this->pmssReadRepoExecutableSource('scripts/update.php');
        $mainStart = strpos($source, 'function bootstrapMain(');
        $this->assertTrue($mainStart !== false, 'Expected bootstrapMain function');
        $main = substr($source, $mainStart);
        $selfUpdateStart = strpos($main, "if (!\$options['skip_self_update']) {");
        $this->assertTrue($selfUpdateStart !== false, 'Expected self-update block');

        // Match the closing brace, so the refreshed child cannot skip the restore.
        $selfUpdate = '';
        $depth = 0;
        foreach (token_get_all('<?php '.substr($main, $selfUpdateStart)) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $selfUpdate .= is_array($token) ? $token[1] : $token;
            if ($token === '{' || (is_array($token)
                && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;
            } elseif ($token === '}' && --$depth === 0) {
                break;
            }
        }
        $this->assertSame(0, $depth, 'Expected complete self-update block');
        $restore = "restorePermissionsBestEffort('snapshot staging');";
        $this->pmssAssertStringNotContainsString($restore, $selfUpdate, 'Restore must be outside self-update block');
        $this->assertOrderedStrings([
            $selfUpdate,
            $restore,
            'maybeRunDistUpgrade(',
            'runUpdateStep2(',
        ], $main);

        // Dry runs must never execute the permission helper.
        $this->assertMatches(
            '/'.preg_quote("if (!\$options['dry_run']) {", '/').'\s*'.preg_quote($restore, '/').'\s*\}/',
            $main,
            'Snapshot permission restore must be directly guarded by dry_run'
        );
    }

    /** A failed phase two refreshes the permissions the staged snapshot tightened, then the update stops with phase two's status. */
    public function testPhase2FailureRefreshesPermissionsBeforeFatal(): void
    {
        foreach ([1, 255] as $status) {
            $result = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);', ['FIXTURE_STEP2_RC' => (string) $status]);
            $this->assertSame($status, $result['rc'], $result['output']);
            $this->assertSame(['step2 cron=absent hold=yes', 'root-cron-setup', 'permissions'], $result['events'], 'status '.$status);
        }

        // A phase two that succeeds leaves the permissions alone, and a dry run never starts phase two.
        $ok = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);');
        $this->assertSame([0, ['step2 cron=absent hold=yes', 'root-cron-setup']], [$ok['rc'], $ok['events']], $ok['output']);
        $dry = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(true);', ['FIXTURE_STEP2_RC' => '1']);
        $this->assertSame([0, []], [$dry['rc'], $dry['events']], $dry['output']);
    }
}
