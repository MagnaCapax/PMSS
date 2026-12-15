<?php
/** Shared status helpers for PMSS system probes.
 * @license GPL-3.0-only
 * @author PMSS Team
 */
declare(strict_types=1);

require_once __DIR__.'/runtime.php';
pmssRequireRelativeFiles(__DIR__.'/systemStatus', ['render.php', 'probes.php', 'controlChannel.php']);

/** Return the component report without running version or system-only probes. */
function pmssComponentStatusChecks(array $dependencies = []): array
{
    return pmssStatusChecks(isset($dependencies['probeSpecs']) ? $dependencies : pmssStatusContextResolve($dependencies), false);
}

/** Return the full system report with its trailing component projection. */
function pmssSystemStatusChecks(array $dependencies = []): array
{
    return pmssStatusChecks(pmssStatusContextResolve($dependencies), true);
}
/** Check localnet readability and parent traversal as one system-test result. */
function pmssSystemStatusLocalnetConfigCheck(callable $isFile, callable $isDir, callable $filePerms): array
{
    $localnetConfig = '/etc/seedbox/config/localnet';
    if (!$isFile($localnetConfig)) return pmssStatus('Seedbox localnet (config)', 'WARN', $localnetConfig.' missing');
    $issues = [];
    $configPerms = $filePerms($localnetConfig);
    // Only native fileperms integers can establish access bits; malformed results stay unreadable.
    if (!is_int($configPerms)) $issues[] = 'unable to read localnet file permissions';
    elseif ((($configPerms & 0777) & 0004) === 0) $issues[] = sprintf('%s mode %o missing world-read (rtorrent users may not read filter)', $localnetConfig, $configPerms & 0777);
    foreach (['/etc/seedbox', '/etc/seedbox/config'] as $dir) {
        if (!$isDir($dir)) { $issues[] = $dir.' missing'; continue; }
        $dirPerms = $filePerms($dir);
        if (!is_int($dirPerms)) { $issues[] = 'unable to read permissions for '.$dir; continue; }
        if ((($dirPerms & 0777) & 0001) === 0) $issues[] = sprintf('%s mode %o missing world-exec (users cannot traverse to localnet)', $dir, $dirPerms & 0777);
    }
    return pmssStatus('Seedbox localnet (config)', $issues === [] ? 'OK' : 'ERR', $issues === [] ? $localnetConfig.' readable via 0664 + traversable dirs' : implode('; ', $issues));
}

/** Check OpenVPN client artifacts without probing generated paths for invalid hostnames. */
function pmssSystemStatusOpenvpnClientArtifactCheck(callable $isFile, string $hostname): array
{
    // Reject corrupt identity bytes before trim() can hide boundary NULs.
    if (pmssFilesystemPathHasNulByte($hostname)) return pmssStatus('OpenVPN client artifacts', 'WARN', 'hostname invalid');
    $hostname = trim($hostname);
    if ($hostname === '') return pmssStatus('OpenVPN client artifacts', 'WARN', 'hostname unknown');
    if (!pmssHostnameIsValid($hostname)) return pmssStatus('OpenVPN client artifacts', 'WARN', 'hostname invalid');
    $fqdn = strpos($hostname, '.') !== false ? $hostname : $hostname.'.pulsedmedia.com';
    $slug = str_replace('.', '-', $fqdn);
    $artifacts = ['/home/openvpn-'.$slug.'.ovpn', '/home/openvpn-'.$slug.'.crt'];
    $missing = array_values(array_map('basename', array_filter($artifacts, static function (string $path) use ($isFile): bool { return !$isFile($path); })));
    return $missing === []
        ? pmssStatus('OpenVPN client artifacts', 'OK', basename($artifacts[0]).', '.basename($artifacts[1]))
        : pmssStatus('OpenVPN client artifacts', 'WARN', 'missing: '.implode(', ', $missing));
}

/**
 * Check that a configured OpenVPN server is running rather than restart-looping.
 *
 * Returns null when there is nothing to judge: no server config, no systemd
 * answer, a unit that is not installed, or one that is stopped and disabled on purpose.
 */
function pmssSystemStatusOpenvpnServiceCheck(callable $isFile, callable $runCommand): ?array
{
    if (!$isFile('/etc/openvpn/openvpn.conf')) return null;
    $show = $runCommand('systemctl show openvpn@openvpn -p LoadState -p ActiveState -p SubState -p UnitFileState -p NRestarts 2>/dev/null');
    // Corruption anywhere in the capture cannot establish even a partially healthy state.
    if (!is_string($show) || pmssFilesystemPathHasNulByte($show)) return null;
    $property = static function (string $name) use ($show): string {
        if (preg_match('/^'.$name.'=(\S*)$/m', $show, $match) !== 1) return '';
        // Successful matching still needs a text capture before offset access or reporting.
        return is_array($match) && is_string($match[1] ?? null) ? $match[1] : '';
    };
    $active = $property('ActiveState'); $sub = $property('SubState');
    if ($active === '' || $property('LoadState') === 'not-found') return null;
    if ($active === 'active' && $sub === 'running') return pmssStatus('OpenVPN service', 'OK', 'openvpn@openvpn active (running)');
    if ($active === 'inactive' && $property('UnitFileState') === 'disabled') return null;
    $restarts = $property('NRestarts');
    return pmssStatus('OpenVPN service', 'WARN', sprintf(
        'openvpn@openvpn %s (%s)%s; configured but not running, see journalctl -u openvpn@openvpn',
        $active, $sub === '' ? 'unknown' : $sub, $restarts === '' ? '' : ', '.$restarts.' automatic restarts'
    ));
}

/** Collect an ordered report, projecting shared observations only once. */
function pmssStatusChecks(array $context, bool $includeSystem): array
{
    $readFile = $context['readFile'];
    $isFile = $context['isFile'] ?? 'is_file';
    $codename = (string) $context['codename']; $sourcesPath = (string) $context['sourcesPath'];
    $probeViews = pmssStatusProbeViews($context['probeSpecs'], $context['runCommand'], $context['isExecutable'], $context['pathExists'], $includeSystem);
    $codenameCheck = pmssStatus('OS codename', $codename === '' ? 'WARN' : 'OK', $codename === '' ? 'VERSION_CODENAME missing' : $codename);
    $sourcesExist = $isFile($sourcesPath);
    $sources = $sourcesExist ? $readFile($sourcesPath) : '';
    // Only intact text can establish a match; never convert filesystem observations.
    $componentSourcesMatch = $sourcesExist && is_string($sources) && !pmssFilesystemPathHasNulByte($sources)
        && ($codename === '' || stripos($sources, $codename) !== false);

    $probeViews['component'] = array_merge([
        ['name' => 'os.codename'] + $codenameCheck,
        pmssStatus('apt.sources', $componentSourcesMatch ? 'OK' : 'WARN', !$sourcesExist ? 'missing sources.list' : ($componentSourcesMatch ? 'contains '.$codename : 'codename mismatch')),
    ], $probeViews['component']);
    if (!$includeSystem) return $probeViews['component'];

    $isDir = $context['isDir']; $isExecutable = $context['isExecutable'];
    $isLink = $context['isLink']; $readLink = $context['readLink']; $filePerms = $context['filePerms'];
    $checks = array_merge([$codenameCheck], $probeViews['system']);
    $checks[] = pmssSystemStatusLocalnetConfigCheck($isFile, $isDir, $filePerms);
    if ($sourcesExist && $codename !== '') {
        $checks[] = pmssStatus('Sources codename match', $componentSourcesMatch ? 'OK' : 'WARN', $componentSourcesMatch ? 'sources.list references '.$codename : sprintf('%s not present in sources.list', $codename));
    }
    $hostname = $readFile('/etc/hostname');
    // Failed or malformed reads retain the unknown-host warning without conversion hooks.
    $checks[] = pmssSystemStatusOpenvpnClientArtifactCheck($isFile, is_string($hostname) ? $hostname : '');
    $openvpnService = pmssSystemStatusOpenvpnServiceCheck($isFile, $context['runCommand']);
    if ($openvpnService !== null) $checks[] = $openvpnService;
    $apps = ['flexget' => ['FlexGet', 'flexget'], 'pyload' => ['pyLoad', 'pyLoad']];
    foreach ($apps as $app => [$label]) {
        $path = '/opt/'.$app.'/bin/'.$app;
        $checks[] = pmssStatus('Virtualenv: '.$label.' binary', ($valid = $isFile($path) && $isExecutable($path)) ? 'OK' : 'WARN', $valid ? $path : $path.' missing or not executable');
    }
    foreach ($apps as $app => [$unused, $label]) {
        $label = 'CLI symlink: '.$label;
        $link = '/usr/local/bin/'.$app;
        $expected = '/opt/'.$app.'/bin/'.$app;
        if (!$isLink($link)) {
            $checks[] = pmssStatus($label, 'WARN', $isFile($link) ? sprintf('%s present but not a symlink', $link) : sprintf('%s missing', $link));
            continue;
        }
        $actual = $readLink($link);
        // Failed or corrupt reads share the existing unreadable-target warning.
        $checks[] = !is_string($actual) || $actual === '' || pmssFilesystemPathHasNulByte($actual)
            ? pmssStatus($label, 'WARN', sprintf('%s symlink target unreadable', $link))
            : pmssStatus($label, $actual === $expected ? 'OK' : 'WARN', $actual === $expected ? sprintf('%s -> %s', $link, $actual) : sprintf('%s -> %s (expected %s)', $link, $actual, $expected));
    }

    $checks[] = pmssSystemStatusControlChannelCheck($isFile, $readFile);
    foreach ($probeViews['component'] as $entry) $checks[] = pmssStatus('Component: '.(string) $entry['name'], (string) $entry['status'], (string) ($entry['detail'] ?? ''));

    return $checks;
}
