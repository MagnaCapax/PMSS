<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesCli.php';

/** Installer decisions are tested without network or account writes. */
final class HermesInstallerTest extends TestCase
{
    public function testKeepRunningCronIsOptInAndPreservesForeignBytes(): void
    {
        $foreign = "SHELL=/bin/sh\r\n@daily echo keep\n";
        $this->assertSame(array(), \pmssHermesCronLines('/home/fixtur01', false));
        $lines = \pmssHermesCronLines('/home/fixtur01', true);
        $this->assertSame('@reboot $HOME/bin/install-hermes check >/dev/null 2>&1', $lines[0]);
        $this->assertSame('*/5 * * * * $HOME/bin/install-hermes check >/dev/null 2>&1', $lines[1]);
        $this->assertSame(1, preg_match('~^[0-5]?[0-9] [1-5] \* \* [0-6] \$HOME/bin/install-hermes update >/dev/null 2>&1$~D', $lines[2]));
        $merged = \pmssAgentCronMerge($foreign, '# pmss-hermes', $lines);
        $this->assertSame($merged, \pmssAgentCronMerge($merged, '# pmss-hermes', $lines));
        $this->assertSame($foreign, \pmssAgentCronMerge($merged, '# pmss-hermes', array()));
        $this->assertSame(\pmssAgentUpdateSchedule('/home/fixtur01'), \pmssAgentUpdateSchedule('/copy/fixtur01'));
        $this->assertFalse(\pmssAgentUpdateSchedule('/home/fixtur01') === \pmssAgentUpdateSchedule('/home/qafix01'));
    }

    public function testCheckAndPinnedUpdateAreSilentNoOpsUntilReadyAndEnabled(): void
    {
        foreach (array(array('marked' => false), array('disabled' => true)) as $state) {
            $state['receipt'] = 'older';
            foreach (array('check', 'update') as $verb) {
                $row = $this->hermesLifecycleFixture($verb, $state);
                $this->assertSame(array(0, null, array(), ''), array_slice($row, 0, 4));
            }
        }
        // A later failed install does not end the keep-alive of the copy that is there; it does hold the update.
        foreach (array('failed', '', 'customer-updated') as $status) {
            $state = array('status' => $status, 'receipt' => 'older');
            $this->assertSame(array('listener', 'gateway'), $this->hermesLifecycleFixture('check', $state)[2]);
            $this->assertSame(array(0, null, array(), ''), array_slice($this->hermesLifecycleFixture('update', $state), 0, 4));
        }
        // A dashboard that cannot start does not hold the gateway up.
        $row = $this->hermesLifecycleFixture('check', array('listening' => false, 'failure' => 'start-failed'));
        $this->assertSame(array(null, 'start-failed', array('listener', 'start', 'gateway')), array_slice($row, 0, 3));
        $this->assertSame(array(0, null, array(), ''), array_slice($this->hermesLifecycleFixture('update'), 0, 4));
        foreach (array(true, false) as $listening) {
            $row = $this->hermesLifecycleFixture('check', array('listening' => $listening));
            $this->assertSame(array(0, null, $listening ? array('listener', 'gateway') : array('listener', 'start', 'gateway'), ''),
                array_slice($row, 0, 4));
        }
    }

    public function testInstallOnlyEnablesAfterSuccessAndCronFailureCannotReportReady(): void
    {
        foreach (array(false, true) as $marked) {
            foreach (array(false, true) as $flag) {
                $row = $this->hermesLifecycleFixture('install', array('marked' => $marked), $flag ? array('--keep-running') : array());
                $calls = array('install');
                if ($marked || $flag) $calls[] = 'cron:3';
                if (!$marked && $flag) $calls[] = 'marker';
                $this->assertSame(array(0, null, $calls, '', $marked || $flag, 'ready'), $row);
            }
        }
        foreach (array('install-failed', 'cron-failed') as $failure) {
            $row = $this->hermesLifecycleFixture('install', array('marked' => false, 'failure' => $failure), array('--keep-running'));
            $this->assertSame(array(null, $failure, $failure === 'cron-failed' ? array('install', 'cron:3') : array('install'),
                '', false, 'failed'), $row);
        }
    }

    public function testUpdateRestartsAfterSuccessOrFailureAndPreservesCustomerCheckout(): void
    {
        $calls = array('' => array('install', 'cron:3', 'start', 'gateway'), 'install-failed' => array('install', 'start', 'gateway'),
            'customer-tree' => array('install', 'start', 'gateway'), 'build-failed' => array('install', 'retry', 'start', 'gateway'));
        foreach ($calls as $failure => $expected) {
            $row = $this->hermesLifecycleFixture('update', array('receipt' => 'older', 'failure' => $failure));
            // The state stays ready in every case: the panel opens nothing else.
            $this->assertSame(array($failure === '' ? 0 : null, $failure === '' ? null : $failure, $expected, '', true, 'ready'), $row);
        }
        $this->assertSame(array('gate', 'start', 'gateway'), $this->hermesLifecycleFixture('start', array('disabled' => true))[2]);
        $removed = $this->hermesLifecycleFixture('uninstall');
        $this->assertSame(array('stop', 'cron:0'), $removed[2]);
        $this->assertSame(array(false, 'removed'), array_slice($removed, 4));
    }

    /** Run verb dispatch with memory-only install, cron and runtime observations. */
    private function hermesLifecycleFixture(string $verb, array $state = array(), array $flags = array()): array
    {
        $state = array_merge(array('marked' => true, 'disabled' => false, 'status' => 'ready',
            'receipt' => \HERMES_COMMIT, 'listening' => true, 'failure' => ''), $state);
        $script = 'namespace HermesLifecycleFixture; const HERMES_COMMIT = '.var_export(\HERMES_COMMIT, true).';';
        $script .= <<<'PHP'
class RuntimeException extends \RuntimeException {}
class PmssHermesCustomerTreeChanged extends RuntimeException {}
class PmssHermesQuotaShort extends RuntimeException {}
function pmssAgentHome() { return '/fixture/alice'; }
function is_file($path) { return basename($path) === 'pmss-keep-running' ? $GLOBALS['state']['marked'] : true; }
function is_link($path) { return false; }
function is_dir($path) { return true; }
function file_exists($path) { return $GLOBALS['state']['disabled']; }
function file_get_contents($path) {
    return substr($path, -19) === '/pmss-hermes-commit' ? $GLOBALS['state']['receipt'] : $GLOBALS['state']['status'];
}
function file_put_contents($path, $value, ...$args) {
    if (substr($path, -20) === '/pmss-install.status') $GLOBALS['state']['status'] = trim($value);
    return strlen($value);
}
function unlink($path) {
    if (basename($path) === 'pmss-keep-running') $GLOBALS['state']['marked'] = false;
    if (basename($path) === 'pmss-hermes-commit') $GLOBALS['calls'][] = 'retry';
    return true;
}
function pmssHermesPublicUrl($home) { return 'https://panel.example.test/user-alice/hermes/'; }
function pmssHermesInstall(...$args) {
    $GLOBALS['calls'][] = 'install';
    if ($GLOBALS['state']['failure'] === 'customer-tree') throw new PmssHermesCustomerTreeChanged('customer-tree');
    if ($GLOBALS['state']['failure'] === 'build-failed') $GLOBALS['state']['receipt'] = HERMES_COMMIT;
    if (in_array($GLOBALS['state']['failure'], array('install-failed', 'build-failed'), true))
        throw new RuntimeException($GLOBALS['state']['failure']);
}
function pmssAgentCronApply($home, $tag, $lines) {
    if ($home !== '/fixture/alice' || $tag !== '# pmss-hermes') throw new RuntimeException('Wrong cron target');
    $GLOBALS['calls'][] = 'cron:'.count($lines);
    if ($GLOBALS['state']['failure'] === 'cron-failed') throw new RuntimeException('cron-failed');
}
function pmssHermesPrivateWrite($path, $value) { $GLOBALS['calls'][] = 'marker'; $GLOBALS['state']['marked'] = true; }
function pmssAgentReservedPort($path) { return 24000; }
function pmssHermesListenerReady(...$args) { $GLOBALS['calls'][] = 'listener'; return $GLOBALS['state']['listening']; }
function pmssHermesGateReady($paths) { $GLOBALS['calls'][] = 'gate'; return true; }
function pmssHermesStart($paths) {
    $GLOBALS['calls'][] = 'start';
    if ($GLOBALS['state']['failure'] === 'start-failed') throw new RuntimeException('start-failed');
}
function pmssHermesStop($paths) { $GLOBALS['calls'][] = 'stop'; }
function pmssHermesGatewayEnsure($paths) { $GLOBALS['calls'][] = 'gateway'; }
PHP;
        $script .= \pmssTestingFunctionExports(array('pmssHermesPaths', 'pmssAgentUpdateSchedule', 'pmssHermesCronLines',
            'pmssHermesMain'), 'HermesLifecycleFixture', array('Throwable' => '\\Throwable'));
        $script .= '$GLOBALS["state"] = '.var_export($state, true).'; $GLOBALS["calls"] = []; $result = $error = null; ob_start();'
            .'try { $result = pmssHermesMain('.var_export(array_merge(array('install-hermes', $verb), $flags), true).'); }'
            .'catch (\\Throwable $e) { $error = $e->getMessage(); } $output = ob_get_clean();'
            .'echo json_encode([$result, $error, $GLOBALS["calls"], $output, $GLOBALS["state"]["marked"], $GLOBALS["state"]["status"]]);';
        return $this->pmssRunInlinePhpJson($script);
    }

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
        $command = \pmssHermesStartCommand($paths, $env['HERMES_DASHBOARD_PUBLIC_URL'], 24000, $paths['base'].'/dashboard.log');
        $this->assertStringContainsString('/usr/bin/env -i', $command);
        $this->assertStringContainsString('dashboard --isolated --host 127.0.0.1', $command);
        // Its own session: php-cgi signals its whole process group when it recycles (live QA 2026-10-21).
        $this->assertSame(0, strpos($command, '/usr/bin/setsid nohup '), $command);
        $this->assertFalse(strpos($command, str_repeat('a', 64)) !== false);
        $this->assertFalse(strpos($command, str_repeat('b', 64)) !== false);
    }
}
