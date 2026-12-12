<?php
/** Lock media-stack snapshot records, failure counters and ordered observation effects. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class MediaStackObservationCharacterizationTest extends TestCase
{
    /** Load scripts/lib/mediaStackWatchdog.php with its observation module, or the unsplit baseline. */
    private function source(): string
    {
        $script = <<<'PHP'
namespace MediaStackObservationFixture;
function date($format) { return 'fixture-clock'; }
function is_file($path) {
    $GLOBALS['events'][] = ['file', $path];
    return in_array($path, $GLOBALS['files'], true);
}
function is_dir($path) {
    $GLOBALS['events'][] = ['directory', $path];
    return in_array($path, $GLOBALS['directories'], true);
}
function pmssValidateUsername($user) { return $user === 'fixtur01'; }
PHP;
        $module = 'mediaStackWatchdogObserve.php';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/mediaStackWatchdog.php',
            'MediaStackObservationFixture', is_file(__DIR__.'/../../'.$module) ? [$module] : []);
        return $script;
    }

    private function snapshots(array $cases): array
    {
        $script = $this->source().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as [$apps, $previous, $home, $disabled, $running]) {
    $GLOBALS['events'] = [];
    $GLOBALS['files'] = $disabled;
    $probe = static function ($user, $app) use ($running) {
        $GLOBALS['events'][] = ['probe', $user, $app];
        return $running[$app] ?? false;
    };
    $results[] = [pmssMediaStackWatchdogSnapshot('fixtur01', $apps, $previous, $probe, $home), $GLOBALS['events']];
}
echo json_encode($results);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testDiscoveryKeepsDefinitionOrderAndDirectoryBeforeBinaryProbes(): void
    {
        $script = $this->source().<<<'PHP'
$GLOBALS['events'] = [];
$GLOBALS['directories'] = ['/fixture/home/.config/sonarr'];
$GLOBALS['files'] = ['/fixture/home/.bin/Radarr/Radarr.dll'];
echo json_encode([pmssMediaStackWatchdogExpectedApps('/fixture/home'), $GLOBALS['events']]);
PHP;
        $this->assertSame([
            ['sonarr' => ['label' => 'Sonarr', 'config' => '.config/sonarr', 'binary' => '.bin/Sonarr/Sonarr.dll'],
                'radarr' => ['label' => 'Radarr', 'config' => '.config/radarr', 'binary' => '.bin/Radarr/Radarr.dll']],
            [['directory', '/fixture/home/.config/sonarr'], ['directory', '/fixture/home/.config/radarr'],
                ['file', '/fixture/home/.bin/Radarr/Radarr.dll'], ['directory', '/fixture/home/.config/prowlarr'],
                ['file', '/fixture/home/.bin/Prowlarr/Prowlarr.dll'], ['directory', '/fixture/home/.config/sabnzbd'],
                ['file', '/fixture/home/.bin/sabnzbd/sabnzbd/SABnzbd.py'], ['directory', '/fixture/home/.config/cloudplow'],
                ['file', '/fixture/home/.bin/cloudplow/cloudplow/cloudplow.py'], ['directory', '/fixture/home/.config/jellyfin'],
                ['file', '/fixture/home/.bin/jellyfin/jellyfin.dll'], ['directory', '/fixture/home/.config/autobrr'],
                ['file', '/fixture/home/.bin/autobrr/autobrr']],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testMixedStatesKeepFullPayloadAndDoNotProbeDisabledApps(): void
    {
        $apps = ['radarr' => ['label' => 'Radarr'], 'sonarr' => ['label' => 'Sonarr'], 'jellyfin' => ['label' => 'Jellyfin']];
        $previous = ['apps' => ['radarr' => ['consecutiveFailures' => 8], 'sonarr' => ['consecutiveFailures' => 9],
            'jellyfin' => ['consecutiveFailures' => '2']]];
        $this->assertSame([[
            ['timestamp' => 'fixture-clock', 'username' => 'fixtur01', 'state' => 'failed', 'failureThreshold' => 3,
                'restartPolicy' => 'observe-only', 'apps' => [
                    'radarr' => ['label' => 'Radarr', 'state' => 'running', 'consecutiveFailures' => 0],
                    'sonarr' => ['label' => 'Sonarr', 'state' => 'off', 'consecutiveFailures' => 0],
                    'jellyfin' => ['label' => 'Jellyfin', 'state' => 'failed', 'consecutiveFailures' => 3]]],
            [['file', '/fixture/home/.radarrDisable'], ['probe', 'fixtur01', 'radarr'],
                ['file', '/fixture/home/.sonarrDisable'], ['file', '/fixture/home/.jellyfinDisable'], ['probe', 'fixtur01', 'jellyfin']],
        ]], $this->snapshots([[$apps, $previous, '/fixture/home', ['/fixture/home/.sonarrDisable'], ['radarr' => true]]]));
    }

    public function testCounterEdgesAndMalformedContainersKeepTheirSnapshotShapes(): void
    {
        $cases = $expected = [];
        foreach ([[-9, false, 1, 'stopped'], ['1', false, 2, 'stopped'], [2, false, 3, 'failed'],
            [17, true, 0, 'running'], [null, false, 1, 'stopped']] as [$old, $running, $count, $state]) {
            $cases[] = [['sonarr' => ['label' => 'fixture-label']], ['apps' => ['sonarr' => ['consecutiveFailures' => $old]]], '', [], ['sonarr' => $running]];
            $expected[] = [['timestamp' => 'fixture-clock', 'username' => 'fixtur01',
                'state' => $state === 'running' ? 'healthy' : ($state === 'failed' ? 'failed' : 'degraded'),
                'failureThreshold' => 3, 'restartPolicy' => 'observe-only', 'apps' => [
                    'sonarr' => ['label' => 'fixture-label', 'state' => $state, 'consecutiveFailures' => $count]]],
                [['probe', 'fixtur01', 'sonarr']]];
        }
        foreach ([null, false, 'bad', 1] as $previousApps) {
            $cases[] = [['sonarr' => ['label' => 'fixture-label']], ['apps' => $previousApps], '', [], []];
            $expected[] = $expected[0];
        }
        $cases[] = [[], [], '/fixture/home', [], []];
        $expected[] = [['timestamp' => 'fixture-clock', 'username' => 'fixtur01', 'state' => 'healthy',
            'failureThreshold' => 3, 'restartPolicy' => 'observe-only', 'apps' => []], []];
        $this->assertSame($expected, $this->snapshots($cases));
    }

    public function testFailureCounterStaysIntegerAtTheCeilingAndStillResets(): void
    {
        $cases = $expected = [];
        foreach ([[PHP_INT_MAX, false, false, PHP_INT_MAX, 'failed'],
            [PHP_INT_MAX - 1, false, false, PHP_INT_MAX, 'failed'],
            [PHP_INT_MAX - 2, false, false, PHP_INT_MAX - 1, 'failed'],
            [(string) PHP_INT_MAX, false, false, PHP_INT_MAX, 'failed'],
            [PHP_INT_MAX, true, false, 0, 'running'],
            [PHP_INT_MAX, false, true, 0, 'off'],
            [PHP_INT_MIN, false, false, 1, 'stopped'],
            [-1, false, false, 1, 'stopped'], [0, false, false, 1, 'stopped'],
            ['1', false, false, 2, 'stopped'], [2, false, false, 3, 'failed'],
            [17, false, false, 18, 'failed']] as [$old, $running, $disabled, $count, $state]) {
            $cases[] = [['sonarr' => ['label' => 'Sonarr']], ['apps' => ['sonarr' => ['consecutiveFailures' => $old]]],
                '/fixture/home', $disabled ? ['/fixture/home/.sonarrDisable'] : [], ['sonarr' => $running]];
            $events = [['file', '/fixture/home/.sonarrDisable']];
            if (!$disabled) $events[] = ['probe', 'fixtur01', 'sonarr'];
            // Strict payload comparison also distinguishes an overflowed float after JSON decoding.
            $expected[] = [['timestamp' => 'fixture-clock', 'username' => 'fixtur01',
                'state' => $state === 'failed' ? 'failed' : ($state === 'stopped' ? 'degraded' : 'healthy'),
                'failureThreshold' => 3, 'restartPolicy' => 'observe-only', 'apps' => [
                    'sonarr' => ['label' => 'Sonarr', 'state' => $state, 'consecutiveFailures' => $count]]], $events];
        }
        $this->assertSame($expected, $this->snapshots($cases));
    }
}
