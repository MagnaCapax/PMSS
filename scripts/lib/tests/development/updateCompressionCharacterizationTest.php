<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class UpdateCompressionCharacterizationTest extends LibraryFixtureTestCase
{
    public function testSuspendedLandingPageIsWrittenAsTheAccountAndNeverThroughLinks(): void
    {
        // pmssCreateSuspendedLanding and its fallback page are the last two functions of suspend.php.
        $source = $this->pmssReadRepoFile('scripts/suspend.php');
        $start = strpos($source, 'function pmssCreateSuspendedLanding(');
        $this->assertTrue($start !== false, 'Suspended landing function missing');
        $root = $this->pmssMakeTempDir('pmss-suspend-landing-');
        $user = $this->pmssCurrentOwner();
        $this->pmssWriteFiles($root, ['outside/target' => 'keep', 'outside/other' => 'keep', 'linkedpublic/www/public/.keep' => '', 'outside/dir/.keep' => '', 'plain/.keep' => '', 'linkedindex/www/.keep' => '', 'linkedroot/.keep' => '']);
        $this->pmssEnsureDir($root.'/plain/www');
        symlink($root.'/outside/target', $root.'/linkedindex/www/index.html');
        symlink($root.'/outside/other', $root.'/linkedpublic/www/public/index.html');
        symlink($root.'/outside/dir', $root.'/linkedroot/www');
        $result = $this->pmssRunInlinePhpJson('require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/user/directories.php'), true).'; '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/lighttpd/userFileWrite.php'), true).'; '
            .'eval('.var_export(substr($source, $start), true).'); '
            .'echo json_encode(\pmssTestingStdoutCapture("array_map", [function ($home) { return pmssCreateSuspendedLanding($home, getenv("FIXTURE_USER")); }, '
            .var_export([$root.'/plain', $root.'/linkedindex', $root.'/linkedpublic', $root.'/linkedroot'], true).'])[0]);', ['FIXTURE_USER' => $user]);
        $this->assertSame([true, false, false, false], $result);
        foreach (['/plain/www/index.html', '/plain/www/public/index.html'] as $page) {
            $this->assertStringContainsString($user, (string) file_get_contents($root.$page));
            $this->assertSame(0644, fileperms($root.$page) & 07777);
        }
        foreach (['target', 'other'] as $name) {
            $this->assertSame('keep', file_get_contents($root.'/outside/'.$name), 'A linked index.html is never written through');
        }
        $this->assertSame(['.keep'], array_values(array_diff(scandir($root.'/outside/dir'), ['.', '..'])), 'A linked www is never written into');
    }


    public function testDockerDependencyStepReadsDaemonJsonOnlyThroughTheVerifiedReader(): void
    {
        // Run the Docker dependency step for an account whose daemon.json is a plain file, a link, a FIFO or a hard-linked
        // file; the config it hands on to the data-root check comes only from the plain single-link file.
        $root = $this->pmssMakeTempDir('pmss-docker-dependency-');
        $names = ['plain', 'linked', 'fifo', 'hardlinked'];
        foreach ($names as $name) $this->pmssEnsureDir($root.'/'.$name.'/.config/docker');
        $this->pmssWriteFiles($root, ['outside.json' => '{"data-root":"/outside"}', 'plain/.config/docker/daemon.json' => '{"data-root":"/plain"}', 'hardlinked/other.json' => '{"data-root":"/hard"}']);
        symlink($root.'/outside.json', $root.'/linked/.config/docker/daemon.json');
        $this->assertTrue(posix_mkfifo($root.'/fifo/.config/docker/daemon.json', 0600));
        $this->assertTrue(link($root.'/hardlinked/other.json', $root.'/hardlinked/.config/docker/daemon.json'));
        $result = $this->pmssExecShellCommand('timeout --kill-after=5 30 '.$this->pmssBuildInlinePhpCommand(
            $this->pmssLibraryFixture('DockerDependencyFixture', 'scripts/lib/update/users/dockerDependencies.php', <<<'PHP'
function pmssUserMaintenanceUsernameAllowed($user, $context) { return true; }
function pmssUserLog($user, $message) {}
function pmssDistroVersionFromEnv($fallback = null) { return 12; }
function pmssUserAccountLookup($user) { return ['dir' => $GLOBALS['home'], 'uid' => posix_geteuid(), 'gid' => posix_getegid()]; }
function pmssUserRootlessDockerDataRoot($home, $config) { $GLOBALS['seen'][$GLOBALS['case']] = $config; return ''; }
function pmssPackageVersion($package) { return ''; }
function pmssUserRootlessDockerConfigConverge($user, $home, $uid, $gid, $options) {
    return ['ok' => true, 'removed_storage_driver' => false, 'configured_storage_driver' => false, 'disabled_containerd_snapshotter' => false, 'configured_bridge_mtu' => false];
}
PHP
            .'$GLOBALS["seen"] = [];'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).'; require_once '.var_export($this->pmssRepoPath('scripts/lib/user/rootlessDockerPolicy.php'), true).';'
            )
            .'foreach ('.var_export($names, true).' as $case) { $GLOBALS["case"] = $case; $GLOBALS["home"] = '.var_export($root, true).'."/".$case; pmssEnsureDockerDependencies("fixtur01"); }'
            .'echo json_encode($GLOBALS["seen"]);'), [], '2>&1');
        $this->assertTrue($result['rc'] !== 124, 'The dependency step must not wait on a FIFO');
        $seen = $this->pmssDecodeJsonArray((string) end($result['lines']), $result['output']);
        $this->assertSame(['plain' => ['data-root' => '/plain'], 'linked' => [], 'fifo' => [], 'hardlinked' => []], $seen);
    }

}
