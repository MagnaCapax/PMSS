<?php
/**
 * Discover real customer-side symbols without executing account entrypoints.
 * Dynamic PMSS includes are not followed by PHPStan; scan only the panel root
 * and named integrations, keeping bundled web vendors out of recursive scans.
 *
 * @license GPL-3.0-only
 */

$root = dirname(__DIR__, 2);
$parameters = [
    'scanDirectories' => [$root.'/scripts', $root.'/etc/skel/bin'],
    'scanFiles' => array_merge(glob($root.'/etc/skel/www/*.php') ?: [], [
        $root.'/etc/seedbox/config/template.watchdog.home-write-check.php',
        $root.'/etc/skel/bin/install-openclaw',
        $root.'/etc/skel/bin/install-hermes',
        $root.'/etc/skel/bin/userShowLimits',
        $root.'/etc/skel/www/rutorrent/php/pmssRpcLoad.php',
        $root.'/etc/skel/www/rutorrent/php/pmssRpcXml.php',
        $root.'/etc/skel/www/rutorrent/plugins/geoip/geoipdat.php',
    ]),
];
// Two bounded workers fit CI; the update advisory requests one through the existing switch.
// PHPStan 1.10 has no --no-parallel CLI option.
$parameters['parallel'] = ['maximumNumberOfProcesses' => getenv('PHPSTAN_DISABLE_PARALLEL') === '1' ? 1 : 2];
return ['parameters' => $parameters];
