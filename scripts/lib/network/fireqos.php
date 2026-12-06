<?php
/** FireQOS configuration acquisition and stable public include. @license GPL-3.0-only */
require_once __DIR__.'/../user/identity.php';
require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/fireqosRender.php';
require_once __DIR__.'/fireqosApply.php';
require_once __DIR__.'/fireqosReconcile.php';

/** Resolve managed users and trusted throttle caps in their input order. */
function networkFireqosUserCaps(array $networkConfig, array $users): array
{
    $limitStateDir = pmssResolvePathFromEnv('PMSS_TRAFFIC_LIMIT_STATE_DIR', '/var/run/pmss/trafficLimits');
    $configuredCapMbit = $networkConfig['throttle']['max'] ?? 100;
    $defaultCapMbit = is_numeric($configuredCapMbit) && (int) $configuredCapMbit > 0
        ? (int) $configuredCapMbit : 100;
    $caps = [];

    foreach ($users as $username) {
        if (!pmssValidateUsername($username)) {
            continue;
        }
        // Validate raw bytes before whitespace normalization can erase NUL corruption.
        $uid = pmssUnsignedDecimalIntParse((string) @shell_exec('id -u '.escapeshellarg($username).' 2>/dev/null'), true);
        if ($uid === null) {
            continue;
        }

        $capMbit = null;
        $markerPath = $limitStateDir."/{$username}.enabled";
        if (is_file($markerPath)) {
            // The root runtime marker carries the cap trafficLimits.php chose; an empty marker
            // (written before the cap was recorded there) means the default cap.
            $stored = pmssUnsignedDecimalIntParse((string) pmssReadRegularFileContentsVerified($markerPath, pmssTestModeEnabled() ? null : 0, 32), true);
            $capMbit = ($stored !== null && $stored > 0) ? $stored : $defaultCapMbit;
        }
        $caps[$username] = ['uid' => $uid, 'cap' => $capMbit];
    }
    return $caps;
}

/** Acquire the template before account caps, then render without further host observations. */
function networkBuildFireqosConfig(array $networkConfig, array $users, array $localnets): string
{
    $templatePath = pmssResolvePathFromEnv('PMSS_FIREQOS_TEMPLATE', '/etc/seedbox/config/template.fireqos');
    $template = is_file($templatePath) ? @file_get_contents($templatePath) : false;

    // Interpolate localnets before probing accounts, preserving conversion/failure order.
    $local = "class local commit 10%\n";
    foreach ($localnets as $localnet) $local .= "    match dst {$localnet}\n";
    return networkFireqosConfigRender($template === false ? "interface ##INTERFACE\nrate ##SPEED\n##LOCALNETWORK\n##USERMATCHES\n" : $template,
        $networkConfig, networkFireqosUserCaps($networkConfig, $users), $local);
}
