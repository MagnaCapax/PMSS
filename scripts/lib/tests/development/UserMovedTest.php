<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/user/moved.php';

/** A store that counts the writes that also refresh the account's home cache. */
class MovedRecordingStore extends \UserConfigStore
{
    public $persisted = 0;

    public function persist(string $username, array $payload): bool
    {
        ++$this->persisted;
        return parent::persist($username, $payload);
    }
}

/** Exercise moved argument, persistence, predicate, and reversible lifecycle contracts. */
class UserMovedTest extends InputObservationTestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-moved-']; }

    private function store(): \UserConfigStore
    {
        $store = new \UserConfigStore($this->tempDir.'/config');
        $this->assertTrue($store->set('mvdtst', ['ramMiB' => 512, 'rtorrentPort' => 5000, 'quota' => 5, 'quotaBurst' => 6]));
        return $store;
    }

    public function testCanonicalDatesAndClearParse(): void
    {
        foreach (['2026-01-01', '2028-02-29', '2000-02-29', '9999-12-31', '2020-01-01'] as $date) {
            $this->assertSame(['mvdtst', $date], \pmssUserMovedParseArguments(['userMoved.php', ' MVDTST ', '--until='.$date]));
        }
        $this->assertSame(['mvdtst', null], \pmssUserMovedParseArguments(['userMoved.php', 'mvdtst', '--clear']));
    }

    public function testMalformedArgumentsFailBeforeOperations(): void
    {
        $cases = [[], ['mvdtst'], ['bad;id', '--clear'], ['../mvdtst', '--clear'], ['mvdtst', '--clear', '--until=2026-01-01'],
            ['mvdtst', '--other'], ['mvdtst', '--until=2026-02-30'], ['mvdtst', '--until=2026-1-1'], ['mvdtst', '--until=1900-02-29'],
            ['mvdtst', '--until=0000-01-01'], ['mvdtst', '--until=2026-00-01'], ['mvdtst', '--until=2026-12-32'],
            ['mvdtst', "--until=2026-01-01\n"], ['mvdtst', '--until=2026-01-01;id'], ['mvdtst', '--until=$(id)']];
        foreach ($cases as $args) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($args): void {
                \pmssUserMovedParseArguments(array_merge(['userMoved.php'], $args));
            });
            // Invoke the real CLI too: errors must have a failing exit status.
            $result = $this->pmssRunRepoPhpScriptCommand('scripts/userMoved.php', $args);
            $this->assertTrue($result['rc'] !== 0);
            $this->assertTrue(trim($result['output']) !== '');
        }
    }

    public function testMovedStoreRoundTripsUpdatesAndClearsWithoutCache(): void
    {
        $store = $this->store();
        $this->assertFalse($store->setMovedUntil('missing', '2026-11-01'));
        foreach (['2026-11-01', '2026-12-01'] as $date) {
            $this->assertTrue($store->setMovedUntil('mvdtst', $date));
            $this->assertSame($date, \pmssUserMovedUntil('mvdtst', $store));
            $payload = $store->get('mvdtst');
            $payload['quota'] = 10;
            $this->assertTrue($store->set('mvdtst', $payload));
            $this->assertSame($date, $store->get('mvdtst')['movedUntil']);
        }
        $path = $this->tempDir.'/config/users/mvdtst.json';
        $this->assertSame(0640, fileperms($path) & 0777);
        $this->assertFalse($store->setMovedUntil('mvdtst', '2026-02-30'));
        $this->assertTrue($store->setMovedUntil('mvdtst', null));
        $this->assertFalse(array_key_exists('movedUntil', $store->get('mvdtst')));
        foreach (['2026-02-30', '2026-1-1', "2026-01-01\n", ['2026-01-01'], true] as $invalid) {
            $payload = $store->get('mvdtst');
            $payload['movedUntil'] = $invalid;
            $this->assertTrue($store->set('mvdtst', $payload));
            $this->assertSame(null, \pmssUserMovedUntil('mvdtst', $store));
        }
        // Moving an account must not write the account's home cache, which persist() would.
        $recording = new MovedRecordingStore($this->tempDir.'/config');
        $this->assertTrue($recording->setMovedUntil('mvdtst', '2026-11-01'));
        $this->assertTrue($recording->setMovedUntil('mvdtst', null));
        $this->assertSame(0, $recording->persisted);
    }

    public function testSharedPredicateUsesStoreAndLeavesWebRootPredicateUnchanged(): void
    {
        $this->store();
        $this->pmssWriteFile($this->tempDir.'/home/mvdtst/www/index.php', 'keep');
        $script = 'namespace MovedPredicateFixture; function pmssUserMovedUntil($user) { return \\pmssUserMovedUntil($user, $GLOBALS["store"]); }';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdog.php', 'MovedPredicateFixture');
        $script .= '$GLOBALS["store"] = new \\UserConfigStore('.var_export($this->tempDir.'/config', true).');';
        $script .= '$root = '.var_export($this->tempDir.'/home', true).'; $out = [];';
        $script .= '$out[] = pmssUserServicesParked("mvdtst", $root); $GLOBALS["store"]->setMovedUntil("mvdtst", "2020-01-01");';
        $script .= '$out[] = pmssUserServicesParked("mvdtst", $root); $out[] = pmssUserWebRootUnavailable("mvdtst", $root);';
        $script .= '$GLOBALS["store"]->setMovedUntil("mvdtst", null); $out[] = pmssUserServicesParked("mvdtst", $root);';
        $script .= 'mkdir($root."/mvdtst/www-disabled"); $out[] = pmssUserServicesParked("mvdtst", $root);';
        $script .= '$out[] = pmssUserServicesParked("missing", $root); echo json_encode($out);';
        $this->assertSame([false, true, false, false, true, true], $this->pmssRunInlinePhpJson($script));
    }

    public function testTransmissionWatchdogParksMovedAccountsBeforeAnyStartLogic(): void
    {
        // The cron body runs for one parked and one running account with its account-facing steps recorded.
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/cron'), true), EntrypointFixtureTestCase::pmssEntrypointSource($this->pmssReadRepoFile('scripts/cron/transmissionInstancesCheck.php'), null));
        $script = 'namespace TransmissionWatchdogFixture; $GLOBALS["events"] = [];'
            .'function pmssCronLockAcquire(...$a) { return true; } function pmssListManagedUsersResult(...$a) { return []; }'
            .'function pmssListManagedUsersFromResult($r) { return ["parked", "active"]; }'
            .'function pmssUserServicesParked($user) { return $user === "parked"; }'
            .'function pmssUserWatchdogTerminateProcesses($user, $names) { $GLOBALS["events"][] = ["terminate", $user, $names]; }'
            .'function pmssUserWatchdogBackoffActive($user, $service) { $GLOBALS["events"][] = ["backoff", $user, $service]; return true; }'
            .'function pmssLighttpdTransmissionSelected($user, $home) { $GLOBALS["events"][] = ["selected", $user]; return false; }'
            .'eval('.var_export('namespace TransmissionWatchdogFixture;'.$source, true).'); echo json_encode($GLOBALS["events"]);';
        $this->assertSame([['terminate', 'parked', ['transmission-daemon']], ['backoff', 'active', 'transmission']], $this->pmssRunInlinePhpJson($script),
            'a moved account has its leftover daemon stopped and reaches no start decision; a running account still does');
    }

    public function testLifecyclePersistsBeforeStopAndClearDoesNotStartAnything(): void
    {
        $this->store();
        // Keep logging/shell work hermetic; subclass internal exceptions since PHP cannot alias them.
        $script = 'namespace MovedLifecycleFixture; require_once '.var_export($this->pmssRepoPath('scripts/lib/user/moved.php'), true).';';
        $script .= 'class_alias("UserConfigStore", __NAMESPACE__."\\\\UserConfigStore"); class RuntimeException extends \\RuntimeException {}';
        $script .= 'function pmssUserLifecycleContextLogHomeInfo(...$args) {} function pmssUserLifecycleContextLogStatusMessage(...$args) {}';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/moved.php', 'MovedLifecycleFixture');
        $script .= '$store = new UserConfigStore('.var_export($this->tempDir.'/config', true).'); $events = [];';
        $script .= '$stop = function($user) use ($store, &$events) { $events[] = $store->get($user)["movedUntil"]; return 0; };';
        $script .= '$refresh = function() use (&$events) { $events[] = "refresh"; return 0; }; $out = [];';
        $script .= 'foreach (["2026-11-01", "2026-12-01", null, null] as $date) $out[] = pmssUserMovedApply("mvdtst", $date, $store, $stop, $refresh);';
        $script .= 'echo json_encode([$out, $events, $store->get("mvdtst")]);';
        $result = $this->pmssRunInlinePhpJson($script, [], '2>&1');
        $this->pmssAssertArraySubsetSame([[0, 0, 0, 0],
            ['2026-11-01', 'refresh', '2026-12-01', 'refresh', 'refresh']], $result);
        $this->assertFalse(isset($result[2]['movedUntil']));
    }

    public function testStopsManagedAppsWithoutSignallingSshOrWritingHomeMarkers(): void
    {
        $script = $this->pmssObservationLibraryFixture('MovedStopFixture', 'scripts/lib/user/moved.php', <<<'PHP'
function rtorrentProcessKillManagedPids($user, $signal) { $GLOBALS['events'][] = ['rtorrent', $user, $signal]; }
function pmssUserWatchdogTerminateProcesses($user, $names) { $GLOBALS['events'][] = ['processes', $names]; }
function pmssToggleAppCatalogRead() { return [['watchdogProcess' => 'slskd']]; }
function pmssMediaStackWatchdogAppDefinitions() { return ['sonarr' => []]; }
function pmssMediaStackWatchdogSessionRunning($user, $app) { return true; }
function pmssBuildUserShellCommand($user, $command) { return 'account:'.$user.' '.$command; }
function pmssUserLifecycleStep($action, $user, $step, $command, $dryRun) {
    return observe([$step, $command], 0, 'step');
}
PHP
        );
        $script .= 'echo json_encode(operationObserve(__NAMESPACE__."\\\\pmssUserMovedStopServices", ["mvdtst"]));';
        [$rc, $events] = $this->pmssRunInlinePhpJson($script, [], '2>&1');
        $this->assertSame(0, $rc);
        $this->assertSame(['rtorrent', 'mvdtst', 9], $events[0]);
        $this->assertSame(['lighttpd', 'php-cgi', 'deluged', 'deluge-web', 'qbittorrent-nox', 'rclone', 'transmission-daemon', 'slskd'], $events[1][1]);
        $this->pmssAssertArraySubsetSame([2 => ['stop_sonarr', "account:mvdtst tmux kill-session -t '=sonarr'"],
            3 => ['stop_docker', "php '/scripts/util/userDocker.php' 'mvdtst' 'stop'"]], $events);
    }
}
