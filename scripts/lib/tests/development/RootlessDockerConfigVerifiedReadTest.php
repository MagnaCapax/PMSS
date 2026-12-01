<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/rootlessDockerConfig.php';

/**
 * The daemon.json reads in the converge and in the dependency step open the file once and check
 * the opened inode: a single-link, regular, size-bounded file. The path checks
 * before the read are stubbed open here, so each case exercises the read's own checks.
 */
final class RootlessDockerConfigVerifiedReadTest extends TestCase
{
    private const OTHER_TEXT = '{"other":"unrelated"}';

    /** Run the converge with its path-safety pre-check stubbed open. */
    private function converge(string $home): array
    {
        $script = <<<'PHP'
namespace RootlessDockerVerifiedReadFixture;
function pmssLockFilePathIsSafe($path) { return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/rootlessDockerConfig.php', 'RootlessDockerVerifiedReadFixture');
        $script .= <<<'PHP'
$uid = (int) posix_geteuid();
echo json_encode(pmssUserRootlessDockerConfigConverge('fixtur01', getenv('PMSS_TEST_HOME'), $uid, 0, ['create_when_missing' => true, 'invalid_json_as_empty' => true]));
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_HOME' => $home]);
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

    public function testDependencyStepReadsOnlyThroughTheVerifiedReader(): void
    {
        $this->pmssAssertRepoFileContract('scripts/lib/update/users/dockerDependencies.php', [
            'required' => ['pmssReadRegularFileContentsVerified($configFile, null, PMSS_ROOTLESS_DOCKER_CONFIG_MAX_BYTES)'],
            'forbidden' => ['file_get_contents($configFile)' => 'daemon.json must not be read by path'],
        ]);
        $this->pmssAssertRepoFileContract('scripts/lib/user/rootlessDockerConfig.php', [
            'required' => ['pmssReadRegularFileContentsVerified($configFile, null, PMSS_ROOTLESS_DOCKER_CONFIG_MAX_BYTES)'],
            'forbidden' => ['file_get_contents($configFile)' => 'daemon.json must not be read by path'],
        ]);
    }
}
