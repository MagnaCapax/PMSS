<?php
/** Verify media-stack observation boundaries without account files or tmux processes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class MediaStackObservationInputSafetyTest extends TestCase
{
    private const COMMAND = 'cd "$HOME/.bin/Sonarr" && dotnet Sonarr.dll';
    private const QUERY = "tmux list-panes -s -t '=sonarr' -F '#{pane_start_command}'";

    public function testMalformedHomesNeverReachFilesystemProbes(): void
    {
        $cases = [];
        foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions('/fixture/home'))) as $home) {
            $cases[] = [[$home], null];
        }
        $this->assertSame(array_fill(0, count($cases), [[], [], true]),
            $this->observe('pmssMediaStackWatchdogExpectedApps', $cases));
    }

    public function testOrdinaryHomesKeepDefinitionAndProbeOrder(): void
    {
        $events = [];
        foreach (['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'cloudplow', 'jellyfin', 'autobrr'] as $app) {
            $events[] = ['directory', '/fixture/home/.config/'.$app];
            if ($app === 'sonarr') continue;
            $binaries = ['radarr' => 'Radarr/Radarr.dll', 'prowlarr' => 'Prowlarr/Prowlarr.dll',
                'sabnzbd' => 'sabnzbd/sabnzbd/SABnzbd.py', 'cloudplow' => 'cloudplow/cloudplow/cloudplow.py',
                'jellyfin' => 'jellyfin/jellyfin.dll', 'autobrr' => 'autobrr/autobrr'];
            $events[] = ['file', '/fixture/home/.bin/'.$binaries[$app]];
        }
        $this->assertSame([[['sonarr' => ['label' => 'Sonarr', 'config' => '.config/sonarr', 'binary' => '.bin/Sonarr/Sonarr.dll'],
            'radarr' => ['label' => 'Radarr', 'config' => '.config/radarr', 'binary' => '.bin/Radarr/Radarr.dll']], $events, true]],
            $this->observe('pmssMediaStackWatchdogExpectedApps', [[['/fixture/home'], null]]));
    }

    public function testCorruptPaneBytesNeverCertifyACommandFragment(): void
    {
        $cases = [];
        foreach (\pmssTestingNulInsertions(self::COMMAND) as $output) $cases[] = [['sonarr', $output], null];
        $this->assertSame(array_fill(0, count($cases), [false, [], true]),
            $this->observe('pmssMediaStackWatchdogPaneOwned', $cases));
    }

    public function testOrdinaryPaneMatchingAndLineEndingsStayUnchanged(): void
    {
        $cases = $expected = [];
        foreach ([[self::COMMAND, true], [self::COMMAND."\r\n", true], ['', false], ['bash', false],
            [self::COMMAND."\nbash", false], ['cd "$HOME/.bin/Radarr" && dotnet Radarr.dll', false]] as [$output, $owned]) {
            $cases[] = [['sonarr', $output], null];
            $expected[] = [$owned, [], true];
        }
        $this->assertSame($expected, $this->observe('pmssMediaStackWatchdogPaneOwned', $cases));
    }

    public function testSessionCapturesNeedSuccessfulStatusAndText(): void
    {
        $cases = $expected = [];
        foreach ([null, false, true, 0, 'capture', [], ['rc' => 0], ['stdout' => self::COMMAND]] as $capture) {
            $cases[] = [['fixtur01', 'sonarr'], $capture];
            $expected[] = [false, $this->commandEvents(), true];
        }
        foreach ([null, false, true, '0', 0.0, -1, 1, 124, 0] as $rc) {
            foreach ([null, false, 1, [], '', self::COMMAND, self::COMMAND."\0"] as $stdout) {
                $cases[] = [['fixtur01', 'sonarr'], ['rc' => $rc, 'stdout' => $stdout]];
                $expected[] = [$rc === 0 && $stdout === self::COMMAND, $this->commandEvents(), true];
            }
        }
        $this->assertSame($expected, $this->observe('pmssMediaStackWatchdogSessionRunning', $cases));
    }

    public function testInvalidNamesShortCircuitAndCaptureFaultsKeepIdentity(): void
    {
        $this->assertSame(array_fill(0, 3, [false, [], true]), $this->observe('pmssMediaStackWatchdogSessionRunning', [
            [['', 'sonarr'], null], [['fixtur01', 'unknown'], null], [['fixtur01', "sonarr\0"], null],
        ]));
        $this->assertSame(array_fill(0, 2, [null, $this->commandEvents(), true]),
            $this->observe('pmssMediaStackWatchdogSessionRunning', [
                [['fixtur01', 'sonarr'], null, \RuntimeException::class], [['fixtur01', 'sonarr'], null, \Error::class],
            ]));
    }

    private function commandEvents(): array
    {
        return [['shell', 'fixtur01', self::QUERY], ['capture', 'fixture-command', 10]];
    }

    /** Intercept all system boundaries; only the real observation functions run in the child. */
    private function observe(string $function, array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('MediaStackObservationInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_dir($path) { return observe(['directory', $path], $path === '/fixture/home/.config/sonarr', 'directory'); }
function is_file($path) { return observe(['file', $path], $path === '/fixture/home/.bin/Radarr/Radarr.dll', 'file'); }
function pmssValidateUsername($user) { return $user === 'fixtur01'; }
function pmssBuildUserShellCommand($user, $query) { return observe(['shell', $user, $query], 'fixture-command', 'shell'); }
function pmssCommandCapture($command, $timeout) { return observe(['capture', $command, $timeout], $GLOBALS['capture'], 'capture'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/mediaStackWatchdogObserve.php', 'MediaStackObservationInputFixture');
        $script .= '$function = '.var_export($function, true).'; $cases = '.var_export($cases, true).';'.<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$rows = [];
foreach ($cases as $case) {
    [$arguments, $capture] = $case;
    $kind = $case[2] ?? null;
    $fault = $kind === null ? null : new $kind('capture failure');
    $GLOBALS['faults'] = ['capture' => $fault];
    [[$value, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\\'.$function, $arguments]);
    $rows[] = [$value, $events, $caught === $fault];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
