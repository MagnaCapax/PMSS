<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * Two root scripts run for real in a namespace whose stubs record the host operations (account locking, services, the
 * firewall); everything else they do is the shipped code: unsuspend writes the web login from the unlocked shadow hash,
 * and setupNetwork builds its firewall rules from the setting it loaded.
 */
final class LifecycleScriptRunTest extends TestCase
{
    private const BCRYPT = '$2y$10$fixturesalt.fixturehash';

    /** The script's code evaluated in $namespace after the $stubs, with its own require lines dropped (the stubs and $requires supply them). */
    private function scriptRun(string $namespace, string $script, string $requires, string $stubs, string $after, array $environment): array
    {
        $path = $this->pmssRepoPath($script);
        $code = 'namespace '.$namespace.'; '.$requires.$stubs.'$GLOBALS["events"] = []; $source = \file_get_contents('.var_export($path, true).'); '
            .'$source = \preg_replace("/^require_once .*;\n/m", "", \substr($source, \strpos($source, "<?php") + 5)); '
            .'\register_shutdown_function(function () { '.$after.' }); eval("namespace '.$namespace.';".$source);';
        $result = $this->pmssExecInlinePhp($code, $environment, '2>&1');
        $decoded = json_decode(substr($result['output'], (int) strrpos($result['output'], '{"events"')), true);
        $this->assertTrue(is_array($decoded), $result['output']);
        return $decoded;
    }

    public function testUnsuspendUnlocksTheAccountThenRestoresItsWebPasswordFromShadow(): void
    {
        $user = $this->pmssCurrentOwner();
        $base = realpath($this->pmssMakeTempDir('pmss-unsuspend-run-'));
        $home = $base.'/home/'.$user;
        $this->pmssWriteFile($home.'/www-disabled/index.php', 'content');
        $this->pmssWriteFile($home.'/.lighttpd/.htpasswd', $user.':$apr1$legacy$hash'."\n");
        $this->pmssWriteFile($base.'/shadow', $user.':'.self::BCRYPT.":20000:0:99999:7:::\n");
        $stubs = 'function pmssStdoutHeartbeatStartForStdout() {} function pmssRequireHomeMounted($n) {} '
            .'function pmssUserLifecycleRequireUserRoots($argv, $n, $a) { $h = \getenv("FIXTURE_HOME"); return ["username" => \getenv("FIXTURE_USER"), "homeDir" => $h, "activeRoot" => $h."/www", "disabledRoot" => $h."/www-disabled"]; } '
            .'function pmssUserLifecycleRequireWebRootState(...$a) { return ["activeRootExists" => false, "disabledRootExists" => true]; } '
            .'function pmssUserLifecycleWebRootContainsUserContent($root) { return true; } function pmssUserLifecycleContextLogHomeInfo(...$a) {} '
            .'function pmssUserLifecycleContextLogStatusMessage($action, $step, $user, $status, ...$rest) { $GLOBALS["events"][] = "log ".$step." ".$status; } '
            .'function pmssUserLifecycleRunSteps($action, $user, $steps, $dry) { foreach ($steps as $s) $GLOBALS["events"][] = $s[0].": ".$s[1]; return []; } '
            .'function pmssUserHtpasswdSyncFromShadow($u, $shadow, $path, &$outcome = null) { return \pmssUserHtpasswdSyncFromShadow($u, \getenv("FIXTURE_SHADOW"), $path, $outcome); } '
            .'function pmssUserLifecycleSyncSuspendedState(...$a) {} function pmssUserLifecycleRefreshManagedNginxConfig(...$a) { return 0; } '
            .'function pmssUserLifecycleWebStackStartAndVerify(...$a) { return 0; } function pmssUserLifecycleStep(...$a) { return 0; } function pmssCliReturnWithStderr($m) { return 1; } '
            .'$argv = ["x", \getenv("FIXTURE_USER")]; ';
        $run = $this->scriptRun('UnsuspendFixture', 'scripts/unsuspend.php', 'require '.var_export($this->pmssRepoPath('scripts/lib/lighttpd/htpasswd.php'), true).'; ', $stubs,
            'echo \json_encode(["events" => $GLOBALS["events"]]);', ['FIXTURE_HOME' => $home, 'FIXTURE_USER' => $user, 'FIXTURE_SHADOW' => $base.'/shadow', 'PMSS_HOME_DIR' => $base.'/home']);

        $this->assertSame("usermod -U '".$user."'", substr($run['events'][0], strlen('unlock_account: ')));
        $this->assertSame(['unlock_account', 'set_expiry'], array_map(static function (string $e): string { return strstr($e, ':', true); }, array_slice($run['events'], 0, 2)));
        $this->assertSame('log sync_htpasswd_shadow OK', $run['events'][2]);
        $this->assertSame($user.':'.self::BCRYPT."\n", file_get_contents($home.'/.lighttpd/.htpasswd'));
        $this->assertSame('content', file_get_contents($home.'/www/index.php'));
    }

    public function testSetupNetworkBuildsTheFirewallFromTheLoadedPrivateSourceSetting(): void
    {
        $stubs = 'function pmssListManagedUsers($c) { return []; } function networkLoadConfig() { return \json_decode(\getenv("FIXTURE_CONFIG"), true); } '
            .'function networkLoadLocalnets() { return []; } function networkSetupUplinkRead($c) { return ["eth0", "1000"]; } function networkIptablesOwnerMatchAvailable() { return false; } '
            .'function logMessage($m) {} function file_put_contents($path, $data) { return \strlen($data); } '
            .'function networkApplyIptablesAtomically($filter, $nat) { $GLOBALS["applied"] = $filter; return true; } '
            .'function networkBuildFireqosConfig(...$a) { return ""; } function networkApplyFireqos($c) { return true; } ';
        $requires = '';
        foreach (['config', 'setup', 'rules'] as $library) $requires .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/network/'.$library.'.php'), true).'; ';
        $drops = [];
        foreach (['{"dropPrivateSources":false}' => 'off', '{"dropPrivateSources":true}' => 'on', '{}' => 'unset'] as $config => $label) {
            $run = $this->scriptRun('SetupNetworkFixture', 'scripts/util/setupNetwork.php', $requires, $stubs,
                'echo \json_encode(["events" => [], "applied" => $GLOBALS["applied"] ?? null]);', ['FIXTURE_CONFIG' => $config]);
            $rules = implode("\n", (array) $run['applied']);
            $this->assertStringContainsString('-s 224.0.0.0/3 -j DROP', $rules, $label.': the other bogon drops stay');
            foreach (['100.64.0.0/10', '172.16.0.0/12', '192.168.0.0/16'] as $range) {
                $drops[$label][$range] = strpos($rules, '-s '.$range.' -j DROP') !== false;
            }
        }
        $all = ['100.64.0.0/10' => true, '172.16.0.0/12' => true, '192.168.0.0/16' => true];
        $this->assertSame(['off' => array_map('boolval', array_fill_keys(array_keys($all), false)), 'on' => $all, 'unset' => $all], $drops);
    }
}
