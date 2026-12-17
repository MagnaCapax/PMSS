<?php
namespace PMSS\Tests;

/**
 * Run scripts/util/update-step2.php unchanged with every step recorded and none executed: the steps run through the
 * stand-ins below, whose callables are named in the event list but not called, except the web stack set-up.
 */
trait UpdateStep2FlowTrait
{
    /**
     * Scenario: regenRc and refreshRc (exit status of the nginx regeneration and refresh steps), stopAt (a step label that ends the run).
     *
     * @return array{events:array<int, array>, completed:mixed, pending:mixed, stopped:?string}
     */
    protected function pmssRunUpdateStep2Flow(array $scenario = []): array
    {
        $source = $this->pmssReadRepoFile('scripts/util/update-step2.php');
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $script = 'namespace UpdateStep2FlowFixture; $GLOBALS["scenario"] = '.var_export($scenario, true).';'.<<<'PHP'
const PMSS_UPDATE_STEP_CLASS_SOFT_FAIL = 'soft';
const PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED = 'must';
class Stop extends \Exception {}
class RuntimeException extends \RuntimeException {}
class users { public static function listHomeUsers() { return []; } }
$GLOBALS['events'] = [];
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
function stopAt(string $label): void { if (($GLOBALS['scenario']['stopAt'] ?? null) === $label) throw new Stop($label); }
function callableName($callable): string { return is_string($callable) ? $callable : (is_array($callable) ? implode('::', $callable) : 'closure'); }
function requireRoot() {}
function pmssRequireRelativeFiles($dir, $files) {}
function pmssConstantDefaultsDefine($constants) {}
function pmssUpdateStep2RegisterShutdownGuard() { ev('guard'); }
function register_shutdown_function($callback) { ev('shutdown-hook'); }
function pmssRunProfiledCallable($label, $callable, $args = [], $class = null) {
    ev('callable', $label, callableName($callable));
    stopAt($label);
    if ($callable === 'pmssConfigureWebStack') return pmssConfigureWebStack();
    return ['Detecting distribution metadata' => ['name' => 'Debian', 'version' => '12', 'codename' => 'bookworm'],
        'Checking top-level root ownership invariant' => true, 'Running post-install storage benchmark' => 0][$label] ?? null;
}
function pmssRunProfiledCallableBatch(array $items) { foreach ($items as $item) { ev('callable', $item[0], callableName($item[1])); stopAt($item[0]); } }
function pmssRunProfiledStep($label, $step) { ev('profiled', $label); stopAt($label); $step(); }
function runStep($label, $command) {
    ev('step', $label, $command);
    stopAt($label);
    if ($command === '/scripts/util/createNginxConfig.php') return $GLOBALS['scenario']['regenRc'] ?? 0;
    return strpos($command, '--reload') !== false ? ($GLOBALS['scenario']['refreshRc'] ?? 0) : 0;
}
function logmsg($message) {}
function pmssLogJson($event) { if (($event['event'] ?? '') === 'phase') ev('phase', $event['name'], $event['status']); }
function pmssJsonLogPath() { return ''; }
function pmssCorrelationId() { return ''; }
function pmssProfileSummary() {}
function pmssDockerPackageVersions() { return []; }
function pmssUpdateStep2DistroContextBuild($distribution) { return $distribution; }
function pmssUpdateStep2PackagePhase($distribution, $versions) { ev('package-phase'); }
function pmssUpdateStep2HandleUserMaintenanceSummary($summary) { ev('summary'); }
function pmssUpdateStep2HandleClassifiedFailure(...$args) { ev('failure', $args[0]); }
function pmssQuotaHomeRecalculationNeeded($a, $b) { return false; }
function pmssSetupLetsEncryptEmailResolve($hostname) { return null; }
function pmssHostnameRead() { return 'node.example.test'; }
function pmssSystemdUnitActionIfPresent($unit, $label, $action) { ev('unit', $label); }
function pmssEnvFlagEnabled($name) { return false; }
function pmssWriteManagedPathFile(...$args) { ev('marker', $args[0]); }
function pmssWriteCompletedVersionMarker(...$args) { ev('marker', $args[0]); }
function pmssDpkgStatusIndicatesPresent($status) { return false; }
function pmssRepoMediaareaDpkgStatus() { return ''; }
function putenv($setting) { return true; }
function glob($pattern) { return []; }
function file_exists($path) { return false; }
function file_get_contents($path) { return ''; }
function is_dir($path) { return false; }
function is_file($path) { return false; }
function posix_getpwnam($name) { return false; }
PHP
            .'$stopped = null; try { eval('.var_export('namespace UpdateStep2FlowFixture;'.$source, true).'); } catch (Stop $stop) { $stopped = $stop->getMessage(); } catch (\RuntimeException $failure) { $stopped = $failure->getMessage(); }'
            .'echo "\n@@FLOW@@".json_encode(["events" => $GLOBALS["events"], "completed" => $GLOBALS["PMSS_UPDATE_STEP2_COMPLETED"] ?? null,'
            .' "pending" => $GLOBALS["PMSS_UPDATE_STEP2_WEB_REFRESH_PENDING"] ?? null, "stopped" => $stopped]);';
        $run = $this->pmssExecInlinePhp($script);
        $parts = explode('@@FLOW@@', $run['output']);
        $flow = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($flow) && count($parts) > 1, 'update-step2 flow run failed: '.substr($run['output'], 0, 1500));
        return $flow;
    }

    /**
     * The steps of an ordinary run, in order: the label, and for a function step "label|function".
     *
     * @return string[]
     */
    protected function pmssUpdateStep2Steps(): array
    {
        $steps = [];
        foreach ($this->pmssRunUpdateStep2Flow()['events'] as $event) {
            if ($event[0] === 'callable') $steps[] = $event[1].'|'.$event[2];
            elseif ($event[0] === 'step' || $event[0] === 'profiled') $steps[] = $event[1];
        }
        return $steps;
    }

    /** Position of the first event of a kind (with the given label, when one is given), or -1. */
    protected function updateStep2Position(array $flow, string $kind, ?string $label = null): int
    {
        foreach ($flow['events'] as $index => $event) {
            if ($event[0] === $kind && ($label === null || ($event[1] ?? null) === $label)) return $index;
        }
        return -1;
    }
}
