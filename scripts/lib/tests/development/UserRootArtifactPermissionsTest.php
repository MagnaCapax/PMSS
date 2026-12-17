<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UserRootArtifactPermissionsTest extends TestCase
{
    /** Exercise the lstat decision and captured user log without system changes. */
    private function decide(string $path, $stat, string $writer = 'scripts/util/writeHomeMarker.php'): array
    {
        $code = 'function pmssUserLog($user, $message) { $GLOBALS["logs"][] = $message; } '
            .'$GLOBALS["logs"] = []; '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/user/rootArtifactPermissions.php'), true).'; '
            .'$allowed = pmssUserRootArtifactRepairable("testuser", '
            .var_export($path, true).', '.var_export($stat, true).', '.var_export($writer, true).'); '
            .'echo json_encode([$allowed, $GLOBALS["logs"]]);';
        $run = $this->pmssExecInlinePhpWithTempStderr($code);
        $this->assertSame(0, $run['result']['rc']);
        return $this->pmssDecodeJsonArray($run['result']['output']);
    }

    public function testUserOwnedRegularFileRemainsUnadopted(): void
    {
        $home = $this->pmssMakeTempDir('pmss-root-artifact-permissions-');
        $path = $home.'/.billingServiceId';
        file_put_contents($path, "123\n");
        chmod($path, 0660);
        $before = lstat($path);
        // The decision reads the metadata it is given: present the file as owned by another account whoever runs the test.
        $tenantOwned = ['uid' => 1234] + $before;

        [$allowed, $logs] = $this->decide($path, $tenantOwned);

        $this->assertFalse($allowed);
        $this->pmssAssertArraySubsetSame(['uid' => $before['uid'], 'mode' => $before['mode']], lstat($path));
        $this->assertSame("123\n", file_get_contents($path));
        $this->assertSame(1, count($logs));
        $this->assertStringContainsAllStrings([
            '.billingServiceId', 'uid=1234', 'left unadopted',
            'readers require a root-owned file', 'scripts/util/writeHomeMarker.php',
        ], $logs[0]);
    }

    /** A tenant-written recipient must not become the trusted root-owned file (notificationEmail.php). */
    public function testTenantWrittenNotifyEmailRemainsUnadopted(): void
    {
        $home = $this->pmssMakeTempDir('pmss-root-artifact-permissions-');
        $path = $home.'/.notifyEmail';
        file_put_contents($path, "elsewhere@example.test\n");
        chmod($path, 0644);
        $before = lstat($path);

        [$allowed, $logs] = $this->decide($path, ['uid' => 1234] + $before, 'billing-system provisioning');

        $this->assertFalse($allowed);
        $this->assertSame($before['mode'], lstat($path)['mode']);
        $this->assertSame(1, count($logs));
        $this->assertStringContainsAllStrings(['.notifyEmail', 'left unadopted', 'billing-system provisioning'], $logs[0]);
        $this->assertStringNotContainsString('elsewhere@example.test', $logs[0]);
    }

    public function testRootOwnedRegularFileIsEligibleForExistingRepairs(): void
    {
        foreach (['.billingId', '.notifyEmail', '.quota', '.trafficData'] as $name) {
            [$allowed, $logs] = $this->decide('/home/testuser/'.$name, ['mode' => 0100600, 'uid' => 0]);
            $this->assertTrue($allowed, $name);
            $this->assertSame([], $logs, $name);
        }
    }

    /** Every root-owned entry whose reader trusts a root owner goes through the gate. */
    public function testGatedSetIsEveryRootTrustedEntryWithItsWriter(): void
    {
        require_once $this->pmssRepoPath('scripts/lib/user/rootArtifactPermissions.php');
        require_once $this->pmssRepoPath('scripts/lib/traffic/storage.php');
        $traffic = \pmssTrafficDataPaths('fixtureacct');
        $writers = \pmssUserRootArtifactWriters('fixtureacct', $traffic);
        // Every marker whose reader trusts a root owner has a writer entry, and the named writer exists.
        $markers = ['.billingServiceId', '.billingId', '.billingClientId', '.notifyEmail', '.quota'];
        foreach (array_merge(array_map(function (string $name): string { return '/home/fixtureacct/'.$name; }, $markers), array_values($traffic)) as $path) {
            $this->assertTrue(isset($writers[$path]), $path.' has no gate entry');
            if (strpos($writers[$path], 'scripts/') === 0) {
                $this->assertTrue(is_file($this->pmssRepoPath($writers[$path])), $writers[$path]);
            }
        }
    }

    /** An account-owned marker is neither chowned nor chmodded by either repair phase, while a root-owned one is still repaired. */
    public function testUserPermissionsAppliesTheGateToBothRepairPhases(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/user/permissions.php');
        // Only the policy lists, the gate and the traffic paths are real; every step that changes the account is a recorder.
        $source = (string) preg_replace('/^require_once .*;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $stubs = <<<'PHP'
namespace RootArtifactConvergeFixture;
$GLOBALS['calls'] = [];
function pmssUserPermissionsHomePrepare(...$arguments) {}
function pmssTrafficSetImmutable(...$arguments) {}
function pmssUserPermissionsOwnerWalk(...$arguments) {}
function pmssUserPermissionsAccountRun(...$arguments) {}
function pmssUserPermissionsOpenedGroupSet($user, $home, $path) { $GLOBALS['calls'][] = ['group', basename($path)]; }
function pmssUserPermissionsOwnerApply($home, $path) { $GLOBALS['calls'][] = ['owner', basename($path)]; }
function pmssUserPermissionsModeApply($user, $home, $uid, $path) { $GLOBALS['calls'][] = ['mode', basename($path)]; }
function lstat($path) {
    $owners = json_decode(getenv('FIXTURE_OWNERS'), true);
    return isset($owners[basename($path)]) ? ['mode' => 0100640, 'uid' => $owners[basename($path)]] : false;
}
PHP;
        $script = 'function pmssUserLog($user, $message) {}';
        foreach (['user/permissionsPolicy.php', 'user/rootArtifactPermissions.php', 'traffic/storage.php'] as $library) {
            $script .= ' require_once '.var_export($this->pmssRepoPath('scripts/lib/'.$library), true).';';
        }
        $script .= ' eval('.var_export($stubs.$source, true).');'
            .' \RootArtifactConvergeFixture\pmssUserPermissionsConverge("fixtur01", "/home/fixtur01", ["uid" => 1000, "gid" => 1000]);'
            .' echo json_encode($GLOBALS["calls"]);';
        $touched = function (array $owners) use ($script): array {
            $run = $this->pmssExecInlinePhp($script, ['FIXTURE_OWNERS' => json_encode($owners)]);
            $this->assertSame(0, $run['rc'], $run['output']);
            $calls = $this->pmssDecodeJsonArray($run['output']);
            $calls = array_values(array_filter($calls, static function (array $call): bool { return in_array($call[1], ['.billingId', '.notifyEmail'], true); }));
            sort($calls);
            return $calls;
        };

        $this->assertSame([['group', '.billingId'], ['group', '.notifyEmail'], ['mode', '.billingId'], ['mode', '.notifyEmail']],
            $touched(['.billingId' => 0, '.notifyEmail' => 0]), 'root-owned markers get their group and mode repaired');
        $this->assertSame([['group', '.billingId'], ['mode', '.billingId']], $touched(['.billingId' => 0, '.notifyEmail' => 1234]),
            'a marker the account owns is left alone in both phases');
        $this->assertSame([], $touched(['.billingId' => 1234, '.notifyEmail' => 1234]));
    }

    public function testSymlinkIsLeftAsIsWithoutFollowingTarget(): void
    {
        $home = $this->pmssMakeTempDir('pmss-root-artifact-permissions-');
        $target = $home.'/target';
        $path = $home.'/.billingClientId';
        file_put_contents($target, "456\n");
        chmod($target, 0660);
        $this->pmssCreateSymlinkOrSkip($target, $path);
        $before = lstat($target);

        [$allowed, $logs] = $this->decide($path, lstat($path));

        $this->assertFalse($allowed);
        $this->assertTrue(is_link($path));
        $this->pmssAssertArraySubsetSame(['mode' => $before['mode'], 'uid' => $before['uid']], lstat($target));
        $this->assertSame(1, count($logs));
        $this->assertStringContainsAllStrings(['.billingClientId', 'left as-is'], $logs[0]);
    }

    public function testDirectoryIsLeftAsIsAndAbsentPathIsQuiet(): void
    {
        $home = $this->pmssMakeTempDir('pmss-root-artifact-permissions-');
        $path = $home.'/.billingId';
        mkdir($path);

        [$allowed, $logs] = $this->decide($path, lstat($path));
        $this->assertFalse($allowed);
        $this->assertTrue(is_dir($path));
        $this->assertSame(1, count($logs));
        $this->assertStringContainsAllStrings(['.billingId', 'left as-is'], $logs[0]);

        [$allowed, $logs] = $this->decide($home.'/.billingClientId', @lstat($home.'/.billingClientId'));
        $this->assertFalse($allowed);
        $this->assertSame([], $logs);
    }
}
