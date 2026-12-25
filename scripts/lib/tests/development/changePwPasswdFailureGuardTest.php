<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../user/passwordFile.php';
require_once __DIR__.'/../../user/changePwCredential.php';
require_once __DIR__.'/../../user/credentialGenerate.php';
require_once __DIR__.'/../../lighttpd/htpasswd.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/panelSessionAuth.php';

class changePwPasswdFailureGuardTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-change-pw-']; }

    public function testChangePwNeverPutsThePasswordOnACommandLineAndReportsJsonl(): void
    {
        foreach ([true, false] as $bcrypt) {
            $result = $this->observeChangePw(['args' => ['--jsonl', 'fixtur01', 'secret-pw-1'], 'bcrypt' => $bcrypt]);
            $this->assertSame(0, $result['exit'], json_encode($result));
            $this->assertSame([], array_filter($result['events'], static function (array $event): bool { return $event[0] === 'shell'; }), 'no shell command at all');
            $this->assertSame(['passwd secret-pw-1', $bcrypt ? 'htpasswd-hash' : 'htpasswd-update secret-pw-1', 'qbittorrent secret-pw-1'],
                array_slice($this->changePwSteps($result), 0, 3));
            $payload = $result['jsonl'];
            $this->assertSame(['username', 'new_credential', 'passwd_rc', 'htpasswd_rc', 'qbittorrent_updated', 'ts'], array_keys($payload));
            $this->assertSame(['fixtur01', 'secret-pw-1', 0, 0, true], array_values(array_diff_key($payload, ['ts' => 0])));
            $this->assertSame('', $result['stdout'], 'JSONL mode prints no human text');
        }
        $stdin = $this->observeChangePw(['args' => ['--password-stdin', 'fixtur01'], 'stdin' => 'from-stdin']);
        $this->assertSame('passwd from-stdin', $this->changePwSteps($stdin)[0]);
        $generated = $this->observeChangePw(['args' => ['fixtur01', '']]);
        $this->assertSame('passwd generated-pw', $this->changePwSteps($generated)[0]);
        $this->assertTrue(strpos($generated['stdout'], 'new password:   generated-pw') !== false, $generated['stdout']);
    }

    public function testGeneratedAccountCredentialsUseSharedCharacterSet(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/user/credentialGenerate.php');
        foreach (['legacyPasswordSeed', 'rand(', 'mt_rand('] as $legacyCall) {
            $this->assertTrue(strpos($source, $legacyCall) === false);
        }
        $lengths = [];
        for ($i = 0; $i < 1000; $i++) {
            $password = \pmssAccountPasswordGenerate();
            $length = strlen($password);
            $lengths[$length] = true;
            $this->assertTrue($length >= 9 && $length <= 14);
            $this->assertMatches('/^[A-Za-z0-9][A-Za-z0-9_-]{7,12}[A-Za-z0-9]$/', $password);
            foreach (['!', '@', '#', '$', '%', '&', ':'] as $forbidden) {
                $this->assertTrue(strpos($password, $forbidden) === false);
            }
        }
        // 1000 draws over 6 lengths: every length appears (a miss has probability below 1e-75).
        $this->assertSame(6, count($lengths));
        $this->assertSame(12, strlen(\pmssAccountPasswordGenerate(12)));
    }

    public function testPasswdFailureExitsBeforeHttpCredentialSync(): void
    {
        foreach ([true, false] as $bcrypt) {
            $result = $this->observeChangePw(['args' => ['--jsonl', 'fixtur01', 'secret-pw-1'], 'bcrypt' => $bcrypt, 'passwdRc' => 1]);
            $this->assertSame(1, $result['exit']);
            $this->assertSame(['passwd secret-pw-1'], $this->changePwSteps($result), 'no HTTP or client credential is changed after a failed passwd');
            $this->assertSame(1, $result['jsonl']['passwd_rc']);
            $this->assertSame(null, $result['jsonl']['htpasswd_rc']);
            $this->assertTrue(in_array('passwd failed for fixtur01; aborting credential sync', $result['stderr'], true), implode(' | ', $result['stderr']));
        }
    }

    public function testHtpasswdFailureExitsBeforeQbittorrentSync(): void
    {
        foreach ([[true, 'hashWriteOk'], [false, 'htpasswdRc']] as [$bcrypt, $failing]) {
            $result = $this->observeChangePw(['args' => ['--jsonl', 'fixtur01', 'secret-pw-1'], 'bcrypt' => $bcrypt, $failing => $failing === 'hashWriteOk' ? false : 1]);
            $this->assertSame(1, $result['exit']);
            $this->assertSame(['passwd secret-pw-1', $bcrypt ? 'htpasswd-hash' : 'htpasswd-update secret-pw-1'], $this->changePwSteps($result), 'the client password is not synced after a failed htpasswd');
            $this->assertSame(0, $result['jsonl']['passwd_rc']);
            $this->assertSame(1, $result['jsonl']['htpasswd_rc']);
            $this->assertTrue(in_array('htpasswd update failed for fixtur01; aborting credential sync', $result['stderr'], true), implode(' | ', $result['stderr']));
        }
    }

    public function testBcryptShadowAndHtpasswdUseOneHashAcrossUnsuspendSync(): void
    {
        $versionPath = $this->tempDir.'/debian_version';
        file_put_contents($versionPath, "12.15\n");
        $this->assertTrue(\pmssChangePwBcryptSupported($versionPath));
        file_put_contents($versionPath, "11.11\n");
        $this->assertTrue(\pmssChangePwBcryptSupported($versionPath));

        $username = $this->pmssCurrentOwner();
        $password = 'test-secret-with-special-$-chars';
        $inputPath = $this->tempDir.'/chpasswd-input';
        $argsPath = $this->tempDir.'/chpasswd-args';
        $binDir = $this->tempDir.'/bin';
        mkdir($binDir, 0700);
        $this->pmssWriteExecutableFile($binDir.'/chpasswd', "#!/bin/sh\nprintf '%s' \"\$*\" > \"\$PMSS_TEST_ARGS\"\ncat > \"\$PMSS_TEST_INPUT\"\n", 0755, 0700);
        $output = [];
        $this->pmssWithPathPrefixedEnv($binDir, ['PMSS_TEST_INPUT' => $inputPath, 'PMSS_TEST_ARGS' => $argsPath], function () use ($username, $password, &$output, &$status, &$hash): void {
            [$status, $hash] = \pmssChangePwShadowUpdate($username, $password, true, $output);
        });
        $this->assertEquals(0, $status);
        $this->assertTrue(strpos($hash, '$2y$') === 0);
        $this->assertTrue(password_verify($password, $hash));
        $this->assertSame('-e', (string) file_get_contents($argsPath));
        $this->assertFalse(strpos((string) file_get_contents($argsPath), $password) !== false);
        $this->assertFalse(strpos((string) file_get_contents($argsPath), $hash) !== false);
        $this->assertSame($username.':'.$hash."\n", (string) file_get_contents($inputPath));

        $homeRoot = $this->pmssTrackHomeRoot($this->tempDir.'/home');
        $htpasswdPath = $homeRoot.'/'.$username.'/.lighttpd/.htpasswd';
        mkdir(dirname($htpasswdPath), 0755, true);
        $this->assertTrue(\pmssUserHtpasswdHashWrite($htpasswdPath, $username, $hash, $username));
        $beforeSync = (string) file_get_contents($htpasswdPath);
        $this->assertSame($username.':'.$hash."\n", $beforeSync);
        $shadowPath = $this->tempDir.'/shadow';
        file_put_contents($shadowPath, $username.':'.$hash.':20000:0:99999:7:::'."\n");
        $this->assertTrue(\pmssUserHtpasswdSyncFromShadow($username, $shadowPath));
        $this->assertSame($beforeSync, (string) file_get_contents($htpasswdPath));
    }

    public function testDebianTenAndUnknownVersionsKeepPasswdPath(): void
    {
        $versionPath = $this->tempDir.'/debian_version';
        foreach (["10.13\n", "bookworm/sid\n", "", "12.invalid\n"] as $version) {
            file_put_contents($versionPath, $version);
            $this->assertFalse(\pmssChangePwBcryptSupported($versionPath));
        }
        $this->assertFalse(\pmssChangePwBcryptSupported($this->tempDir.'/missing-version'));

        $inputPath = $this->tempDir.'/passwd-input';
        $argsPath = $this->tempDir.'/passwd-args';
        $binDir = $this->tempDir.'/bin';
        mkdir($binDir, 0700);
        $this->pmssWriteExecutableFile($binDir.'/passwd', "#!/bin/sh\nprintf '%s' \"\$*\" > \"\$PMSS_TEST_ARGS\"\ncat > \"\$PMSS_TEST_INPUT\"\n", 0755, 0700);
        $output = [];
        $this->pmssWithPathPrefixedEnv($binDir, ['PMSS_TEST_INPUT' => $inputPath, 'PMSS_TEST_ARGS' => $argsPath], function () use (&$output, &$status, &$hash): void {
            [$status, $hash] = \pmssChangePwShadowUpdate('alice', 'legacy-secret', false, $output);
        });
        $this->assertSame(0, $status);
        $this->assertSame('', $hash);
        $this->assertSame('alice', (string) file_get_contents($argsPath));
        $this->assertSame("legacy-secret\nlegacy-secret\n", (string) file_get_contents($inputPath));
    }

    public function testHtpasswdUpdateRunsAsAccountAndProducesValidLine(): void
    {
        $username = $this->pmssCurrentOwner();
        $path = $this->tempDir.'/.lighttpd/.htpasswd';
        mkdir(dirname($path), 0700);
        $binDir = $this->tempDir.'/bin';
        mkdir($binDir, 0700);
        $stub = <<<'SH'
#!/bin/sh
if [ "$1" = -c ]; then shift; fi
if [ "$1" = -i ]; then shift; else exit 2; fi
if [ "$1" = -B ]; then shift; else exit 2; fi
printf '%s' "$*" > "$PMSS_TEST_ARGS"
IFS= read -r password
printf '%s' "$password" > "$PMSS_TEST_INPUT"
printf '%s' "$password" | php -r '$hash = password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT); $rows = is_file($argv[1]) ? file($argv[1]) : []; $rows = array_filter($rows, function ($row) use ($argv) { return strpos($row, $argv[2].":") !== 0; }); $rows[] = $argv[2].":".$hash."\n"; file_put_contents($argv[1], implode("", $rows));' "$@"
SH;
        $this->pmssWriteExecutableFile($binDir.'/htpasswd', $stub."\n", 0755, 0700);
        $output = [];
        $this->pmssWithPathPrefixedEnv($binDir, ['PMSS_TEST_ARGS' => $this->tempDir.'/htpasswd-args', 'PMSS_TEST_INPUT' => $this->tempDir.'/htpasswd-input'], function () use ($username, $path, &$output, &$legacyEntry): void {
            $this->assertEquals(0, \pmssUserHtpasswdPasswordUpdate($username, 'test-pass-1', $path, $output));
            $this->assertSame('test-pass-1', (string) file_get_contents($this->tempDir.'/htpasswd-input'));
            $this->assertFalse(strpos((string) file_get_contents($this->tempDir.'/htpasswd-args'), 'test-pass-1') !== false);
            $this->assertEquals(0600, fileperms($path) & 0777);
            $line = trim((string) file_get_contents($path));
            $this->assertTrue(strpos($line, $username.':') === 0);
            $hash = substr($line, strlen($username) + 1);
            $this->assertTrue(strpos($hash, '$2y$') === 0);
            $this->assertTrue(\pmssPanelSessionPasswordMatchesHash('test-pass-1', $hash));
            $this->assertFalse(\pmssPanelSessionPasswordMatchesHash('wrong', $hash));
            $legacyEntry = 'legacy:$apr1$old$unchanged';
            file_put_contents($path, $line."\n".$legacyEntry."\n");
            $this->assertEquals(0, \pmssUserHtpasswdPasswordUpdate($username, 'test-pass-2', $path, $output));
        });
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $this->assertEquals(2, count($lines));
        $this->assertSame($legacyEntry, $lines[0]);
        $this->assertTrue(strpos($lines[1], $username.':$2y$') === 0);
    }

    public function testHtpasswdUpdateRejectsLinkedFile(): void
    {
        $username = $this->pmssCurrentOwner();
        $dir = $this->tempDir.'/.lighttpd';
        mkdir($dir, 0700);
        [$target, $path] = $this->pmssCreateSymlinkedFileOrSkip($this->tempDir.'/target', $dir.'/.htpasswd', "unchanged\n");
        $output = [];
        $this->assertTrue(\pmssUserHtpasswdPasswordUpdate($username, 'test-pass', $path, $output) !== 0);
        $this->assertEquals("unchanged\n", file_get_contents($target));
    }

    public function testHtpasswdUpdateRejectsLinkedDirectory(): void
    {
        $username = $this->pmssCurrentOwner();
        [$targetDir, $linkedDir] = $this->pmssCreateSymlinkedDirectoryOrSkip($this->tempDir.'/target-dir', $this->tempDir.'/.lighttpd');
        $target = $targetDir.'/.htpasswd';
        file_put_contents($target, "unchanged\n");
        $output = [];
        $this->assertTrue(\pmssUserHtpasswdPasswordUpdate($username, 'test-pass', $linkedDir.'/.htpasswd', $output) !== 0);
        $this->assertEquals("unchanged\n", file_get_contents($target));
    }

    public function testQbittorrentHashWritePrecedesNonGracefulRestart(): void
    {
        $steps = $this->changePwSteps($this->observeChangePw(['args' => ['fixtur01', 'secret-pw-1']]));
        $this->assertSame(['passwd secret-pw-1', 'htpasswd-hash', 'qbittorrent secret-pw-1', 'qbittorrent-stop 9'], $steps, 'killed once, after the hash write, never asked to shut down gracefully');
        $unchanged = $this->changePwSteps($this->observeChangePw(['args' => ['fixtur01', 'secret-pw-1'], 'qb' => false]));
        $this->assertSame('qbittorrent secret-pw-1', end($unchanged), 'a client that was not updated is left running');
    }

    /** Run scripts/changePw.php for fixtur01 with every credential helper recorded instead of run. */
    private function observeChangePw(array $case): array
    {
        $source = $this->pmssReadRepoFile('scripts/changePw.php');
        $source = substr($source, strpos($source, '<?php') + 5);
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', preg_replace('/^\h*require_once [^\n]+;\n/m', '', $source));
        $script = 'namespace ChangePwFixture;require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';$GLOBALS["case"] = '.var_export($case, true).';'.<<<'PHP'
class userFilesystem { public static function requireCliUserHome($username, ...$rest) { return ['username' => $username]; } }
function record(...$event) { $GLOBALS['result']['events'][] = $event; }
function fixtureExit($code) { $GLOBALS['result']['exit'] = $code; exit($code); }
function fwrite($handle, $text) { if ($handle === STDERR) { $GLOBALS['result']['stderr'][] = trim($text); return strlen($text); } return \fwrite($handle, $text); }
function shell_exec($command) { record('shell', $command); }
function exec($command) { record('shell', $command); }
function passthru($command) { record('shell', $command); }
function system($command) { record('shell', $command); }
function is_dir($path) { return true; }
function is_file($path) { return false; }
function pmssRequireHomeMounted($name) {}
function pmssAccountPathRun($user, $home, $paths, $command) { return true; }
function pmssChangePwPasswordReadLine($stream) { return $GLOBALS['case']['stdin'] ?? null; }
function pmssAccountPasswordGenerate() { return 'generated-pw'; }
function pmssChangePwBcryptSupported() { return $GLOBALS['case']['bcrypt'] ?? true; }
function pmssChangePwShadowUpdate($user, $password, $bcrypt, &$output) {
    record('passwd', $password);
    $rc = $GLOBALS['case']['passwdRc'] ?? 0;
    $output = $rc === 0 ? [] : ['passwd: refused'];
    return [$rc, 'hash'];
}
function pmssUserHtpasswdHashWrite($file, $user, $hash, $owner) { record('htpasswd-hash'); return $GLOBALS['case']['hashWriteOk'] ?? true; }
function pmssUserHtpasswdPasswordUpdate($user, $password, $file, &$output) { record('htpasswd-update', $password); return $GLOBALS['case']['htpasswdRc'] ?? 0; }
function pmssUpdateQbittorrentPasswordAsUser($user, $password) { record('qbittorrent', $password); return $GLOBALS['case']['qb'] ?? true; }
function pmssTorrentClientNativeStop($user, $client, $signal) { record('qbittorrent-stop', $signal); }
function pmssQbittorrentConfigPath($user) { return '/nonexistent/qbittorrent.conf'; }
function pmssQbittorrentPasswordSyncWarning($updated, $configured) {}
function pmssJsonEmitPayload($payload, $message, $flags = 0) { $GLOBALS['result']['jsonl'] = $payload; return 0; }
$GLOBALS['result'] = ['exit' => null, 'events' => [], 'stderr' => [], 'stdout' => '', 'jsonl' => null];
\pmssTestingStdoutShutdownCapture(static function ($output) { $GLOBALS['result']['stdout'] = $output; return json_encode($GLOBALS['result']); });
$argv = array_merge(['changePw.php'], $GLOBALS['case']['args']);
PHP;
        $script .= 'eval('.var_export('namespace ChangePwFixture;'.$source, true).');';
        $run = $this->pmssExecInlinePhp($script);
        $result = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($result) && $result['events'] !== [], 'changePw fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1200)));
        return $result;
    }

    /** The recorded credential steps, each with the password it was handed. */
    private function changePwSteps(array $result): array
    {
        return array_map(static function (array $event): string { return implode(' ', array_map('strval', $event)); }, $result['events']);
    }
}
