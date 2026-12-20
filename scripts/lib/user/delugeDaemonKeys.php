<?php
/** Retire weak Deluge daemon pairs as the account, preserving both files in place. @license GPL-3.0-only */

require_once __DIR__.'/../lighttpd/accountPath.php';
require_once __DIR__.'/integerSetting.php';
require_once __DIR__.'/watchdogTimeout.php';

/** Apply only to a stopped daemon; account output is never a root-side data channel. */
function pmssDelugeApplyDaemonKeys(string $username): bool
{
    if (!pmssValidateUsername($username) || pmssUserWatchdogBackoffActive($username, 'deluge-ssl')) return false;
    $home = rtrim(pmssUserHomeFilePath($username, ''), '/');
    $sslDir = $home.'/.config/deluge/ssl';
    $cert = $sslDir.'/daemon.cert';
    clearstatcache();
    $existed = @lstat($cert) !== false;
    // Avoid spawning on new accounts, but send substituted entries to the refusal checks.
    if (!$existed && !is_link($sslDir) && !is_link($sslDir.'/daemon.pkey')) return false;

    $code = <<<'PHP'
<?php
$sslDir = $argv[1];
$key = $sslDir.'/daemon.pkey';
$cert = $sslDir.'/daemon.cert';
$directory = @lstat($sslDir);
$keyStat = @lstat($key);
$certStat = @lstat($cert);
// Refusals precede missing-pair handling, including a dangling link or a FIFO.
if (is_array($directory) && ($directory['mode'] & 0170000) !== 0040000) exit(1);
foreach ([$keyStat, $certStat] as $entry) {
    if (is_array($entry) && (($entry['mode'] & 0170000) !== 0100000
        || $entry['uid'] !== posix_geteuid())) exit(1);
}
if ($keyStat === false || $certStat === false) exit(0);
if ($certStat['size'] < 1 || $certStat['size'] > 65536) exit(1);
// Nonblocking open and inode verification avoid blocking on a substituted FIFO.
$stream = @fopen($cert, 'rbn');
if ($stream === false) exit(1);
$opened = @fstat($stream);
if (!is_array($opened) || $opened['dev'] !== $certStat['dev'] || $opened['ino'] !== $certStat['ino']) {
    fclose($stream);
    exit(1);
}
$pem = stream_get_contents($stream, 65536);
fclose($stream);
$public = is_string($pem) ? @openssl_pkey_get_public($pem) : false;
$details = $public === false ? false : @openssl_pkey_get_details($public);
if (!is_array($details) || !isset($details['type'], $details['bits'])) exit(1);
if ($details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] >= 2048) exit(0);
$suffix = '.weak-'.date('YmdHis');
// Check both destinations before the first move; never overwrite a prior backup.
if (@lstat($key.$suffix) !== false || @lstat($cert.$suffix) !== false) exit(1);
if (!@rename($key, $key.$suffix)) exit(1);
exit(@rename($cert, $cert.$suffix) ? 0 : 1);
PHP;
    $command = 'exec /bin/bash -c '.escapeshellarg(pmssLockChildClosePrefix().'exec php -- '.escapeshellarg($sslDir));
    $ok = pmssAccountPathRun($username, $home, [$home], $command,
        $code, pmssUserWatchdogTimeoutSeconds(15), $timedOut);
    if ($timedOut) pmssUserWatchdogBackoffRecord($username, 'deluge-ssl');
    if (!$ok) {
        pmssLogStatus('WARN', 'Deluge daemon key repair refused or failed for '.$username, 1);
        return false;
    }
    clearstatcache(true, $cert);
    if (!$existed || @lstat($cert) !== false) return false;
    pmssUserLog($username, 'deluge weak daemon key pair retired; regeneration requested');
    return true;
}
