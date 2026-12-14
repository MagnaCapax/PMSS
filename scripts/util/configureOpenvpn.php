#!/usr/bin/env php
<?php
/**
 * Configure OpenVPN server and client artifacts with structured logging.
 *
 * This utility makes OpenVPN setup observable and idempotent:
 * - Ensures packages and EasyRSA are present
 * - Seeds server configuration from template
 * - Generates/refreshes client .ovpn and CA exports under /home
 * - Restarts OpenVPN service as needed
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/update/runtime/commands.php';
require_once __DIR__.'/../lib/openvpn/certificates.php';
require_once __DIR__.'/../lib/openvpn/dhParameters.php';
// Shared runtime helpers are loaded directly above; package installation for
// OpenVPN/EasyRSA remains owned by the central package phase.

requireRoot();

$hostname = pmssHostnameRead('localhost');
$clientArtifactsEnabled = true;
if (!pmssHostnameIsValid($hostname)) {
    logmsg('[WARN] OpenVPN hostname invalid; skipping client artifact publication');
    $hostname = 'localhost';
    $clientArtifactsEnabled = false;
}
$fqdn = strpos($hostname, '.') !== false ? $hostname : $hostname.'.pulsedmedia.com';
$slug = str_replace('.', '-', $fqdn);

$openvpnDir   = '/etc/openvpn';
$easyRsaDir   = $openvpnDir.'/easy-rsa';
$easyRsaShare = '/usr/share/easy-rsa';
$serverConf   = $openvpnDir.'/openvpn.conf';
$tplServer    = '/etc/seedbox/config/template.openvpn.server.config';
$tplClient    = '/etc/seedbox/config/template.openvpn.client.config';
$clientOvpn   = '/home/openvpn-'.$slug.'.ovpn';
$clientCrt    = '/home/openvpn-'.$slug.'.crt';
$bundleTgz    = '/etc/skel/www/openvpn-config.tgz';
$serverCert   = $easyRsaDir.'/pki/issued/server.crt';
$serverCertificateRenewalPlan = pmssOpenvpnServerCertificateRenewalPlan($serverCert);
$serverCertificateRenewalNeeded = (bool) $serverCertificateRenewalPlan['renew'];
// An empty or corrupt pki/dh.pem crash-loops OpenVPN, so it must also defeat the fast path.
$dhRepairPlan = pmssOpenvpnDhParametersRepairPlan($easyRsaDir);

// Fast-path using the same binary/config/artifact checks expected by systemTest.
$alreadyConfigured = pmssCommandPath('openvpn') !== ''
    && is_file($serverConf)
    && is_file($serverCert)
    && !$serverCertificateRenewalNeeded
    && !$dhRepairPlan['repair']
    && (!$clientArtifactsEnabled || (is_file($clientOvpn) && is_file($clientCrt) && is_file($bundleTgz)));
if ($alreadyConfigured) {
    pmssLogStatus('SKIP', 'OpenVPN already configured; skipping provisioning', 0);
    return;
}
if ($dhRepairPlan['repair']) {
    logmsg('[INFO] OpenVPN DH parameters '.$dhRepairPlan['reason'].'; regeneration required');
}
if ($serverCertificateRenewalNeeded) {
    logmsg('[INFO] OpenVPN server certificate '.$serverCertificateRenewalPlan['reason'].'; renewal required');
} elseif (in_array($serverCertificateRenewalPlan['reason'], ['invalid', 'unreadable', 'unsupported'], true)) {
    logmsg('[WARN] OpenVPN server certificate expiry unavailable: '.$serverCertificateRenewalPlan['reason']);
}

// 1) Package presence (informational)
// OpenVPN/EasyRSA packages are expected to be installed during the package phase.
if (!is_file('/usr/sbin/openvpn') || (!is_dir($easyRsaShare) && !is_dir($easyRsaDir))) {
    logmsg('[INFO] OpenVPN/EasyRSA packages not detected; provisioning may be incomplete');
}

// 2) Ensure directories
if (runStep('Ensuring OpenVPN directory', 'install -d -m 0755 '.escapeshellarg($openvpnDir)) !== 0
    || (!pmssEnvFlagEnabled('PMSS_DRY_RUN') && !is_dir($openvpnDir))) {
    logmsg('[WARN] Unable to ensure OpenVPN directory; skipping provisioning');
    return;
}

// 3) Seed EasyRSA
if (!is_dir($easyRsaDir) || !file_exists($easyRsaDir.'/easyrsa')) {
    if (is_dir($easyRsaShare)) {
        runStep('Seeding EasyRSA from system share', sprintf('cp -r %s %s', escapeshellarg($easyRsaShare), escapeshellarg($openvpnDir)));
    } else {
        logmsg('[WARN] EasyRSA package not installed (expected from the dpkg baseline); skipping OpenVPN provisioning');
        return;
    }
}

// 4) EasyRSA vars (non-interactive)
if (!file_exists($easyRsaDir.'/vars')) {
    $vars = <<<EOF
set_var EASYRSA_REQ_COUNTRY "FI"
set_var EASYRSA_REQ_PROVINCE "Uusimaa"
set_var EASYRSA_REQ_CITY "Helsinki"
set_var EASYRSA_REQ_ORG "Pulsed Media"
set_var EASYRSA_REQ_EMAIL "sales@pulsedmedia.com"
set_var EASYRSA_BATCH "1"
EOF;
    $varsPath = $easyRsaDir.'/vars';
    if (!is_dir($easyRsaDir)) {
        runStep('Creating EasyRSA directory (vars)', 'install -d -m 0755 '.escapeshellarg($easyRsaDir));
    }
    if (@file_put_contents($varsPath, $vars) === false) {
        logmsg('[WARN] Failed to write EasyRSA vars at '.$varsPath);
    }
}

// 5) Initialize PKI if missing
if (file_exists($easyRsaDir.'/easyrsa') && !file_exists($easyRsaDir.'/pki/ca.crt')) {
    $cmd = 'bash -lc '.escapeshellarg('cd '.escapeshellarg($easyRsaDir).'; '
        .'./easyrsa init-pki; '
        .'./easyrsa build-ca nopass; '
        .'./easyrsa build-server-full server nopass; '
        .'./easyrsa gen-dh');
    runStep('Initializing EasyRSA PKI and server keys', $cmd);
}

// 5b) Renew the server leaf before OpenVPN restarts when the CA is still present.
if ($serverCertificateRenewalNeeded && file_exists($easyRsaDir.'/easyrsa') && file_exists($easyRsaDir.'/pki/ca.crt')) {
    $backupCommand = pmssOpenvpnPkiBackupCommand($easyRsaDir);
    $renewCommand = pmssOpenvpnServerCertificateRenewCommand($easyRsaDir);
    if ($backupCommand === '' || $renewCommand === '') {
        logmsg('[WARN] OpenVPN server certificate renewal skipped because command construction failed');
    } elseif (runStep('Backing up OpenVPN PKI before server certificate renewal', $backupCommand) === 0) {
        $renewRc = runStep('Renewing OpenVPN server certificate', $renewCommand);
        if ($renewRc === 0 && !pmssEnvFlagEnabled('PMSS_DRY_RUN')) {
            $postRenewalPlan = pmssOpenvpnServerCertificateRenewalPlan($serverCert);
            if ((bool) $postRenewalPlan['renew']) {
                logmsg('[WARN] OpenVPN server certificate still requires renewal after EasyRSA run');
            } elseif (is_int($postRenewalPlan['not_after'])) {
                logmsg('[OK] OpenVPN server certificate renewed until '.gmdate('Y-m-d H:i:s\Z', $postRenewalPlan['not_after']));
            }
        }
    } else {
        logmsg('[WARN] OpenVPN server certificate renewal skipped because PKI backup failed');
    }
}

// 5c) Replace unusable DH parameters under the existing CA; step 5 just built them for a new PKI.
$dhRepairPlan = pmssOpenvpnDhParametersRepairPlan($easyRsaDir);
if ($dhRepairPlan['repair']) {
    $dhRepairCommand = pmssOpenvpnDhParametersRepairCommand($easyRsaDir);
    if ($dhRepairCommand === '') {
        logmsg('[WARN] OpenVPN DH parameter repair skipped because command construction failed');
    } else {
        runStep('Regenerating OpenVPN DH parameters ('.$dhRepairPlan['reason'].') after PKI backup', $dhRepairCommand);
    }
}

// 6) Server configuration from template
if (file_exists($tplServer) && (!file_exists($serverConf) || md5_file($serverConf) !== md5_file($tplServer))) {
    runStep('Installing OpenVPN server configuration', sprintf('cp -p %s %s', escapeshellarg($tplServer), escapeshellarg($serverConf)));
}

// 7) Restart OpenVPN service
if (pmssSystemdRuntimeAvailable()) {
    runStep('Restarting OpenVPN service', 'bash -lc "systemctl restart openvpn@openvpn || systemctl restart openvpn || true"');
} elseif (file_exists('/etc/init.d/openvpn')) {
    runStep('Restarting OpenVPN service (sysvinit)', '/etc/init.d/openvpn restart');
}

// 8) Client artifacts (.ovpn + CA)
if ($clientArtifactsEnabled && file_exists($tplClient) && !file_exists($clientOvpn) && ($content = file_get_contents($tplClient)) !== false) {
    $rendered = str_replace([
        '##SERVER_HOSTNAME##',
        '##CONFIG_FILENAME##',
    ], [
        $fqdn,
        'openvpn-'.$slug,
    ], $content);
    if (@file_put_contents($clientOvpn, $rendered) === false) {
        logmsg('[WARN] Failed to write OpenVPN client profile at '.$clientOvpn);
    } else {
        if (!@chmod($clientOvpn, 0644)) {
            logmsg('[WARN] Failed to chmod OpenVPN client profile at '.$clientOvpn);
        }
        logmsg('OpenVPN client profile written to '.$clientOvpn);
    }
}

if ($clientArtifactsEnabled && !file_exists($clientCrt) && file_exists($easyRsaDir.'/pki/ca.crt')) {
    runStep('Exporting CA certificate for clients', sprintf('cp -p %s %s', escapeshellarg($easyRsaDir.'/pki/ca.crt'), escapeshellarg($clientCrt)));
}

// 9) Bundle client artifacts for download (historic behavior)
// Historically we have published the OpenVPN client bundle to /etc/skel/www so
// users can download the config package via the web root. AGENTS.md mandates a
// lockdown for /etc/skel/www unless explicitly instructed — and this path is
// explicitly approved here for OpenVPN client bundle publication.
if ($clientArtifactsEnabled && file_exists($clientOvpn) && file_exists($clientCrt) && is_dir('/etc/skel/www')) {
    $cmd = 'bash -lc '.escapeshellarg('cd /home; tar -czf '.escapeshellarg($bundleTgz).' '
        .escapeshellarg(basename($clientOvpn)).' '.escapeshellarg(basename($clientCrt)));
    runStep('Bundling OpenVPN client package for web download', $cmd);
}

logmsg('OpenVPN configuration task complete');
