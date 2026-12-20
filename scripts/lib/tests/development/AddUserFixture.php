<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/user/add/provisioningRuntime.php';

/** Run addUser's configuration step and the whole addUser.php flow for an account called fixtur01, every host operation recorded. */
trait AddUserFixture
{
    /**
     * Cases: present (files that exist), user (extra account fields).
     *
     * @return array<int, array> the events in order: store, deny, step, fatal
     */
    protected function observeUserConfigApply(array $case): array
    {
        $script = 'namespace UserConfigApplyFixture;$GLOBALS["case"] = '.var_export($case, true).';'.<<<'PHP'
class users { public function addUser($name, $payload) { record('store', $payload); } }
class Stop extends \Exception {}
function record(...$event) { $GLOBALS['events'][] = $event; }
function is_file($path) { return in_array($path, $GLOBALS['case']['present'] ?? [], true); }
function logProvisionMessage($message) {}
function runProvisionStep($description, $command) { record('step', $description); return 0; }
function pmssAddUserRunRequiredProvisionStep($description, $command, $detail, $code) { record('step', $description); }
function pmssEnsureIntelRenderNodeDenies($logger) { record('deny'); }
function pmssReadRegularFileInt($path) { return 0; }
function pmssUpdateQbittorrentPassword($user, $password) { return false; }
function pmssAddUserFatalExit($status, $detail, $code) { record('fatal', $status, $detail, $code); throw new Stop(); }
$GLOBALS['events'] = [];
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/userConfigApply.php', 'UserConfigApplyFixture')
            .'try { pmssAddUserUserConfigApply(new users(), '.var_export(($case['user'] ?? []) + ['name' => 'fixtur01', 'memory' => 1024, 'quota' => 100], true)
            .', "/fixture/home"); } catch (Stop $stop) {} echo json_encode($GLOBALS["events"]);';
        $run = $this->pmssExecInlinePhp($script);
        $events = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($events), 'userConfigApply fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1200)));
        return $events;
    }

    /**
     * Cases: present (files that exist), failing (a command substring whose step exits 1), environmentOk, appStart (steps the app profile asks to run).
     *
     * @return array{exit:?int, events:array<int, array>}
     */
    protected function observeAddUser(array $case): array
    {
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', EntrypointFixtureTestCase::pmssEntrypointSource($this->pmssReadRepoFile('scripts/addUser.php'), '/^\h*require_once [^\n]+;\n/m'));
        $script = 'namespace AddUserFixture;$GLOBALS["case"] = '.var_export($case, true).';'.<<<'PHP'
class users {}
function record(...$event) { $GLOBALS['result']['events'][] = $event; }
function fixtureExit($code) { $GLOBALS['result']['exit'] = $code; exit($code); }
function is_file($path) { return in_array($path, $GLOBALS['case']['present'] ?? [], true); }
function file_exists($path) { return false; }
function pmssAddUserParseCli($argv) { return ['user' => ['name' => 'fixtur01'], 'help' => false]; }
function pmssCliArgv($argv) { return []; }
function pmssStdoutHeartbeatStartForStdout() {}
function pmssRequireHomeMounted($name) {}
function pmssNormalizeUsername($name) { return $name; }
function pmssAddUserRuntimeInit() {}
function pmssUsernameCreateValidationError($name) { return null; }
function pmssUserLifecycleContextLog(...$args) {}
function pmssRuntimeLockPath($name) { return '/run/'.$name; }
function pmssLockFileAcquire($path, $nonBlocking, $mode, $createParent, $closeOnBusy, &$busy) { $busy = false; return true; }
function pmssAddUserEnsurePreflightState($db, $user, $home) {}
function pmssAddUserFailureRollbackInit($db, $name, $home) {}
function pmssAddUserSystemUserCreate($user, $home) { record('create'); }
function pmssAddUserUserConfigApply($db, $user, $home) { record('config'); }
function pmssUserAppProfileApply($user, $home, $x = null, $phase = 'early') { return $phase === 'early' ? ($GLOBALS['case']['appStart'] ?? []) : []; }
function pmssUpdateUserEnvironment($name) { record('environment'); return $GLOBALS['case']['environmentOk'] ?? true; }
function logProvisionMessage($message) {}
function runProvisionStep($description, $command) {
    record('step', $description);
    return isset($GLOBALS['case']['failing']) && strpos($command, $GLOBALS['case']['failing']) !== false ? 1 : 0;
}
function pmssAddUserPostProvision($user, $home) { record('post'); }
function pmssAddUserFatalExit($status, $detail, $code, $extra = [], $stderr = null) { record('fatal', $code); fixtureExit(1); }
function finalizeProvision($status, $message, $exitCode) { record('finalize', $status); fixtureExit($exitCode); }
$GLOBALS['result'] = ['exit' => null, 'events' => []];
register_shutdown_function(static function () { echo json_encode($GLOBALS['result']); });
$argv = ['addUser.php', 'fixtur01'];
PHP
            .\pmssTestingFunctionExports(['pmssAddUserRunRequiredProvisionStep'], 'AddUserFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/add/artifactVerification.php', 'AddUserFixture')
            .'eval('.var_export('namespace AddUserFixture;'.$source, true).');';
        $run = $this->pmssExecInlinePhp($script);
        $result = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($result) && $result['events'] !== [], 'addUser fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1200)));
        return $result;
    }

    /** The event names in order, with the label or code of steps and fatals appended. */
    protected function addUserSteps(array $result): array
    {
        return array_map(static function (array $event): string { return implode(' ', array_map('strval', $event)); }, $result['events']);
    }

    /** All artifact files a finished account has, as paths under a fixture home. */
    protected function addUserArtifacts(): array
    {
        return ['/etc/nginx/users/fixtur01', '/home/fixtur01/.rtorrent.rc', '/home/fixtur01/.lighttpd.conf',
            '/home/fixtur01/.lighttpd/.htpasswd', '/home/fixtur01/.quota'];
    }
}
