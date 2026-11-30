<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesCli.php';

/** Installer decisions are tested without network or account writes. */
final class HermesInstallerTest extends TestCase
{
    public function testSharedPrivateFileGateKeepsBoundsAndFreshModes(): void
    {
        $file = $this->pmssWriteFile($this->pmssMakeTempDir('agent-private').'/value', '1234');
        foreach ([[4, 0600, true], [3, 0600, false], [4, 0644, false], [4, 0600, true]] as $case) {
            chmod($file, $case[1]);
            $this->assertSame($case[2], \pmssAgentPrivateFileIsSafe($file, $case[0]));
        }
        $this->assertFalse(\pmssAgentPrivateFileIsSafe($file.'.missing', 4));
        $this->assertFalse(\pmssAgentPrivateFileIsSafe(dirname($file), 4096));
        symlink($file, $file.'.link');
        $this->assertFalse(\pmssAgentPrivateFileIsSafe($file.'.link', 4));
    }

    public function testPinnedReleaseAndHashesMustAllMatch(): void
    {
        $this->assertSame('v0.22.7', \HERMES_TAG);
        $this->assertTrue(\pmssHermesPinMatches(\HERMES_COMMIT,
            \HERMES_INSTALL_SH_SHA256, \HERMES_LOCK_JSON_SHA256));
        $this->assertFalse(\pmssHermesPinMatches(str_repeat('0', 40), \HERMES_INSTALL_SH_SHA256, \HERMES_LOCK_JSON_SHA256));
        $this->assertFalse(\pmssHermesPinMatches(\HERMES_COMMIT, str_repeat('0', 64), \HERMES_LOCK_JSON_SHA256));
        $this->assertFalse(\pmssHermesPinMatches(\HERMES_COMMIT, \HERMES_INSTALL_SH_SHA256, str_repeat('0', 64)));
    }

    public function testInstallFailureToleranceIsOnlyForProductsPathMessage(): void
    {
        $this->assertTrue(\pmssHermesInstallStageAccepted('products', 0, '', false));
        $this->assertTrue(\pmssHermesInstallStageAccepted('products', 1, 'cannot update PATH in profile', true));
        $this->assertFalse(\pmssHermesInstallStageAccepted('products', 1, 'cannot update PATH in profile', false));
        $this->assertFalse(\pmssHermesInstallStageAccepted('path', 1, 'cannot update PATH in profile', true));
        $this->assertFalse(\pmssHermesInstallStageAccepted('products', 1, 'dependency failed', true));
    }

    public function testConfigFailureTextNamesTheKeyAndBoundsAndScrubsTheOutput(): void
    {
        $hex = hash('sha256', 'pmss-hermes-config-fixture');
        $head = 'Could not set Hermes configuration key model.base_url (exit 7)';
        // 512 bytes of eight-letter words: kept whole at 512, cut to the tail behind '...' at 513.
        $exact = rtrim(str_repeat('abcdefg ', 64)).'h';
        $this->assertSame(512, strlen($exact));
        $cases = array(
            // ANSI colour, NUL, CRLF and non-ASCII bytes collapse to one printable line.
            array("\033[31merror\033[0m: bad\0value\r\nline\xC3\xA9 two", ': error: bad value line two'),
            array('', ''),
            array("  \n\t ", ''),
            // A token-shaped run is redacted; a path and a 31-character word are kept; 32 characters are not.
            array('see /home/a/.hermes/config.yaml '.$hex, ': see /home/a/.hermes/config.yaml [redacted]'),
            array(str_repeat('w', 31).' '.str_repeat('w', 32), ': '.str_repeat('w', 31).' [redacted]'),
            array($exact, ': '.$exact),
            array($exact.'i', ': ...'.substr($exact.'i', -512)),
        );
        foreach ($cases as $case) {
            $this->assertSame($head.$case[1], \pmssHermesConfigFailureText('model.base_url', 7, $case[0]));
        }
        // Cutting the raw text first would keep the token's last 30 characters (too short for the redaction to
        // match); redacting before the cut removes the whole token.
        $straddle = str_repeat('x ', 300).$hex.' '.str_repeat('y ', 241);
        $cut = \pmssHermesConfigFailureText('model.base_url', 7, $straddle);
        $this->assertStringContainsString('[redacted] y y', $cut);
        $this->assertFalse(strpos($cut, substr($hex, 40, 12)) !== false);
        $this->assertSame(strlen($head) + 2 + 3 + 512, strlen($cut));
    }

    public function testConfigSetFailureReachesTheLogWithKeyExitAndOutputOnly(): void
    {
        $hex = hash('sha256', 'pmss-hermes-config-stub');
        $home = $this->pmssMakeTempDir('hermes-config-set-');
        $paths = \pmssHermesPaths($home);
        $argvFile = $home.'/argv.txt';
        $stub = <<<'SH'
#!/bin/sh
printf '%s\n' "$@" > ARGV
printf 'settings file has a formatting error at line 3\n%s\n' 'HEX'
exit 1
SH;
        $this->pmssWriteFile($paths['exe'], str_replace(array('ARGV', 'HEX'), array(escapeshellarg($argvFile), $hex), $stub)."\n");
        chmod($paths['exe'], 0755);
        $message = null;
        try {
            \pmssHermesConfigSet($paths, 'model.base_url', 'https://models.example.test/v1');
        } catch (\RuntimeException $error) {
            $message = $error->getMessage();
        }
        $this->assertSame('Could not set Hermes configuration key model.base_url (exit 1): '
            .'settings file has a formatting error at line 3 [redacted]', $message);
        $this->assertSame("config\nset\nmodel.base_url\nhttps://models.example.test/v1\n", file_get_contents($argvFile));
        // A passing command raises nothing; a missing launcher reports the shell's own exit code.
        $this->pmssWriteFile($paths['exe'], "#!/bin/sh\nexit 0\n");
        chmod($paths['exe'], 0755);
        \pmssHermesConfigSet($paths, 'dashboard.public_url', 'https://node.example.test/user-alice/hermes/');
        unlink($paths['exe']);
        $this->assertThrowsRuntime(static function () use ($paths): void {
            \pmssHermesConfigSet($paths, 'dashboard.public_url', 'https://node.example.test/user-alice/hermes/');
        }, 'Could not set Hermes configuration key dashboard.public_url (exit 127)');
    }

    public function testPinnedInstallerStagesBuildTheDashboardAndRestoreShellFiles(): void
    {
        $home = $this->pmssMakeTempDir('hermes-stages-');
        $paths = \pmssHermesPaths($home);
        $this->pmssWriteFile($paths['exe'], 'launcher');
        $this->pmssWriteFile($paths['tree'].'/hermes_cli/web_dist/index.html', 'built');
        $this->pmssWriteFile($home.'/.bashrc', "original\n");
        $script = 'namespace HermesInstallFixture; class RuntimeException extends \\RuntimeException {} '
            .'$GLOBALS["paths"] = '.var_export($paths, true).';';
        $script .= <<<'PHP'
function pmssAgentRun(array $args, $env = null): array {
    $GLOBALS['calls'][] = $args;
    file_put_contents($GLOBALS['paths']['home'].'/.bashrc', "changed by upstream\n");
    return [0, ''];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/bin/pmssHermesInstall.php', 'HermesInstallFixture');
        $script .= 'pmssHermesUpstreamInstall($GLOBALS["paths"]); echo json_encode($GLOBALS["calls"]);';
        $calls = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(['venv', 'python-deps', 'config', 'products', 'complete'], array_column($calls, 3));
        foreach ($calls as $args) {
            $this->assertSame('bash', $args[0]);
            $this->assertTrue(in_array(\HERMES_COMMIT, $args, true));
            $this->assertTrue(in_array('--non-interactive', $args, true));
            $this->assertTrue(in_array('--skip-browser', $args, true));
            $this->assertTrue(in_array('--skip-computer-use', $args, true));
        }
        $this->assertSame("original\n", file_get_contents($home.'/.bashrc'));
    }

    public function testDashboardPreloadHelperGetsTheRuntimePrefixOnceAndRefusesOtherBuilds(): void
    {
        $dist = $this->pmssMakeTempDir('pmss-hermes-dist-');
        // Verbatim from the v0.22.7 react-vendor chunk (QA VM build, 2026-11-04).
        $loader = 'var nn=`modulepreload`,rn=function(e){return`/`+e},an={};';
        $this->pmssWriteFile($dist.'/assets/index-abc.js', $loader.'import("./ChatPage-x.js");');
        $this->pmssWriteFile($dist.'/assets/ChatPage-x.js', 'export const c="/api/ws";');
        \pmssHermesDashboardPreloadPrefix($dist);
        $patched = file_get_contents($dist.'/assets/index-abc.js');
        $this->assertStringContainsString('rn=function(e){return(window.__HERMES_BASE_PATH__||"")+"/"+e}', $patched);
        $this->assertStringContainsString('import("./ChatPage-x.js")', $patched);
        $this->assertSame('export const c="/api/ws";', file_get_contents($dist.'/assets/ChatPage-x.js'));
        \pmssHermesDashboardPreloadPrefix($dist);
        $this->assertSame($patched, file_get_contents($dist.'/assets/index-abc.js'), 'a second run changes nothing');
        foreach (array('', $loader) as $second) {
            $other = $this->pmssMakeTempDir('pmss-hermes-dist-');
            $this->pmssWriteFile($other.'/assets/index-abc.js', $second === '' ? 'const x=1;' : $loader);
            if ($second !== '') $this->pmssWriteFile($other.'/assets/vendor-y.js', $loader);
            $this->assertThrowsRuntime(static function () use ($other): void {
                \pmssHermesDashboardPreloadPrefix($other);
            }, 'unexpected asset loader');
        }
    }
    public function testProviderEndpointAndEnvironmentWiring(): void
    {
        $endpoint = 'https://models.example.test/v1';
        $this->assertSame('HERMES_CUSTOM_MODELS_EXAMPLE_TEST_API_KEY', \pmssHermesCustomKeyEnv($endpoint));
        $this->assertSame('HERMES_CUSTOM_MODELS_EXAMPLE_TEST_8443_API_KEY',
            \pmssHermesCustomKeyEnv('https://models.example.test:8443/v1'));
        $this->assertSame(array('key' => 'x', 'endpoint' => $endpoint),
            \pmssHermesProviderSeed(array('key' => 'x', 'endpoint' => $endpoint), false));
        $this->assertSame(null, \pmssHermesProviderSeed(array('key' => 'x', 'endpoint' => $endpoint), true));
        $this->assertSame(null, \pmssHermesProviderSeed(null, false));
        $source = $this->pmssReadRepoFile('etc/skel/bin/pmssHermesInstall.php');
        $this->assertStringContainsAllStrings(["'model.base_url', \$provider['endpoint']", "'model.api_key', '\${'.\$keyEnv.'}'"], $source);
        $this->assertFalse(strpos($source, "rtrim(\$provider['endpoint'], '/').'/v1'") !== false);
    }

    public function testMarkedKeyOnlyIsReconciled(): void
    {
        $marked = "HERMES_CUSTOM_MODELS_EXAMPLE_TEST_API_KEY=old # pmss-hermes-virsilipas\n";
        $this->assertSame("HERMES_CUSTOM_MODELS_EXAMPLE_TEST_API_KEY=new # pmss-hermes-virsilipas\n",
            \pmssHermesKeyReconcile($marked, 'new'));
        $this->assertSame("HERMES_CUSTOM_MODELS_EXAMPLE_TEST_API_KEY=old\n",
            \pmssHermesKeyReconcile("HERMES_CUSTOM_MODELS_EXAMPLE_TEST_API_KEY=old\n", 'new'));
        $this->assertSame("HERMES_CUSTOM_MODELS_EXAMPLE_TEST_API_KEY=\$new # pmss-hermes-virsilipas\n",
            \pmssHermesKeyReconcile($marked, '$new'));
    }

    public function testWrapperUsesCloseOnExecLockAndNoCronSupervisor(): void
    {
        $wrapper = $this->pmssReadRepoFile('etc/skel/bin/install-hermes');
        $cli = $this->pmssReadRepoFile('etc/skel/bin/pmssHermesCli.php');
        $this->assertStringContainsAllStrings(['flock -x -w 10 -o', '/.hermes/pmss.lock'], $wrapper);
        $this->assertFalse(strpos($cli, "'@reboot php") !== false);
        $this->assertFalse(strpos($cli, "'* * * * * php") !== false);
    }

    public function testServiceCredentialsStayOutOfProcessCommandLine(): void
    {
        $home = $this->pmssMakeTempDir('pmss-hermes-env-');
        $paths = \pmssHermesPaths($home);
        $this->pmssWriteFile($paths['env'],
            'HERMES_DASHBOARD_BASIC_AUTH_PASSWORD='.str_repeat('a', 64)."\n"
            .'HERMES_DASHBOARD_BASIC_AUTH_SECRET='.str_repeat('b', 64)."\n");
        chmod($paths['env'], 0600);
        $env = \pmssHermesEnv($paths, 'https://node.example.com/user-alice/hermes/');
        $this->assertSame($paths['base'].'/locks', $env['HERMES_GATEWAY_LOCK_DIR']);
        $this->assertSame('https://node.example.com/user-alice/hermes/', $env['HERMES_DASHBOARD_PUBLIC_URL']);
        $source = $this->pmssReadRepoFile('etc/skel/bin/pmssHermesRuntime.php');
        $this->assertStringContainsAllStrings(['proc_open($command,', '$pipes, null, array())'], $source);
        $command = \pmssHermesStartCommand($paths, $env['HERMES_DASHBOARD_PUBLIC_URL'], 24000, $paths['base'].'/dashboard.log');
        $this->assertStringContainsString('/usr/bin/env -i', $command);
        $this->assertStringContainsString('dashboard --isolated --host 127.0.0.1', $command);
        // Its own session: php-cgi signals its whole process group when it recycles (live QA 2026-10-21).
        $this->assertSame(0, strpos($command, '/usr/bin/setsid nohup '), $command);
        $this->assertFalse(strpos($command, str_repeat('a', 64)) !== false);
        $this->assertFalse(strpos($command, str_repeat('b', 64)) !== false);
        $process = proc_open('exec sleep 2', array(0 => array('pipe', 'r'),
            1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
        $this->assertTrue(is_resource($process));
        $pid = proc_get_status($process)['pid'];
        $cmdline = (string) @file_get_contents('/proc/'.$pid.'/cmdline');
        $this->assertFalse(strpos($cmdline, str_repeat('a', 64)) !== false);
        $this->assertFalse(strpos($cmdline, str_repeat('b', 64)) !== false);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_terminate($process);
        proc_close($process);
    }
}
