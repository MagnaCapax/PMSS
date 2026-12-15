<?php
/** FireQOS configuration acquisition and stable public include. @license GPL-3.0-only */
require_once __DIR__.'/../user/identity.php';
require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/fireqosRender.php';
require_once __DIR__.'/fireqosApply.php';
require_once __DIR__.'/fireqosReconcile.php';

/** Read the authoritative runtime cap; legacy empty or unreadable markers retain the configured default. */
function networkFireqosMarkerCapRead(string $markerPath, array $networkConfig): ?int
{
    $configuredCapMbit = $networkConfig['throttle']['max'] ?? 100;
    $defaultCapMbit = is_numeric($configuredCapMbit) && (int) $configuredCapMbit > 0
        ? (int) $configuredCapMbit : 100;
    if (!is_file($markerPath)) return null;
    // Keep the root-owner, regular-file and bounded-read checks shared with the panel projection writer.
    $capText = pmssReadRegularFileContentsVerified($markerPath, pmssTestModeEnabled() ? null : 0, 32);
    $stored = is_string($capText) ? pmssUnsignedDecimalIntParse($capText, true) : null;
    return ($stored !== null && $stored > 0) ? $stored : $defaultCapMbit;
}

/** Resolve managed users and trusted throttle caps in their input order. */
function networkFireqosUserCaps(array $networkConfig, array $users): array
{
    $limitStateDir = pmssResolvePathFromEnv('PMSS_TRAFFIC_LIMIT_STATE_DIR', '/var/run/pmss/trafficLimits');
    $caps = [];

    foreach ($users as $username) {
        if (!pmssValidateUsername($username)) {
            continue;
        }
        // Only observed text can supply a UID; casts can invoke hooks or invent numeric evidence.
        // Decimal parsing still rejects raw NUL bytes before whitespace normalization.
        $uidText = @shell_exec('id -u '.escapeshellarg($username).' 2>/dev/null');
        $uid = is_string($uidText) ? pmssUnsignedDecimalIntParse($uidText, true) : null;
        if ($uid === null) {
            continue;
        }

        $markerPath = $limitStateDir."/{$username}.enabled";
        $capMbit = networkFireqosMarkerCapRead($markerPath, $networkConfig);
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
