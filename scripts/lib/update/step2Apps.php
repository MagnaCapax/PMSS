<?php
/** Load application installers and retire global legacy services. @license GPL-3.0-only */

// Configure OpenVPN via dedicated utility for better logging/observability.
runStep('Configuring OpenVPN', 'php /scripts/util/configureOpenvpn.php');
runStep('Configuring WireGuard', 'php /scripts/util/wireguardConfigure.php');
runStep('Configuring netconsole', 'php /scripts/util/netconsoleConfigure.php');

// Load application installers automatically (sorted for deterministic order),
// but skip helper-only modules and account-scoped app maintenance that no
// longer belongs in the system-wide updater.
$apps = glob('/scripts/lib/update/apps/*.php') ?: [];
sort($apps);
foreach ($apps as $app) {
    if (in_array(basename($app), [
        'arr.php',
        'openvpn.php',
        'pythonVenv.php',
        'remoteBinary.php',
        'servarr.php',
    ], true)) {
        continue;
    }
    pmssRunProfiledStep('Loading app installer '.basename($app), static function () use ($app): void {
        include_once $app;
    });
}

require_once __DIR__.'/apps/arr.php';
pmssRunProfiledCallable('Converging shared ARR install ownership', 'pmssArrConvergeSharedInstallOwnership', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);

// Reapply system service disablement after app installers in case any package
// postinst scripts (re)started daemons mid-update.
pmssRunProfiledCallable('Applying system service disable/mask policy (post-app)', 'pmssStopDisableMaskSeedboxSystemServices');

// Root must never run an ARR application; when it happens by accident the app writes
// unauthenticated wildcard-bound defaults. Converge root-side ARR configs to
// authenticated loopback defaults so the accident is not rewarded.
pmssRunProfiledCallable('Blocking root execution of ARR applications', 'pmssEnsureArrRootExecutionBlocked', ['logmsg']);

$letsEncryptEmail = pmssSetupLetsEncryptEmailResolve(pmssHostnameRead());
if ($letsEncryptEmail === null) {
    logmsg('[SKIP] no valid Let\'s Encrypt email configured in /etc/seedbox/config/letsencrypt-email');
} else {
    runStep('Updating Let\'s Encrypt configuration', pmssBuildCommand('/scripts/util/setupLetsEncrypt.php', [$letsEncryptEmail]));
}
// Drop obsolete global autodl configuration
if (file_exists('/etc/autodl.cfg')) { unlink('/etc/autodl.cfg'); }

// These features follow the installed release; remove only the obsolete file or link (ADR 0272).
runStep('Removing retired host marker files',
    'for path in /etc/seedbox/config/qbittorrentLoopbackOwnerGuard.enabled /etc/seedbox/config/socket-table-privacy.enabled /etc/seedbox/config/qbittorrentWebuiEnforce.enabled /etc/seedbox/config/agentWebLogin.enabled /etc/seedbox/config/ext4-group-prealloc.enabled; do if [ -L "$path" ] || [ -f "$path" ]; then rm -f -- "$path"; fi; done');

// Legacy daemons that should never run globally.
foreach (['btsync', 'rslsync', 'pyload', 'sabnzbdplus'] as $legacySvc) {
    if (file_exists('/etc/init.d/'.$legacySvc)) {
        runStep("Stopping legacy service {$legacySvc}", "/etc/init.d/{$legacySvc} stop");
    }
    pmssSystemdUnitActionIfPresent($legacySvc, "Disabling {$legacySvc} systemd unit", 'disable');
}
pmssRunProfiledStep('Adjusting lighttpd security settings', static function (): void {
    $configDir  = '/etc/lighttpd';
    $configFile = $configDir.'/lighttpd.conf';
    $htpasswd   = $configDir.'/.htpasswd';

    if (!is_dir($configDir)) {
        logmsg('[SKIP] /etc/lighttpd missing; skipping lighttpd hardening');
        return;
    }

    runStep('Restricting /etc/lighttpd directory permissions', 'chmod 750 /etc/lighttpd');

    if (is_file($configFile)) {
        runStep('Adjusting /etc/lighttpd/lighttpd.conf permissions', 'chmod 750 '.$configFile);
        runStep('Setting ownership on /etc/lighttpd/lighttpd.conf', 'chown root:root '.$configFile);
    } else {
        logmsg('[SKIP] lighttpd.conf missing; skipping lighttpd permission adjustments');
    }

    if (is_file($htpasswd)) {
        runStep('Setting ownership on /etc/lighttpd/.htpasswd', 'chown root:root '.$htpasswd);
        runStep('Adjusting /etc/lighttpd/.htpasswd permissions', 'chmod 640 '.$htpasswd);
    } else {
        logmsg('[SKIP] lighttpd .htpasswd missing; per-user instances manage authentication');
    }
});
