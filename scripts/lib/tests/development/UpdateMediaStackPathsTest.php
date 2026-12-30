<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once dirname(__DIR__, 2).'/update/users/mediaStackPaths.php';

/** Per-user update moves media-stack app pages to the account path, as the account. */
class UpdateMediaStackPathsTest extends LibraryFixtureTestCase
{
    public function testAccountWithoutMediaStackRoutesIsANoOp(): void
    {
        $home = $this->pmssMakeTempDir('pmss-update-media-none-');
        $calls = [];
        $run = function ($user, $label, $command) use (&$calls) { $calls[] = $command; return 0; };
        $this->assertSame('none', \pmssUserMediaStackPathsConverge('fixtur01', $home, $run, $this->pmssRepoPath('etc/skel/install-media-stack.sh')));

        $this->pmssEnsureDir($home.'/.lighttpd/custom.d');
        symlink($home.'/elsewhere.conf', $home.'/.lighttpd/custom.d/media-stack.conf');
        $this->assertSame('none', \pmssUserMediaStackPathsConverge('fixtur01', $home, $run, $this->pmssRepoPath('etc/skel/install-media-stack.sh')));
        $this->assertSame([], $calls, 'nothing runs for an account without PMSS media-stack routes');
    }

    public function testMoveRunsAsTheAccountAndAFailureIsReported(): void
    {
        $home = $this->pmssMakeTempDir('pmss-update-media-cmd-');
        $this->pmssWriteRelativeFile($home, '.lighttpd/custom.d/media-stack.conf', "# routes\n");
        $installer = $this->pmssRepoPath('etc/skel/install-media-stack.sh');
        $seen = [];
        $run = function ($user, $label, $command) use (&$seen) { $seen[] = [$user, $command]; return count($seen) === 1 ? 0 : 3; };

        $this->assertSame('ok', \pmssUserMediaStackPathsConverge('fixtur01', $home, $run, $installer));
        [$user, $command] = $seen[0];
        $this->assertSame('fixtur01', $user);
        // Root's shell opens the installer and feeds it on stdin to bash running as the account,
        // in a session of its own and without a pty (a pty would echo the script and make bash interactive).
        $this->assertStringContainsAllStrings([
            'timeout --kill-after=10s 300s env -i PATH=', "setsid -w runuser -u 'fixtur01' -- /bin/bash -c ",
            'exec /bin/bash -s -- --move-app-paths', '< '.escapeshellarg($installer),
        ], $command);
        $this->assertSame(1, preg_match('/ < '.preg_quote(escapeshellarg($installer), '/').'$/', $command), 'the redirect belongs to root\'s shell, outside the account command');
        $this->assertStringNotContainsString('sudo', $command);
        $this->assertStringNotContainsString('--pty', $command);
        $this->assertStringNotContainsString($home, $command, 'root never names a path in the account home');
        $this->assertSame('failed', \pmssUserMediaStackPathsConverge('fixtur01', $home, $run, $installer));
        $this->assertSame('failed', \pmssUserMediaStackPathsConverge('fixtur01', $home, $run, $home.'/missing-installer.sh'));
        $this->assertSame(2, count($seen), 'a missing installer runs nothing');
    }

    public function testUpdateMovesOldPathsOnceLeavesChosenBaseUrlsAndRepeatsAsANoOp(): void
    {
        $me = trim((string) shell_exec('id -un'));
        $this->assertMatches('/^[a-z_][a-z0-9_-]*$/', $me);
        $home = $this->pmssMakeTempDir('pmss-update-media-e2e-');
        $stub = $this->pmssMakeTempDir('pmss-update-media-stub-');
        // Process control is recorded, never performed: the installer finds these first on PATH.
        $this->pmssWriteExecutableFile($stub.'/pkill', "#!/bin/sh\necho \"\$*\" >> ".escapeshellarg($stub.'/pkill.log')."\n");
        $this->pmssWriteExecutableFile($stub.'/lighttpd', "#!/bin/sh\nexit 0\n");
        $this->pmssWriteExecutableFile($stub.'/tmux', "#!/bin/sh\nexit 1\n");
        $files = [
            '.lighttpd/custom.d/media-stack.conf' => "\$HTTP[\"url\"] =~ \"^/sonarr(\\\$|/)\" {\n}\n",
            '.config/sonarr/config.xml' => "<Config>\n  <Port>18989</Port>\n  <UrlBase>/public-{$me}/sonarr</UrlBase>\n</Config>\n",
            '.config/radarr/config.xml' => "<Config>\n  <Port>17878</Port>\n  <UrlBase>/my-radarr</UrlBase>\n</Config>\n",
            '.config/prowlarr/config.xml' => "<Config>\n  <Port>19696</Port>\n  <UrlBase>/public-{$me}/prowlarr</UrlBase>\n</Config>\n",
            '.config/sabnzbd/sabnzbd.ini' => "[misc]\nport = 18080\nurl_base = /public-{$me}/sabnzbd\n",
            '.config/autobrr/config.toml' => "port = 17474\nbaseUrl = \"/public-{$me}/autobrr/\"\n",
            // The account's environment refresh delivers the helper before the path move runs.
            'bin/mediaStackLinks.sh' => $this->pmssReadRepoFile('etc/skel/bin/mediaStackLinks.sh'),
        ];
        foreach ($files as $path => $content) {
            $this->pmssWriteRelativeFile($home, $path, $content);
        }
        // Prowlarr's database holds the link it uses to reach Sonarr, as an install at the old base URL wrote it.
        $database = $home.'/.config/prowlarr/prowlarr.db';
        $withDatabase = trim((string) shell_exec('command -v sqlite3 2>/dev/null')) !== '';
        if ($withDatabase) {
            $this->pmssExecShellCommand('sqlite3 '.escapeshellarg($database).' '.escapeshellarg('CREATE TABLE Applications (Id INTEGER PRIMARY KEY, Name TEXT, Settings TEXT);'
                ."INSERT INTO Applications (Name, Settings) VALUES ('Sonarr', '{\"baseUrl\": \"http://127.0.0.1:18989/public-{$me}/sonarr\"}');"));
        }
        $run = function ($user, $label, $command) use ($stub) {
            return $this->pmssExecShellCommand('PATH='.escapeshellarg($stub).':"$PATH" '.$command, [], '')['rc'];
        };
        $asSelf = function ($user, $command) use ($home) { return 'env HOME='.escapeshellarg($home).' '.$command; };
        $installer = $this->pmssRepoPath('etc/skel/install-media-stack.sh');
        $read = function ($path) use ($home) { return (string) file_get_contents($home.'/'.$path); };

        $this->assertSame('ok', \pmssUserMediaStackPathsConverge($me, $home, $run, $installer, $asSelf));
        $this->assertStringContainsString("<UrlBase>/user-{$me}/apps/sonarr</UrlBase>", $read('.config/sonarr/config.xml'));
        $this->assertStringContainsString("<UrlBase>/user-{$me}/apps/prowlarr</UrlBase>", $read('.config/prowlarr/config.xml'));
        $this->assertStringContainsString('<UrlBase>/my-radarr</UrlBase>', $read('.config/radarr/config.xml'), 'a base URL the account chose stays');
        $this->assertStringContainsString("url_base = /user-{$me}/apps/sabnzbd", $read('.config/sabnzbd/sabnzbd.ini'));
        $this->assertStringContainsString("baseUrl = \"/user-{$me}/apps/autobrr/\"", $read('.config/autobrr/config.toml'));
        $this->assertStringContainsString("\"^/user-{$me}/apps/sonarr(\\\$|/)\"", $read('.lighttpd/custom.d/media-stack.conf'));
        $this->assertSame(2, count(file($stub.'/pkill.log')), 'the move reloads the account lighttpd once (lighttpd and php-cgi)');
        $link = function () use ($database) { return trim($this->pmssExecShellCommand('sqlite3 '.escapeshellarg($database).' '.escapeshellarg('SELECT Settings FROM Applications'))['output']); };
        if ($withDatabase) {
            $this->assertSame('{"baseUrl": "http://127.0.0.1:18989/user-'.$me.'/apps/sonarr"}', $link(), 'the update step moves the stored link along with the base URL');
            $databaseSum = md5_file($database);
        }

        $snapshot = [];
        foreach (array_keys($files) as $path) {
            $snapshot[$path] = $read($path);
        }
        $this->assertSame('ok', \pmssUserMediaStackPathsConverge($me, $home, $run, $installer, $asSelf));
        foreach ($snapshot as $path => $content) {
            $this->assertSame($content, $read($path), 'second update leaves '.$path);
        }
        $this->assertSame(2, count(file($stub.'/pkill.log')), 'the second update restarts nothing');
        if ($withDatabase) {
            $this->assertSame($databaseSum, md5_file($database), 'the second update leaves the database as it is');
        }
    }
    public function testFailedMoveLeavesTheAccountDueForTheNextUpdate(): void
    {
        $root = $this->pmssMakeTempDir('pmss-update-media-retry-');
        $script = $this->pmssLibraryFixture('MediaStackRetryFixture', 'scripts/lib/update/userMaintenance.php', <<<'PHP'
class RuntimeException extends \RuntimeException {}
class UserConfigStore {}
class users { public static function listHomeUsers() { return ['fixtur01', 'fixtur02']; } }
function logMessage($message) {}
function pmssUserLog($user, $message) { $GLOBALS['logs'][$user][] = $message; }
function pmssLogJson($data) { $GLOBALS['summaryStatus'] = $data['status']; }
function pmssUserAccountLookup($user) { return null; }
function pmssUserCgroupSliceSelfHeal(...$args) { return true; }
function pmssEnsureLingerAndDocker($user) {}
function pmssUserServicesParked($user) { return false; }
function is_file($path) { return strpos($path, '/scripts/') === 0 ? true : \is_file($path); }
function file_get_contents($path) { return $path === '/etc/seedbox/config/version' ? 'fixture' : \file_get_contents($path); }
function runUserStep($user, $label, $command, $skip = []) { return 0; }
function pmssUpdateUserEnvironment($user, $sha, &$reason) { return true; }
function pmssUserMediaStackPathsConverge($user) { $GLOBALS['moved'][] = $user; return $GLOBALS['media'][$user]; }
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'$GLOBALS["root"] = '.var_export($root, true).';'
            .'\putenv("PMSS_TEST_MODE=1"); \putenv("PMSS_DRY_RUN=0"); \putenv("PMSS_DOCKER_PACKAGES_CHANGED=0");'
            .'\putenv("PMSS_LOG_DIR=".$GLOBALS["root"]); \putenv("PMSS_USER_REFRESH_STATE_DIR=".$GLOBALS["root"]."/state");',
            ['users/refreshState.php', 'users/legacyCpuQuota.php', 'users/maintenanceAccount.php']);
        $script .= \pmssTestingJsonReportSource(<<<'PHP'
foreach (['failed', 'ok', 'ok'] as $fixtur01) {
    $GLOBALS['media'] = ['fixtur01' => $fixtur01, 'fixtur02' => 'none'];
    $GLOBALS['moved'] = $GLOBALS['logs'] = [];
    \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUpdateAllUsers', ['index-sha']);
    $runs[] = ['moved' => $GLOBALS['moved'], 'logs' => $GLOBALS['logs'], 'status' => $GLOBALS['summaryStatus'],
        'marked' => [pmssUserRefreshAlreadyDone('fixtur01', pmssUserRefreshSignature('index-sha')),
            pmssUserRefreshAlreadyDone('fixtur02', pmssUserRefreshSignature('index-sha'))]];
}
PHP, '$runs', '$runs = [];');
        $runs = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(['fixtur01', 'fixtur02'], $runs[0]['moved']);
        $this->assertSame([false, true], $runs[0]['marked'], 'a failed move leaves the account without its refresh marker');
        $this->assertSame('warn', $runs[0]['status']);
        $this->assertStringContainsString('[WARN] Skipping user refresh marker: media-stack app path move failed; will retry next update', implode("\n", $runs[0]['logs']['fixtur01']));
        $this->assertSame(['fixtur01'], $runs[1]['moved'], 'the next update retries the failed account and skips the completed one');
        $this->assertSame([true, true], $runs[1]['marked']);
        $this->assertSame('ok', $runs[1]['status']);
        $this->assertSame([], $runs[2]['moved'], 'once moved, a same-version update skips both accounts');
    }
    public function testRetryAfterAPartialMoveRestartsTheAppsTheFailedMoveChanged(): void
    {
        $me = trim((string) shell_exec('id -un'));
        $this->assertMatches('/^[a-z_][a-z0-9_-]*$/', $me);
        $home = $this->pmssMakeTempDir('pmss-update-media-partial-');
        $stub = $this->pmssMakeTempDir('pmss-update-media-partial-stub-');
        $log = $stub.'/tmux.log';
        // tmux reports a running Sonarr session; every call is recorded, nothing is started for real.
        $this->pmssWriteExecutableFile($stub.'/tmux', "#!/bin/sh\necho \"\$*\" >> ".escapeshellarg($log)."\n"
            ."case \"\$*\" in *list-panes*=sonarr*) echo \"\$HOME/.bin/Sonarr/Sonarr.dll\" ;; *list-panes*) exit 1 ;; esac\nexit 0\n");
        $this->pmssWriteExecutableFile($stub.'/pkill', "#!/bin/sh\nexit 0\n");
        $this->pmssWriteExecutableFile($stub.'/lighttpd', "#!/bin/sh\nexit 0\n");
        // An earlier move changed Sonarr's base URL and then failed before rewriting the routes.
        $this->pmssWriteRelativeFile($home, '.lighttpd/custom.d/media-stack.conf', "\$HTTP[\"url\"] =~ \"^/sonarr(\\\$|/)\" {\n}\n");
        $this->pmssWriteRelativeFile($home, '.config/sonarr/config.xml', "<Config>\n  <Port>18989</Port>\n  <UrlBase>/user-{$me}/apps/sonarr</UrlBase>\n</Config>\n");
        // The other apps keep their installed ports (the move reuses them) and the bases the account chose.
        $this->pmssWriteRelativeFile($home, '.config/radarr/config.xml', "<Config>\n  <Port>17878</Port>\n  <UrlBase>/my-radarr</UrlBase>\n</Config>\n");
        $this->pmssWriteRelativeFile($home, '.config/prowlarr/config.xml', "<Config>\n  <Port>19696</Port>\n  <UrlBase>/my-prowlarr</UrlBase>\n</Config>\n");
        $this->pmssWriteRelativeFile($home, '.config/sabnzbd/sabnzbd.ini', "[misc]\nport = 18080\nurl_base = /my-sabnzbd\n");
        $this->pmssWriteRelativeFile($home, '.config/autobrr/config.toml', "port = 17474\nbaseUrl = \"/my-autobrr/\"\n");
        $this->pmssWriteRelativeFile($home, 'bin/mediaStackLinks.sh', $this->pmssReadRepoFile('etc/skel/bin/mediaStackLinks.sh'));
        $run = function ($user, $label, $command) use ($stub) {
            return $this->pmssExecShellCommand('PATH='.escapeshellarg($stub).':"$PATH" '.$command, [], '')['rc'];
        };
        $asSelf = function ($user, $command) use ($home) { return 'env HOME='.escapeshellarg($home).' '.$command; };

        $this->assertSame('ok', \pmssUserMediaStackPathsConverge($me, $home, $run, $this->pmssRepoPath('etc/skel/install-media-stack.sh'), $asSelf));
        $this->assertStringContainsString("\"^/user-{$me}/apps/sonarr(\\\$|/)\"", (string) file_get_contents($home.'/.lighttpd/custom.d/media-stack.conf'));
        $this->assertStringContainsString('kill-session -t =sonarr', (string) @file_get_contents($log), 'the retry restarts Sonarr, whose base URL the failed move had already changed');
    }
}
