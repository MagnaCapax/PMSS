<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/user/rootlessDockerConfig.php';

/**
 * The daemon.json reads in the converge and in the dependency step open the file once and check
 * the opened inode: a single-link, regular, size-bounded file. The path checks
 * before the read are stubbed open here, so each case exercises the read's own checks.
 */
final class RootlessDockerConfigVerifiedReadTest extends LibraryFixtureTestCase
{
    private const OTHER_TEXT = '{"other":"unrelated"}';

    /** Run the converge with its path-safety pre-check stubbed open. */
    private function converge(string $home): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('RootlessDockerVerifiedReadFixture', 'scripts/lib/user/rootlessDockerConfig.php', <<<'PHP'
function pmssLockFilePathIsSafe($path) { return true; }
PHP
            ).'$home = '.var_export($home, true).';'.<<<'PHP'
$uid = (int) posix_geteuid();
echo json_encode(pmssUserRootlessDockerConfigConverge('fixtur01', $home, $uid, 0, ['create_when_missing' => true, 'invalid_json_as_empty' => true]));
PHP);
    }

    private function configHome(): string
    {
        $home = $this->pmssMakeTempDir('pmss-rootless-docker-verified-');
        @mkdir($home.'/.config/docker', 0700, true);
        return $home;
    }

    public function testRegularFileOfTheAccountIsStillConverged(): void
    {
        $home = $this->configHome();
        $this->pmssWriteFile($home.'/.config/docker/daemon.json', "{}\n");

        $this->pmssAssertArraySubsetSame(['ok' => true, 'changed' => true, 'reason' => ''], $this->converge($home));
        $this->assertSame(['native.cgroupdriver=cgroupfs'], $this->pmssReadJsonArrayFile($home.'/.config/docker/daemon.json', [])['exec-opts']);
    }

    public function testLinkAtThePathIsNotReadOrReplaced(): void
    {
        $home = $this->configHome();
        $this->pmssWriteFile($home.'/other.json', self::OTHER_TEXT);
        $this->pmssCreateSymlinkOrSkip($home.'/other.json', $home.'/.config/docker/daemon.json');

        $this->pmssAssertArraySubsetSame(['ok' => false, 'changed' => false, 'reason' => 'read_failed'], $this->converge($home));
        $this->assertSame(self::OTHER_TEXT, file_get_contents($home.'/other.json'));
        $this->assertTrue(is_link($home.'/.config/docker/daemon.json'));
    }

    public function testFifoAtThePathDoesNotBlock(): void
    {
        if (!function_exists('posix_mkfifo')) {
            throw new SkipTest('posix_mkfifo unavailable');
        }
        $home = $this->configHome();
        $fifo = $home.'/.config/docker/daemon.json';
        if (!@posix_mkfifo($fifo, 0600)) {
            throw new SkipTest('cannot create a FIFO here');
        }

        $this->pmssAssertArraySubsetSame(['ok' => false, 'changed' => false, 'reason' => 'read_failed'], $this->converge($home));
        $this->assertSame(0010000, fileperms($fifo) & 0170000, 'the FIFO must be left in place');
    }

    public function testSecondNameForTheFileIsRefused(): void
    {
        $home = $this->configHome();
        $this->pmssWriteFile($home.'/other-name.json', self::OTHER_TEXT);
        if (!@link($home.'/other-name.json', $home.'/.config/docker/daemon.json')) {
            throw new SkipTest('cannot create a hard link here');
        }

        $this->pmssAssertArraySubsetSame(['ok' => false, 'reason' => 'read_failed'], $this->converge($home));
        $this->assertSame(self::OTHER_TEXT, file_get_contents($home.'/other-name.json'));
    }

    public function testOversizeFileIsRefusedUnread(): void
    {
        $home = $this->configHome();
        $big = '{"pad":"'.str_repeat('a', PMSS_ROOTLESS_DOCKER_CONFIG_MAX_BYTES).'"}';
        $this->pmssWriteFile($home.'/.config/docker/daemon.json', $big);

        $this->pmssAssertArraySubsetSame(['ok' => false, 'changed' => false, 'reason' => 'read_failed'], $this->converge($home));
        $this->assertSame(strlen($big), filesize($home.'/.config/docker/daemon.json'));
    }

    /** The dependency step reads daemon.json through the verified reader: a link, a second name or a FIFO at the path is never read. */
    public function testDependencyStepReadsOnlyThroughTheVerifiedReader(): void
    {
        $base = $this->pmssMakeTempDir('pmss-docker-dependencies-');
        $this->pmssWriteFile($base.'/outside.json', '{"data-root":"/outside/store"}');
        $homes = ['regular' => $base.'/regular', 'symlink' => $base.'/symlink', 'second name' => $base.'/second', 'fifo' => $base.'/fifo'];
        foreach ($homes as $home) $this->pmssEnsureDir($home.'/.config/docker');
        $this->pmssWriteFile($homes['regular'].'/.config/docker/daemon.json', '{"data-root":"/regular/store"}');
        $this->assertTrue(symlink($base.'/outside.json', $homes['symlink'].'/.config/docker/daemon.json'));
        $this->assertTrue(link($base.'/outside.json', $homes['second name'].'/.config/docker/daemon.json'));
        $this->assertTrue(function_exists('posix_mkfifo') && posix_mkfifo($homes['fifo'].'/.config/docker/daemon.json', 0600));

        $stubs = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/pathSafety.php'), true).';'
            .' define("PMSS_ROOTLESS_DOCKER_CONFIG_MAX_BYTES", 1048576); define("PMSS_ROOTLESS_DOCKER_BRIDGE_MTU", 1400);'
            .' function pmssUserMaintenanceUsernameAllowed($user, $caller) { return true; }'
            .' function pmssDistroVersionFromEnv() { return 12; }'
            .' function pmssUserAccountLookup($user) { return ["dir" => getenv("FIXTURE_HOME"), "uid" => 1234, "gid" => 1234]; }'
            .' function pmssUserLog($user, $message) {}'
            .' function pmssJsonDecodeAssoc($raw) { return json_decode($raw, true); }'
            .' function pmssUserRootlessDockerDataRoot($home, $config) { $GLOBALS["seen"] = $config; return ""; }'
            .' function pmssUserRootlessDockerStoreExists($dataRoot) { return false; }'
            .' function pmssUserRootlessDockerBridgeMtuSupported($version) { return false; }'
            .' function pmssPackageVersion($name) { return "27"; }'
            .' function pmssUserRootlessDockerConfigConverge($user, $home, $uid, $gid, $options) { return ["ok" => true, "reason" => "", "removed_storage_driver" => false,'
            .' "configured_storage_driver" => false, "disabled_containerd_snapshotter" => false, "configured_bridge_mtu" => false]; }';
        $run = FunctionObservationTestCase::pmssObservationRowsSource('foreach (json_decode(getenv("HOMES"), true) as $name => $home) { \putenv("FIXTURE_HOME=".$home); $GLOBALS["seen"] = "unset";'
            .' pmssEnsureDockerDependencies("fixtur01"); $rows[$name] = $GLOBALS["seen"]; }');
        $seen = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('DockerDependencyFixture', 'scripts/lib/update/users/dockerDependencies.php', $stubs).$run,
            ['HOMES' => json_encode($homes)]);

        $this->assertSame(['regular' => ['data-root' => '/regular/store'], 'symlink' => [], 'second name' => [], 'fifo' => []], $seen);
    }
}
