<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

/**
 * Run a traffic cron script unchanged with its host effects replaced: the helper output and the iptables
 * listing come from the scenario, restores and shell calls are recorded, and its log directories are a temp tree.
 */
trait TrafficCronFlowTrait
{
    /**
     * Scenario: helper (monitoring helper output lines), listing (iptables OUTPUT listing lines), linkSpeed (Mbit/s or null),
     * ingress (uid => ['ingress' => bytes, 'delta' => bytes]).
     *
     * @return array{events:array<int, array>, logs:array<string, string>, rc:int}
     */
    protected function pmssRunTrafficCron(string $cron, array $scenario): array
    {
        $root = $this->pmssMakeTempDir('pmss-traffic-cron-');
        $source = EntrypointFixtureTestCase::pmssEntrypointSource($this->pmssReadRepoFile('scripts/cron/'.$cron.'.php'), '/^\h*require_once [^\n]+;\n/m');
        $dirs = ["'/var/log/pmss/traffic/'" => $root.'/traffic/', "'/var/log/pmss/traffic-ingress'" => $root.'/ingress', "'/var/run/pmss/trafficIngress'" => $root.'/state'];
        foreach ($dirs as $literal => $path) {
            $count = 0;
            $source = str_replace($literal, var_export($path, true), $source, $count);
            $this->assertSame($cron === 'trafficLog' ? (int) ($literal === "'/var/log/pmss/traffic/'") : (int) ($literal !== "'/var/log/pmss/traffic/'"), $count, $literal);
            $this->pmssEnsureDir($path);
        }
        $script = 'namespace TrafficCronFixture; $GLOBALS["scenario"] = '.var_export($scenario, true).';'
            .'$linkSpeed = $GLOBALS["scenario"]["linkSpeed"] ?? null;'
            .'foreach (["network/iptables.php", "traffic.php", "resources/log.php"] as $lib) require_once '.var_export($this->pmssRepoPath('scripts/lib/'), true).'.$lib;'
            .<<<'PHP'
$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo "\n@@EVENTS@@".json_encode($GLOBALS['events'])."\n"; });
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
class Logger { public function __construct($file) {} public function msg($message) { ev('log', $message); } }
function pmssCronLockAcquire($name, $onBusy = null) { return true; }
function pmssEnsureSafeDir($dir, $mode) { return true; }
function pmssResourceLogManagedUserUids() { return ['fixtur01' => 1001, 'fixtur02' => 1002]; }
function networkLoadLocalnets() { return ['192.0.2.0/24']; }
function pmssTrafficIngressReadCounters($uid) { return $GLOBALS['scenario']['ingress'][$uid] ?? null; }
function pmssTrafficIngressUpdateState($path, $counters) { return ['delta' => $counters['delta'], 'previous_ingress' => null]; }
/** The real checked loader and apply step, with the helper's output and the kernel's tables behind them. */
function networkLoadMonitoringCommands($runner = null, $logger = null) {
    return \networkLoadMonitoringCommands(function (array &$output, int &$rc): void { $output = $GLOBALS['scenario']['helper']; $rc = 0; }, $logger);
}
function networkMonitoringOutputRulesApply($commands, $replace = null, $run = null, $logger = null) {
    return \networkMonitoringOutputRulesApply($commands, function (array $rules): bool { ev('restore', $rules); return true; }, function (string $rule): void { ev('iptables', $rule); }, $logger);
}
function pmssTrafficCollectOutputUsage($runner = null, $logger = null) {
    return \pmssTrafficCollectOutputUsage(function (string $command, array &$output, int &$rc): void {
        ev('iptables-command', $command);
        $output = strpos($command, '-L OUTPUT') !== false ? $GLOBALS['scenario']['listing'] : [];
        $rc = 0;
    }, $logger);
}
foreach (['exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen'] as $name) {
    eval('namespace TrafficCronFixture; function '.$name.'(...$args) { ev("shell", $args[0] ?? null); return false; }');
}
PHP
            .'eval('.var_export('namespace TrafficCronFixture;'.$source, true).');';
        $run = $this->pmssExecInlinePhp($script);
        $parts = explode('@@EVENTS@@', $run['output']);
        $events = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($events), 'traffic cron run produced no event record: '.substr($run['output'], 0, 1500));
        $logs = [];
        foreach (array_merge(glob($root.'/traffic/*') ?: [], glob($root.'/ingress/*') ?: []) as $file) {
            $logs[substr($file, strlen($root) + 1)] = (string) preg_replace('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/m', 'T', (string) file_get_contents($file));
        }
        return ['events' => $events, 'logs' => $logs, 'rc' => $run['rc']];
    }
}
