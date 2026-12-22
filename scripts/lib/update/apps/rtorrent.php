<?php
/**
 * rTorrent / libtorrent build helper.
 *
 * Owns target selection and ordered source/build recipes; dependency preflight,
 * xmlrpc-c bootstrap and post-build activation live in the rtorrent/ modules.
 *
 * This bootstrap has been battle-tested in production deployments since 2010
 * and should remain unchanged unless absolutely necessary. Coordinate with the
 * platform team before modifying the flow.
 *
 * @author  Aleksi Ursin <123067457+MagnaCapax@users.noreply.github.com>
 * @copyright 2010-2025 Magna Capax Finland Oy
 *
 * #TODO Replace HTTP downloads and ad-hoc compiles with a reproducible,
 *       package-based approach (dpkg baselines or managed repository). (GH #132)
 * #TODO Refactor to use runStep wrappers and verify downloads via checksums. (GH #132)
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/remoteBinary.php';
require_once __DIR__.'/../distro.php';
require_once dirname(__DIR__, 2).'/rtorrent/legacyDirectives.php';
require_once __DIR__.'/rtorrent/prerequisites.php';
require_once __DIR__.'/rtorrent/xmlrpc.php';
require_once __DIR__.'/rtorrent/activation.php';

/**
 * Resolve rtorrent/libtorrent targets by detected Debian major version.
 *
 * Debian 10+ requires the 0.9.8/0.13.8 udns builds while legacy Debian
 * 8/9 keeps the historic 0.9.6/0.13.6 fallback.
 */
function pmssRtorrentResolveTargetVersions(array $distroInfo, string $legacyDebianVersion = ''): array
{
    $majorVersion = (int) ($distroInfo['version'] ?? 0);
    if ($majorVersion <= 0 && preg_match('/^\s*([0-9]+)/', $legacyDebianVersion, $matches)) {
        $majorVersion = (int) $matches[1];
    }

    // Both components move together between the legacy and udns build families.
    $build = $majorVersion >= 10 ? '8-udns' : '6';
    return [
        'rtorrent'   => '0.9.'.$build,
        'libtorrent' => '0.13.'.$build,
    ];
}

if (pmssEnvFlagEnabled('PMSS_RTORRENT_NO_ENTRYPOINT')) {
    return;
}

$rtorrentVersion = pmssAppVersionProbeOutput('rtorrent -h');
// Resolve the target branch from distro detection instead of string-prefix
// checks on /etc/debian_version so codename/major overrides stay consistent.
$distroInfo = pmssDetectDistro();
$debianVersion = (string) @file_get_contents('/etc/debian_version');
$targets = pmssRtorrentResolveTargetVersions($distroInfo, $debianVersion);

$checksums = [
    'rtorrent-0.9.8-udns.tar.gz' => '58a5d96c97c858736cf6dab2eec606c080bd23c0ab22864aecaac6d59233eefb',
    'libtorrent-0.13.8-udns.tar.gz' => 'eac93f60a9dd5cd0b010b3f4c6f3b08878c050feb4d57fb847c584c94cea4708',
    'rtorrent-0.9.6.tar.gz' => '1e69c24f1f26f8f07d58d673480dc392bfc4317818c1115265b08a7813ff5b0e',
    'libtorrent-0.13.6.tar.gz' => '2838a08c96edfd936aff8fbf99ecbb930c2bfca3337dd1482eb5fccdb80d5a04',
];

// A matched include previously reached EOF, whose include result is 1.
if (strpos($rtorrentVersion, "version {$targets['rtorrent']}.") !== false) return 1;
echo "*** Updating rTorrent\n";
if (!pmssRtorrentBuildPrerequisitesEnsure()) return;

runStep('Cleaning legacy libtorrent libraries', 'rm -rf /usr/local/lib/libtorrent*; ldconfig;');
echo "**** Remove old rtorrent packages\n";
runStep('Cleaning previous rtorrent sources', 'rm -rf /tmp/rtorrent* /tmp/libtorrent*');
pmssRtorrentXmlrpcBuild();

// Acquisition stays rTorrent-first; compilation reverses the same recipe for dependency order.
// Each recipe holds pre-autogen commands, configure flags and the post-install command.
$packages = [
    'rtorrent' => ['make clean; ', '--with-xmlrpc-c --disable-debug', ''],
    'libtorrent' => ['', '--with-udns --with-posix-fallocate --disable-debug', ' ldconfig'],
];
echo "**** get new packages\n";
foreach ($packages as $name => $recipe) {
    if (($checksums[$name.'-'.$targets[$name].'.tar.gz'] ?? '') === '') {
        logmsg('[WARN] Missing checksum for rtorrent/libtorrent tarballs; aborting');
        return;
    }
}
echo "**** uncompressing ...\n";
foreach ($packages as $name => $recipe) {
    $source = $name.'-'.$targets[$name];
    if (!pmssRunPinnedRemoteArchiveStep($name.' '.$targets[$name].' source',
        'https://pulsedmedia.com/remote/pkg/'.$source.'.tar.gz', $checksums[$source.'.tar.gz'],
        $source.'.tar.gz', $source, 'Extracting '.$name.' source', [])) return;
}
echo "**** compiling ....\n";
foreach (array_reverse($packages, true) as $name => $recipe) {
    echo "***** {$name}\n";
    runStep('Compiling '.$name, 'cd /root/compile/'.$name.'-'.$targets[$name]
        .'; rm -f scripts/{libtool,lt*}.m4; '.$recipe[0].'./autogen.sh; ./autogen.sh; ./configure '
        .$recipe[1].'; make -j12; make install;'.$recipe[2]);
}
pmssRtorrentBuildActivate();
