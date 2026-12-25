<?php
/** Managed route selection and framing; proxy-rule bytes live in proxyRule.php. @license GPL-3.0-only */
require_once __DIR__.'/proxyRule.php';
require_once dirname(__DIR__).'/toggleAppCatalog.php';

/**
 * Render one selected route, preserving redirects, legacy aliases and catalog policy.
 *
 * The target is a loopback port, or a string for a unix socket path.
 *
 * @param int|string $port
 */
function pmssLighttpdManagedProxyFragment(string $proxyName, string $user, $port): string
{
    $base = '/user-'.$user.'/'.$proxyName;
    $pathMap = static function (string $path): array { return [$path.'/' => '/', $path => '']; };
    // Every row has one label, optional redirect suffix and homogeneous proxy rules.
    $routes = [
        'deluge' => ['Deluge', null, [
            // Keep panel Basic credentials out of the app's independent login (Deluge asks for its own password).
            ['^'.$base.'($|/)', $pathMap($base), true, false, false, false, true],
            ['^/deluge-'.$user.'($|/)', $pathMap('/deluge-'.$user), true, false, false, false, true],
        ]],
        // The panel gate stays: rclone checks the same account credential itself, so the Basic header must reach it.
        'rclone' => ['rclone', null, [['^'.$base.'/', [], false, false, true]]],
        'qbittorrent' => ['qBittorrent', '/', [['^'.$base.'/', [$base.'/' => '/'], false, true, false, true, true]]],
        'transmission' => ['Transmission Docker', '/web/', [['^'.$base.'/', [$base.'/' => '/transmission/'], false, false, false, false, true]]],
        'invidious' => ['Invidious', null, [
            ['^/user-'.$user.'/apps/invidious($|/)', $pathMap('/user-'.$user.'/apps/invidious'), false, true],
        ]],
    ];
    if (!isset($routes[$proxyName])) {
        $catalog = pmssToggleAppCatalogRead();
        if (!isset($catalog[$proxyName])) return '';
        // A Bearer row keeps the panel gate and passes the app's token only with a panel session (ADR 0111, 2026-12-24).
        $bearerLogin = !empty($catalog[$proxyName]['bearerAuthorization']) ? '/user-'.$user.'/panelSessionLogin.php?return='.$base.'/' : '';
        $routes[$proxyName] = [$catalog[$proxyName]['label'], '/', [
            ['^'.$base.'/', [], false, true, false, false,
                $catalog[$proxyName]['stripAuthorization'] ?? false, $catalog[$proxyName]['forwardedProtoHeader'] ?? '', $bearerLogin],
        ]];
    }
    [$label, $redirect, $rules] = $routes[$proxyName];
    $fragment = "# PMSS-managed: {$label} reverse proxy.\n"
        .($proxyName === 'deluge' ? "# Legacy path /deluge-{$user}/ kept for compatibility until at least 2028-01-28.\n" : '')."\n";
    // Redirects stay before their proxy rules and behind the panel's existing gate.
    if ($redirect !== null) {
        $fragment .= '$HTTP["url"] == "'.$base."\" {\n"
            .'  url.redirect = ( "" => "'.$base.$redirect."\" )\n}\n\n";
    }
    foreach ($rules as $rule) {
        $fragment .= pmssLighttpdProxyRuleFragment($rule[0], $port, ...array_slice($rule, 1))."\n\n";
    }
    return $fragment;
}
