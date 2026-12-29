<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPermissionsTrees.php';
require_once dirname(__DIR__, 2).'/update/systemPermissionsSecrets.php';
require_once dirname(__DIR__, 2).'/systemStatus.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

class SetupPermissionsLocalnetTraversalContractTest extends FunctionObservationTestCase
{
    use UpdateStep2FlowTrait;

    public function testSeedboxParentTraversalStepRemainsInPermissionTargets(): void
    {
        $root = $this->policyRoot();
        $this->applyPolicy($root);
        $this->assertSame(0751, $this->modeOf($root.'/etc/seedbox'), 'accounts must be able to traverse to localnet');
    }

    public function testToggleAppCatalogPathLosesGroupWriteOnly(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/update/systemPermissionsTrees.php');
        $this->assertTrue(preg_match('#"(find /etc/skel/www [^"]+)"#', $source, $match) === 1, 'catalog permission step missing');
        $dir = $this->pmssMakeTempDir('pmss-skel-www-');
        $catalog = $this->pmssWriteFile($dir.'/toggleAppCatalog.php', "<?php return [];\n");
        $other = $this->pmssWriteFile($dir.'/other.php', "x\n");
        chmod($dir, 0770);
        chmod($catalog, 0660);
        chmod($other, 0660);
        $command = str_replace(['\\\\', '/etc/skel/www'], ['\\', escapeshellarg($dir)], $match[1]);
        $result = $this->pmssExecShellCommand($command);
        clearstatcache();
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(0750, fileperms($dir) & 0777);
        $this->assertSame(0640, fileperms($catalog) & 0777);
        $this->assertSame(0660, fileperms($other) & 0777);
    }

    public function testConfigDirectoryRootKeepsTraversePermission(): void
    {
        $configDir = $this->pmssMakeTempDir('pmss-config-root-', 0700);
        $this->pmssWriteFiles($configDir, ['template' => 'public', 'users/fixtur01.json' => '{}'], 0700);
        \pmssConfigPermissionsSweep($configDir);
        $this->assertSame(0775, $this->modeOf($configDir));
        $this->assertSame(0750, $this->modeOf($configDir.'/users'));
    }

    public function testPermissionTargetsFilterBeforeChmod(): void
    {
        $root = $this->policyRoot();
        $outside = $root.'/outside/target';
        $log = $this->applyPolicy($root);
        // Content pass: world-write goes away from files and directories, never through a link.
        $this->assertSame(0660, $this->modeOf($root.'/etc/skel/writable.txt'));
        $this->assertSame(0775, $this->modeOf($root.'/etc/seedbox/wdir'));
        // Files pass: other access goes away from plain files.
        $this->assertSame(0640, $this->modeOf($root.'/etc/skel/public.txt'));
        $this->assertSame(0640, $this->modeOf($root.'/etc/seedbox/public.cfg'));
        $this->assertSame(0666, $this->modeOf($outside), 'a link inside the tree must not carry the change to its target');
        // OpenVPN configs: only the top-level regular *.conf files are tightened and handed to root.
        $this->assertSame(0640, $this->modeOf($root.'/etc/openvpn/a.conf'));
        $this->assertSame(0644, $this->modeOf($root.'/etc/openvpn/sub/b.conf'));
        $this->assertSame(0644, $this->modeOf($root.'/etc/openvpn/c.key'));
        $this->assertTrue(strpos($log, $root.'/etc/openvpn/a.conf') !== false, 'a.conf must be handed to root');
        foreach (['b.conf', 'c.key', 'link.conf', 'outside'] as $untouched) {
            $this->assertFalse(strpos($log, $untouched) !== false, $untouched.' must not be handed to root: '.$log);
        }
    }

    public function testPermissionHardeningSkipsSymlinkTargetsBeforeActing(): void
    {
        $root = $this->policyRoot(true);
        $log = $this->applyPolicy($root);
        foreach (['skel-out/writable.txt' => 0666, 'wg-out/wg0.conf' => 0644, 'vpn-out/ta.key' => 0644, 'vpn-out/x.conf' => 0644] as $path => $mode) {
            $this->assertSame($mode, $this->modeOf($root.'/'.$path), $path.' sits behind a link and must stay as it was');
        }
        foreach (['/etc/skel', '/etc/wireguard', '/etc/openvpn/ta.key', 'vpn-out', 'wg-out', 'skel-out'] as $linked) {
            $this->assertFalse(strpos($log, $linked) !== false, $linked.' is a link and must not be owned or changed: '.$log);
        }

        $configDir = $this->pmssMakeTempDir('pmss-config-links-', 0700);
        $outside = $this->pmssMakeTempDir('pmss-config-outside-', 0700);
        $this->pmssWriteFile($outside.'/secret', 'x');
        chmod($outside.'/secret', 0600);
        symlink($outside.'/secret', $configDir.'/fileLink');
        symlink($outside, $configDir.'/dirLink');
        \pmssConfigPermissionsSweep($configDir);
        $this->assertSame(0600, $this->modeOf($outside.'/secret'));
        $this->assertSame(0700, $this->modeOf($outside));
    }

    public function testSystemTestChecksBothSeedboxTraversalDirectories(): void
    {
        $perms = ['/etc/seedbox/config/localnet' => 0100664, '/etc/seedbox' => 040751, '/etc/seedbox/config' => 040775];
        $check = function (array $override) use ($perms): array {
            $perms = $override + $perms;
            return \pmssSystemStatusLocalnetConfigCheck(
                static function (string $path): bool { return true; },
                static function (string $path): bool { return true; },
                static function (string $path) use ($perms) { return $perms[$path]; }
            );
        };
        $this->assertSame('OK', $check([])['status']);
        foreach (['/etc/seedbox', '/etc/seedbox/config'] as $dir) {
            $result = $check([$dir => 040750]);
            $this->assertSame('ERR', $result['status'], $dir);
            $this->assertTrue(strpos($result['detail'], $dir.' mode 750 missing world-exec') !== false, $result['detail']);
        }
    }

    public function testStartRtorrentKeepsLocalnetReadabilityPreflightAndHint(): void
    {
        $unreadable = $this->preflight(['localnet' => 'data', 'readable' => false, 'session' => true]);
        $this->assertSame(['test -r'], array_map(static function (array $c): string { return substr($c[1], 0, 7); }, $unreadable['commands']));
        $this->assertSame('fixtur01', $unreadable['commands'][0][0], 'the check must run as the account, not as root');
        $this->assertSame(2, count($unreadable['messages']));
        $this->assertTrue(strpos($unreadable['messages'][0], 'not readable by fixtur01') !== false, $unreadable['messages'][0]);
        $this->assertTrue(strpos($unreadable['messages'][1], 'ls -ld /etc/seedbox /etc/seedbox/config /etc/seedbox/config/localnet') !== false, $unreadable['messages'][1]);
        $this->assertSame([], $this->preflight(['localnet' => 'data', 'readable' => true, 'session' => true])['messages']);
        $empty = $this->preflight(['localnet' => '', 'readable' => true, 'session' => true]);
        $this->assertSame(['[WARN] /etc/seedbox/config/localnet is empty; rTorrent will likely fail with a localnet ip filter error.'], $empty['messages']);
        $this->assertSame(1, $this->preflight(['localnet' => 'data', 'timed_out' => true])['exit']);
    }

    public function testStartRtorrentRefreshesExecutorThroughManagedWriter(): void
    {
        $lock = "<?php // .rtorrentExecute.lock\nflock(\$h, LOCK_EX);\n";
        $result = $this->preflight(['skel' => $lock, 'executor' => "<?php // old\n", 'session' => true]);
        $this->assertSame($lock, $result['executor']);
        $this->assertSame([['fixtur01', $result['home'].'/.rtorrentExecute.php', 0755]], $result['writes']);
        $this->assertSame([], $result['rootWrites'], 'root must not write into the account home itself');
        $this->assertSame([], $this->preflight(['skel' => $lock, 'executor' => $lock, 'session' => true])['writes']);
        $linked = $this->preflight(['skel' => $lock, 'executorLink' => "<?php // elsewhere\n", 'session' => true]);
        $this->assertSame([], $linked['writes']);
        $this->assertSame("<?php // elsewhere\n", $linked['linkTarget']);
    }

    public function testStartRtorrentCreatesSessionAsAccountUser(): void
    {
        $result = $this->preflight([]);
        $this->assertSame([['fixtur01', "mkdir -m 755 -p -- '".$result['home']."/session'", 15]], $result['commands']);
        $this->assertSame(0755, $result['sessionMode']);
        $this->assertSame([], $result['rootWrites'], 'root must not create or chown the session directory itself');
        $linked = $this->preflight(['sessionLink' => true]);
        $this->assertSame([], $linked['commands']);
        $this->assertSame([], $linked['rootWrites']);
        $this->assertSame(0700, $linked['linkTargetMode']);
    }

    public function testUpdateStep2RegistersPermissionShutdownRescueBeforeWork(): void
    {
        // The rescue guard is registered before the lock and the first work step, so a stop anywhere after it leaves the permissions to be restored;
        // only a finished run tells it there is nothing to rescue.
        $flow = $this->pmssRunUpdateStep2Flow();
        $order = [$this->updateStep2Position($flow, 'guard'), $this->updateStep2Position($flow, 'callable', 'Acquiring update-step2 lock'),
            $this->updateStep2Position($flow, 'callable', 'Applying runtime service templates'), $this->updateStep2Position($flow, 'phase', 'setupPermissions')];
        $this->assertSame([0], array_slice($order, 0, 1), json_encode($order));
        $this->assertTrue($order[1] > 0 && $order[1] < $order[2] && $order[2] < $order[3], json_encode($order));
        $this->assertTrue($flow['completed']);
        $early = $this->pmssRunUpdateStep2Flow(['stopAt' => 'Applying runtime service templates']);
        $this->assertSame([null, 'Applying runtime service templates'], [$early['completed'], $early['stopped']]);
        $this->assertSame(0, $this->updateStep2Position($early, 'guard'));
    }

    private function modeOf(string $path): int
    {
        clearstatcache(true, $path);
        return fileperms($path) & 0777;
    }

    private function fixtureFile(string $path, int $mode): void
    {
        $this->pmssWriteFile($path, "x\n");
        chmod($path, $mode);
    }

    private function fixtureDir(string $path, int $mode): void
    {
        mkdir($path, 0755, true);
        chmod($path, $mode);
    }

    /** A root holding /etc/skel, /etc/seedbox and /etc/openvpn, with links that lead outside it when asked. */
    private function policyRoot(bool $linked = false): string
    {
        $root = $this->pmssMakeTempDir('pmss-policy-root-');
        $this->fixtureFile($root.'/outside/target', 0666);
        $this->fixtureDir($root.'/etc/seedbox', 0750);
        $this->fixtureFile($root.'/etc/seedbox/public.cfg', 0644);
        $this->fixtureDir($root.'/etc/seedbox/wdir', 0777);
        if ($linked) {
            foreach (['skel-out/writable.txt' => 0666, 'wg-out/wg0.conf' => 0644, 'vpn-out/ta.key' => 0644, 'vpn-out/x.conf' => 0644] as $path => $mode) {
                $this->fixtureFile($root.'/'.$path, $mode);
            }
            $this->fixtureDir($root.'/etc/openvpn', 0755);
            symlink($root.'/skel-out', $root.'/etc/skel');
            symlink($root.'/wg-out', $root.'/etc/wireguard');
            symlink($root.'/vpn-out/ta.key', $root.'/etc/openvpn/ta.key');
            return $root;
        }
        $this->fixtureFile($root.'/etc/skel/writable.txt', 0666);
        $this->fixtureFile($root.'/etc/skel/public.txt', 0644);
        $this->fixtureFile($root.'/etc/seedbox/writable.cfg', 0666);
        symlink($root.'/outside/target', $root.'/etc/skel/link');
        symlink($root.'/outside/target', $root.'/etc/seedbox/link');
        foreach (['a.conf', 'sub/b.conf', 'c.key'] as $file) {
            $this->fixtureFile($root.'/etc/openvpn/'.$file, 0644);
        }
        symlink($root.'/outside/target', $root.'/etc/openvpn/link.conf');
        return $root;
    }

    /** Run the real tree and secret policies with every /etc path mapped under the root; returns what chown was asked to own. */
    private function applyPolicy(string $root): string
    {
        $log = $root.'/chown.log';
        $bin = $this->pmssMakeInvocationLogStub('chown', $log, 'pmss-chown-stub-');
        $script = $this->pmssObservationFunctionsFixture('PolicyFixture',
            ['pmssSkipSymlink', 'pmssPermissionTargetExists', 'pmssEnsureRootOwnership', 'pmssPermissionStepsRun',
                'pmssSystemPermissionsTreesApply', 'pmssSystemPermissionsSecretsApply'], '$GLOBALS["root"] = '.var_export($root, true).';'.<<<'PHP'
function m($path) { return strpos($path, '/etc/') === 0 ? $GLOBALS['root'].$path : $path; }
function is_link($path) { return \is_link(m($path)); }
function is_dir($path) { return \is_dir(m($path)); }
function is_file($path) { return \is_file(m($path)); }
function file_exists($path) { return \file_exists(m($path)); }
function chmod($path, $mode) { return \chmod(m($path), $mode); }
function unlink($path) { return \unlink(m($path)); }
function logmsg($message) {}
function pmssConfigPermissionsSweep($path) {}
function runStep($message, $command) {
    \exec(str_replace('/etc/', $GLOBALS['root'].'/etc/', $command).' 2>&1', $output, $rc);
    return $rc;
}
PHP, [])
            .'$codes = []; pmssSystemPermissionsTreesApply($codes); pmssSystemPermissionsSecretsApply($codes);';
        $result = $this->pmssExecInlinePhp($script, ['PATH' => $bin.':'.getenv('PATH')]);
        $this->assertSame(0, $result['rc'], $result['output']);
        return is_file($log) ? (string) file_get_contents($log) : '';
    }

    /** Run the real start preflight against a fixture account home; /etc paths are mapped under the same root. */
    private function preflight(array $case): array
    {
        $root = $this->pmssMakeTempDir('pmss-preflight-root-', 0755);
        $home = $root.'/home/fixtur01';
        $this->fixtureDir($home, 0755);
        if (isset($case['localnet'])) $this->pmssWriteFile($root.'/etc/seedbox/config/localnet', $case['localnet']);
        if (isset($case['skel'])) $this->pmssWriteFile($root.'/etc/skel/.rtorrentExecute.php', $case['skel']);
        if (isset($case['executor'])) $this->pmssWriteFile($home.'/.rtorrentExecute.php', $case['executor']);
        $this->fixtureDir($root.'/elsewhere', 0700);
        if (isset($case['executorLink'])) {
            $this->pmssWriteFile($root.'/elsewhere/executor', $case['executorLink']);
            symlink($root.'/elsewhere/executor', $home.'/.rtorrentExecute.php');
        }
        if (!empty($case['session'])) $this->fixtureDir($home.'/session', 0755);
        if (!empty($case['sessionLink'])) symlink($root.'/elsewhere', $home.'/session');
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', substr($this->pmssReadRepoFile('scripts/lib/rtorrent/startPreflight.php'), 6));
        $script = 'namespace PreflightFixture;$GLOBALS["case"] = '.var_export($case, true).';$GLOBALS["root"] = '.var_export($root, true).';'.<<<'PHP'
function m($path) { return strpos($path, '/etc/') === 0 ? $GLOBALS['root'].$path : $path; }
function is_file($path) { return \is_file(m($path)); }
function is_link($path) { return \is_link(m($path)); }
function file_exists($path) { return \file_exists(m($path)); }
function file_get_contents($path) { return \file_get_contents(m($path)); }
function filesize($path) { return \filesize(m($path)); }
function copy($from, $to) { $GLOBALS['result']['rootWrites'][] = ['copy', $to]; return \copy(m($from), $to); }
function chown($path, $user) { $GLOBALS['result']['rootWrites'][] = ['chown', $path]; return true; }
function mkdir($path) { $GLOBALS['result']['rootWrites'][] = ['mkdir', $path]; return true; }
function logmsg($message) { $GLOBALS['result']['messages'][] = $message; }
function pmssReadRegularFileContentsVerified($path) { return \file_get_contents($path); }
function pmssReplaceAccountFile($user, $home, $path, $data, $mode, $flag) {
    $GLOBALS['result']['writes'][] = [$user, $path, $mode];
    return \file_put_contents($path, $data) !== false && \chmod($path, $mode);
}
function pmssUserWatchdogProcessPids($user, $pattern, $excluded, &$rc, &$output) { $rc = 0; $output = []; return []; }
function rtorrentProcessExecutorPids($user, &$rc, &$output) { $rc = 0; $output = []; return ['all' => []]; }
function pmssBuildUserShellCommand($user, $command) { return [$user, $command]; }
function pmssUserWatchdogCommandRun($command, $seconds, $user, $service) {
    $GLOBALS['result']['commands'][] = [$command[0], $command[1], $seconds];
    if (!empty($GLOBALS['case']['timed_out'])) return ['rc' => 0, 'timed_out' => true];
    if (strpos($command[1], 'test -r') === 0) return ['rc' => ($GLOBALS['case']['readable'] ?? true) ? 0 : 1, 'timed_out' => false];
    \exec($command[1].' 2>&1', $output, $rc);
    return ['rc' => $rc, 'timed_out' => false];
}
function fixtureExit($code) { $GLOBALS['result']['exit'] = $code; exit($code); }
$GLOBALS['result'] = ['messages' => [], 'commands' => [], 'writes' => [], 'rootWrites' => [], 'exit' => null];
register_shutdown_function(static function () { echo json_encode($GLOBALS['result']); });
PHP
            .'$user = "fixtur01"; $home = '.var_export($home, true).';'
            .'eval('.var_export('namespace PreflightFixture;'.$source, true).');';
        $result = $this->pmssRunInlinePhpJson($script);
        clearstatcache();
        $result['home'] = $home;
        $result['executor'] = is_file($home.'/.rtorrentExecute.php') ? (string) file_get_contents($home.'/.rtorrentExecute.php') : null;
        $result['linkTarget'] = is_file($root.'/elsewhere/executor') ? (string) file_get_contents($root.'/elsewhere/executor') : null;
        $result['sessionMode'] = is_dir($home.'/session') ? fileperms($home.'/session') & 0777 : null;
        $result['linkTargetMode'] = fileperms($root.'/elsewhere') & 0777;
        $result['elsewhereEntries'] = array_values(array_diff(scandir($root.'/elsewhere'), ['.', '..', 'executor']));
        return $result;
    }
}
