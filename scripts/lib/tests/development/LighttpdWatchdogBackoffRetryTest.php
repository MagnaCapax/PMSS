<?php
/**
 * The lighttpd watchdog retry (ADR 0035 amendment, Refs #1286): one start inside the 15-minute backoff for one account with
 * no lighttpd process per run, bounded to one per 900 s per account by a second marker and only for the lighttpd caller.
 * The library runs for real against temporary runtime, home and config directories with a stub pgrep and a stub starter;
 * the cron script runs with recorders for its helpers, to show when an account is chosen and when it is retried.
 */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogBackoffRetry.php';

final class LighttpdWatchdogBackoffRetryTest extends EntrypointFixtureTestCase
{
    private const DEADLINE_ENV = ['PMSS_TEST_MODE' => '1', 'PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS' => '1'];

    /** Temporary home, config, bin and runtime directories for fixture accounts, with the environment that selects them. */
    private function fixture(array $users): array
    {
        $homes = $this->pmssMakeTempDir('pmss-retry-homes-');
        foreach ($users as $user) $this->pmssEnsureUserWebHome($homes, $user);
        $config = $this->pmssMakeTempDir('pmss-retry-config-').'/seedbox/config';
        return ['homes' => $homes, 'config' => $config, 'bin' => $this->pmssMakeTempDir('pmss-retry-bin-'),
            'work' => $this->pmssMakeTempDir('pmss-retry-work-'),
            'env' => ['PMSS_RUNTIME_DIR' => $this->pmssMakeTempDir('pmss-retry-runtime-'), 'PMSS_HOME_DIR' => $homes,
                'PMSS_CONFIG_DIR' => $config]];
    }

    /** A pgrep stub that finds a lighttpd process (this test's own PID) only for the listed accounts. */
    private function pgrepStub(string $bin, array $running): void
    {
        $arms = '';
        foreach ($running as $user) $arms .= $user.') echo '.getmypid()." ;;\n";
        $this->pmssWriteExecutableFiles($bin, ['pgrep' => "#!/bin/sh\ncase \"\$2\" in\n".$arms."*) exit 1 ;;\nesac\n"]);
    }

    /** A starter that logs each account it is asked to start, then runs $body; a sleep makes it run to its deadline. */
    private function starter(string $work, string $body = ''): string
    {
        $path = $work.'/startLighttpd';
        $this->pmssWriteExecutableFile($path, "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> ".escapeshellarg($work.'/starts.log')."\n".$body);
        return $path;
    }

    /** The accounts the stub starter was asked to start, in order. */
    private function starts(string $work): array
    {
        $log = $work.'/starts.log';
        return is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)), 'strlen')) : [];
    }

    /** Stamp a marker $age seconds before $now. */
    private function mark(string $user, string $service, int $now, int $age): void
    {
        $this->assertTrue(\pmssUserWatchdogBackoffStamp($user, $service, $now - $age));
    }

    public function testBackoffSinceReadsAStampOnlyInsideItsWindowAndStampReportsTheWrite(): void
    {
        $fx = $this->fixture([]);
        $this->pmssWithEnv($fx['env'], function (): void {
            $at = 1700000000;
            list($wrote, $printed) = $this->pmssCaptureStdout(static function () use ($at): bool {
                return \pmssUserWatchdogBackoffStamp('fixtur01', 'lighttpd', $at);
            });
            $this->assertTrue($wrote);
            $this->assertSame('', $printed);
            $path = \pmssUserWatchdogBackoffPath('fixtur01', 'lighttpd');
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame((string) $at, file_get_contents($path));
            $this->assertSame($at, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd', $at + 899));
            $this->assertTrue(\pmssUserWatchdogBackoffActive('fixtur01', 'lighttpd', $at + 899));
            // The window is 900 s: at exactly that age the stamp no longer counts.
            $this->assertSame(null, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd', $at + 900));
            $this->assertFalse(\pmssUserWatchdogBackoffActive('fixtur01', 'lighttpd', $at + 900));
            // Another service or account has no stamp.
            $this->assertSame(null, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd-retry', $at));
            $this->assertSame(null, \pmssUserWatchdogBackoffSince('fixtur02', 'lighttpd', $at));
            foreach (['', 'abc', '12x'] as $garbage) {
                file_put_contents($path, $garbage);
                $this->assertSame(null, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd', $at), 'content "'.$garbage.'"');
            }
            // Names that cannot become a marker file are refused, and so is a path that is not a regular file.
            $this->assertFalse(\pmssUserWatchdogBackoffStamp('../fixtur01', 'lighttpd', $at));
            $this->assertFalse(\pmssUserWatchdogBackoffStamp('fixtur01', 'Bad Service', $at));
            $this->assertSame(null, \pmssUserWatchdogBackoffSince('../fixtur01', 'lighttpd', $at));
            $blocked = \pmssUserWatchdogBackoffPath('fixtur01', 'lighttpd-retry');
            $this->assertTrue(mkdir($blocked));
            $this->assertFalse(\pmssUserWatchdogBackoffStamp('fixtur01', 'lighttpd-retry', $at));
            $this->assertTrue(is_dir($blocked));
        });
    }

    public function testStartInBackoffSkipsBothReadsOnlyForASpecWithoutAGate(): void
    {
        $fx = $this->fixture(['fixtur01']);
        $this->pmssWriteFile($fx['homes'].'/fixtur01/ready', '');
        $env = $fx['env'] + ['PMSS_TOGGLE_APP_STATE_DIR' => $fx['work'].'/state'];
        $this->pmssWithEnv($env, function () use ($fx): void {
            $work = $fx['work'];
            $this->mark('fixtur01', 'demo', time(), 60);
            $spec = function (string $name, array $options = []) use ($work): array {
                return \pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($work.'/'.$name), 'start requested', '', $options);
            };
            $ensure = function (array $spec, bool $startInBackoff): string {
                list(, $printed) = $this->pmssCaptureStdout(static function () use ($spec, $startInBackoff): void {
                    \pmssUserWatchdogEnsureServices('fixtur01', [$spec], ['demo' => false], $startInBackoff);
                });
                return $printed;
            };
            // The default keeps the backoff read: nothing starts.
            $ensure($spec('default'), false);
            $this->assertFalse(file_exists($work.'/default'));
            // The opt-in starts a plain spec inside the backoff.
            $this->assertStringContainsString('Start demo for user: fixtur01', $ensure($spec('plain'), true));
            $this->assertTrue(file_exists($work.'/plain'));
            // A spec with a secured marker or a crash-loop gate keeps both reads whatever the caller asks.
            $ensure($spec('secured', ['securedMarker' => 'ready']), true);
            $this->assertFalse(file_exists($work.'/secured'));
            $ensure($spec('gated', ['crashLoop' => 'demo']), true);
            $this->assertFalse(file_exists($work.'/gated'));
            $this->assertFalse(file_exists($work.'/state'), 'the crash-loop gate was not reached');
        });
    }

    public function testChooseTakesTheOldestOpenBackoffWithNoProcessAndNoOpenBound(): void
    {
        $users = ['fixtur01', 'fixtur02', 'fixtur03', 'fixtur04', 'fixtur05', 'fixtur06', 'fixtur07', 'fixtur08'];
        $fx = $this->fixture($users);
        $this->pmssEnsureDir($fx['homes'].'/fixtur04/www-disabled');
        $this->pmssWriteFile($fx['config'].'/users/fixtur05.json', json_encode(['lighttpdEnabled' => false]));
        $this->pgrepStub($fx['bin'], ['fixtur03']);
        $this->pmssWithPathPrefixedEnv($fx['bin'], $fx['env'], function () use ($users, $fx): void {
            $now = 1700000000;
            $choose = function (?int $at = null) use ($users, $fx, $now): ?string {
                return \pmssLighttpdWatchdogRetryChoose($users, $fx['homes'], $at ?? $now);
            };
            $this->mark('fixtur01', 'lighttpd', $now, 100);
            // Each of these is older than fixtur01, so only its own disqualifier keeps it from being chosen.
            $this->mark('fixtur02', 'lighttpd', $now, 500);
            $this->mark('fixtur02', 'lighttpd-retry', $now, 50);   // its retry bound is open
            $this->mark('fixtur03', 'lighttpd', $now, 400);        // a running daemon with an open backoff stays skipped
            $this->mark('fixtur04', 'lighttpd', $now, 300);        // parked
            $this->mark('fixtur05', 'lighttpd', $now, 200);        // lighttpd disabled by config
            $this->mark('fixtur06', 'lighttpd', $now, 901);        // its window has closed
            // fixtur07 has no marker.
            $this->assertSame('fixtur01', $choose());
            $this->mark('fixtur08', 'lighttpd', $now, 250);
            $this->assertSame('fixtur08', $choose(), 'the oldest open marker goes first');
            $this->mark('fixtur08', 'lighttpd-retry', $now, 10);
            $this->assertSame('fixtur01', $choose());
            $this->mark('fixtur01', 'lighttpd-retry', $now, 10);
            $this->assertSame(null, $choose());
            $this->assertSame(null, \pmssLighttpdWatchdogRetryChoose([], $fx['homes'], $now));
        });
    }

    public function testRetryWritesItsBoundFirstAndRunsOnlyTheStart(): void
    {
        $fx = $this->fixture(['fixtur01']);
        $starter = $this->starter($fx['work']);
        $this->pmssWithEnv($fx['env'], function () use ($fx, $starter): void {
            $now = time();
            $this->mark('fixtur01', 'lighttpd', $now, 100);
            list($ran, $printed) = $this->pmssCaptureStdout(function () use ($fx, $now, $starter): bool {
                return \pmssLighttpdWatchdogRetryRun('fixtur01', $fx['homes'], $now, $now, $starter);
            });
            $this->assertTrue($ran);
            $this->assertSame(['fixtur01'], $this->starts($fx['work']));
            $this->assertSame($now, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd-retry', $now));
            $this->assertStringContainsString('retry for fixtur01', $printed);
            $this->assertStringNotContainsString('re-armed', $printed);
            // The open bound ends a second call: no start, and the stamp stays where it was.
            list($again) = $this->pmssCaptureStdout(function () use ($fx, $now, $starter): bool {
                return \pmssLighttpdWatchdogRetryRun('fixtur01', $fx['homes'], $now, $now + 60, $starter);
            });
            $this->assertFalse($again);
            $this->assertSame(['fixtur01'], $this->starts($fx['work']));
            $this->assertSame($now, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd-retry', $now + 60));
        });
    }

    public function testRetryStartsNothingWhenItsBoundMarkerCannotBeWritten(): void
    {
        $fx = $this->fixture(['fixtur01']);
        $starter = $this->starter($fx['work']);
        $this->pgrepStub($fx['bin'], []);
        $this->pmssWithPathPrefixedEnv($fx['bin'], $fx['env'], function () use ($fx, $starter): void {
            $now = time();
            $this->mark('fixtur01', 'lighttpd', $now, 100);
            // A directory where the marker file belongs: it reads as no bound, and no write can succeed.
            $this->assertTrue(mkdir(\pmssUserWatchdogBackoffPath('fixtur01', 'lighttpd-retry')));
            $this->assertSame('fixtur01', \pmssLighttpdWatchdogRetryChoose(['fixtur01'], $fx['homes'], $now));
            list($ran, $printed) = $this->pmssCaptureStdout(function () use ($fx, $now, $starter): bool {
                return \pmssLighttpdWatchdogRetryRun('fixtur01', $fx['homes'], $now, $now, $starter);
            });
            $this->assertFalse($ran);
            $this->assertStringContainsString('could not be written', $printed);
            $this->assertSame([], $this->starts($fx['work']));
        });
    }

    public function testRetryStartsNothingForAnAccountParkedOrDisabledSinceItWasChosen(): void
    {
        $fx = $this->fixture(['fixtur01', 'fixtur02']);
        $starter = $this->starter($fx['work']);
        $this->pmssEnsureDir($fx['homes'].'/fixtur01/www-disabled');
        $this->pmssWriteFile($fx['config'].'/users/fixtur02.json', json_encode(['lighttpdEnabled' => false]));
        $this->pmssWithEnv($fx['env'], function () use ($fx, $starter): void {
            $now = time();
            foreach (['fixtur01', 'fixtur02'] as $user) {
                $this->mark($user, 'lighttpd', $now, 100);
                list($ran) = $this->pmssCaptureStdout(function () use ($user, $fx, $now, $starter): bool {
                    return \pmssLighttpdWatchdogRetryRun($user, $fx['homes'], $now, $now, $starter);
                });
                $this->assertFalse($ran, $user);
                $this->assertSame(null, \pmssUserWatchdogBackoffSince($user, 'lighttpd-retry', $now), $user.' wrote no bound');
            }
            $this->assertSame([], $this->starts($fx['work']));
        });
    }

    public function testRetryStartsNothingWhenTheBackoffClosedOrWasWrittenSinceTheAccountWasChosen(): void
    {
        $fx = $this->fixture(['fixtur01']);
        $starter = $this->starter($fx['work']);
        $this->pmssWithEnv($fx['env'], function () use ($fx, $starter): void {
            $now = time();
            $run = function (int $chosenAt) use ($fx, $now, $starter): bool {
                list($ran) = $this->pmssCaptureStdout(function () use ($fx, $chosenAt, $now, $starter): bool {
                    return \pmssLighttpdWatchdogRetryRun('fixtur01', $fx['homes'], $chosenAt, $now, $starter);
                });
                return $ran;
            };
            // No backoff is open: the account was handled in this run, or its window closed.
            $this->assertFalse($run($now));
            $this->mark('fixtur01', 'lighttpd', $now, 901);
            $this->assertFalse($run($now));
            // A backoff written after the account was chosen is the account's own timeout in this run.
            $this->mark('fixtur01', 'lighttpd', $now, 5);
            $this->assertFalse($run($now - 10));
            $this->assertSame([], $this->starts($fx['work']));
            $this->assertSame(null, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd-retry', $now), 'no bound was written');
            // One that was open when the account was chosen still allows the retry.
            $this->assertTrue($run($now));
            $this->assertSame(['fixtur01'], $this->starts($fx['work']));
        });
    }

    public function testRetryWhoseStartFiresItsDeadlineReArmsTheBackoffAndSaysSo(): void
    {
        $fx = $this->fixture(['fixtur01']);
        $starter = $this->starter($fx['work'], "sleep 30\n");
        $this->pmssWithEnv($fx['env'] + self::DEADLINE_ENV, function () use ($fx, $starter): void {
            $now = time();
            $this->mark('fixtur01', 'lighttpd', $now, 100);
            $began = microtime(true);
            list($ran, $printed) = $this->pmssCaptureStdout(function () use ($fx, $now, $starter): bool {
                return \pmssLighttpdWatchdogRetryRun('fixtur01', $fx['homes'], $now, $now, $starter);
            });
            $this->assertTrue(microtime(true) - $began < 20, 'the 30 s start was cut at its 1 s deadline');
            $this->assertTrue($ran);
            $this->assertStringContainsString('the start fired its deadline again', $printed);
            // The deadline wrote the lighttpd marker again, after the retry marker.
            $this->assertTrue(\pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd', $now) >= $now);
            $this->assertSame($now, \pmssUserWatchdogBackoffSince('fixtur01', 'lighttpd-retry', $now));
        });
    }

    public function testAStalledAccountIsRetriedAtMostOncePer900Seconds(): void
    {
        $fx = $this->fixture(['fixtur01']);
        $starter = $this->starter($fx['work']);
        $this->pgrepStub($fx['bin'], []);
        $this->pmssWithPathPrefixedEnv($fx['bin'], $fx['env'], function () use ($fx, $starter): void {
            $start = 1700000000;
            // The first start fired its deadline 30 s in, and opened the window.
            $this->mark('fixtur01', 'lighttpd', $start + 30, 0);
            $retries = [];
            $this->pmssCaptureStdout(function () use ($fx, $starter, $start, &$retries): void {
                for ($at = $start + 60; $at <= $start + 3600; $at += 60) {
                    $user = \pmssLighttpdWatchdogRetryChoose(['fixtur01'], $fx['homes'], $at);
                    if ($user === null) continue;
                    $this->assertTrue(\pmssLighttpdWatchdogRetryRun($user, $fx['homes'], $at, $at, $starter));
                    $retries[] = $at - $start;
                    // A start that always runs to its deadline writes the backoff again 30 s after it began.
                    $this->assertTrue(\pmssUserWatchdogBackoffStamp($user, 'lighttpd', $at + 30));
                }
            });
            // One retry at the first run, then one each time the retry marker expires while the window is still open.
            $this->assertSame([60, 960, 1860, 2760], $retries);
            foreach ($retries as $i => $offset) {
                if ($i > 0) $this->assertTrue($offset - $retries[$i - 1] >= 900, 'retries are at least 900 s apart');
            }
            $this->assertSame(count($retries), count($this->starts($fx['work'])));
        });
    }

    /** Run the real cron with recorders for the retry helpers and an open backoff on every account; returns the events in order. */
    private function cronEvents(array $users, ?string $chosen): array
    {
        $script = 'namespace RetryCronFixture;extract('.var_export(['users' => $users, 'chosen' => $chosen, 'argv' => ['cron', $users[0]]], true).');'.<<<'PHP'
$events = [];
register_shutdown_function(static function () { echo "\n@@".json_encode($GLOBALS['events']); });
function pmssCronLockAcquire(...$args) { return true; }
function pmssManagedUsersSelectFromCommand(...$args) { return ['exitCode' => 0, 'users' => $GLOBALS['users']]; }
function pmssUserWatchdogSnapshotRead() { return []; }
function pmssLighttpdWatchdogRetryChoose($users, $homeRoot) { $GLOBALS['events'][] = ['choose', $users, $homeRoot]; return $GLOBALS['chosen']; }
function pmssLighttpdWatchdogRetryRun($user, $homeRoot, $chosenAt) { $GLOBALS['events'][] = ['retry', $user, $homeRoot, $chosenAt > 0 && $chosenAt <= time()]; return true; }
function pmssUserWatchdogHandleSuspended(...$args) { return false; }
function pmssUserLighttpdEnabled($user) { return true; }
function pmssHermesUiConverge(...$args) {}
function pmssLighttpdTransmissionRouteConverge(...$args) {}
function pmssLighttpdProxyRouteConverge(...$args) {}
function pmssUserWatchdogBackoffActive($user, $service) { $GLOBALS['events'][] = ['backoff skip', $user, $service]; return true; }
PHP
            .'eval('.var_export('namespace RetryCronFixture;'.$this->pmssEntrypointFileSource('scripts/cron/checkLighttpdInstances.php'), true).');';
        $run = $this->pmssExecInlinePhp($script, ['PMSS_HOME_DIR' => '/fixture/homes']);
        $this->assertSame(0, $run['rc'], $run['output']);
        return $this->pmssDecodeJsonArray(substr($run['output'], (int) strrpos($run['output'], '@@') + 2), $run['output']);
    }

    public function testCronChoosesBeforeTheLoopAndRetriesTheChosenAccountAfterIt(): void
    {
        $users = ['fixtur01', 'fixtur02'];
        $this->assertSame([
            ['choose', $users, '/fixture/homes'],
            ['backoff skip', 'fixtur01', 'lighttpd'],
            ['backoff skip', 'fixtur02', 'lighttpd'],
            ['retry', 'fixtur02', '/fixture/homes', true],
        ], $this->cronEvents($users, 'fixtur02'));
        // With nobody chosen there is no retry; the accounts with an open backoff are still skipped.
        $this->assertSame([
            ['choose', $users, '/fixture/homes'],
            ['backoff skip', 'fixtur01', 'lighttpd'],
            ['backoff skip', 'fixtur02', 'lighttpd'],
        ], $this->cronEvents($users, null));
    }
}
