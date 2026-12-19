<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/**
 * The per-account maintenance pass skips accounts it already refreshed for this version (resume), except after a Docker
 * package change: the signal the package phase sets means every account's rootless Docker daemon is restarted, so no
 * account may be skipped as done. The pass runs for two accounts with recorded steps and the real resume markers.
 */
class DockerPackageChangeResumeTest extends LibraryFixtureTestCase
{
    public function testResumeSkipIsLiftedWhenDockerPackagesChanged(): void
    {
        $root = $this->pmssMakeTempDir('pmss-docker-resume-');
        foreach (['fixtur01', 'fixtur02'] as $user) {
            foreach (['.tmp', '.irssi', 'www/recycle'] as $directory) {
                mkdir($root.'/'.$user.'/'.$directory, 0755, true);
            }
        }
        $runs = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('DockerResumeFixture', 'scripts/lib/update/userMaintenance.php', <<<'PHP'
class RuntimeException extends \RuntimeException {}
class UserConfigStore {}
class users { public static function listHomeUsers() { return ['fixtur01', 'fixtur02']; } }
function logMessage($message) { if (strpos($message, 'skipping (resume)') !== false) $GLOBALS['resumed'][] = explode(' ', $message)[1]; }
function pmssUserLog($user, $message) {}
function pmssLogJson($data) {}
function pmssUserAccountLookup($user) { return null; }
function pmssUserCgroupSliceSelfHeal(...$args) { return true; }
function pmssEnsureLingerAndDocker($user) { $GLOBALS['docker'][] = $user; }
function is_file($path) { return strpos($path, '/scripts/') === 0 ? true : \is_file($path); }
function file_get_contents($path) { return $path === '/etc/seedbox/config/version' ? 'fixture' : \file_get_contents($path); }
function pmssUserContextIdentity($ctx) { return [$ctx['user'], $ctx['home']]; }
function posix_getpwnam($user) { return ['uid' => 424242]; }
function pmssQbittorrentAccountPids(...$args) { return []; }
function pmssQbittorrentWebUiAuthEnsure(...$args) {}
function pmssQbittorrentApplyManagedConfig(...$args) { return false; }
function pmssDelugeApplyManagedConfig(...$args) { return false; }
function runUserStep($user, $label, $command, $skip = []) {
    return 0;
}
function pmssUpdateUserEnvironment($user, $sha, &$reason) {
    pmssUserConfigureHttp(['user' => $user, 'home' => $GLOBALS['root'].'/'.$user, 'user_esc' => escapeshellarg($user)]);
    return true;
}
PHP
            .'$GLOBALS["root"] = '.var_export($root, true).';'
            .'\putenv("PMSS_TEST_MODE=1"); \putenv("PMSS_DRY_RUN=0");'
            .'\putenv("PMSS_LOG_DIR=".$GLOBALS["root"]); \putenv("PMSS_USER_REFRESH_STATE_DIR=".$GLOBALS["root"]."/state");',
            ['users/refreshState.php', 'users/legacyCpuQuota.php', 'users/maintenanceAccount.php', 'users/http.php', '../testing/outputFixture.php']).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
// Two passes with no Docker change, then one after a Docker package change.
foreach (['0', '0', '1'] as $dockerChanged) {
    \putenv('PMSS_DOCKER_PACKAGES_CHANGED='.$dockerChanged);
    $GLOBALS['resumed'] = $GLOBALS['docker'] = [];
    pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUpdateAllUsers', ['index-sha']);
    $rows[] = [$GLOBALS['resumed'], $GLOBALS['docker']];
}
PHP));
        $both = ['fixtur01', 'fixtur02'];
        // [skipped as done, rootless Docker step reached]
        $this->assertSame([[[], $both], [$both, []], [[], $both]], $runs,
            'the first pass refreshes both accounts, the second skips both as done, and after a Docker package change both are refreshed again: '.json_encode($runs));
    }
}
