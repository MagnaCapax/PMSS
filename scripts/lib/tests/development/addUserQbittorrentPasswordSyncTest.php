<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/AddUserFixture.php';

class addUserQbittorrentPasswordSyncTest extends LibraryFixtureTestCase
{
    use AddUserFixture;

    /** Provisioning runs the user-config phase; the account's qBittorrent.conf is created by one of its steps. */
    private function runConfigPhase(string $password): array
    {
        $home = $this->pmssMakeTempDir('pmss-add-qbt-');
        $conf = $home.'/fixtur01/.config/qBittorrent/qBittorrent.conf';
        $script = $this->pmssLibraryFixture('AddUserQbtFixture', 'scripts/lib/user/add/userConfigApply.php', <<<'PHP'
class users { public function addUser($name, $payload) {} }
function pmssEnsureIntelRenderNodeDenies($logger) {}
function is_file($path) { return \is_file($path) || $path === '/etc/nginx/users/fixtur01'; }
function logProvisionMessage($message) { $GLOBALS['steps'][] = $message; }
function runProvisionStep($description, $command) { $GLOBALS['steps'][] = $description; return 0; }
function pmssAddUserRunRequiredProvisionStep($description, $command, $failure, $code) {
    $GLOBALS['steps'][] = $description;
    // What the user-config tool leaves behind: the file with the upstream defaults.
    @mkdir(dirname(getenv('CONF')), 0755, true);
    file_put_contents(getenv('CONF'), "[Preferences]\nWebUI\\Port=8080\n");
}
PHP).<<<'PHP'
$GLOBALS['steps'] = [];
pmssAddUserUserConfigApply(new users(), ['name' => 'fixtur01', 'password' => getenv('ACCOUNT_PASSWORD'), 'memory' => 1024, 'quota' => 1000], '/fixture/home');
echo json_encode(['steps' => $GLOBALS['steps'], 'conf' => (string) @file_get_contents(getenv('CONF'))]);
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_HOME_DIR' => $home, 'CONF' => $conf, 'ACCOUNT_PASSWORD' => $password], '2>&1');
    }

    /** The account's password, as a qBittorrent PBKDF2 hash, is in the config once provisioning has applied the user configuration. */
    public function testProvisioningSyncsQbittorrentPasswordAfterUserConfig(): void
    {
        $result = $this->runConfigPhase('account-password-1');
        $this->assertTrue(preg_match('/WebUI\\\\Password_PBKDF2="?@ByteArray\(([A-Za-z0-9+\/=]+):([A-Za-z0-9+\/=]+)\)/', $result['conf'], $m) === 1, $result['conf']);
        foreach (['account-password-1' => true, 'adminadmin' => false] as $password => $matches) {
            $this->assertSame($matches, hash_equals(base64_decode($m[2]), hash_pbkdf2('sha512', $password, base64_decode($m[1]), 100000, 64, true)), $password);
        }
        $this->assertSame('Synced qBittorrent password', end($result['steps']));
        $this->assertTrue(array_search('Apply user configuration', $result['steps'], true) < count($result['steps']) - 1);
    }

    /** Services start only after the user-config phase, which is the one that stores the password. */
    public function testQbittorrentPasswordSyncStillRunsBeforeServiceStartup(): void
    {
        $steps = $this->addUserSteps($this->observeAddUser(['present' => $this->addUserArtifacts(), 'appStart' => [['Start fixture app', 'true']]]));
        $config = array_search('config', $steps, true);
        $app = array_search('step Start fixture app', $steps, true);
        $this->assertTrue($config !== false && $app !== false && $config < $app, implode(' | ', $steps));
        foreach ($steps as $index => $step) {
            if (strpos($step, 'step ') === 0) $this->assertTrue($index > $config, $step.' ran before the user configuration phase: '.implode(' | ', $steps));
        }
    }

    /** The welcome page never shows the upstream default password and tells the customer to set their own. */
    public function testWelcomePageNoLongerAdvertisesLegacyAdminadminPassword(): void
    {
        // An account whose tree has no configure page still gets the older welcome page, which lists the app passwords itself.
        $page = $this->pmssWithCustomerPanelRender(function (string $home, callable $render): string {
            $this->assertTrue(unlink($home.'/www/configure.php'));
            return $render('welcome.php', ['minBytes' => 5000, 'query' => ''])['stdout'];
        });
        $this->assertStringContainsString('set a separate WebUI password', $page);
        $this->assertStringNotContainsString('admin'.'admin', $page);
    }

    /** Run the customer qBittorrent endpoint for a start request against an account whose config holds the given lines. */
    private function requestQbittorrentStart(string $configLines, ?string $postedPassword): array
    {
        $home = $this->pmssMakeTempDir('pmss-qbt-frontend-');
        foreach (glob($this->pmssRepoPath('etc/skel/www').'/*.php') as $file) {
            $this->pmssWriteFile($home.'/www/'.basename($file), (string) file_get_contents($file));
        }
        // Only the request plumbing is replaced: the toggle reports instead of starting a daemon.
        $this->pmssWriteFile($home.'/www/scriptsInc.php', <<<'PHP'
<?php
require_once __DIR__.'/scriptsIncFiles.php';
require_once __DIR__.'/scriptsIncAppProcess.php';
function pmssFrontendActionRequest() { return 'start'; }
function pmssFrontendPostActionRequired() {}
function pmssFrontendToggleAction($file, $start, $stop) { echo 'TOGGLED'; }
PHP
        );
        $conf = $this->pmssWriteFile($home.'/.config/qBittorrent/qBittorrent.conf', "[Preferences]\nGeneral\\Locale=en\n".$configLines);
        chmod($conf, 0600);
        $run = $this->pmssExecArgvCommand([PHP_BINARY, '-r', '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = '
            .($postedPassword === null ? '[]' : var_export(['qbittorrentPassword' => $postedPassword], true)).';'
            .' ob_start(); register_shutdown_function(function () { echo json_encode([http_response_code(), ob_get_clean()]); }); require '.var_export($home.'/www/qbittorrent.php', true).';'],
            ['HOME' => $home, 'PMSS_HOME_DIR' => dirname($home)], '2>/dev/null'); // the page trusts only paths below the home root
        return [$this->pmssDecodeJsonArray($run['output'], $run['output']), (string) file_get_contents($conf)];
    }

    /** A start without a stored WebUI password asks for one (428), stores it as a PBKDF2 hash, and leaves an account that has one alone. */
    public function testQbittorrentFrontendRequestsPasswordOnlyWhenHashIsMissing(): void
    {
        [$answer, $conf] = $this->requestQbittorrentStart('', null);
        $this->assertSame([428, 'qBittorrent WebUI password sync required'], $answer);
        $this->assertStringNotContainsString('Password_PBKDF2', $conf);

        [$answer, $conf] = $this->requestQbittorrentStart('', 'webui-password-1');
        $this->assertSame('TOGGLED', $answer[1]);
        $this->assertTrue(preg_match('/WebUI\\\\Password_PBKDF2="?@ByteArray\(([A-Za-z0-9+\/=]+):([A-Za-z0-9+\/=]+)\)/', $conf, $m) === 1, $conf);
        $this->assertTrue(hash_equals(base64_decode($m[2]), hash_pbkdf2('sha512', 'webui-password-1', base64_decode($m[1]), 100000, 64, true)));
        $this->assertStringNotContainsString('webui-password-1', $conf);

        $stored = "WebUI\\Password_PBKDF2=\"@ByteArray(".base64_encode(str_repeat('s', 16)).':'.base64_encode(str_repeat('h', 64)).")\"\n";
        [$answer, $after] = $this->requestQbittorrentStart($stored, 'another-password');
        $this->assertSame([200, 'TOGGLED'], [$answer[0] === false ? 200 : $answer[0], $answer[1]]);
        $this->assertStringContainsString($stored, $after);
    }

    public function testWelcomeRetriesQbittorrentStartWithPasswordPost(): void
    {
        $this->assertOrderedStrings([
            'function pmssActionRequest(action, passwordValue)',
            'if (xhr.status === 428 && action.passwordField)',
            "window.prompt('Set a separate qBittorrent WebUI password and keep it for future logins.')",
            'pmssActionRequest(action, password).done',
            'if (action.passwordField && passwordValue !== undefined)',
            "request.type = 'POST';",
            'request.data[action.passwordField] = passwordValue;',
            'function pmssRunAction(button, url, successMessage, shouldReload, pendingMessage, passwordFieldName, passwordValue)',
            "url.indexOf('qbittorrent.php') === 0 ? 'qbittorrentPassword' : ''",
            'pmssActionRequest(action, passwordValue).done',
        ], $this->pmssReadScriptsIncSources());
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/welcome.php', ['pmssActionScriptJs()', 'pmssCustomerAppsSectionHtmlBuild($appsStatus']);
    }
}
