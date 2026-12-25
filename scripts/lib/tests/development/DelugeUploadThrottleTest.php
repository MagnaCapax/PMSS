<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/user/deluge.php';

/** Regression coverage for #1263; all processes and paths are fixtures. */
final class DelugeUploadThrottleTest extends EntrypointFixtureTestCase
{
    /** Run the actual controllers with memory-backed I/O, independent of the testing UID. */
    private function observe(array $cases): array
    {
        return $this->pmssRunInlinePhpJson('namespace DelugeThrottleFixture; require '.var_export($this->pmssRepoPath('scripts/lib/user/deluge.php'), true).';'.<<<'PHP'
function pmssValidateUsername($user) { return $user === 'fixtur01'; }
function pmssUserWatchdogProcessRunning($user, $process) { return $GLOBALS['case']['running'] ?? false; }
function pmssReadTorrentThrottle($user) { return $GLOBALS['case']['cap'] ?? null; }
function pmssDelugeConfigPath($user) { return '/fixture/core.conf'; }
function pmssReadRegularFileContents($path) { return $GLOBALS['raw']; }
function pmssIntegerSettingFileReadOrNull($path, $parser) { return $GLOBALS['applied']; }
function pmssIntegerSettingRuntimeUserPath($bucket, $user) { return '/fixture/runtime/'.$bucket.'/'.$user; }
function pmssIntegerSettingStorageDirEnsure($path, $mode) {
    $GLOBALS['events'][] = ['directory', $path, $mode]; return $GLOBALS['case']['directory'] ?? true;
}
function pmssIntegerSettingTargetModesPersist($targets, $value) {
    $GLOBALS['events'][] = ['record', $targets, $value];
    if (!($GLOBALS['case']['recordWrite'] ?? true)) return false;
    $GLOBALS['applied'] = $value; return true;
}
function pmssDelugeConfigFileWrite($path, $content, $label) {
    $GLOBALS['events'][] = ['write', $label];
    if (!($GLOBALS['case']['configWrite'] ?? true)) return false;
    $GLOBALS['raw'] = $content; return true;
}
function pmssIntegerSettingFileRemove(string $path) {
    $GLOBALS['events'][] = ['remove', $path];
    if (!($GLOBALS['case']['recordRemove'] ?? true)) return false;
    $GLOBALS['applied'] = 0; return true;
}
function pmssLogStatus($level, $message, $rc) { $GLOBALS['events'][] = ['log', $level]; }
PHP
            .\pmssTestingFunctionExports(['pmssDelugeApplyUploadThrottle', 'pmssDelugeUploadThrottleNeedsUpdate',
                'pmssDelugeUploadThrottleRecordWrite', 'pmssDelugeUploadThrottleRecordPath', 'pmssDelugeUploadThrottleAppliedRead'], 'DelugeThrottleFixture')
            .\pmssTestingCaseRowsSource($cases, <<<'PHP'
    $GLOBALS['raw'] = $GLOBALS['case']['raw']; $GLOBALS['applied'] = $GLOBALS['case']['applied']; $GLOBALS['events'] = [];
    $user = $GLOBALS['case']['user'] ?? 'fixtur01';
    $needed = pmssDelugeUploadThrottleNeedsUpdate($user);
    $readOnly = $GLOBALS['events'] === [] && $GLOBALS['raw'] === $GLOBALS['case']['raw']
        && $GLOBALS['applied'] === $GLOBALS['case']['applied'];
    $changed = pmssDelugeApplyUploadThrottle($user);
    $rows[] = [$needed, $readOnly, $changed, $GLOBALS['events'], $GLOBALS['raw'], $GLOBALS['applied'],
        pmssDelugeUploadThrottleNeedsUpdate($user)];
PHP));
    }

    private function config($value): string
    {
        return '{"file":1,"format":1}'.json_encode([
            'max_upload_speed' => $value, 'max_upload_speed_per_torrent' => 77,
            'download_location' => '/srv/fixture-data',
        ], JSON_PRESERVE_ZERO_FRACTION);
    }

    public function testNumericComparisonAndRecordedCapRemoval(): void
    {
        foreach ([
            [250, 250, 0, null], [250.0, 250, 0, null], [2.5E2, 250, 0, null],
            [249.5, 250, 0, 250], [-1.0, 250, 0, 250], [null, 250, 0, 250],
            ['250', 250, 0, 250], [true, 250, 0, 250], [500, 250, 0, 250], [100, 250, 0, 250],
            [250, null, 0, null], [250.0, 0, 0, null], [-1.0, null, 250, null],
            [250.0, null, 250, -1], [250, 0, 250, -1], [100, null, 250, null],
            [250.5, null, 250, null], ['250', null, 250, null],
            [PHP_INT_MAX, PHP_INT_MAX, 0, null],
            [(float) PHP_INT_MAX, PHP_INT_MAX, 0, PHP_INT_MAX],
        ] as [$current, $cap, $applied, $expected]) {
            $updated = \pmssDelugeUploadThrottleConfig($this->config($current), $cap, $applied);
            if ($expected === null) {
                $this->assertSame(null, $updated);
                continue;
            }
            $decoded = \pmssDelugeConfigDecode($updated);
            $this->pmssAssertArraySubsetSame(['max_upload_speed' => $expected,
                'max_upload_speed_per_torrent' => 77, 'download_location' => '/srv/fixture-data'], $decoded['config']);
            $this->assertSame(['file' => 1, 'format' => 1], $decoded['meta']);
        }
    }

    public function testMalformedDocumentsAreNeverRewritten(): void
    {
        foreach (['', '{}', '{}{"max_upload_speed":', '{}{"max_upload_speed":1}junk', "{}{}\0"] as $raw) {
            $this->assertSame(null, \pmssDelugeUploadThrottleConfig($raw, 250));
        }
    }

    public function testStoppedCapWriteIsRecordedAndFloatSaveDoesNotRestart(): void
    {
        [$write, $saved] = $this->observe([
            ['raw' => $this->config(-1.0), 'cap' => 250, 'applied' => 0],
            ['raw' => $this->config(250.0), 'cap' => 250, 'applied' => 250],
        ]);
        $this->pmssAssertArraySubsetSame([true, true, true], $write);
        $this->assertSame([['directory', '/fixture/runtime/delugeUploadThrottle', 0700],
            ['record', ['/fixture/runtime/delugeUploadThrottle/fixtur01' => 0600], 250],
            ['write', 'upload throttle']], $write[3]);
        $this->assertSame(250, \pmssDelugeConfigDecode($write[4])['config']['max_upload_speed']);
        $this->pmssAssertArraySubsetSame([5 => 250, 6 => false], $write);
        $this->assertSame([false, true, false, [], $this->config(250.0), 250, false], $saved);
    }

    public function testNoCapPreservesCustomerLimitsAndReleasesOnlyRecordedLimits(): void
    {
        foreach ([[250.0, null, false], [250.0, 250, true], [100, 250, false]] as [$value, $applied, $changed]) {
            $original = $this->config($value);
            [$result] = $this->observe([['raw' => $original, 'applied' => $applied ?? 0]]);
            $this->pmssAssertArraySubsetSame([$changed, true, $changed], $result);
            $remove = ['remove', '/fixture/runtime/delugeUploadThrottle/fixtur01'];
            $this->assertSame($changed ? [['write', 'upload throttle'], $remove]
                : ($applied === null ? [] : [$remove]), $result[3]);
            $this->assertSame(0, $result[5]);
            $this->assertSame($changed ? -1 : $value,
                \pmssDelugeConfigDecode($result[4])['config']['max_upload_speed']);
            if (!$changed) $this->assertSame($original, $result[4]);
            $this->assertFalse($result[6]);
        }
    }

    public function testFailedRecordRemovalWarnsWithoutForgettingOwnership(): void
    {
        $raw = $this->config(100);
        [$result] = $this->observe([['raw' => $raw, 'applied' => 250, 'recordRemove' => false]]);
        $this->assertSame([false, true, false,
            [['remove', '/fixture/runtime/delugeUploadThrottle/fixtur01'], ['log', 'WARN']], $raw, 250, false], $result);
    }

    public function testRunningDaemonDefersConfigAndRecordWrites(): void
    {
        $original = $this->config(-1.0);
        [$result] = $this->observe([['raw' => $original, 'cap' => 250, 'applied' => 0, 'running' => true]]);
        $this->assertSame([true, true, false, [], $original, 0, true], $result);
    }

    public function testReadAndPublicationFailuresLeaveConfigurationUntouched(): void
    {
        foreach ([['raw' => null], ['raw' => '{}broken'], ['applied' => null],
            ['directory' => false], ['recordWrite' => false], ['configWrite' => false],
            ['user' => '../fixtur01']] as $failure) {
            $case = $failure + ['raw' => $this->config(-1.0), 'cap' => 250, 'applied' => 0];
            [$result] = $this->observe([$case]);
            $this->pmssAssertArraySubsetSame([1 => true, 2 => false, 4 => $case['raw']], $result);
        }
    }

    public function testSymlinkedAppliedRecordDefersWithoutChangingTheTarget(): void
    {
        $root = $this->pmssMakeTempDir('pmss-deluge-record-link-');
        $this->pmssTrackEnvOverrides(['PMSS_RUNTIME_DIR' => $root.'/runtime', 'PMSS_CONFIG_DIR' => $root.'/config']);
        $this->pmssWriteFile($root.'/config/users/fixtur01.json', '{"uploadThrottleKib":250}');
        $record = $root.'/runtime/delugeUploadThrottle/fixtur01';
        $target = $this->pmssWriteFile($root.'/target', '250');
        $this->pmssWriteSymlinks(dirname($record), [basename($record) => $target]);
        $this->assertFalse(\pmssDelugeUploadThrottleNeedsUpdate('fixtur01'));
        $this->assertSame('250', file_get_contents($target));
        $this->assertTrue(is_link($record));
    }

    public function testWatchdogComparesThenStopsThenWrites(): void
    {
        // A running daemon whose throttle is out of date is compared, stopped, and only then is its config written
        // (deluged would overwrite the file on exit); an up-to-date running daemon is left running.
        $stale = $this->observeDelugeWatchdog(true, true);
        $this->assertSame([['needs', true], ['stop', 15, 'deluged'], ['stop', 15, 'deluge-web'],
            ['apply', 'pmssDelugeApplyManagedConfig', false], ['apply', 'pmssDelugeApplyUploadThrottle', false],
            ['apply', 'pmssDelugeApplyDaemonKeys', false], ['result', ['deluged' => false]]], $stale);
        $current = $this->observeDelugeWatchdog(true, false);
        $this->assertSame([['needs', false], ['apply', 'pmssDelugeApplyManagedConfig', true], ['apply', 'pmssDelugeApplyUploadThrottle', true],
            ['apply', 'pmssDelugeApplyDaemonKeys', true], ['result', ['deluged' => true]]], $current);
        $stopped = $this->observeDelugeWatchdog(false, true);
        $this->assertSame([['apply', 'pmssDelugeApplyManagedConfig', false], ['apply', 'pmssDelugeApplyUploadThrottle', false],
            ['apply', 'pmssDelugeApplyDaemonKeys', false], ['result', ['deluged' => false]]], $stopped);
    }

    /** Run scripts/cron/checkDelugeInstances.php's per-account callback for fixtur01, with every process action recorded. */
    private function observeDelugeWatchdog(bool $running, bool $needsUpdate): array
    {
        $source = $this->pmssEntrypointFileSource('scripts/cron/checkDelugeInstances.php', [], '/^require_once [^\n]+;\n/m');
        $run = $this->pmssExecInlinePhp('namespace { function pmssDelugeUploadThrottleNeedsUpdate($user) { return $GLOBALS["needsUpdate"]; } } namespace DelugeCronFixture { '
            .'$GLOBALS["running"] = '.var_export($running, true).'; $GLOBALS["needsUpdate"] = '.var_export($needsUpdate, true).';'.<<<'PHP'
function record(...$event) { $GLOBALS['events'][] = $event; }
function pmssCronLockAcquire(...$args) { return true; }
function pmssUserWatchdogServiceSpec(...$args) { return $args; }
function pmssBuildUserServiceShellCommand(...$args) { return ''; }
function pmssUserWatchdogRunService($label, $enable, $processes, $parked, $specs, $callback, $library) { record('result', $callback('fixtur01')); }
function pmssDelugeCredentialReadyForStart($user) { return true; }
function pmssUserWatchdogProcessRunning($user, $process) { return $GLOBALS['running']; }
function pmssUserWatchdogRestartProcessesIf($user, $running, $processes, $needs, $message, $signal = 9, $terminator = null) {
    if (!$running) return $running;
    $need = $needs();
    record('needs', $need);
    if (!$need) return $running;
    $terminator();
    $GLOBALS['running'] = false;
    return false;
}
function pmssTorrentClientNativeStopPids($user, $client, $options = []) { return [1]; }
function pmssTorrentClientNativeStop($user, $client, $signal, $options = []) { record('stop', $signal, $options['processName'] ?? 'deluged'); }
function pmssUserWatchdogTerminateProcessesWithGrace($user, $processes) { record('terminate'); }
function pmssDelugeHostlistSyncLocalclientPassword($user) { return false; }
function pmssUserWatchdogApplyManagedConfigWhenStopped($user, $running, $function) { record('apply', $function, $running); }
function pmssUserLog($user, $message) {}
$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo json_encode($GLOBALS['events']); });
PHP
            .'eval('.var_export('namespace DelugeCronFixture;'.$source, true).'); }');
        $events = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($events), 'deluge watchdog fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1200)));
        return $events;
    }
}
