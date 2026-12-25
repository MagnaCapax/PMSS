<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/RecordedScriptTrait.php';
require_once dirname(__DIR__, 2).'/user/credentialProcess.php';
require_once dirname(__DIR__, 2).'/user/changePwCredential.php';
require_once dirname(__DIR__, 2).'/user/credentialGenerate.php';
require_once dirname(__DIR__, 2).'/user/passwordFile.php';
require_once dirname(__DIR__, 2).'/user/add/cli.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssAccountAgent.php';

class CredentialProcessTransportTest extends TestCase
{
    use RecordedScriptTrait;

    private function assertStdinTransport(array $arguments, ?float $timeout = null): void
    {
        $dir = $this->pmssMakeTempDir('pmss-credential-process-');
        $script = $dir.'/record.php';
        file_put_contents($script, '<?php file_put_contents(getenv("PMSS_TEST_ARGS"), json_encode(array_slice($argv, 1))); file_put_contents(getenv("PMSS_TEST_INPUT"), stream_get_contents(STDIN));');
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script);
        foreach ($arguments as $argument) { $command .= ' '.escapeshellarg($argument); }
        $secret = 'sample-credential-42';
        $output = [];
        $this->pmssWithEnv([
            'PMSS_TEST_ARGS' => $dir.'/args', 'PMSS_TEST_INPUT' => $dir.'/input',
        ], function () use ($command, $secret, $timeout, &$output): void {
            $this->assertSame(0, \pmssCredentialProcessRun($command, $secret, $output, false, $timeout));
        });
        $this->assertSame($arguments, json_decode((string) file_get_contents($dir.'/args'), true));
        $this->assertSame($secret."\n", file_get_contents($dir.'/input'));
        $this->assertFalse(strpos($command, $secret) !== false);
    }

    /** Run the account rebuild script with every project function recorded; returns [password command, its stdin input]. */
    private function recreateHandoff(array $arguments): array
    {
        $stubs = <<<'STUBS'
function is_dir($path) { return true; }
function is_link($path) { return false; }
function file_exists($path) { return false; }
function realpath($path) { return $path; }
function stat($path) { return ['uid' => 4242, 'gid' => 4242]; }
function pmssNormalizeUsername($name) { return strtolower($name); }
function pmssUserAccountLookup($name) { return ['uid' => 4242, 'gid' => 4242]; }
function pmssLockFileAcquire(...$a) { return true; }
function pmssRecreateRestoreHome(...$a) { return []; }
function pmssRecreateBonusMarkersRender(...$a) { return []; }
function pmssPikkumiesPreinstallStateClear($name) { return true; }
function pmssRecreateCredentialPathIsSafe($path) { return true; }
function pmssUpdateUserEnvironment(...$a) { return true; }
function pmssPortManagerReservationPath() { return ''; }
function pmssCredentialProcessRun($command, $input = null, ...$rest) { $GLOBALS['handoff'] = [$command, $input]; return 0; }
STUBS;
        $handoff = $this->pmssRunScriptRecorded('scripts/recreateUser.php',
            '$GLOBALS["handoff"] = null; $argv = '.var_export($arguments, true).'; $argc = count($argv);',
            $stubs, [], ['pmssRequireRelativeFiles'], '$GLOBALS["handoff"]');
        $this->assertTrue(is_array($handoff), 'the rebuild reached the password step');
        return $handoff;
    }

    /** The rebuilt account's password goes to the password script on its stdin, never into the command text. */
    public function testRecreateHandoffUsesStdin(): void
    {
        $script = escapeshellarg($this->pmssRepoPath('scripts/changePw.php'));
        $this->assertSame(["php $script --password-stdin 'fixtur01'", 'dummy-secret'], $this->recreateHandoff(['recreateUser.php', 'fixtur01', '512', '10', 'dummy-secret']));
        $this->assertSame(["php $script 'fixtur01'", null], $this->recreateHandoff(['recreateUser.php', 'fixtur01', '512', '10']), 'without a password nothing is handed over');
        $this->assertStdinTransport(['--password-stdin', 'fixtur01']);
    }

    /** The account-creation step hands the password to changePw as stdin input and puts it in no command text. */
    public function testAddUserHandoffUsesStdin(): void
    {
        $secret = 'sample-credential-42';
        $user = $this->pmssFixtureUserForCurrentUid('fixtur01');
        $home = $this->pmssMakeTempDir('pmss-add-handoff-');
        // The step runner records its calls instead of running them; everything else is the real step.
        $script = 'function pmssEnsureUserHomeDir() { return true; } '
            .'function runProvisionStep($d, $c, $l = null, $s = null) { $GLOBALS["calls"][$d] = [$c, $l, $s]; return 0; } '
            .'function pmssAddUserRunRequiredProvisionStep($d, $c, $f, $code, $l = null, $s = null) { runProvisionStep($d, $c, $l, $s); } '
            .'function pmssAddUserFatalExit($status, $detail, $message) { throw new RuntimeException($message); } '
            .'function logProvisionMessage($message) {} '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/user/add/systemUserCreate.php'), true).'; '
            .'$GLOBALS["calls"] = []; '
            .'pmssAddUserSystemUserCreate(["name" => getenv("FIXTURE_USER"), "password" => getenv("FIXTURE_SECRET")], getenv("FIXTURE_HOME")); '
            .'echo json_encode($GLOBALS["calls"]);';
        $calls = $this->pmssRunInlinePhpJson($script, ['FIXTURE_USER' => $user, 'FIXTURE_SECRET' => $secret, 'FIXTURE_HOME' => $home]);
        $this->assertTrue(isset($calls['Set initial password']), 'the password step ran: '.json_encode(array_keys($calls)));
        [$command, , $stdin] = $calls['Set initial password'];
        $this->assertSame($secret, $stdin);
        $this->assertMatches('/^\S*changePw\.php --password-stdin \S+$/', $command);
        $this->assertStringContainsString($user, $command);
        $commandText = json_encode(array_map(static function ($call) { return [$call[0], $call[1]]; }, $calls));
        $this->assertFalse(strpos($commandText, $secret) !== false);
    }

    /** The qBittorrent password reaches the account's child on stdin within a 45 second deadline; the command text and arguments never hold it. */
    public function testQbittorrentHandoffUsesStdin(): void
    {
        $stubs = <<<'STUBS'
namespace QbittorrentHandoffFixture;
function posix_getpwnam($name) { return ['name' => $name, 'uid' => 4242, 'gid' => 4242]; }
function posix_geteuid() { return 0; }
function pmssCredentialProcessRun(string $command, ?string $credential, ?array &$output = null, bool $stderrOnly = false, ?float $timeout = null) { $GLOBALS['call'] = [$command, $credential, $timeout]; return 0; }
STUBS;
        $script = '$GLOBALS["call"] = null; eval('.var_export($stubs, true).');'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/qbittorrent.php', 'QbittorrentHandoffFixture')
            .'$result = \QbittorrentHandoffFixture\pmssUpdateQbittorrentPasswordAsUser("fixtur01", "dummy-secret"); echo json_encode([$result, $GLOBALS["call"]]);';
        [$result, $call] = $this->pmssRunInlinePhpJson($script, ['PMSS_HOME_DIR' => '/home'], '2>&1');
        [$command, $credential, $timeout] = $call;
        $this->assertTrue($result);
        $this->assertSame('dummy-secret', $credential, 'the password is handed over as the stdin input');
        $this->assertSame(45, (int) $timeout);
        $this->assertStringNotContainsString('dummy-secret', $command, 'the password is in no argument');
        $this->assertMatches("~ 'fixtur01' '/home/fixtur01'\$~", $command, 'only the account name and home are arguments');
        $this->assertStdinTransport(['-r', 'account'], 45);
    }

    /** The htpasswd update hands the password to htpasswd on stdin; arguments and environment never carry it. */
    public function testHtpasswdHandoffUsesStdin(): void
    {
        $secret = 'sample-credential-42';
        $user = $this->pmssFixtureUserForCurrentUid('fixtur01');
        $dir = $this->pmssMakeTempDir('pmss-htpasswd-handoff-');
        $path = $dir.'/home/.lighttpd/.htpasswd';
        $this->pmssEnsureDir(dirname($path), 0700);
        $this->pmssWriteExecutableFile($dir.'/bin/htpasswd', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$FIXTURE_DIR/args\"\nenv > \"\$FIXTURE_DIR/env\"\ncat > \"\$FIXTURE_DIR/input\"\n"
            ."if [ \"\$1\" = -c ]; then shift; fi\nprintf 'account:stub\\n' > \"\$3\"\n");
        $this->pmssWithPathPrefixedEnv($dir.'/bin', ['FIXTURE_DIR' => $dir], function () use ($secret, $user, $dir, $path): void {
            // A new file is created with -c; an existing one is updated in place so its other entries stay.
            foreach ([['-c', '-i', '-B', $path, $user], ['-i', '-B', $path, $user]] as $expectedArguments) {
                $output = [];
                $this->assertSame(0, \pmssUserHtpasswdPasswordUpdate($user, $secret, $path, $output));
                $this->assertSame($expectedArguments, explode("\n", rtrim((string) file_get_contents($dir.'/args'), "\n")));
                $this->assertSame($secret."\n", file_get_contents($dir.'/input'));
                $this->assertFalse(strpos((string) file_get_contents($dir.'/env'), $secret) !== false);
            }
        });
    }

    public function testChangePwStdinAndPositionalValuesMatch(): void
    {
        $stream = \pmssTestingMemoryStreamCreate("same-value\nsecond-line\n");
        $this->assertSame('same-value', \pmssChangePwPasswordReadLine($stream));
        fclose($stream);
        $blank = \pmssTestingMemoryStreamCreate("\n");
        $this->assertSame('', \pmssChangePwPasswordReadLine($blank));
        fclose($blank);
        $empty = \pmssTestingMemoryStreamCreate();
        $this->assertSame(null, \pmssChangePwPasswordReadLine($empty));
        fclose($empty);
    }

    /**
     * changePw.php evaluated with recording stand-ins for the account lookup, the shadow update, htpasswd and the qBittorrent sync.
     * Without $toTheEnd the account has no lighttpd directory and the script stops there; with it every step is reached.
     */
    private function changePwScript(bool $toTheEnd): string
    {
        $source = $this->pmssReadRepoFile('scripts/changePw.php');
        $source = preg_replace('/^require_once .*;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $stubs = 'namespace ChangePwFixture; class userFilesystem { public static function requireCliUserHome($user, ...$rest) { return ["username" => $user, "homeDir" => "/home/".$user]; } } '
            .'function record($entry) { \file_put_contents(\getenv("FIXTURE_RECORD"), \json_encode($entry)."\n", FILE_APPEND); } '
            .'function pmssRequireHomeMounted($context) {} function pmssChangePwBcryptSupported() { return true; } function pmssAccountPathRun($user, $home, $paths, $command) { return true; } function is_dir($path) { return '.($toTheEnd ? 'true' : 'false').'; } '
            .'function is_file($path) { return false; } '
            .'function pmssChangePwShadowUpdate($user, $password, $bcrypt, &$output) { record([$user, $password]); $output = []; return [0, "fixture-hash"]; } '
            .'function pmssUserHtpasswdHashWrite($file, $user, $hash, $owner) { record(["htpasswd"]); return true; } '
            .'function pmssUpdateQbittorrentPasswordAsUser($user, $password) { record(["qbittorrent-sync"]); return false; } '
            .'function pmssQbittorrentConfigPath($user) { return "/fixture/qBittorrent.conf"; } '
            .'function pmssQbittorrentPasswordSyncWarning($updated, $configExists) { record(["sync-warning"]); } ';
        return 'require '.var_export($this->pmssRepoPath('scripts/lib/user/changePwCredential.php'), true).'; require '.var_export($this->pmssRepoPath('scripts/lib/user/credentialGenerate.php'), true).'; '
            .'$argv = json_decode(getenv("FIXTURE_ARGV"), true); eval('.var_export($stubs.$source, true).');';
    }
    /**
     * changePw reads the credential from standard input with --password-stdin, generates one only for an empty line or an
     * empty argument, and never sets an empty or missing one. The script runs with the account lookup and the shadow update
     * as recording stand-ins and stops at the account's missing lighttpd directory, so no account or file is touched.
     */
    public function testChangePwReadsTheCredentialFromStdinAndGeneratesOnlyForAnEmptyLine(): void
    {
        $script = $this->changePwScript(false);
        $run = function (string $input, array $arguments) use ($script): array {
            $record = $this->pmssMakeTempPath('pmss-changepw-record-');
            $result = $this->pmssExecShellCommand('printf %s '.escapeshellarg($input).' | env FIXTURE_RECORD='.escapeshellarg($record)
                .' FIXTURE_ARGV='.escapeshellarg(json_encode(array_merge(['changePw.php'], $arguments))).' '.$this->pmssBuildInlinePhpCommand($script));
            $set = array_map(static function (string $line) { return json_decode($line, true); }, array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($record)))));
            return ['rc' => $result['rc'], 'output' => $result['output'], 'set' => $set,
                'printed' => preg_match('/new password:\s+(\S+)/', $result['output'], $m) === 1 ? $m[1] : ''];
        };
        $generatedPattern = '/^[A-Za-z0-9][A-Za-z0-9_-]{7,12}[A-Za-z0-9]$/';

        // A line on standard input is the password; an empty line asks for a generated one. Either way the password
        // that reaches the shadow update is the one printed, and the script goes on to the lighttpd directory (and stops there).
        $given = $run("fixture-given-credential\n", ['--password-stdin', 'fixtur01']);
        $this->assertSame([1, [['fixtur01', 'fixture-given-credential']], 'fixture-given-credential'], [$given['rc'], $given['set'], $given['printed']], $given['output']);
        $generated = $run("\n", ['--password-stdin', 'fixtur01']);
        $this->assertSame(1, count($generated['set']), $generated['output']);
        $this->assertMatches($generatedPattern, $generated['set'][0][1]);
        $this->assertSame($generated['set'][0][1], $generated['printed']);

        // The positional form generates for an empty argument too, and keeps a given one.
        $emptyArgument = $run('', ['fixtur01', '']);
        $this->assertSame(1, count($emptyArgument['set']), $emptyArgument['output']);
        $this->assertMatches($generatedPattern, $emptyArgument['set'][0][1]);
        $this->assertSame([['fixtur01', 'positional-credential']], $run('', ['fixtur01', 'positional-credential'])['set']);

        // No input at all is an error: nothing is generated, printed or set.
        $none = $run('', ['--password-stdin', 'fixtur01']);
        $this->assertSame([1, [], ''], [$none['rc'], $none['set'], $none['printed']], $none['output']);
    }

    public function testAddUserRandHandoffGeneratesOnlyForReceivedEmptyLine(): void
    {
        // Exercise the actual transport, line reader and generator without touching an account.
        $dir = $this->pmssMakeTempDir('pmss-change-pw-stdin-');
        $script = $dir.'/changePw-fixture.php';
        $reader = var_export(dirname(__DIR__, 2).'/user/changePwCredential.php', true);
        $generator = var_export(dirname(__DIR__, 2).'/user/credentialGenerate.php', true);
        file_put_contents($script, "<?php require_once {$reader}; require_once {$generator}; "
            .'$password = pmssChangePwPasswordReadLine(STDIN); if ($password === null) exit(1); '
            .'echo $password === "" ? pmssAccountPasswordGenerate() : $password;');
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script);

        $output = [];
        foreach ([['fixtur01', 'rand', '512', '100'], ['--user=fixtur01', '--password=rand', '--ram-mib=512', '--disk-quota-gib=100']] as $arguments) {
            $user = \pmssAddUserParseCli(array_merge(['addUser.php'], $arguments))['user'];
            $this->assertSame('', $user['password']);
            $this->assertSame(0, \pmssCredentialProcessRun($command, $user['password'], $output));
            $this->assertSame(1, count($output));
            $this->assertMatches('/^[A-Za-z0-9][A-Za-z0-9_-]{7,12}[A-Za-z0-9]$/', $output[0]);
        }
        $this->assertSame(0, \pmssCredentialProcessRun($command, 'provided-value', $output));
        $this->assertSame(['provided-value'], $output);
        $this->assertSame(1, \pmssCredentialProcessRun($command, null, $output));
        $this->assertSame([], $output);
    }

    public function testCapturedStderrSharesStdoutOnPhp73Descriptors(): void
    {
        $command = $this->pmssBuildInlinePhpCommand('fwrite(STDERR, "diagnostic\n"); exit(7);');
        $output = [];
        foreach ([null, 2.0] as $timeout) {
            $this->assertSame(7, \pmssCredentialProcessRun($command, 'provided-value', $output, false, $timeout));
            $this->assertSame(['diagnostic'], $output);
        }
    }

    public function testBoundedStderrCaptureKeepsCredentialStdoutOnTheInheritedConsole(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-credential-timed-stderr-');
        $library = $this->pmssRepoPath('scripts/lib/user/credentialProcess.php');
        $command = $this->pmssBuildInlinePhpCommand('echo "generated-value\n"; fwrite(STDERR, "diagnostic\n"); exit(7);');
        foreach ([false, true] as $capture) {
            file_put_contents($dir.'/harness.php', '<?php require '.var_export($library, true).'; '
                .'echo "before\n"; $output = '.($capture ? '[]' : 'null').'; '
                .'$rc = pmssCredentialProcessRun('.var_export($command, true).', null, $output, true, 2); '
                .'echo "after\n"; file_put_contents('.var_export($dir.'/result.json', true).', json_encode([$rc, $output]));');
            $run = $this->pmssExecShellCommandWithTempStderr(escapeshellarg(PHP_BINARY).' '.escapeshellarg($dir.'/harness.php'));
            $this->assertSame([7, $capture ? ['diagnostic'] : null], json_decode(file_get_contents($dir.'/result.json'), true));
            $this->assertSame("before\ngenerated-value\nafter", $run['result']['output']);
            $this->assertSame($capture ? '' : "diagnostic\n", file_get_contents($run['stderrPath']));
        }
    }

    /**
     * PMSS#1187: addUser ignores SIGPIPE and hands changePw its stdout. When the backend stops
     * reading, changePw's first write fails; it must not abort with exit 255 because of that.
     */
    public function testChangePwSurvivesAStdoutNobodyReads(): void
    {
        $script = $this->changePwScript(true);
        $record = $this->pmssMakeTempPath('pmss-changepw-record-');
        $environment = 'FIXTURE_RECORD='.escapeshellarg($record).' FIXTURE_ARGV='.escapeshellarg(json_encode(['changePw.php', '--password-stdin', 'fixtur01'])).' ';
        $process = proc_open($environment.$this->pmssBuildInlinePhpCommand($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        // The script waits for its password on stdin, so it cannot write before its reader is gone.
        fclose($pipes[1]);
        fwrite($pipes[0], "fixture-given-credential\n");
        fclose($pipes[0]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stderr);
        // Every credential step ran to the end, in order, although the banner could not be written.
        $steps = array_map(static function (string $line) { return json_decode($line, true); }, array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($record)))));
        $this->assertSame([['fixtur01', 'fixture-given-credential'], ['htpasswd'], ['qbittorrent-sync'], ['sync-warning']], $steps);
    }
    public function testProvisionStepLogsFailureStderrAndPreservesExitStatus(): void
    {
        $result = $this->provisionStepHarness('fwrite(STDERR, "PHP Fatal error: fixture failed\n"); exit(255);', 'provided-value');
        $this->assertSame(255, $result['rc']);
        $this->assertStringContainsString(' :: PHP Fatal error: fixture failed', $result['log']);
        $this->assertStringContainsString('PHP Fatal error: fixture failed', $result['stderr']);
        $this->assertSame(['steps' => 1, 'err' => 1, 'ok' => 0, 'last_error' => 'Set initial password rc=255'], $result['stats']);
        $this->assertStringContainsString('fixture failed', json_encode($result['events']));
    }

    public function testProvisionStepKeepsGeneratedPasswordOnStdoutOnly(): void
    {
        $result = $this->provisionStepHarness('echo "new password: generated-value\n"; fwrite(STDERR, "sync failed\n"); exit(7);', '');
        $this->assertSame(7, $result['rc']);
        $this->assertStringContainsString('new password: generated-value', $result['output']);
        $this->assertStringContainsString(' :: sync failed', $result['log']);
        $this->assertFalse(strpos($result['log'].json_encode($result['events']), 'generated-value') !== false);
    }

    public function testProvisionStepRedactsBeforeCompactingAndBoundingDiagnostics(): void
    {
        $secret = str_repeat('sample-secret-', 30);
        $result = $this->provisionStepHarness('$password = rtrim(fgets(STDIN), "\n"); fwrite(STDERR, "Rejected ".$password."\r\n\t\033".str_repeat("x", 350)); exit(1);', $secret);
        $this->assertStringContainsString(' :: Rejected [REDACTED] ', $result['log']);
        $excerpt = explode(' :: ', trim($result['log']), 2)[1];
        $this->assertSame(303, strlen($excerpt));
        $this->assertSame('...', substr($excerpt, -3));
        $this->assertFalse(strpos($result['log'].json_encode($result['events']), 'sample-secret-') !== false);
        $this->assertFalse(strpos($result['log'], "\033") !== false);
    }

    public function testProvisionStepWithoutDiagnosticRetainsFailureLine(): void
    {
        foreach (['exit(9);', 'fwrite(STDERR, " \n\t "); exit(9);'] as $child) {
            $result = $this->provisionStepHarness($child, 'provided-value');
            $this->assertSame(9, $result['rc']);
            $this->assertStringContainsString('Set initial password failed (rc=9, duration=', $result['log']);
            $this->assertFalse(strpos($result['log'], ' :: ') !== false);
        }
    }

    public function testProvisionStepSuccessPreservesConsoleWithoutPersistingChildOutput(): void
    {
        $result = $this->provisionStepHarness('echo "new password: provided-value\n"; fwrite(STDERR, "advisory\n");', 'provided-value');
        $this->assertSame(0, $result['rc']);
        $this->assertStringContainsString('new password: provided-value', $result['output']);
        $this->assertStringContainsString('advisory', $result['stderr']);
        $this->assertStringContainsString('Set initial password completed (duration=', $result['log']);
        $this->assertSame(['steps' => 1, 'err' => 0, 'ok' => 1], $result['stats']);
        $this->assertStringContainsAndOmitsStrings([], ['provided-value', 'advisory'], $result['log'].json_encode($result['events']));
    }

    /** Exercise the real process and provisioning wrappers with isolated log sinks. */
    private function provisionStepHarness(string $childSource, string $stdin): array
    {
        $dir = $this->pmssMakeTempDir('pmss-provision-step-');
        file_put_contents($dir.'/child.php', '<?php '.$childSource);
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($dir.'/child.php');
        $library = $this->pmssRepoPath('scripts/lib/user/add/provisioningRuntime.php');
        file_put_contents($dir.'/harness.php', '<?php require '.var_export($library, true).'; '
            .'function pmssUserBaseContext($action, $phase, $user, $extra) { return $extra; } '
            .'function pmssUserWriteLogs($event) { $GLOBALS["events"][] = $event; } '
            .'function pmssUserLifecycleContextLog($action, $phase, $user, $extra) { pmssUserWriteLogs(pmssUserBaseContext($action, $phase, $user, $extra)); } '
            .'$user = ["name" => "fixtur01"]; $events = []; $provisionStats = ["steps" => 0, "err" => 0, "ok" => 0]; '
            .'$rc = runProvisionStep("Set initial password", '.var_export($command, true).', null, '.var_export($stdin, true).'); '
            .'file_put_contents('.var_export($dir.'/result.json', true).', json_encode(["rc" => $rc, "stats" => $provisionStats, "events" => $events]));');
        $run = $this->pmssExecShellCommandWithTempStderr(escapeshellarg(PHP_BINARY).' '.escapeshellarg($dir.'/harness.php'), [
            'PMSS_ADDUSER_LOG_PATH' => $dir.'/provision.log',
        ]);
        $this->assertSame(0, $run['result']['rc'], $run['result']['output'].file_get_contents($run['stderrPath']));
        return json_decode(file_get_contents($dir.'/result.json'), true) + [
            'output' => $run['result']['output'], 'stderr' => file_get_contents($run['stderrPath']),
            'log' => file_get_contents($dir.'/provision.log'),
        ];
    }

    public function testShadowUpdateCapturesStderrOnPhp73Descriptors(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-shadow-stderr-');
        mkdir($dir.'/bin');
        $this->pmssWriteExecutableFile($dir.'/bin/chpasswd', "#!/bin/sh\ncat >/dev/null\nprintf 'shadow failure\n' >&2\nexit 4\n", 0755, 0700);
        $output = [];
        $this->pmssWithEnv(['PATH' => $dir.'/bin:'.getenv('PATH')], function () use (&$output): void {
            [$status, $hash] = \pmssChangePwShadowUpdate('fixtur01', 'provided-value', true, $output);
            $this->assertSame(4, $status);
            $this->assertSame('', $hash);
        });
        $this->assertSame(['shadow failure'], $output);
    }

    public function testAccountAgentRunCapturesStderrOnPhp73Descriptors(): void
    {
        [$status, $output] = \pmssAgentRun(['sh', '-c', 'printf out; printf err >&2; exit 3']);
        $this->assertSame(3, $status);
        $this->assertSame('outerr', $output);
    }

    public function testProcOpenDescriptorsDoNotUsePhp74Types(): void
    {
        // PHP 7.4 added the 'redirect' and 'null' descriptor types; match both array spellings, not $map['null'].
        $open = '(?:(?<![\\w\\])])\\[|\\barray\\s*\\()\\s*';
        $descriptors = [
            '/'.$open.'[\'\"]'.'redirect'.'[\'\"]\\s*,\\s*\\d+/',
            '/'.$open.'[\'\"]'.'null'.'[\'\"]\\s*[\\])]/',
        ];
        $checked = 0;
        foreach (['scripts', 'etc/skel/bin'] as $root) {
            foreach ($this->pmssRepoFiles($root, '/\\.php$/D') as $relative => $file) {
                $source = (string) file_get_contents($file->getPathname());
                foreach ($descriptors as $descriptor) {
                    $this->assertFalse(preg_match($descriptor, $source) === 1, $relative);
                }
                $checked++;
            }
        }
        $this->assertTrue($checked > 0, 'Expected PHP files to scan');
        $r = 'redi'.'rect';
        $n = 'nu'.'ll';
        foreach (["2 => ['$r', 1]", "2 => array('$r', 1)", "2 => array( \"$r\" , 1 )", "1 => ['$n']", "1 => array('$n')", "[['pipe', 'r'], ['$n']]"] as $sample) {
            $this->assertTrue(preg_match($descriptors[0], $sample) === 1 || preg_match($descriptors[1], $sample) === 1, $sample);
        }
        foreach (["\$states['$n']", "\$rows[0]['$n']", "['$r', '/user-x/app', '/user-x/app/']"] as $sample) {
            $this->assertFalse(preg_match($descriptors[0], $sample) === 1 || preg_match($descriptors[1], $sample) === 1, $sample);
        }
    }
}
