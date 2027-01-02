<?php
namespace PMSS\Tests;

/**
 * Execute scripts/util/update-step2.php, its package phase and failure classifier with host effects recorded.
 * Profiled callbacks are named in the event list rather than called, except the web-stack setup.
 */
trait UpdateStep2FlowTrait
{
    /** Expand phase includes in place so the isolated run keeps the entrypoint's scope and order. */
    protected function pmssUpdateStep2Source(): string
    {
        $expand = function (string $path) use (&$expand): string {
            $source = $this->pmssReadRepoFile($path);
            return preg_replace_callback("~require __DIR__\\.'([^']*/step2[A-Za-z]+\\.php)';~", function ($match) use ($path, $expand): string {
                $part = $expand(dirname($path).$match[1]);
                return substr($part, strpos($part, '<?php') + 5);
            }, $source);
        };
        return $expand('scripts/util/update-step2.php');
    }

    /**
     * Scenario: regenRc and refreshRc (exit status of the nginx regeneration and refresh steps), stopAt (a step label that ends the run), baselineOk (false: the dpkg baseline fails on its first run and again after recovery), excluded (a source host: the baseline install succeeded with that source left out, ADR 0386).
     *
     * @return array{events:array<int, array>, completed:mixed, pending:mixed, stopped:?string, rc:int}
     */
    protected function pmssRunUpdateStep2Flow(array $scenario = []): array
    {
        $source = $this->pmssUpdateStep2Source();
        $source = substr($source, strpos($source, '<?php') + 5);
        foreach (['runtime/stepPolicy.php', 'packagePhase.php'] as $module) {
            $source = substr($this->pmssReadRepoFile('scripts/lib/update/'.$module), 5).$source;
        }
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', $source);
        $script = 'namespace UpdateStep2FlowFixture; $GLOBALS["scenario"] = '.var_export($scenario, true).';'.<<<'PHP'
const PMSS_UPDATE_STEP_CLASS_SOFT_FAIL = 'soft';
const PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED = 'must';
const PMSS_UPDATE_STEP_CLASS_SKIP_IF_MISSING = 'skip';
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
function register_shutdown_function($callback) { ev('shutdown-hook'); $GLOBALS['shutdown'][] = $callback; }
function pmssRunProfiledCallable($label, $callable, $args = [], $class = null) {
    ev('callable', $label, callableName($callable));
    stopAt($label);
    if ($label === 'Applying distro dpkg baseline selections') $GLOBALS['PMSS_PACKAGES_EXCLUDED_SOURCE'] = $GLOBALS['scenario']['excluded'] ?? '';
    if ($callable === 'pmssConfigureWebStack') return pmssConfigureWebStack();
    return ['Detecting distribution metadata' => ['name' => 'Debian', 'version' => '12', 'codename' => 'bookworm'],
        'Applying distro dpkg baseline selections' => $GLOBALS['scenario']['baselineOk'] ?? true,
        'Reapplying distro dpkg baseline selections' => $GLOBALS['scenario']['baselineOk'] ?? true,
        'Checking top-level root ownership invariant' => $GLOBALS['scenario']['ownership'] ?? true,
        'Running post-install storage benchmark' => $GLOBALS['scenario']['benchmarkRc'] ?? 0][$label] ?? null;
}
function pmssRunProfiledCallableBatch(array $items) {
    foreach ($items as $item) {
        ev('callable', $item[0], callableName($item[1])); stopAt($item[0]);
        if ($item[1] === 'pmssEnsureSystemdDbusDisclosureHardening' && ($GLOBALS['scenario']['rulesLoaded'] ?? true) === false) $GLOBALS['PMSS_ACCESS_RULES_LOADED'] = false;
    }
}
function pmssRunProfiledStep($label, $step) { ev('profiled', $label); stopAt($label); if (strpos($label, 'Loading app installer ') !== 0) $step(); }
function runStep($label, $command) {
    ev('step', $label, $command, $GLOBALS['pmssRootCronRestored'] ?? false);
    stopAt($label);
    if ($command === '/scripts/util/createNginxConfig.php') return $GLOBALS['scenario']['regenRc'] ?? 0;
    if ($command === '/scripts/util/setupPermissions.php') return $GLOBALS['scenario']['permissionsRc'] ?? 0;
    return strpos($command, '--reload') !== false ? ($GLOBALS['scenario']['refreshRc'] ?? 0) : 0;
}
function logmsg($message) { ev('log', $message); }
function pmssLogJson($event) {
    if (($event['event'] ?? '') === 'phase') ev('phase', $event['name'], $event['status']);
    if (($event['event'] ?? '') === 'step_failed') ev('failure', $event['step'], $event['rc'], $event['reason'], $event['classification']);
}
function pmssJsonLogPath() { return ''; }
function pmssCorrelationId() { return ''; }
function pmssProfileSummary() {}
function pmssDockerPackageVersions() { return []; }
function pmssUpdateStep2DistroContextBuild($distribution) { return $distribution + ['repoVersion' => 12, 'baselineVersion' => 12, 'repoMessage' => '']; }
function aptCmd($args) { return 'apt '.$args; }
function pmssRecoverDpkgBaseline($label) { return true; }
function pmssDockerPackageVersionsChanged($before, $after) { return false; }
function pmssUpdateStep2HandleUserMaintenanceSummary($summary) { ev('summary'); }
function pmssQuotaHomeRecalculationNeeded($a, $b) { ev('quota-decision'); return $GLOBALS['scenario']['quotaNeeded'] ?? false; }
function pmssSetupLetsEncryptEmailResolve($hostname) { return null; }
function pmssHostnameRead() { return 'node.example.test'; }
function pmssSystemdUnitActionIfPresent($unit, $label, $action) { ev('unit', $label); }
function pmssEnvFlagEnabled($name) { return $GLOBALS['scenario']['dry'] ?? false; }
function pmssWriteManagedPathFile(...$args) { ev('marker', $args[0]); }
function pmssWriteCompletedVersionMarker(...$args) { ev('marker', $args[0]); }
function pmssDpkgStatusIndicatesPresent($status) { return false; }
function pmssRepoMediaareaDpkgStatus() { return ''; }
function putenv($setting) { return true; }
function glob($pattern) { return $GLOBALS['scenario']['apps'] ?? []; }
function file_exists($path) { return false; }
function file_get_contents($path) { return ''; }
function is_dir($path) { return false; }
function is_file($path) { return $path === '/scripts/util/setupRootCron.php' && empty($GLOBALS['scenario']['missingCron']); }
function posix_getpwnam($name) { return false; }
PHP
            // The flow report is also printed from a real shutdown function, so a run that ends with exit() still reports its events.
            .'function flowReport(): void { if (!empty($GLOBALS["flowPrinted"])) return; $GLOBALS["flowPrinted"] = true;'
            .' echo "\n@@FLOW@@".json_encode(["events" => $GLOBALS["events"], "completed" => $GLOBALS["PMSS_UPDATE_STEP2_COMPLETED"] ?? null,'
            .' "pending" => $GLOBALS["PMSS_UPDATE_STEP2_WEB_REFRESH_PENDING"] ?? null, "stopped" => $GLOBALS["stopped"] ?? null]); }'
            .'\register_shutdown_function(__NAMESPACE__."\\\\flowReport");'
            .'$stopped = null; try { eval('.var_export('namespace UpdateStep2FlowFixture;'.$source, true).'); } catch (Stop $stop) { $stopped = $stop->getMessage(); } catch (\RuntimeException $failure) { $stopped = $failure->getMessage(); }'
            .'$GLOBALS["stopped"] = $stopped;'
            .'if (!empty($GLOBALS["scenario"]["runShutdown"])) foreach ($GLOBALS["shutdown"] ?? [] as $callback) $callback();'
            .'flowReport();';
        $run = $this->pmssExecInlinePhp($script);
        $parts = explode('@@FLOW@@', $run['output']);
        $flow = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($flow) && count($parts) > 1, 'update-step2 flow run failed: '.substr($run['output'], 0, 1500));
        $flow['rc'] = $run['rc'];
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
