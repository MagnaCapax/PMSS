<?php
/** Exercise stopped Deluge certificate retirement and account-side path refusals in temporary trees. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class DelugeDaemonKeysTest extends LibraryFixtureTestCase
{
    /** The threshold is RSA-specific; successful retirement keeps both original files. */
    public function testWeakPairIsPreservedAndCurrentAlgorithmsAreUntouched(): void
    {
        foreach (['weak', 'strong', 'ec'] as $case) {
            $row = $this->scenario($case);
            $weak = $case === 'weak';
            $this->assertSame([$weak, 1, [], $weak ? 1 : 0], array_slice($row, 0, 4), $case);
            $this->assertSame([$weak ? 2 : 0, !$weak, !$weak, true, true, 0600], array_slice($row, 4, 6), $case);
        }
    }

    /** Cheap no-op paths must never create an account child or a repair log. */
    public function testAbsentPairRunningDaemonAndActiveBackoffDoNotSpawnOrLog(): void
    {
        foreach (['absent', 'key-only', 'running', 'backoff'] as $case) {
            $row = $this->scenario($case);
            $this->assertSame([false, 0, [], 0, 0], array_slice($row, 0, 5), $case);
        }
        $this->assertSame([false, 1, [], 0, 0], array_slice($this->scenario('cert-only'), 0, 5));
    }

    /** Refusals retain source bytes and do not overwrite existing backup targets. */
    public function testUnsafeFilesInvalidCertificatesAndBackupCollisionsAreRefused(): void
    {
        $cases = ['ssl-link', 'key-link', 'cert-link', 'key-link-alone', 'cert-link-alone', 'key-dangling', 'cert-dangling',
            'key-fifo', 'cert-fifo', 'key-directory', 'cert-directory', 'key-collision', 'cert-collision', 'invalid', 'oversized'];
        if (posix_geteuid() === 0) $cases = array_merge($cases, ['foreign-key', 'foreign-cert']);
        foreach ($cases as $case) {
            $row = $this->scenario($case);
            $this->assertSame([false, 1, ['WARN'], 0], array_slice($row, 0, 4), $case);
            $this->assertSame([true, true], array_slice($row, 7, 2), $case.' preserves original bytes');
            if (strpos($case, '-collision') !== false) $this->assertSame([1, true, true], array_slice($row, 4, 3), $case);
        }
    }

    /** A slow SSL repair must not suppress the independent daemon start retry. */
    public function testTimeoutRecordsOnlyTheSslBackoffAndPreservesThePair(): void
    {
        $row = $this->scenario('timeout');
        $this->assertSame([false, 1, ['WARN'], 0, 0, true, true, true, true, 0600, true, false], $row);
    }

    /** Run the real stdin payload and Bash descriptor closure, with account launch and clock confined to fixtures. */
    private function scenario(string $case): array
    {
        static $pairs = [];
        $kind = in_array($case, ['strong', 'ec'], true) ? $case : 'weak';
        // Generate disposable real pairs once per algorithm; no production key material is used.
        if (!isset($pairs[$kind])) {
            $options = $kind === 'ec' ? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
                : ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $kind === 'strong' ? 2048 : 1024];
            $key = openssl_pkey_new($options);
            $this->assertTrue($key !== false);
            $csr = openssl_csr_new(['commonName' => 'fixtur01'], $key, ['digest_alg' => 'sha256']);
            $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
            $this->assertTrue(openssl_pkey_export($key, $private));
            $this->assertTrue(openssl_x509_export($cert, $public));
            $pairs[$kind] = [$private, $public];
        }
        $root = $this->pmssMakeTempDir('pmss-deluge-keys-', 0700);
        $script = $this->pmssLibraryFixture('DelugeKeysFixture', 'scripts/lib/user/delugeDaemonKeys.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/watchdogProcess.php'), true).';'.<<<'PHP'
function pmssValidateUsername($user) { return $user === 'fixtur01'; }
function pmssLogStatus($level, $message, $rc) { $GLOBALS['warnings'][] = $level; }
function pmssUserLog($user, $message) { $GLOBALS['logs'][] = $message; }
function pmssAccountPathRun($user, $home, $paths, $command, $input, $timeout, &$timedOut) {
    $GLOBALS['children']++;
    if ($timeout !== 15 || $paths !== [$home] || $user !== 'fixtur01') throw new \RuntimeException('Unexpected scope');
    $timedOut = $GLOBALS['case'] === 'timeout';
    if ($timedOut) return false;
    // Descriptor 12 is genuinely inherited; a successful payload proves the Bash wrapper closed it.
    $input = '<?php namespace DelugeKeyChildFixture; function date($format) { return "20000101000000"; } '
        .'if (file_exists("/proc/self/fd/12")) exit(12); '.substr($input, 5);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'], 12 => ['file', $GLOBALS['root'].'/lock', 'a']], $pipes);
    fwrite($pipes[0], $input); fclose($pipes[0]);
    return proc_close($process) === 0;
}
PHP);
        $script .= '[$root, $case, $private, $public] = '.var_export(array_merge([$root, $case], $pairs[$kind]), true).';'.<<<'PHP'
$home = $root.'/homes/fixtur01';
$ssl = $home.'/.config/deluge/ssl';
mkdir($ssl, 0700, true);
mkdir($root.'/runtime', 0700);
putenv('PMSS_HOME_DIR='.$root.'/homes'); putenv('PMSS_RUNTIME_DIR='.$root.'/runtime'); putenv('PMSS_UPDATE_LOCK_FDS=12');
putenv('PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS');
$key = $ssl.'/daemon.pkey'; $cert = $ssl.'/daemon.cert';
file_put_contents($key, $private); chmod($key, 0600);
file_put_contents($cert, $public); chmod($cert, 0600);
$warnings = $logs = []; $children = 0;
// Every unsafe object and its outside target belongs to this scenario's temporary tree.
if (in_array($case, ['absent', 'cert-only', 'cert-link-alone'], true)) unlink($key);
if (in_array($case, ['absent', 'key-only', 'key-link-alone'], true)) unlink($cert);
if ($case === 'ssl-link') { rename($ssl, $root.'/outside'); symlink($root.'/outside', $ssl); }
foreach (['key' => $key, 'cert' => $cert] as $label => $path) {
    if ($case === $label.'-link' || $case === $label.'-link-alone') {
        rename($path, $root.'/outside-'.$label); symlink($root.'/outside-'.$label, $path);
    }
    if ($case === $label.'-dangling') { unlink($path); symlink($root.'/missing', $path); }
    if ($case === $label.'-fifo' || $case === $label.'-directory') {
        unlink($path);
        if ($case === $label.'-fifo') posix_mkfifo($path, 0600); else mkdir($path, 0700);
    }
    if ($case === $label.'-collision') file_put_contents($path.'.weak-20000101000000', 'prior backup');
    if ($case === 'foreign-'.$label) chown($path, posix_geteuid() + 1);
}
if ($case === 'invalid' || $case === 'oversized') file_put_contents($cert, $case === 'invalid' ? 'invalid' : str_repeat('x', 65537));
if ($case === 'backoff') \pmssUserWatchdogBackoffRecord('fixtur01', 'deluge-ssl');
// Snapshot only regular sources, so refusal fixtures never read a FIFO.
$sourceKey = is_file($key) ? file_get_contents($key) : null;
$sourceCert = is_file($cert) ? file_get_contents($cert) : null;
$changed = \pmssUserWatchdogApplyManagedConfigWhenStopped('fixtur01', $case === 'running', __NAMESPACE__.'\\pmssDelugeApplyDaemonKeys');
// The next pass sees an absent certificate and must neither spawn nor announce again.
if ($case === 'weak' && pmssDelugeApplyDaemonKeys('fixtur01')) throw new \RuntimeException('Repeated retirement');
clearstatcache();
$backups = glob($ssl.'/*.weak-*') ?: [];
$originalKey = $case === 'ssl-link' ? $root.'/outside/daemon.pkey' : ($root.'/outside-key');
$originalCert = $case === 'ssl-link' ? $root.'/outside/daemon.cert' : ($root.'/outside-cert');
$keyPreserved = !is_file($originalKey) || file_get_contents($originalKey) === $private;
$certPreserved = !is_file($originalCert) || file_get_contents($originalCert) === $public;
// Check the backups after retirement, and the original source paths after every refusal.
if ($case === 'weak') {
    $keyPreserved = file_get_contents($key.'.weak-20000101000000') === $private && fileowner($key.'.weak-20000101000000') === posix_geteuid();
    $certPreserved = file_get_contents($cert.'.weak-20000101000000') === $public && (fileperms($cert.'.weak-20000101000000') & 0777) === 0600;
} else {
    $keyPreserved = $keyPreserved && ($sourceKey === null || (is_file($key) && file_get_contents($key) === $sourceKey));
    $certPreserved = $certPreserved && ($sourceCert === null || (is_file($cert) && file_get_contents($cert) === $sourceCert));
}
if (strpos($case, '-collision') !== false) $keyPreserved = $keyPreserved && file_get_contents($backups[0]) === 'prior backup';
$mode = file_exists($key.'.weak-20000101000000') && $case === 'weak' ? fileperms($key.'.weak-20000101000000') & 0777 : 0600;
echo json_encode([$changed, $children, $warnings, count($logs), count($backups), file_exists($key), file_exists($cert),
    $keyPreserved, $certPreserved, $mode, \pmssUserWatchdogBackoffActive('fixtur01', 'deluge-ssl'),
    \pmssUserWatchdogBackoffActive('fixtur01', 'deluged')]);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
