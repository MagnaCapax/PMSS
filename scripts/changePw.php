#!/usr/bin/env php
<?php
/**
 * Update a tenant's system and HTTP credentials.
 *
 * - Accepts an optional password argument; otherwise generates a 9 to 14 character
 *   credential from the shared character set and random_int().
 * - Shares one bcrypt hash between shadow and htpasswd on Debian 11+;
 *   older or unknown releases retain the legacy password update.
 * - Passwords are echoed to the operator; call sites must ensure the terminal
 *   history is handled appropriately.
 *
 * @author    Aleksi Ursin <123067457+MagnaCapax@users.noreply.github.com>
 * @copyright 2010-2025 Magna Capax Finland Oy
 *
 * @license GPL-3.0-only
 */
// addUser (and a recreateUser run over a connection that may drop) hands this script its own
// stdout. When the backend that started it stops reading (it closes an SSH channel after 15 s of silence while addUser works),
// the first echo below fails with EPIPE and PHP CLI aborts with exit 255 before any
// credential is set, so addUser rolls the account back (PMSS#1187). The credential update
// must finish, and report success, whether or not anyone is still reading its output.
ignore_user_abort(true);

$jsonlOutput = false;
$passwordStdin = false;
$arguments = [];
$parseOptions = true;
foreach (array_slice($argv, 1) as $token) {
    if ($parseOptions && $token === '--') {
        $parseOptions = false;
        continue;
    }
    if ($parseOptions && $token === '--jsonl') {
        $jsonlOutput = true;
        continue;
    }
    if ($parseOptions && $token === '--password-stdin') {
        $passwordStdin = true;
        continue;
    }

    $arguments[] = $token;
}

$username = $arguments[0] ?? '';
$password = $arguments[1] ?? '';

$usage = 'Usage: changePw.php [--jsonl] [--password-stdin] USERNAME [PASSWORD]';
if ($username === '') {
    die($usage . "\nAn empty password or stdin line generates a random password; missing stdin input is an error\n");
}

require_once __DIR__.'/lib/userLifecycle.php';
require_once __DIR__.'/lib/homeMount.php';
require_once __DIR__.'/lib/user/qbittorrent.php';
require_once __DIR__.'/lib/torrentClients/identity.php';
require_once __DIR__.'/lib/user/passwordFile.php';
require_once __DIR__.'/lib/user/changePwCredential.php';
require_once __DIR__.'/lib/user/credentialGenerate.php';
require_once __DIR__.'/lib/lighttpd/htpasswd.php';
require_once __DIR__.'/lib/user/userFilesystem.php';

if ($passwordStdin) {
    $password = pmssChangePwPasswordReadLine(STDIN);
    if ($password === null) {
        fwrite(STDERR, "Password input is unavailable\n");
        exit(1);
    }
}

// Guard: PMSS requires /home to be a separately mounted filesystem. Changing
// a user's password when /home is unavailable would fail or write to stale paths.
pmssRequireHomeMounted('changePw.php');

['username' => $username] = userFilesystem::requireCliUserHome($username, 'password', "Invalid username: %s\n", "\t**** USER NOT FOUND ****\n\n", 'Rejected username due to validation failure in changePw.php');

if ($password === '') {
    $password = generatePassword();
}

if (!$jsonlOutput) {
    echo "\t *******  {$username}     new password:   {$password} \n";
}

$useBcrypt = pmssChangePwBcryptSupported();
$passwdOutput = [];
[$passwdReturnCode, $passwordHash] = pmssChangePwShadowUpdate($username, $password, $useBcrypt, $passwdOutput);
if ($passwdReturnCode !== 0) {
    fwrite(STDERR, "passwd failed for {$username}; aborting credential sync\n");
    if ($passwdOutput !== []) {
        fwrite(STDERR, implode("\n", $passwdOutput)."\n");
    }
    if ($jsonlOutput) {
        pmssChangePwEmitJsonl($username, $password, $passwdReturnCode, null, null);
    }
    exit(1);
}

$homeDir = '/home/'.$username;
$htpasswdFile = $homeDir.'/.lighttpd/.htpasswd';
$htpasswdDir = dirname($htpasswdFile);

if (!is_dir($htpasswdDir)) {
    fwrite(STDERR, "lighttpd credential directory missing for {$username}; aborting credential sync\n");
    if ($jsonlOutput) {
        pmssChangePwEmitJsonl($username, $password, $passwdReturnCode, null, null);
    }
    exit(1);
}

$htpasswdOutput = [];
$htpasswdReturnCode = $useBcrypt
    ? (pmssUserHtpasswdHashWrite($htpasswdFile, $username, $passwordHash, $username) ? 0 : 1)
    : pmssUserHtpasswdPasswordUpdate($username, $password, $htpasswdFile, $htpasswdOutput);
if ($htpasswdReturnCode !== 0) {
    fwrite(STDERR, "htpasswd update failed for {$username}; aborting credential sync\n");
    if ($htpasswdOutput !== []) {
        fwrite(STDERR, implode("\n", $htpasswdOutput)."\n");
    }
    if ($jsonlOutput) {
        pmssChangePwEmitJsonl($username, $password, $passwdReturnCode, $htpasswdReturnCode, null);
    }
    exit(1);
}

// Revoke socket cookies as the account, even before its new UI helpers are delivered.
$socketRecord = $homeDir.'/.lighttpd/pikkumies-socket';
// Use the account-file runner: revocation needs no PTY (nor a mounted /dev/pts).
if (!pmssAccountPathRun($username, $homeDir, [$socketRecord],
    'test ! -L '.escapeshellarg($homeDir.'/.lighttpd').' && rm -f -- '
    .escapeshellarg($socketRecord))) {
    fwrite(STDERR, "Socket admission revocation failed for {$username}\n");
}

// A panel password change also invalidates vanilla Hermes browser sessions.
$hermesInstaller = $homeDir.'/bin/install-hermes';
if (is_file($hermesInstaller) && !is_link($hermesInstaller) && is_executable($hermesInstaller)) {
    exec(pmssBuildUserShellCommand($username, escapeshellarg($hermesInstaller).' rotate-session').' >/dev/null 2>&1');
}
$pikkumiesHermes = $homeDir.'/bin/pikkumiesHermesUi.php';
if (is_file($pikkumiesHermes) && !is_link($pikkumiesHermes)) {
    exec(pmssBuildUserShellNoPamCommand($username,
        'HOME='.escapeshellarg($homeDir).' /usr/bin/php '.escapeshellarg($pikkumiesHermes).' stop-simplified').' >/dev/null 2>&1');
    exec(pmssBuildUserShellNoPamCommand($username,
        'HOME='.escapeshellarg($homeDir).' /usr/bin/php '.escapeshellarg($pikkumiesHermes).' rotate-session').' >/dev/null 2>&1');
}

// Sync password to qBittorrent if installed.
// Deluge is intentionally excluded: its auth file stores passwords in plaintext,
// making account password sync a security risk (see GH#211).
$qbittorrentUpdated = pmssUpdateQbittorrentPasswordAsUser($username, $password);

// qBittorrent writes its in-memory config during graceful shutdown. Kill it
// after the hash write so stale settings cannot restore the previous password;
// watchdog cron will restart it.
if ($qbittorrentUpdated) {
    pmssTorrentClientNativeStop($username, 'qbittorrent', 9);
}

if ($qbittorrentUpdated && !$jsonlOutput) {
    echo "\t *******  qBittorrent password updated\n";
}

if ($jsonlOutput) {
    pmssChangePwEmitJsonl($username, $password, $passwdReturnCode, $htpasswdReturnCode, $qbittorrentUpdated);
}

// The account password has changed: an optional client sync must not abort recreate/addUser.
pmssQbittorrentPasswordSyncWarning($qbittorrentUpdated, is_file(pmssQbittorrentConfigPath($username)));

// Say success explicitly. After a failed write to a stdout nobody reads, PHP CLI keeps exit status 255
// even with ignore_user_abort, unless the script exits with its own code (PMSS#1187).
exit(0);

function generatePassword(): string
{
    return pmssAccountPasswordGenerate();
}

/**
 * Emit one machine-readable credential sync result.
 */
function pmssChangePwEmitJsonl(string $username, string $password, ?int $passwdReturnCode, ?int $htpasswdReturnCode, ?bool $qbittorrentUpdated): void
{
    $payload = [
        'username'            => $username,
        'new_credential'      => $password,
        'passwd_rc'           => $passwdReturnCode,
        'htpasswd_rc'         => $htpasswdReturnCode,
        'qbittorrent_updated' => $qbittorrentUpdated,
        'ts'                  => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    pmssJsonEmitPayload($payload, 'Failed to encode changePw JSONL payload.', JSON_UNESCAPED_SLASHES);
}
