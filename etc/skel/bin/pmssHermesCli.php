<?php
/** Account-owned vanilla Hermes lifecycle. Invoked only by the locked wrapper. */
require_once __DIR__.'/pmssHermesInstall.php';

function pmssHermesGateReady(array $paths): bool
{
    if (!is_file($paths['exe']) || is_link($paths['exe'])) return false;
    list($urlRc, $url) = pmssAgentRun(array($paths['exe'], 'config', 'get', 'dashboard.public_url'));
    list($userRc, $user) = pmssAgentRun(array($paths['exe'], 'config', 'get', 'dashboard.basic_auth.username'));
    return $urlRc === 0 && $userRc === 0
        && trim($url, " \t\r\n\"") === pmssHermesPublicUrl($paths['home'])
        && trim($user, " \t\r\n\"") === basename($paths['home']);
}

function pmssHermesRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (new DirectoryIterator($path) as $item) if (!$item->isDot()) pmssHermesRemoveTree($item->getPathname());
    rmdir($path);
}

/** No supervisor until the account opts in. */
function pmssHermesCronLines(string $home, bool $enabled): array
{
    $check = ' $HOME/bin/install-hermes check >/dev/null 2>&1';
    return $enabled ? array('@reboot'.$check, '*/5 * * * *'.$check,
        pmssAgentUpdateSchedule($home).' $HOME/bin/install-hermes update >/dev/null 2>&1') : array();
}

function pmssHermesMain(array $args): int
{
    $verb = $args[1] ?? '';
    if (!in_array($verb, array('install', 'check', 'update', 'start', 'stop', 'status', 'uninstall', 'repair-gate', 'rotate-session', 'reconcile-key'), true)) {
        echo "Usage: install-hermes install [--keep-running] | check | update | start | stop | status | uninstall [--purge] | repair-gate | rotate-session | reconcile-key\n";
        return $verb === '' ? 0 : 1;
    }
    $paths = pmssHermesPaths(pmssAgentHome());
    $marked = is_file($paths['keepRunning']) && !is_link($paths['keepRunning']);
    if ($verb === 'check' || $verb === 'update') {
        // The marker is written only by an install that succeeded, so it is the proof a check needs.
        if (!$marked || file_exists($paths['disabled'])) return 0;
        if ($verb === 'update' && (trim((string) @file_get_contents($paths['base'].'/pmss-install.status')) !== 'ready'
            || trim((string) @file_get_contents($paths['base'].'/pmss-hermes-commit')) === HERMES_COMMIT)) return 0;
    }
    if ($verb === 'install' || $verb === 'update') {
        try {
            pmssHermesInstall($paths, pmssHermesPublicUrl($paths['home']));
            if ($marked || in_array('--keep-running', $args, true)) {
                pmssAgentCronApply($paths['home'], '# pmss-hermes', pmssHermesCronLines($paths['home'], true));
                if (!$marked) pmssHermesPrivateWrite($paths['keepRunning'], "enabled\n");
            }
            file_put_contents($paths['base'].'/pmss-install.status', "ready\n", LOCK_EX);
            @unlink($paths['base'].'/pmss-install.reason');
        } catch (Throwable $error) {
            if ($verb === 'update') {
                // The account still has its Hermes: the state stays ready, so the panel opens it. Without the receipt of a
                // half-done build the next weekly run tries again.
                if (trim((string) @file_get_contents($paths['base'].'/pmss-hermes-commit')) === HERMES_COMMIT)
                    @unlink($paths['base'].'/pmss-hermes-commit');
                try { pmssHermesStart($paths); } catch (Throwable $restartError) {}
                try { pmssHermesGatewayEnsure($paths); } catch (Throwable $restartError) {}
                throw $error;
            }
            if (is_dir($paths['base']) && !is_link($paths['base'])) {
                file_put_contents($paths['base'].'/pmss-install.status',
                    $error instanceof PmssHermesCustomerTreeChanged ? "customer-updated\n" : "failed\n", LOCK_EX);
                $reason = $error instanceof PmssHermesQuotaShort ? ($error->getCode() === 1 ? 'files' : 'quota') : 'error';
                file_put_contents($paths['base'].'/pmss-install.reason', $reason."\n", LOCK_EX);
            }
            throw $error;
        }
        if ($verb === 'update') { pmssHermesStart($paths); pmssHermesGatewayEnsure($paths); }
    } elseif ($verb === 'rotate-session') {
        pmssHermesSessionRotate($paths);
    } elseif ($verb === 'reconcile-key') {
        pmssHermesProviderKeyRefresh($paths);
    } elseif ($verb === 'repair-gate') {
        if (!is_file($paths['exe'])) throw new RuntimeException('Hermes is not installed');
        pmssHermesCredentialsEnsure($paths);
        pmssHermesConfigSet($paths, 'dashboard.public_url', pmssHermesPublicUrl($paths['home']));
        pmssHermesConfigSet($paths, 'dashboard.basic_auth.username', basename($paths['home']));
    } elseif ($verb === 'start' || $verb === 'check') {
        if ($verb === 'start' && !pmssHermesGateReady($paths)) throw new RuntimeException('Dashboard login gate is not configured');
        @unlink($paths['disabled']);
        try {
            if ($verb === 'start' || !pmssHermesListenerReady($paths,
                pmssAgentReservedPort($paths['home'].'/.media-stack-port-hermes') ?: 0)) pmssHermesStart($paths);
        } finally {
            // The gateway runs the scheduled jobs; a dashboard that cannot start must not hold them up.
            if ($marked) pmssHermesGatewayEnsure($paths);
        }
    } elseif ($verb === 'stop' || $verb === 'uninstall') {
        if (!is_dir($paths['base']) || is_link($paths['base'])) throw new RuntimeException('Hermes state is absent or unsafe');
        file_put_contents($paths['disabled'], "stopped\n", LOCK_EX);
        pmssHermesStop($paths);
        if ($verb === 'uninstall') {
            file_put_contents($paths['base'].'/pmss-install.status', "removed\n", LOCK_EX);
            pmssAgentCronApply($paths['home'], '# pmss-hermes', array());
            if ($marked) unlink($paths['keepRunning']);
            if (in_array('--purge', $args, true)) {
                $launcher = $paths['home'].'/.local/bin/hermes';
                if (is_link($launcher) && strpos((string) readlink($launcher), $paths['tree']) !== false) unlink($launcher);
                pmssHermesRemoveTree($paths['base']);
            }
        }
    } else echo pmssHermesListenerReady($paths, pmssAgentReservedPort($paths['home'].'/.media-stack-port-hermes') ?: 0)
        ? "running\n" : "stopped\n";
    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try { exit(pmssHermesMain($argv)); }
    catch (Throwable $error) { fwrite(STDERR, $error->getMessage()."\n"); exit(1); }
}
