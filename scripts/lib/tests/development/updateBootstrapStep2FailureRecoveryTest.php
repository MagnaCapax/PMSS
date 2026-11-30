<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UpdateBootstrapStep2FailureRecoveryTest extends TestCase
{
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

    public function testPhase2FailureRefreshesPermissionsBeforeFatal(): void
    {
        $source = $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/update.php', [
            'function restorePermissionsBestEffort(string $context): void',
            "restorePermissionsBestEffort('update-step2 failure');",
            '/scripts/util/setupPermissions.php',
        ]);
        $this->assertOrderedStrings(
            ["restorePermissionsBestEffort('update-step2 failure');", "fatal('update-step2.php exited with status '.\$rc, \$rc);"],
            $source,
            'update.php should still fatal when update-step2 exits non-zero: ',
            'Permission recovery must run before update.php surfaces the update-step2 failure: '
        );
    }
}
