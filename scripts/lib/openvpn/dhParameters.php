<?php
/**
 * OpenVPN Diffie-Hellman parameter helpers.
 *
 * EasyRSA writes pki/dh.pem once, while it builds a new PKI. A file that came out
 * empty or corrupt (an interrupted generation) was never looked at again, and
 * openvpn@openvpn then crash-looped on "Cannot load DH parameters". These helpers
 * judge the file on every run and build the repair; the provisioning utility owns
 * the orchestration.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__).'/runtime.php';
require_once __DIR__.'/certificates.php';

const PMSS_OPENVPN_DH_PARSE_TIMEOUT_SECONDS = 30;

/**
 * Classify a DH parameter file as valid, missing, empty, invalid or unknown.
 *
 * Valid means openssl decodes it, which is what OpenVPN needs at startup. Unknown
 * means openssl gave no verdict (binary absent, launch failure, timeout), so a
 * caller must never replace the file on it. The command runner is injectable:
 * (string $command, int $timeoutSeconds) returns ['rc' => int, ...].
 */
function pmssOpenvpnDhParametersState(string $path, ?callable $runCommand = null): string
{
    if ($path === '' || strpos($path, "\0") !== false) {
        return 'unknown';
    }
    clearstatcache(true, $path);
    if (!file_exists($path)) {
        return 'missing';
    }
    $size = is_file($path) ? @filesize($path) : false;
    if ($size === false) {
        return 'unknown';
    }
    if ($size === 0) {
        return 'empty';
    }

    // Launch failure reports rc 125, never openssl's own 1, so fork exhaustion cannot read as a corrupt file.
    $runCommand = $runCommand ?? static function (string $command, int $timeoutSeconds): array {
        return pmssCommandCapture($command, $timeoutSeconds, false, 'openssl launch failed', 125);
    };
    $result = $runCommand('openssl dhparam -in '.escapeshellarg($path).' -noout 2>&1', PMSS_OPENVPN_DH_PARSE_TIMEOUT_SECONDS);
    $rc = is_array($result) && isset($result['rc']) ? (int) $result['rc'] : -1;

    // openssl exits 1 when it cannot decode the file; 127 (absent), 124/137 (timeout) and 125 mean it never judged it.
    return $rc === 0 ? 'valid' : ($rc === 1 ? 'invalid' : 'unknown');
}

/**
 * Decide whether pki/dh.pem needs regenerating.
 *
 * Only an existing CA makes it a repair: a new PKI gets its parameters from the
 * initial EasyRSA build. 'reason' is the file state, for logging.
 */
function pmssOpenvpnDhParametersRepairPlan(string $easyRsaDir, ?callable $runCommand = null): array
{
    $state = pmssOpenvpnDhParametersState($easyRsaDir.'/pki/dh.pem', $runCommand);
    $pkiPresent = is_file($easyRsaDir.'/easyrsa') && is_file($easyRsaDir.'/pki/ca.crt');

    return [
        'repair' => $pkiPresent && in_array($state, ['missing', 'empty', 'invalid'], true),
        'reason' => $state,
    ];
}

/**
 * Build the command that replaces pki/dh.pem under the existing CA.
 *
 * The PKI backup runs first and a failed backup stops the chain, as for the
 * server certificate renewal. The unusable file is removed before EasyRSA runs
 * so no EasyRSA version can stop at an overwrite prompt.
 */
function pmssOpenvpnDhParametersRepairCommand(string $easyRsaDir, string $backupRoot = '/var/backups/pmss/config/openvpn'): string
{
    $backup = pmssOpenvpnPkiBackupCommand($easyRsaDir, $backupRoot);
    if ($backup === '') {
        return '';
    }

    $script = 'set -e; cd '.escapeshellarg($easyRsaDir).'; rm -f pki/dh.pem; ./easyrsa --batch gen-dh';

    return $backup.' && bash -lc '.escapeshellarg($script);
}
