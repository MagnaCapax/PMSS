<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/watchdog.php';
require_once dirname(__DIR__, 2).'/user/toggleApp.php';
require_once dirname(__DIR__, 2).'/lighttpd/proxyFragments.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/toggleAppRuntime.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureSettings.php';

/** Security contracts for the two opt-in toggle apps. */
class ToggleAppTest extends TestCase
{
    public function testHangingBootstrapBacksOffApp(): void
    {
        $runtime = $this->pmssMakeTempDir('pmss-toggle-timeout-');
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime, 'PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS' => '1'], function (): void {
            $start = microtime(true);
            $this->assertFalse(\pmssToggleAppBootstrapRun('sleep 30', 'fixtur02', 'slskd'));
            $this->assertTrue(microtime(true) - $start < 1 + PMSS_COMMAND_TIMEOUT_BACKSTOP_GRACE_SECONDS + 3);
            $this->assertTrue(\pmssUserWatchdogBackoffActive('fixtur02', 'slskd'));
            $this->assertTrue(\pmssToggleAppBootstrapRun('true', 'fixtur03', 'slskd'));
        });
    }

    public function testCatalogIsPureDataAndKeepsLegacyValues(): void
    {
        // ADR 0101: the catalog returns inert rows, and root requires the file, so it may hold no code.
        $source = $this->pmssReadRepoFile('etc/skel/www/toggleAppCatalog.php');
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) $this->assertFalse(in_array($token[0], array(T_FUNCTION, T_VARIABLE), true));
            else $this->assertFalse($token === '`');
        }
        $this->assertFalse((bool) preg_match('/\bfn\s*\(/', $source));
        $catalog = require $this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php');
        $this->assertSame(array('slskd', 'copyparty', 'qui', 'scryer'), array_keys($catalog));
        $this->assertSame(array('.slskdEnable', '.config/slskd/slskd.yml', array('slskd-peer')),
            array($catalog['slskd']['enable'], $catalog['slskd']['config'], $catalog['slskd']['extraPortServices']));
        $this->assertSame(array('.copypartyEnable', '.config/copyparty/copyparty.conf', array()),
            array($catalog['copyparty']['enable'], $catalog['copyparty']['config'], $catalog['copyparty']['extraPortServices']));
        $this->assertSame('.config/slskd/slskd.env', $catalog['slskd']['ownerEnv']);
        $this->assertSame('Soulseek client. Set your Soulseek account and shared folders in Configure.', $catalog['slskd']['description']);
        $this->assertSame("nohup 'python3' '/usr/local/bin/copyparty-sfx.py' '-c' '/home/fixtur01/.config/copyparty/copyparty.conf'",
            \pmssToggleAppLaunchCommand($catalog['copyparty'], '/home/fixtur01/'.$catalog['copyparty']['config'], '/home/fixtur01'));
        $this->assertSame(array('.config/slskd/slskd.yml' => "web:\n  port: 23001\n  ip_address: 127.0.0.1\n  https:\n    disabled: true\n  url_base: /user-fixtur01/slskd\n  authentication:\n    disabled: false\n    username: fixtur01\n    password: secret\nsoulseek:\n  listen_ip_address: 0.0.0.0\n  listen_port: 23002\n"),
            \pmssToggleAppConfigs('slskd', 'fixtur01', '/home/fixtur01', 23001, 'secret', 23002));
        $this->assertSame(array('.config/copyparty/copyparty.conf' => "[global]\n  i: 127.0.0.1\n  p: 23001\n  rp-loc: /user-fixtur01/copyparty\n  xff-hdr: X-Forwarded-For\n  xff-src: 127.0.0.1\n  xf-proto: X-PMSS-Forwarded-Proto\n  rproxy: -1\n\n[accounts]\n  fixtur01: secret\n\n[/]\n  /home/fixtur01/data\n  accs:\n    A: fixtur01\n"),
            \pmssToggleAppConfigs('copyparty', 'fixtur01', '/home/fixtur01', 23001, 'secret', 0));
        $expectedProxy = <<<'PROXY'
# PMSS-managed: {LABEL} reverse proxy.

$HTTP["url"] == "/user-fixtur01/{ID}" {
  url.redirect = ( "" => "/user-fixtur01/{ID}/" )
}

$HTTP["url"] =~ "^/user-fixtur01/{ID}/" {
{AUTH_HEADER}{SCHEME_HEADERS}  proxy.server = ( "" => ( (
    "host" => "127.0.0.1",
    "port" => 23001
  ) ) ),
  proxy.forwarded = ( "for" => 1,
                      "host" => 1,
                      "by" => 1
  ),
  proxy.header = (
      "upgrade" => "enable"
  )
}

PROXY;
        $schemeHeaders = <<<'SCHEME'
  $HTTP["scheme"] == "http" {
    setenv.set-request-header = ( "X-PMSS-Forwarded-Proto" => "http", "Authorization" => "" )
  }
  $HTTP["scheme"] == "https" {
    setenv.set-request-header = ( "X-PMSS-Forwarded-Proto" => "https", "Authorization" => "" )
  }
SCHEME;
        foreach ($catalog as $app => $row) {
            $this->assertSame(array('.pmss/apps/'.$app.'.secured', '.pmss/apps/'.$app.'.state',
                '.pmss/apps/'.$app.'.restart', '.pmss/apps/'.$app.'.login'),
                array($row['securedMarker'], $row['stateFile'], $row['restartFile'], $row['loginFile']));
            $authHeader = $app === 'qui' ? '' : '  setenv.set-request-header = ( "Authorization" => "" )'."\n";
            if ($app === 'scryer' || $app === 'slskd') {
                // Bearer rows (ADR 0111): the panel gate stays; Bearer needs the panel session cookie.
                $authHeader = '  $REQUEST_HEADER["Authorization"] =~ "^Basic " {'."\n"
                    .'    setenv.set-request-header = ( "Authorization" => "" )'."\n  }\n"
                    .'  $REQUEST_HEADER["Authorization"] =~ "^Bearer " {'."\n"
                    .'    $REQUEST_HEADER["Cookie"] !~ "(^|; *)pmss_panel_session=" {'."\n"
                    .'      url.access-deny = ( "" )'."\n    }\n  }\n"
                    .'  $REQUEST_HEADER["Cookie"] !~ "(^|; *)pmss_panel_session=" {'."\n"
                    .'    $REQUEST_HEADER["Accept"] =~ "text/html" {'."\n"
                    .'      url.redirect-code = 302'."\n"
                    .'      url.redirect = ( "" => "/user-fixtur01/panelSessionLogin.php?return=/user-fixtur01/'.$app.'/" )'."\n    }\n  }\n";
            }
            $this->assertSame(str_replace(array('{LABEL}', '{ID}', '{AUTH_HEADER}', '{SCHEME_HEADERS}'),
                array($row['label'], $app, $authHeader, $app === 'copyparty' ? $schemeHeaders."\n" : ''), $expectedProxy)."\n",
                \pmssLighttpdManagedProxyFragment($app, 'fixtur01', 23001));
        }
    }

    public function testCopypartyLegacySchemeConfigConvergesOnceWithPrivateCredentials(): void
    {
        $home = $this->pmssMakeTempDir('toggle-scheme-');
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function () use ($home): void {
            $proxy = \pmssLighttpdManagedProxyFragment('copyparty', 'fixtur01', 23001);
            $bootstrap = static function () use ($home, $proxy): bool {
                return \pmssToggleAppBootstrap('copyparty', 'fixtur01', $home, 23001, $proxy);
            };
            $this->assertTrue($bootstrap());
            $path = $home.'/.config/copyparty/copyparty.conf';
            $login = $home.'/.pmss/apps/copyparty.login';
            $oldLogin = file_get_contents($login);
            // Model the prior generated config, keeping its existing service credential.
            file_put_contents($path, str_replace("  xff-src: 127.0.0.1\n  xf-proto: X-PMSS-Forwarded-Proto\n", '', file_get_contents($path)));
            $this->assertTrue($bootstrap());
            $config = file_get_contents($path);
            $this->assertStringContainsAllStrings(["  xff-src: 127.0.0.1\n", "  xf-proto: X-PMSS-Forwarded-Proto\n", "  rproxy: -1\n"], $config);
            $this->assertStringNotContainsString('allow-csrf', $config);
            $credentials = file_get_contents($login);
            $this->assertTrue($oldLogin !== $credentials);
            $this->assertStringNotContainsString(explode("\n", trim($credentials))[1], $proxy);
            clearstatcache();
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(0600, fileperms($login) & 0777);
            $this->assertTrue($bootstrap());
            $this->assertSame($credentials, file_get_contents($login));
            $this->assertSame($config, file_get_contents($path));
        });
    }

    public function testSlskdOwnerEnvironmentLaunchPreservesQuotedValuesAndManagedPrecedence(): void
    {
        $home = $this->pmssMakeTempDir("toggle-owner-'quote-");
        $values = array("network 'name", 'network $" secret', $home.'/music one;'.$home.'/music two');
        $contents = '';
        foreach (array_combine(array('SLSKD_SLSK_USERNAME', 'SLSKD_SLSK_PASSWORD', 'SLSKD_SHARED_DIR'), $values) as $key => $value) {
            $contents .= $key.'='.escapeshellarg($value)."\n";
        }
        $path = $this->pmssWriteFile($home.'/.config/slskd/slskd.env', $contents, 0700);
        chmod($path, 0600);
        $this->assertSame($values, $this->slskdOwnerEnvironmentLaunch($home));
        // If a future app combines both sources, managed environment must win.
        $this->pmssWriteFile($home.'/.config/slskd/slskd.yml', "SLSKD_SLSK_USERNAME='managed'\n");
        $this->assertSame(array('managed', $values[1], $values[2]), $this->slskdOwnerEnvironmentLaunch($home, true));
        $this->assertSame($contents, file_get_contents($path));
        $this->assertSame(0600, fileperms($path) & 0777);
    }

    public function testPanelWrittenSlskdEnvIsSourcedByLoader(): void
    {
        $home = $this->pmssEnsureDir($this->pmssMakeTempDir("toggle-panel-'quote-").'/exampleu');
        $this->pmssWriteFile($home.'/.lighttpd/.htpasswd', 'exampleu:'.crypt('secret', '$6$rounds=5000$pmssconfigure$')."\n");
        $values = array("network 'name", 'network \'$" ; $(touch forbidden) `id` \\ secret',
            $this->pmssEnsureDir($home.'/music one').';'.$this->pmssEnsureDir($home.'/music \'$" two'));
        $result = \pmssConfigureActionApply($home, 'slskdSettings', array('password' => 'secret',
            'username' => $values[0], 'soulseekPassword' => $values[1], 'sharedDir' => $values[2]));
        $this->assertTrue($result['ok']);
        $this->assertSame($values, $this->slskdOwnerEnvironmentLaunch($home));
        $this->assertFalse(file_exists($home.'/forbidden'));
    }

    public function testSlskdOptionalOwnerEnvironmentSkipsUnsafeOrMalformedFiles(): void
    {
        foreach (array('missing', 'empty', 'malformed', 'public', 'readonly', 'symlink', 'directory') as $case) {
            $home = $this->pmssMakeTempDir('toggle-owner-'.$case.'-');
            $path = $home.'/.config/slskd/slskd.env';
            if ($case !== 'missing') {
                $this->pmssWriteFile($path, $case === 'malformed' ? "SLSKD_SLSK_PASSWORD='unfinished\n"
                    : ($case === 'empty' ? '' : "SLSKD_SLSK_USERNAME='unexpected'\n"), 0700);
                chmod($path, $case === 'public' ? 0644 : ($case === 'readonly' ? 0400 : 0600));
                if ($case === 'symlink') {
                    rename($path, $path.'.target');
                    symlink($path.'.target', $path);
                } elseif ($case === 'directory') {
                    unlink($path);
                    mkdir($path, 0700);
                }
            }
            $this->assertSame(array('', '', ''), $this->slskdOwnerEnvironmentLaunch($home), $case);
        }
    }

    public function testSlskdBootstrapPreservesOwnerSettingsAndStillRepairsManagedConfig(): void
    {
        $home = $this->pmssMakeTempDir('toggle-owner-bootstrap-');
        $this->pmssWithEnv(array('PMSS_TEST_MODE' => '1'), function () use ($home): void {
            $proxy = \pmssLighttpdManagedProxyFragment('slskd', 'fixtur02', 23001);
            $bootstrap = static function () use ($home, $proxy): bool {
                return \pmssToggleAppBootstrap('slskd', 'fixtur02', $home, 23001, $proxy, 23002);
            };
            $this->assertTrue($bootstrap());
            $owner = $home.'/.config/slskd/slskd.env';
            $this->assertFalse(file_exists($owner));
            $config = $home.'/.config/slskd/slskd.yml';
            $login = $home.'/.pmss/apps/slskd.login';
            $managed = file_get_contents($config);
            $credentials = file_get_contents($login);
            foreach (array('first', 'edited') as $value) {
                $contents = "SLSKD_SLSK_USERNAME='{$value}'\nSLSKD_SHARED_DIR='/music'\n";
                $this->pmssWriteFile($owner, $contents);
                chmod($owner, 0600);
                $inode = fileinode($owner);
                for ($cycle = 0; $cycle < 2; $cycle++) $this->assertTrue($bootstrap());
                clearstatcache();
                $this->assertSame($contents, file_get_contents($owner));
                $this->assertSame($inode, fileinode($owner));
                $this->assertSame(0600, fileperms($owner) & 0777);
                $this->assertSame($credentials, file_get_contents($login));
                $this->assertSame($managed, file_get_contents($config));
            }
            // The new settings channel must not make exact-byte security validation unreachable.
            file_put_contents($config, "web:\n  authentication:\n    disabled: true\n");
            $this->assertTrue($bootstrap());
            $this->assertTrue($credentials !== file_get_contents($login));
            $this->assertSame($contents, file_get_contents($owner));
            $this->assertSame(\pmssToggleAppConfigs('slskd', 'fixtur02', $home, 23001,
                explode("\n", trim(file_get_contents($login)))[1], 23002)['.config/slskd/slskd.yml'], file_get_contents($config));
        });
    }

    /** Execute the real launch shell with a harmless stand-in for the app. */
    private function slskdOwnerEnvironmentLaunch(string $home, bool $managed = false): array
    {
        $row = (require $this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php'))['slskd'];
        $keys = array('SLSKD_SLSK_USERNAME', 'SLSKD_SLSK_PASSWORD', 'SLSKD_SHARED_DIR');
        $row['launch'] = array(PHP_BINARY, '-r', 'echo json_encode(array_map("strval", array_map("getenv", '.var_export($keys, true).')));');
        $row['workingDirectory'] = '{home}';
        $row['sourceEnv'] = $managed;
        $command = \pmssToggleAppLaunchCommand($row, $home.'/'.$row['config'], $home);
        $this->assertStringNotContainsString('network $" secret', $command);
        $result = $this->pmssExecShellCommand($command.' </dev/null', array_fill_keys($keys, ''));
        $this->assertSame(0, $result['rc'], $result['output']);
        return $this->pmssDecodeJsonArray($result['output']);
    }

    public function testRootCatalogGuardRefusesUnsafeFilesAndDirectories(): void
    {
        $dir = $this->pmssMakeTempDir('toggle-catalog-', 0700);
        $path = $dir.'/catalog.php';
        copy($this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php'), $path);
        chmod($path, 0600);
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1', 'PMSS_TOGGLE_APP_CATALOG_PATH' => $path], function () use ($path, $dir): void {
            $this->assertSame(array('slskd', 'copyparty', 'qui', 'scryer'), array_keys(\pmssToggleAppCatalogRead()));
            chmod($path, 0660);
            $this->assertThrowsRuntime(static function (): void { \pmssToggleAppCatalogRead(); });
            chmod($path, 0600);
            chmod($dir, 0770);
            $this->assertThrowsRuntime(static function (): void { \pmssToggleAppCatalogRead(); });
            chmod($dir, 0700);
            $link = $dir.'/link.php';
            symlink($path, $link);
            putenv('PMSS_TOGGLE_APP_CATALOG_PATH='.$link);
            $this->assertThrowsRuntime(static function (): void { \pmssToggleAppCatalogRead(); });
            $cron = $this->pmssRunRepoPhpScriptCommand('scripts/cron/checkToggleApps.php', array(),
                array('PMSS_TEST_MODE' => '1', 'PMSS_TOGGLE_APP_CATALOG_PATH' => $link));
            $this->assertSame(1, $cron['rc']);
            $this->assertStringContainsString('Unsafe toggle-app catalog', $cron['output']);
            $directoryLink = $dir.'-link';
            symlink($dir, $directoryLink);
            putenv('PMSS_TOGGLE_APP_CATALOG_PATH='.$directoryLink.'/catalog.php');
            $this->assertThrowsRuntime(static function (): void { \pmssToggleAppCatalogRead(); });
        });
    }

    public function testSingleCronAndCatalogOnlyWiring(): void
    {
        $cron = $this->pmssReadRepoFile('etc/seedbox/config/root.cron');
        $this->assertSame(1, substr_count($cron, 'checkToggleApps.php'));
        $this->assertFalse((bool) preg_match('/check(?:Slskd|Copyparty)Instances/', $cron));
    }

    public function testAppIdsStayInCatalogRenderersAndCompatibilityShims(): void
    {
        $paths = array_merge(glob($this->pmssRepoPath('etc/skel/www/*.php')) ?: array(),
            glob($this->pmssRepoPath('scripts/cron/*.php')) ?: array(),
            array($this->pmssRepoPath('scripts/lib/user/toggleApp.php'),
                $this->pmssRepoPath('scripts/lib/lighttpd/proxyFragments.php'),
                $this->pmssRepoPath('scripts/terminateUser.php')));
        foreach ($paths as $path) {
            if (in_array(basename($path), array('toggleAppCatalog.php', 'toggleAppRuntime.php', 'slskd.php', 'copyparty.php', 'configureAppOwnerSettings.php'), true)) continue;
            // DroppedNeedle's description names slskd as the client it drives; that is display copy, not wiring.
            $source = str_replace('drive your own slskd or SABnzbd', '', (string) file_get_contents($path));
            $this->assertFalse((bool) preg_match('/slskd|copyparty/i', $source), $path);
        }
    }

    public function testEndpointRejectsUnknownIdsBeforeWritingAndStartsKnownId(): void
    {
        $this->pmssWithCustomerPanelRender(function (string $home): void {
            foreach (array('unknown', '../x', 'slskd') as $app) {
                $php = '$_SERVER["REQUEST_METHOD"]="POST";'
                    .'$_SERVER["HTTP_X_REQUESTED_WITH"]="XMLHttpRequest";'
                    .'$_GET["app"]='.var_export($app, true).';$_GET["action"]="start";'
                    .'$pmssToggleAppModulePaths=array('.var_export($home.'/www/toggleApp.php', true).');'
                    .'register_shutdown_function(function(){echo "HTTP=".(http_response_code() ?: 200);});'
                    .'require '.var_export($home.'/www/toggleApp.php', true).';';
                $result = $this->pmssExecShellCommand('cd '.escapeshellarg($home.'/www').' && '.$this->pmssBuildInlinePhpCommand($php));
                $this->assertSame(0, $result['rc'], $result['output']);
                $this->assertStringContainsString($app === 'slskd' ? 'HTTP=200' : 'HTTP=404', $result['output']);
                if ($app !== 'slskd') $this->assertFalse(is_file($home.'/.slskdEnable'));
            }
            $this->assertTrue(is_file($home.'/.slskdEnable'));
            $this->assertSame("not secured\n", file_get_contents($home.'/.pmss/apps/slskd.state'));
        });
    }

    /** Run the customer endpoint for one app and action; the module list stands in for the lighttpd Lua module being present or not. */
    private function pmssRunToggleEndpoint(string $home, string $app, string $action, array $modulePaths): array
    {
        $php = '$_SERVER["REQUEST_METHOD"]="POST";'
            .'$_SERVER["HTTP_X_REQUESTED_WITH"]="XMLHttpRequest";'
            .'$_GET["app"]='.var_export($app, true).';$_GET["action"]='.var_export($action, true).';'
            .'$pmssToggleAppModulePaths='.var_export($modulePaths, true).';'
            .'register_shutdown_function(function(){echo "HTTP=".(http_response_code() ?: 200);});'
            .'require '.var_export($home.'/www/toggleApp.php', true).';';
        $result = $this->pmssExecShellCommand('cd '.escapeshellarg($home.'/www').' && '.$this->pmssBuildInlinePhpCommand($php));
        $this->assertSame(0, $result['rc'], $result['output']);
        return $result;
    }

    public function testBearerAppIsRefusedOnAHostWithoutTheLuaModuleAndNothingIsWritten(): void
    {
        $catalog = require $this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php');
        $this->pmssWithCustomerPanelRender(function (string $home) use ($catalog): void {
            foreach (array('slskd' => 'slskd', 'scryer' => 'Scryer') as $app => $label) {
                $result = $this->pmssRunToggleEndpoint($home, $app, 'start', array());
                $this->assertStringContainsString('HTTP=409', $result['output'], $app);
                $body = preg_match('/(\{.*\})/', $result['output'], $json) === 1 ? json_decode($json[1], true) : null;
                $this->assertTrue(is_array($body), $result['output']);
                $this->assertStringContainsString($label.' needs a server update first', $body['message']);
                $this->assertFalse(is_file($home.'/'.$catalog[$app]['enable']), $app.' marker must not be written');
                $this->assertFalse(is_file($home.'/'.$catalog[$app]['stateFile']), $app.' state must not be written');
            }
        });
    }

    public function testBearerAppStartsAndStopsNormallyWhereTheModuleIsPresentAndOtherAppsAreNeverRefused(): void
    {
        $this->pmssWithCustomerPanelRender(function (string $home): void {
            $present = array($home.'/www/toggleApp.php');
            $result = $this->pmssRunToggleEndpoint($home, 'scryer', 'start', $present);
            $this->assertStringContainsString('HTTP=200', $result['output']);
            $this->assertTrue(is_file($home.'/.scryerEnable'));
            // Turning it off is never refused, module or not, so a customer can always clean up.
            $result = $this->pmssRunToggleEndpoint($home, 'scryer', 'disable', array());
            $this->assertStringContainsString('HTTP=200', $result['output']);
            clearstatcache();
            $this->assertFalse(is_file($home.'/.scryerEnable'), $result['output']);
            // An app that does not sign in with a Bearer token has no use for the module.
            $result = $this->pmssRunToggleEndpoint($home, 'copyparty', 'start', array());
            $this->assertStringContainsString('HTTP=200', $result['output']);
            $this->assertTrue(is_file($home.'/.copypartyEnable'));
        });
    }

    public function testCustomerAndRootAgreeWhetherThisHostHasTheLuaModule(): void
    {
        $catalog = require $this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php');
        $this->assertSame(!\pmssLighttpdPanelSessionMagnetModuleLoadable(), \pmssToggleAppNeedsServerUpdate($catalog['scryer']));
        $this->assertFalse(\pmssToggleAppNeedsServerUpdate($catalog['qui'], array()));
    }

    public function testLegacySpecHasNoNewFields(): void
    {
        $this->assertSame(['processName' => 'demo', 'command' => 'true', 'userLogMessage' => 'start'],
            \pmssUserWatchdogServiceSpec('demo', 'true', 'start'));
        $spec = \pmssUserWatchdogServiceSpec('slskd', 'true', 'start', 'slskd',
            ['securedMarker' => '.pmss/apps/slskd.secured', 'crashLoop' => 'slskd']);
        $this->assertSame('slskd', $spec['crashLoop']);
    }

    public function testMissingAndUnsafeMarkerNeverQualify(): void
    {
        $home = $this->pmssMakeTempDir('toggle-marker-');
        $this->assertFalse(\pmssUserWatchdogSecuredMarkerPresent($home, '.pmss/apps/slskd.secured'));
        $this->pmssEnsureDir($home.'/.pmss/apps');
        $this->pmssWriteFile($home.'/.pmss/apps/slskd.secured', 'secured');
        $this->assertTrue(\pmssUserWatchdogSecuredMarkerPresent($home, '.pmss/apps/slskd.secured'));
        $this->assertFalse(\pmssUserWatchdogSecuredMarkerPresent($home, '../other'));
        $this->assertFalse(\pmssUserWatchdogSecuredMarkerPresent($home, '/etc/passwd'));
    }

    public function testFiveFailedStartsGiveUpAndRestartClearsGate(): void
    {
        $state = ['failures' => 0, 'pending' => false, 'restart' => ''];
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $state['pending'] = true;
            $state = \pmssUserWatchdogCrashTransition($state, false, '');
            $this->assertSame($attempt, $state['failures']);
        }
        $this->assertSame(5, $state['failures']);
        $state = \pmssUserWatchdogCrashTransition($state, false, 'slskd.restart.abc');
        $this->assertSame(0, $state['failures']);
        $this->assertFalse($state['pending']);
        $state['pending'] = true;
        $state = \pmssUserWatchdogCrashTransition($state, true, 'slskd.restart.abc');
        $this->assertSame(0, $state['failures']);
    }

    public function testCrashHistoryPersistsOutsideCustomerHome(): void
    {
        $dir = $this->pmssMakeTempDir('toggle-state-');
        $this->pmssWithEnv(['PMSS_TOGGLE_APP_STATE_DIR' => $dir], function () use ($dir): void {
            $state = ['failures' => 4, 'pending' => true, 'restart' => ''];
            $this->assertSame($state, \pmssUserWatchdogCrashState('fixtur02', 'slskd', $state));
            $this->assertSame($state, \pmssUserWatchdogCrashState('fixtur02', 'slskd'));
            $this->assertTrue(is_file($dir.'/fixtur02-slskd.json'));
            $this->assertTrue(!empty(\pmssUserWatchdogCrashState('bad-user', 'slskd')['storageError']));
        });
    }

    public function testRestartSignalChangesMetadataWithoutReadingMarker(): void
    {
        $home = $this->pmssMakeTempDir('toggle-restart-');
        $this->assertTrue(\pmssToggleAppRestartSignal('slskd', $home));
        $first = \pmssUserWatchdogRestartToken($home, 'slskd');
        $this->assertTrue($first !== '');
        $this->assertTrue(\pmssToggleAppRestartSignal('slskd', $home));
        $this->assertTrue(\pmssUserWatchdogRestartToken($home, 'slskd') !== $first);
    }

    public function testBootstrapWritesPrivateLoopbackConfigsAndLogin(): void
    {
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function (): void {
            foreach (['slskd', 'copyparty'] as $app) {
                $home = $this->pmssMakeTempDir('toggle-'.$app.'-');
                $proxy = \pmssLighttpdManagedProxyFragment($app, 'fixtur02', 23001);
                $this->assertTrue(\pmssToggleAppBootstrap($app, 'fixtur02', $home, 23001, $proxy, $app === 'slskd' ? 23002 : 0));
                $config = $home.'/.config/'.$app.'/'.($app === 'slskd' ? 'slskd.yml' : 'copyparty.conf');
                $login = $home.'/.pmss/apps/'.$app.'.login';
                $body = (string) file_get_contents($config);
                $credentials = (string) file_get_contents($login);
                $this->assertSame(0600, fileperms($config) & 0777);
                $this->assertSame(0600, fileperms($login) & 0777);
                $this->assertStringContainsString('127.0.0.1', $body);
                $this->assertStringContainsString('/user-fixtur02/'.$app, $body);
                $this->assertStringContainsString('fixtur02', $credentials);
                $this->assertStringNotContainsString('slskd\nslskd', $credentials);
                $this->assertTrue((bool) preg_match('/fixtur02\\n[a-f0-9]{48}\\n/', $credentials));
                $this->assertTrue(is_file($home.'/.pmss/apps/'.$app.'.secured'));
                $this->assertStringContainsString('^/user-fixtur02/'.$app.'/', (string) file_get_contents($home.'/.lighttpd/custom.d/pmss-'.$app.'.conf'));
                if ($app === 'slskd') {
                    $this->assertStringContainsString('disabled: true', $body);
                    $this->assertStringContainsString('authentication:', $body);
                    $this->assertStringContainsString("soulseek:\n  listen_ip_address: 0.0.0.0\n  listen_port: 23002\n", $body);
                    $this->assertStringNotContainsString('50300', $body);
                } else {
                    $this->assertStringContainsString('rp-loc: /user-fixtur02/copyparty', $body);
                    $this->assertStringContainsString("[/]\n  {$home}/data\n  accs:\n    A: fixtur02", $body);
                }
            }
        });
    }

    public function testWatchdogReloadsRegeneratedLoginOnceWithoutCountingACrash(): void
    {
        $root = $this->pmssMakeTempDir('toggle-regeneration-');
        $script = <<<'PHP'
namespace ToggleRegenerationFixture;
function pmssCustomerNativeStop(array $binaries): void {
    $GLOBALS['stops'][] = [$binaries, file_get_contents($GLOBALS['config'])];
    $GLOBALS['running'] = false;
}
function pmssUserWatchdogCommandRun($command, $seconds, $user, $service): array {
    if ($command === 'exec </dev/null >/dev/null 2>&1; start-app') { $GLOBALS['starts']++; $GLOBALS['running'] = true; }
    return ['rc' => 0];
}
function pmssUserLog($user, $message): void {}
PHP;
        // Catalog callbacks name global renderers even when bootstrap is namespaced.
        $script .= 'require_once '.var_export($this->pmssRepoPath('etc/skel/www/toggleAppRuntime.php'), true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/toggleAppRuntime.php', 'ToggleRegenerationFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdog.php', 'ToggleRegenerationFixture', ['watchdogPolicy.php']);
        $script .= '$root = '.var_export($root, true).';';
        $script .= <<<'PHP'
putenv('PMSS_TEST_MODE=1');
putenv('PMSS_HOME_DIR='.$root.'/home');
putenv('PMSS_RUNTIME_DIR='.$root.'/runtime');
putenv('PMSS_TOGGLE_APP_STATE_DIR='.$root.'/state');
$home = $root.'/home/fixture';
$proxy = 'proxy';
$GLOBALS['starts'] = 0;
$GLOBALS['stops'] = [];
$GLOBALS['running'] = true;
$bootstrap = static function (bool $restart = false) use ($home, $proxy): bool {
    return pmssToggleAppBootstrap('copyparty', 'fixture', $home, 23001, $proxy, 0, $restart);
};
$initial = $bootstrap();
$login = $home.'/.pmss/apps/copyparty.login';
$oldLogin = file_get_contents($login);
$GLOBALS['config'] = $home.'/.config/copyparty/copyparty.conf';
file_put_contents($GLOBALS['config'], 'mismatch');
pmssUserWatchdogCrashState('fixture', 'copyparty', ['failures' => 4, 'pending' => true, 'restart' => '']);
$spec = pmssUserWatchdogServiceSpec('copyparty', static function () use ($bootstrap): string {
    return $bootstrap(true) ? 'start-app' : '';
}, 'start', '', ['securedMarker' => '.pmss/apps/copyparty.secured', 'crashLoop' => 'copyparty']);
$cycles = [];
for ($cycle = 0; $cycle < 3; $cycle++) {
    ob_start();
    pmssUserWatchdogEnsureServices('fixture', [$spec], ['copyparty' => $GLOBALS['running']]);
    ob_end_clean();
    $cycles[] = [count($GLOBALS['stops']), $GLOBALS['starts'], pmssUserWatchdogCrashState('fixture', 'copyparty')];
}
echo json_encode([$initial, $GLOBALS['stops'], $cycles, $oldLogin !== file_get_contents($login),
    pmssUserWatchdogRestartToken($home, 'copyparty'), $bootstrap(true), file_get_contents($login),
    file_get_contents($GLOBALS['config'])]);
PHP;
        list($initial, $stops, $cycles, $rotated, $token, $unchanged, $login, $config) = $this->pmssRunInlinePhpJson($script);
        $this->assertTrue($initial);
        $this->assertSame([[['/usr/local/bin/copyparty-sfx.py'], 'mismatch']], $stops);
        $this->assertTrue($rotated);
        $this->assertTrue($unchanged);
        $this->assertTrue($token !== '');
        foreach (array(false, true, false) as $cycle => $pending) {
            $this->assertSame([1, $cycle === 0 ? 0 : 1, ['failures' => 0, 'pending' => $pending, 'restart' => $token]], $cycles[$cycle]);
        }
        $this->assertStringContainsString(explode("\n", trim($login))[1], $config);
    }

    /** The root side starts the app through the account's own bootstrap and asks it to restart when its login was regenerated. */
    public function testRootBootstrapAsksTheAccountToRestartOnChange(): void
    {
        // The account has no record in this empty store, so the Bearer-app opt-in step has nothing to write.
        $script = 'namespace ToggleBootstrapFixture; putenv("PMSS_CONFIG_DIR='.$this->pmssMakeTempDir('toggle-empty-config-', 0700).'"); $GLOBALS["commands"] = [];'
            .'function pmssUserWatchdogBackoffActive($user, $app) { return false; }'
            .'function pmssPortManagerAssignServicePort($user, $service) { return 23001; }'
            .'function pmssBuildUserServiceShellCommand($user, $command) { return $command; }'
            .'function pmssUserWatchdogCommandRun($command, $seconds, $user, $service) { $GLOBALS["commands"][] = $command; return ["rc" => 0]; }'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/toggleApp.php', 'ToggleBootstrapFixture')
            .'echo json_encode([pmssToggleAppPrepare("fixtur01", "slskd"), $GLOBALS["commands"]]);';
        [$prepared, $commands] = $this->pmssRunInlinePhpJson($script);
        $this->assertTrue($prepared);
        $this->assertSame(1, count($commands));
        $this->assertMatches('~/home/fixtur01/www/toggleAppRuntime\.php\W+bootstrap\W+slskd\W+23001\W~', $commands[0]);
        $this->assertMatches('~ --restart-on-change\W[\s\S]*>/dev/null 2>&1$~', $commands[0]);
    }

    public function testBootstrapRestartOptInPreservesGuardsAndRetriesFailedSignal(): void
    {
        $root = $this->pmssMakeTempDir('toggle-regeneration-guards-');
        $script = <<<'PHP'
namespace ToggleRegenerationGuardFixture;
function pmssCustomerNativeStop(array $binaries): void { $GLOBALS['stops']++; }
PHP;
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/watchdog.php'), true).';';
        $script .= 'require_once '.var_export($this->pmssRepoPath('etc/skel/www/toggleAppRuntime.php'), true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/toggleAppRuntime.php', 'ToggleRegenerationGuardFixture');
        $script .= '$home = '.var_export($root, true).';';
        $script .= <<<'PHP'
putenv('PMSS_TEST_MODE=1');
$GLOBALS['stops'] = 0;
$bootstrap = static function ($port = 23001, $restart = true) use ($home): bool {
    return pmssToggleAppBootstrap('copyparty', 'fixture', $home, $port, 'proxy', 0, $restart);
};
$invalid = $bootstrap(1);
$first = $bootstrap();
$token = \pmssUserWatchdogRestartToken($home, 'copyparty');
$unchanged = $bootstrap();
$sameToken = $token === \pmssUserWatchdogRestartToken($home, 'copyparty');
$config = $home.'/.config/copyparty/copyparty.conf';
chmod($config, 0644);
clearstatcache();
$repaired = $bootstrap();
$changedToken = $token !== \pmssUserWatchdogRestartToken($home, 'copyparty');
$restart = $home.'/.pmss/apps/copyparty.restart';
unlink($restart);
mkdir($restart);
file_put_contents($config, 'mismatch');
$failed = $bootstrap();
$unsecured = !is_file($home.'/.pmss/apps/copyparty.secured');
rmdir($restart);
$retry = $bootstrap();
file_put_contents($config, 'legacy mismatch');
$legacy = $bootstrap(23001, false);
echo json_encode([$invalid, $first, $unchanged, $sameToken, $repaired, $changedToken,
    $failed, $unsecured, $retry, $legacy, $GLOBALS['stops']]);
PHP;
        $this->assertSame([false, true, true, true, true, true, false, true, true, true, 4], $this->pmssRunInlinePhpJson($script));
    }

    public function testSlskdNeedsItsOwnPeerPort(): void
    {
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function (): void {
            $home = $this->pmssMakeTempDir('toggle-peer-');
            $proxy = \pmssLighttpdManagedProxyFragment('slskd', 'fixtur02', 23001);
            $this->assertFalse(\pmssToggleAppBootstrap('slskd', 'fixtur02', $home, 23001, $proxy));
            $this->assertFalse(\pmssToggleAppBootstrap('slskd', 'fixtur02', $home, 23001, $proxy, 23001));
            $this->assertFalse(is_file($home.'/.pmss/apps/slskd.secured'));
        });
    }

    public function testQuiCliSecuresOnlyAfterAccountExists(): void
    {
        $home = $this->pmssMakeTempDir('toggle-qui-');
        $fixture = $home.'/qui-fixture';
        $this->pmssWriteFile($fixture, <<<'PHP'
#!/usr/bin/env php
<?php
$config = $argv[3] ?? '';
file_put_contents(getenv('PMSS_TEST_QUI_LOG'), json_encode($argv)."\n", FILE_APPEND);
$password = stream_get_contents(STDIN);
file_put_contents(getenv('PMSS_TEST_QUI_STDIN'), $password);
if (getenv('PMSS_TEST_QUI_MODE') === 'fail') exit(2);
if (in_array(getenv('PMSS_TEST_QUI_MODE'), array('exists', 'exists-zero', 'change-fail'), true) && $argv[1] === 'create-user') {
    fwrite(getenv('PMSS_TEST_QUI_MODE') === 'exists' ? STDERR : STDOUT, 'User account already exists. Only one user account is allowed.');
    exit(getenv('PMSS_TEST_QUI_MODE') === 'exists' ? 1 : 0);
}
if (getenv('PMSS_TEST_QUI_MODE') === 'change-fail') exit(2);
file_put_contents($config.'/qui.db', hash('sha256', $password));
PHP
        );
        chmod($fixture, 0700);
        $previous = $this->pmssCaptureEnv(['PMSS_TEST_MODE']);
        putenv('PMSS_TEST_MODE=1');
        putenv('PMSS_TEST_QUI_BINARY='.$fixture);
        putenv('PMSS_TEST_QUI_LOG='.$home.'/argv.log');
        putenv('PMSS_TEST_QUI_STDIN='.$home.'/stdin');
        $proxy = \pmssLighttpdManagedProxyFragment('qui', 'fixtur01', 23001);
        try {
            $this->assertTrue(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
            $config = $home.'/.config/qui/config.toml';
            $secretFile = $home.'/.pmss/apps/qui.session-secret';
            $secret = file_get_contents($secretFile);
            $this->assertSame(1, preg_match('/^[a-f0-9]{64}$/D', $secret));
            $this->assertSame(0600, fileperms($secretFile) & 0777);
            $this->assertSame("host = \"127.0.0.1\"\nport = 23001\nbaseUrl = \"/user-fixtur01/qui/\"\nsessionSecret = \"{$secret}\"\ncheckForUpdates = false\ndisableSelfUpdate = true\n", file_get_contents($config));
            $this->assertSame(0600, fileperms($config) & 0777);
            $login = $home.'/.pmss/apps/qui.login';
            $this->assertSame(0600, fileperms($login) & 0777);
            $this->assertSame(explode("\n", trim(file_get_contents($login)))[1]."\n", file_get_contents($home.'/stdin'));
            $initialLogin = file_get_contents($login);
            $this->assertStringNotContainsString($secret, $initialLogin);
            $this->assertTrue(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
            $this->assertSame($secret, file_get_contents($secretFile));
            $this->assertSame($initialLogin, file_get_contents($login));
            $this->assertSame(1, count(file($home.'/argv.log')));
            // A config mode repair keeps the existing database and must rotate its password too.
            foreach (array('exists-zero', 'exists') as $cycle => $mode) {
                $previousLogin = file_get_contents($login);
                chmod($config, 0644);
                clearstatcache();
                putenv('PMSS_TEST_QUI_MODE='.$mode);
                $this->assertTrue(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
                $credentials = file_get_contents($login);
                $this->assertTrue($previousLogin !== $credentials);
                $password = explode("\n", trim($credentials))[1]."\n";
                $this->assertSame(hash('sha256', $password), file_get_contents($home.'/.config/qui/qui.db'));
                $commands = array_map('json_decode', file($home.'/argv.log', FILE_IGNORE_NEW_LINES));
                $this->assertSame(3 + 2 * $cycle, count($commands));
                $this->assertSame(array('create-user', 'change-password'), array($commands[count($commands) - 2][1], $commands[count($commands) - 1][1]));
                foreach ($commands as $command) $this->assertFalse(in_array(trim($password), $command, true));
                $this->assertSame(0600, fileperms($login) & 0777);
                $this->assertSame(0600, fileperms($config) & 0777);
                $this->assertTrue(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
                $this->assertSame($credentials, file_get_contents($login));
                $this->assertSame($secret, file_get_contents($secretFile));
                $this->assertStringContainsString('sessionSecret = "'.$secret.'"', file_get_contents($config));
                $this->assertSame(count($commands), count(file($home.'/argv.log')));
            }
            // Missing sidecar imports the current config's key even while the database is repaired.
            unlink($secretFile);
            unlink($home.'/.config/qui/qui.db');
            clearstatcache();
            putenv('PMSS_TEST_QUI_MODE=exists');
            $this->assertTrue(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
            $argv = file($home.'/argv.log', FILE_IGNORE_NEW_LINES);
            $this->assertSame(7, count($argv));
            $this->assertStringContainsString('change-password', $argv[6]);
            $this->assertSame($secret, file_get_contents($secretFile));
            $this->assertSame(0600, fileperms($secretFile) & 0777);
            $this->assertStringNotContainsString($secret, implode("\n", $argv));
            foreach ($argv as $line) $this->assertStringNotContainsString(explode("\n", trim(file_get_contents($login)))[1], $line);
            putenv('PMSS_TEST_QUI_MODE=change-fail');
            chmod($config, 0644);
            clearstatcache();
            $previousLogin = file_get_contents($login);
            $previousDb = file_get_contents($home.'/.config/qui/qui.db');
            $this->assertFalse(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
            $this->assertSame($previousLogin, file_get_contents($login));
            $this->assertSame($previousDb, file_get_contents($home.'/.config/qui/qui.db'));
            $this->assertFalse(is_file($home.'/.pmss/apps/qui.secured'));
            unlink($login);
            putenv('PMSS_TEST_QUI_MODE=fail');
            $this->assertFalse(\pmssToggleAppBootstrap('qui', 'fixtur01', $home, 23001, $proxy));
            $this->assertFalse(is_file($home.'/.pmss/apps/qui.secured'));
        } finally {
            $this->pmssRestoreEnvMap($previous);
            foreach (array('PMSS_TEST_QUI_BINARY', 'PMSS_TEST_QUI_LOG', 'PMSS_TEST_QUI_STDIN', 'PMSS_TEST_QUI_MODE') as $key) putenv($key);
        }
    }

    public function testQuiImportsExistingSessionSecretAndKeepsItDuringConfigRepair(): void
    {
        $secretFile = '.pmss/apps/qui.session-secret';
        $configFile = '.config/qui/config.toml';
        foreach (array('"migrated-key"' => 'migrated-key', "'literal-key'" => 'literal-key',
            '"  keep spaces  "' => '  keep spaces  ', json_encode('escaped"quote\\key') => 'escaped"quote\\key',
            '"key#with-comment" # comment' => 'key#with-comment') as $token => $secret) {
            $home = $this->pmssMakeTempDir('toggle-qui-import-');
            $this->pmssWriteFile($home.'/'.$configFile, "host = \"127.0.0.1\"\nsessionSecret = {$token}\n[other]\nsessionSecret = \"decoy\"\n");
            $configs = \pmssToggleAppConfigs('qui', 'fixtur01', $home, 23001, '', 0);
            $this->assertSame($secret, $configs[$secretFile]);
            foreach ($configs as $relative => $contents) $this->assertTrue(\pmssToggleAppPrivateWrite($home.'/'.$relative, $contents));
            $this->assertSame($configs, \pmssToggleAppConfigs('qui', 'fixtur01', $home, 23001, '', 0));
            // Saved key remains authoritative if the managed config is subsequently damaged.
            file_put_contents($home.'/'.$configFile, 'mismatch');
            $this->assertSame($configs, \pmssToggleAppConfigs('qui', 'fixtur01', $home, 23001, 'new-login', 0));
            $this->assertSame(0600, fileperms($home.'/'.$secretFile) & 0777);
        }
    }

    public function testQuiRefusesDamagedOrSymlinkedSessionSecretsWithoutReplacingThem(): void
    {
        foreach (array('', " \n", 'sessionSecret = ""', 'sessionSecret = 123',
            'sessionSecret = "unterminated', "sessionSecret = \"one\"\nsessionSecret = \"two\"") as $contents) {
            $home = $this->pmssMakeTempDir('toggle-qui-refuse-');
            $path = $home.'/'.(strpos($contents, 'sessionSecret') === 0 ? '.config/qui/config.toml' : '.pmss/apps/qui.session-secret');
            $this->pmssWriteFile($path, $contents);
            $this->assertSame(array(), \pmssToggleAppConfigs('qui', 'fixtur01', $home, 23001, '', 0));
            $this->assertSame($contents, file_get_contents($path));
        }
        foreach (array('.pmss/apps/qui.session-secret', '.config/qui/config.toml',
            '.pmss/apps', '.config/qui', '.pmss', '.config') as $relative) {
            $home = $this->pmssMakeTempDir('toggle-qui-symlink-');
            $target = $home.'/target';
            $this->pmssWriteFile($target, 'untouched');
            $this->pmssEnsureDir(dirname($home.'/'.$relative));
            symlink($target, $home.'/'.$relative);
            $this->assertSame(array(), \pmssToggleAppConfigs('qui', 'fixtur01', $home, 23001, '', 0));
            $this->assertSame('untouched', file_get_contents($target));
        }
    }

    public function testScryerWritesPrivateBootstrapFilesAndQuotedLaunch(): void
    {
        $home = $this->pmssMakeTempDir('toggle-scryer-');
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function () use ($home): void {
            $proxy = \pmssLighttpdManagedProxyFragment('scryer', 'fixtur01', 23001);
            $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23001, $proxy));
            $env = $home.'/.config/scryer/scryer.env';
            $password = $home.'/.pmss/apps/scryer.pw';
            $this->assertSame("SCRYER_BIND=127.0.0.1:23001\nSCRYER_BASE_PATH=/user-fixtur01/scryer\nSCRYER_AUTH_ENABLED=true\nSCRYER_ADMIN_USERNAME=fixtur01\nSCRYER_ADMIN_PASSWORD_FILE={$home}/.pmss/apps/scryer.pw\nSCRYER_DISABLE_DEFAULT_ADMIN=true\n", file_get_contents($env));
            $this->assertSame(0600, fileperms($env) & 0777);
            $this->assertSame(0600, fileperms($password) & 0777);
            $this->assertSame(explode("\n", trim(file_get_contents($home.'/.pmss/apps/scryer.login')))[1]."\n", file_get_contents($password));
            $row = (require $this->pmssRepoPath('etc/skel/www/toggleAppCatalog.php'))['scryer'];
            $launch = \pmssToggleAppLaunchCommand($row, "/home/fixtur01/a'b/.config/scryer/scryer.env", "/home/fixtur01/a'b");
            $shell = 'set -a; . '.escapeshellarg("/home/fixtur01/a'b/.config/scryer/scryer.env")
                .'; set +a; exec '.escapeshellarg('/opt/scryer/scryer').' '.escapeshellarg('--data-dir')
                .' '.escapeshellarg("/home/fixtur01/a'b/.local/share/scryer");
            // Scryer reads a relative dotenv path, so it must start in the account home, not root's cwd.
            $this->assertSame('cd '.escapeshellarg("/home/fixtur01/a'b").' && nohup '.escapeshellarg('/bin/sh').' -c '.escapeshellarg($shell), $launch);
        });
    }

    public function testScryerRepairKeepsTheSeededPasswordOnceItsDatabaseExists(): void
    {
        // Scryer seeds its admin only when it creates scryer.db; a rotated password would never sign in (#1242).
        $home = $this->pmssMakeTempDir('toggle-scryer-keep-');
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function () use ($home): void {
            $proxy = \pmssLighttpdManagedProxyFragment('scryer', 'fixtur01', 23001);
            $env = $home.'/.config/scryer/scryer.env';
            $pw = $home.'/.pmss/apps/scryer.pw';
            $login = $home.'/.pmss/apps/scryer.login';
            $secured = $home.'/.pmss/apps/scryer.secured';
            $store = $home.'/.local/share/scryer/scryer.db';
            $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23001, $proxy));
            // Before the first start there is no database: a repair may still pick a new seed.
            $fresh = file_get_contents($login);
            file_put_contents($env, "SCRYER_BIND=127.0.0.1:23001\n");
            $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23001, $proxy));
            $this->assertTrue($fresh !== file_get_contents($login));
            mkdir(dirname($store), 0700, true);
            file_put_contents($store, 'seeded');
            $seeded = file_get_contents($login);
            $repairs = array(
                'env bytes changed' => function () use ($env): void { file_put_contents($env, "SCRYER_BIND=127.0.0.1:23001\n"); },
                'password file mode' => function () use ($pw): void { chmod($pw, 0644); },
                'password file removed' => function () use ($pw): void { unlink($pw); },
                'secured marker removed' => function () use ($secured): void { unlink($secured); },
            );
            foreach ($repairs as $label => $drift) {
                $drift();
                clearstatcache();
                $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23001, $proxy), $label);
                clearstatcache();
                $this->assertSame($seeded, file_get_contents($login), $label);
                $this->assertSame(explode("\n", trim($seeded))[1]."\n", file_get_contents($pw), $label);
                $this->assertStringContainsString('SCRYER_DISABLE_DEFAULT_ADMIN=true', file_get_contents($env), $label);
                foreach (array($env, $pw, $login) as $path) $this->assertSame(0600, fileperms($path) & 0777, $label);
                $this->assertTrue(is_file($secured), $label);
            }
            // A new port rewrites the config and keeps the password.
            $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23005, \pmssLighttpdManagedProxyFragment('scryer', 'fixtur01', 23005)));
            $this->assertStringContainsString('SCRYER_BIND=127.0.0.1:23005', file_get_contents($env));
            $this->assertSame($seeded, file_get_contents($login));
            // Without a valid saved login there is nothing to keep; a symlinked store is not trusted.
            file_put_contents($login, "fixtur01\nnot-a-generated-password\n");
            chmod($login, 0600);
            $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23005, \pmssLighttpdManagedProxyFragment('scryer', 'fixtur01', 23005)));
            $rotated = file_get_contents($login);
            $this->assertSame(1, preg_match('/^fixtur01\n[a-f0-9]{48}\n$/D', $rotated));
            rename($store, $store.'.real');
            symlink($store.'.real', $store);
            chmod($pw, 0644);
            clearstatcache();
            $this->assertTrue(\pmssToggleAppBootstrap('scryer', 'fixtur01', $home, 23005, \pmssLighttpdManagedProxyFragment('scryer', 'fixtur01', 23005)));
            $this->assertTrue($rotated !== file_get_contents($login));
        });
    }

    public function testRepeatedBootstrapLeavesProxyAndMarkerUntouched(): void
    {
        // The watchdog bootstraps every cycle; a rewrite would make the lighttpd watchdog restart the account.
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function (): void {
            foreach (['slskd', 'copyparty'] as $app) {
                $home = $this->pmssMakeTempDir('toggle-idem-'.$app.'-');
                $proxy = \pmssLighttpdManagedProxyFragment($app, 'fixtur02', 23001);
                $peer = $app === 'slskd' ? 23002 : 0;
                $this->assertTrue(\pmssToggleAppBootstrap($app, 'fixtur02', $home, 23001, $proxy, $peer));
                $paths = [$home.'/.lighttpd/custom.d/pmss-'.$app.'.conf', $home.'/.pmss/apps/'.$app.'.secured',
                    $home.'/.config/'.$app.'/'.($app === 'slskd' ? 'slskd.yml' : 'copyparty.conf')];
                clearstatcache();
                $before = array_map(static function (string $path): array { $s = stat($path); return [$s['ino'], $s['mtime']]; }, $paths);
                $this->assertTrue(\pmssToggleAppBootstrap($app, 'fixtur02', $home, 23001, $proxy, $peer));
                clearstatcache();
                $after = array_map(static function (string $path): array { $s = stat($path); return [$s['ino'], $s['mtime']]; }, $paths);
                $this->assertSame($before, $after);
            }
        });
    }

    public function testDetachedLaunchReturnsWhileTheAppKeepsRunning(): void
    {
        // The watchdog passthru()s the start command and waits for EOF on its stdout pipe.
        // The app waits for a release file (bounded at ten seconds): the launch must return while it still waits.
        $dir = $this->pmssMakeTempDir('toggle-detach-');
        $marker = $dir.'/alive';
        $wait = '{ for i in $(seq 1 100); do [ -e '.escapeshellarg($dir.'/release').' ] && { touch '.escapeshellarg($marker).'; exit 0; }; sleep 0.1; done; touch '.escapeshellarg($dir.'/gave-up').'; }';
        $command = \pmssToggleAppDetachedGroup('true', $wait);
        $proc = proc_open('bash -c '.escapeshellarg($command), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertFalse(is_file($dir.'/gave-up'), 'the launch returned only after the app ended');
        $this->assertFalse(is_file($marker));
        touch($dir.'/release');
        for ($i = 0; $i < 50 && !is_file($marker); $i++) usleep(100000);
        $this->assertTrue(is_file($marker), 'the app kept running after the launch returned');
        // Files the app creates stay private even under a loose caller umask.
        $created = dirname($marker).'/created';
        exec('umask 022; bash -c '.escapeshellarg(\pmssToggleAppDetachedGroup('true', 'touch '.escapeshellarg($created))));
        for ($i = 0; $i < 50 && !is_file($created); $i++) usleep(100000);
        clearstatcache();
        $this->assertSame(0600, fileperms($created) & 0777);
    }

    public function testProxyRetainsPrefixAndSkeletonShipsEndpoints(): void
    {
        foreach (['slskd', 'copyparty'] as $app) {
            $proxy = \pmssLighttpdManagedProxyFragment($app, 'fixtur02', 23001);
            $this->assertStringContainsString('^/user-fixtur02/'.$app.'/', $proxy);
            $this->assertStringNotContainsString('map-urlpath', $proxy);
        }
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/root.cron', 'checkToggleApps.php');

        // The skeleton update delivers the endpoints, their runtime and the catalog to an account that already exists.
        $files = ['www/slskd.php', 'www/copyparty.php', 'www/toggleApp.php', 'www/toggleAppRuntime.php', 'www/toggleAppCatalog.php', 'www/configureAppOwnerSettings.php'];
        $home = $this->pmssMakeTempDir('pmss-toggle-delivery-home-');
        $skeleton = $this->pmssMakeTempDir('pmss-toggle-delivery-skel-');
        $this->pmssEnsureDir($home.'/fixtur02');
        foreach ($files as $file) {
            $this->pmssWriteFile($skeleton.'/'.$file, $this->pmssReadRepoFile('etc/skel/'.$file));
        }
        $this->pmssRunInlinePhp('require '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).'; require '.var_export($this->pmssRepoPath('scripts/lib/update/users.php'), true)
            .'; pmssUserApplySkeletonFiles(["user" => "fixtur02", "home" => getenv("PMSS_HOME_DIR")."/fixtur02"]);', ['PMSS_HOME_DIR' => $home, 'PMSS_SKEL_DIR' => $skeleton], '2>&1');
        foreach ($files as $file) {
            $this->assertSame($this->pmssReadRepoFile('etc/skel/'.$file), $this->pmssReadFileOrEmpty($home.'/fixtur02/'.$file), $file.' is delivered to an existing account');
        }
    }

    public function testSiblingProxyConflictPreventsSecuredMarker(): void
    {
        $home = $this->pmssMakeTempDir('toggle-proxy-conflict-');
        $dir = $home.'/.lighttpd/custom.d';
        $this->pmssEnsureDir($dir);
        $this->pmssWriteFile($dir.'/custom.conf', '$HTTP["url"] =~ "^/user-fixtur02/slskd/" {}');
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function () use ($home): void {
            $this->assertFalse(\pmssToggleAppBootstrap('slskd', 'fixtur02', $home, 23001,
                \pmssLighttpdManagedProxyFragment('slskd', 'fixtur02', 23001)));
            $this->assertFalse(is_file($home.'/.pmss/apps/slskd.secured'));
        });
    }

    /** An app that signs in with a Bearer token needs a panel session, so turning it on turns the account's session login on, once. */
    public function testBearerAppTurnsOnPanelSessionLoginOnceAndOtherAppsDoNot(): void
    {
        $dir = $this->pmssMakeTempDir('toggle-session-login-', 0700);
        $store = new \UserConfigStore($dir.'/seedbox/config');
        $this->assertTrue($store->set('fixtur01', ['ramMiB' => 512, 'rtorrentPort' => 5000, 'quota' => 5, 'quotaBurst' => 6]));
        $catalog = \pmssToggleAppCatalogRead();
        $module = [__FILE__];
        $renders = [];
        $render = static function (string $user) use (&$renders): array { $renders[] = $user; return ['rc' => 0, 'timed_out' => false]; };
        $this->assertFalse(\pmssUserPanelSessionLoginEnabled('fixtur01', $store), 'default account starts without it');
        $this->assertFalse(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog['copyparty'], $store, $module, $render), 'an app with its own cookie login changes nothing');
        $this->assertFalse(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog['scryer'], $store, [], $render), 'without mod_magnet nothing is written');
        $this->assertFalse(\pmssUserPanelSessionLoginEnabled('fixtur01', $store));
        $this->assertFalse(\pmssToggleAppSessionLoginEnsure('nobody99', $catalog['scryer'], $store, $module, $render), 'an account without a record is not invented');
        $this->assertSame([], $renders, 'nothing was changed, so no account config was rendered');
        foreach (['scryer', 'slskd'] as $app) {
            $store->setValue('fixtur01', 'panelSessionLogin', false);
            $before = count($renders);
            $this->assertTrue(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog[$app], $store, $module, $render), $app.' turns it on');
            $this->assertTrue(\pmssUserPanelSessionLoginEnabled('fixtur01', $store), $app);
            $this->assertSame($before + 1, count($renders), $app.' renders the account config once, because the store alone changes nothing');
            $this->assertFalse(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog[$app], $store, $module, $render), $app.' second run writes nothing');
            $this->assertSame($before + 1, count($renders), $app.' second run renders nothing');
        }
        // A failed or timed-out render puts the setting back, so the store never says on while the config says off, and the next run tries again.
        foreach ([['rc' => 1, 'timed_out' => false], ['rc' => 0, 'timed_out' => true]] as $failure) {
            $store->setValue('fixtur01', 'panelSessionLogin', false);
            $this->assertFalse(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog['scryer'], $store, $module, static function () use ($failure): array { return $failure; }), json_encode($failure));
            $this->assertFalse(\pmssUserPanelSessionLoginEnabled('fixtur01', $store), 'the setting was put back: '.json_encode($failure));
            $this->assertTrue(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog['scryer'], $store, $module, $render), 'the next run succeeds');
            $this->assertTrue(\pmssUserPanelSessionLoginEnabled('fixtur01', $store));
        }
        // A whole-record write from the provisioning side replaces the record as given; the next stage run sets the key again.
        $record = $store->get('fixtur01');
        unset($record['panelSessionLogin']);
        $this->assertTrue($store->set('fixtur01', $record));
        $this->assertFalse(\pmssUserPanelSessionLoginEnabled('fixtur01', $store));
        $this->assertTrue(\pmssToggleAppSessionLoginEnsure('fixtur01', $catalog['scryer'], $store, $module, $render));
        $this->assertTrue(\pmssUserPanelSessionLoginEnabled('fixtur01', $store));
    }
}
