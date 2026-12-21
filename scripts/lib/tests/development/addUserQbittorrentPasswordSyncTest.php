<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/AddUserFixture.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

class addUserQbittorrentPasswordSyncTest extends LibraryFixtureTestCase
{
    use AddUserFixture;
    use NodeBrowserTrait;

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
        $run = $this->pmssExecArgvCommand([PHP_BINARY, '-r', 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = '
            .($postedPassword === null ? '[]' : var_export(['qbittorrentPassword' => $postedPassword], true)).';'
            .' \pmssTestingStdoutShutdownCapture(static function ($output) { return json_encode([http_response_code(), $output]); }); require '.var_export($home.'/www/qbittorrent.php', true).';'],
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

    /** The older welcome page lists the apps and carries the script that starts them. */
    public function testWelcomePageCarriesTheAppsSectionAndTheScriptThatDrivesIt(): void
    {
        $page = $this->pmssWithCustomerPanelRender(function (string $home, callable $render): string {
            $this->assertTrue(unlink($home.'/www/configure.php'));
            return $render('welcome.php', ['minBytes' => 5000, 'query' => ''])['stdout'];
        });
        $this->assertStringContainsAllStrings(['<section class="pmss-apps-section" data-status-url="welcome.php?status=1">', 'function pmssActionRequest(action, passwordValue)'], $page);
    }

    /**
     * The panel's shared action script, run in node against a jQuery stand-in: a start that the server answers with 428
     * asks for a WebUI password and sends the request again with it; a cancelled prompt, another status or another app does not.
     */
    public function testActionScriptRetriesAQbittorrentStartWithThePasswordTheCustomerTypes(): void
    {
        $script = json_decode($this->pmssRunInlinePhpRequire($this->pmssRepoPath('etc/skel/www/scriptsInc.php'), 'echo json_encode(pmssActionScriptJs());'), true);
        $this->assertTrue(is_string($script) && $script !== '', 'the page script could not be built');
        $result = $this->pmssNodeRunJson($this->pmssNodeJqueryStandIn().'const SCRIPT = '.json_encode($script).';'.<<<'JS'

const prompts = [];
let answers = [];
global.window = { prompt: function (message) { prompts.push(message); return answers.shift(); }, setTimeout: function () { return 1; }, clearTimeout: function () {} };
global.window.parent = global.window;
global.location = { origin: 'https://node.example.test', reload: function () {} };
global.document = {};
global.alert = function (message) { events.push('alert:' + message); };
global.$ = $;
vm.runInThisContext(SCRIPT);
function fresh(typed) { ajaxCalls.length = 0; prompts.length = 0; events.length = 0; answers = typed; }
function seen(outcome) {
    return { ajax: ajaxCalls.map(function (r) { return { url: r.url, type: r.type, data: r.data }; }), prompts: prompts.slice(), outcome: outcome, alerts: events.filter(function (e) { return e.indexOf('alert:') === 0; }) };
}
function request(action, status) {
    const outcome = [];
    pmssActionRequest(action).done(function (payload) { outcome.push(['done', payload]); }).fail(function (xhr, cancelled) { outcome.push(['fail', xhr.status, cancelled]); });
    ajaxCalls[0].error({ status: status });
    return outcome;
}
const result = {};
fresh(['dummy-typed-password-1']);
let outcome = [];
pmssActionRequest({ url: 'qbittorrent.php?start=1', passwordField: 'qbittorrentPassword' }).done(function (payload) { outcome.push(['done', payload]); });
ajaxCalls[0].error({ status: 428 });
ajaxCalls[1].success('started');
result.retried = seen(outcome);
fresh([null]);
result.cancelled = seen(request({ url: 'qbittorrent.php?start=1', passwordField: 'qbittorrentPassword' }, 428));
fresh([]);
result.otherApp = seen(request({ url: 'deluge.php?start=1' }, 428));
fresh([]);
result.otherStatus = seen(request({ url: 'qbittorrent.php?start=1', passwordField: 'qbittorrentPassword' }, 500));
fresh(['dummy-typed-password-2']);
pmssRunAction({}, 'qbittorrent.php?start=1', 'Started', false, '', undefined, undefined);
ajaxCalls[0].error({ status: 428 });
ajaxCalls[1].success('started');
result.runAction = seen([]);
fresh([]);
pmssRunAction({}, 'deluge.php?start=1', 'Started', false, '', undefined, undefined);
ajaxCalls[0].error({ status: 428 });
result.runActionOtherApp = seen([]);
console.log(JSON.stringify(result));
JS
        );
        $retry = ['url' => 'qbittorrent.php?start=1', 'type' => 'POST', 'data' => ['qbittorrentPassword' => 'dummy-typed-password-1']];
        $this->assertSame([['url' => 'qbittorrent.php?start=1', 'type' => 'POST', 'data' => null], $retry], $result['retried']['ajax']);
        $this->assertSame([['done', 'started']], $result['retried']['outcome']);
        $this->assertSame(1, count($result['retried']['prompts']));
        $this->assertStringContainsString('qBittorrent WebUI password', $result['retried']['prompts'][0]);
        $this->assertSame([1, 1, [['fail', 428, true]]], [count($result['cancelled']['ajax']), count($result['cancelled']['prompts']), $result['cancelled']['outcome']]);
        $this->assertSame([1, 0, [['fail', 428, false]]], [count($result['otherApp']['ajax']), count($result['otherApp']['prompts']), $result['otherApp']['outcome']]);
        $this->assertSame([1, 0, [['fail', 500, false]]], [count($result['otherStatus']['ajax']), count($result['otherStatus']['prompts']), $result['otherStatus']['outcome']]);
        $this->assertSame(['qbittorrentPassword' => 'dummy-typed-password-2'], $result['runAction']['ajax'][1]['data']);
        $this->assertSame(['alert:Started'], $result['runAction']['alerts']);
        $this->assertSame([1, 0], [count($result['runActionOtherApp']['ajax']), count($result['runActionOtherApp']['prompts'])]);
    }
}
