<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** The hardware watchdog reboots a host that stops answering it: it is enabled only after every setup step worked. */
class WatchdogInstallerSafetyTest extends TestCase
{
    private const STEPS = ['Ensuring watchdog script directory exists', 'Installing watchdog configuration',
        'Installing watchdog network check', 'Installing watchdog home write check'];
    private const ENABLE = 'Enabling watchdog service';

    /**
     * Run the real installer in a child with the system calls it makes replaced by a recording fixture.
     *
     * @param array{devices?:array<int,string>,types?:array<string,string>,unit?:array<string,string>,fail?:array<int,string>,
     *     unreadable?:bool,writeFails?:bool,regexError?:bool} $scenario
     * @return array{steps:array<int,array{0:string,1:string}>,conf:?string,log:array<int,string>}
     */
    private function pmssWatchdogInstall(array $scenario): array
    {
        $stubs = <<<'PHP'
function runStep($description, $command, $skip = []) {
    $GLOBALS['steps'][] = [$description, $command];
    if ($description === 'Installing watchdog configuration' && empty($GLOBALS['s']['unreadable'])) {
        $GLOBALS['fs']['/etc/watchdog.conf'] = "ping = 127.0.0.1\nwatchdog-device = /dev/watchdog\ninterval = 1\n";
    }
    return in_array($description, $GLOBALS['s']['fail'], true) ? 1 : 0;
}
function logMessage($message) { $GLOBALS['log'][] = $message; }
function pmssSystemdUnitState($action, $unit) { return $GLOBALS['s']['unit'][$action] ?? 'disabled'; }
function is_file($path) { return true; }
function file_exists($path) { return in_array($path, $GLOBALS['s']['devices'], true); }
function filetype($path) { return $GLOBALS['s']['types'][$path] ?? 'char'; }
function file_get_contents($path) { return $GLOBALS['fs'][$path] ?? false; }
function pmssFileWriteComplete($path, $data) {
    if ($GLOBALS['s']['writeFails']) return false;
    $GLOBALS['fs'][$path] = $data;
    return true;
}
PHP;
        $scenario += ['devices' => ['/dev/watchdog'], 'types' => [], 'unit' => [], 'fail' => [], 'unreadable' => false,
            'writeFails' => false, 'regexError' => false];
        $script = '$GLOBALS["s"] = '.var_export($scenario, true).'; $GLOBALS["fs"] = [];'
            .'if ($GLOBALS["s"]["regexError"]) { ini_set("pcre.jit", "0"); ini_set("pcre.backtrack_limit", "1"); }'
            .'eval('.var_export('namespace WatchdogFixture;'.$stubs, true).');'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/apps/watchdog.php', 'WatchdogFixture')
            .'echo json_encode(["steps" => $GLOBALS["steps"] ?? [], "conf" => $GLOBALS["fs"]["/etc/watchdog.conf"] ?? null,'
            .' "log" => $GLOBALS["log"] ?? []]);';

        return $this->pmssRunInlinePhpJson($script);
    }

    /** @param array<int,array{0:string,1:string}> $steps */
    private function pmssStepNames(array $steps): array
    {
        return array_column($steps, 0);
    }

    public function testRequiredSetupStepsFailClosedBeforeServiceActivation(): void
    {
        $this->assertSame(array_merge(self::STEPS, [self::ENABLE]), $this->pmssStepNames($this->pmssWatchdogInstall([])['steps']),
            'with every step working the service is enabled last');
        foreach (self::STEPS as $index => $failing) {
            $run = $this->pmssWatchdogInstall(['fail' => [$failing]]);
            $this->assertSame(array_slice(self::STEPS, 0, $index + 1), $this->pmssStepNames($run['steps']),
                $failing.' failed: nothing after it runs, the service is never enabled');
        }
    }

    public function testWatchdogDeviceRewriteFailureStopsBeforeEnable(): void
    {
        $alternate = ['devices' => ['/dev/watchdog0']];
        $run = $this->pmssWatchdogInstall($alternate);
        $this->assertSame(self::ENABLE, end($run['steps'])[0]);
        $this->assertStringContainsString('watchdog-device = /dev/watchdog0', (string) $run['conf'], 'the daemon is pointed at the device that exists');
        $failed = $this->pmssWatchdogInstall($alternate + ['writeFails' => true]);
        $this->assertSame(self::STEPS, $this->pmssStepNames($failed['steps']), 'a configuration that could not be rewritten never gets enabled');
        $this->assertStringContainsString('watchdog-device = /dev/watchdog'."\n", (string) $failed['conf']);
    }

    public function testAlternateDeviceRequiresReadableAndRewritableConfiguration(): void
    {
        $alternate = ['devices' => ['/dev/watchdog0']];
        $this->assertSame(self::STEPS, $this->pmssStepNames($this->pmssWatchdogInstall($alternate + ['unreadable' => true])['steps']),
            'an unreadable installed configuration cannot be pointed at the alternate device');
        $this->assertSame(self::STEPS, $this->pmssStepNames($this->pmssWatchdogInstall($alternate + ['regexError' => true])['steps']),
            'a failed rewrite of the device line leaves the service disabled');
        $primary = $this->pmssWatchdogInstall(['unreadable' => true]);
        $this->assertSame(self::ENABLE, end($primary['steps'])[0], 'the primary device needs no rewrite and so no readable configuration');
    }

    public function testMaskedAndDevicelessUnitsAreHandledBeforeInstallation(): void
    {
        $this->assertSame([], $this->pmssWatchdogInstall(['unit' => ['is-enabled' => 'masked']])['steps'],
            'an operator mask is left exactly as it is');
        $enabled = $this->pmssWatchdogInstall(['devices' => [], 'unit' => ['is-enabled' => 'enabled']]);
        $this->assertSame([['Disabling watchdog service without a device', 'systemctl disable --now watchdog.service']], $enabled['steps']);
        $this->assertSame([], $this->pmssWatchdogInstall(['devices' => []])['steps'], 'no device and not enabled: nothing to change');
        $notChar = $this->pmssWatchdogInstall(['types' => ['/dev/watchdog' => 'file']]);
        $this->assertSame([], $notChar['steps'], 'a plain file named like the device is not a watchdog');
    }
}
