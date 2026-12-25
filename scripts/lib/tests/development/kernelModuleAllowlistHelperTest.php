<?php
/** Run the kernel.modprobe allowlist helper as the kernel does and check what it loads, refuses and logs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class KernelModuleAllowlistHelperTest extends TestCase
{
    /** A fixture host: lists, an empty kernel log file, a modules.builtin and a modprobe stub that answers -R from map.php. */
    private function host(array $map, string $base = "ext4\nfuse\nwireguard\nraid1\n"): string
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-helper-');
        $this->pmssWriteFile($dir.'/etc/seedbox/config/kernel-modules.allow', "# fixture\n".$base);
        $this->pmssWriteFile($dir.'/dev/kmsg', '');
        $this->pmssEnsureDir($dir.'/run');
        $this->pmssWriteFile($dir.'/lib/modules/'.php_uname('r').'/modules.builtin', "kernel/net/ipv6/ipv6.ko\n");
        $this->pmssWriteFile($dir.'/map.php', '<?php return '.var_export($map, true).';');
        $stub = $this->pmssWriteFile($dir.'/modprobe', "#!".PHP_BINARY."\n<?php\n\$a = array_slice(\$argv, 1);\nfile_put_contents(__DIR__.'/calls.log', implode(' ', \$a).\"\\n\", FILE_APPEND);\n"
            ."if (\$a[0] === '-R') { \$m = include __DIR__.'/map.php'; \$n = end(\$a); if (!isset(\$m[\$n])) exit(1); echo implode(' ', \$m[\$n]).\"\\n\"; exit(0); }\n"
            ."exit(is_file(__DIR__.'/load-fails') ? 1 : 0);\n");
        chmod($stub, 0755);
        chmod($dir.'/etc/seedbox/config/kernel-modules.allow', 0644);
        return $dir;
    }

    /** Run the helper the way the kernel does: `<helper> -q -- <name>`, with the fixture host's paths. */
    private function request(string $dir, string $name, string $extra = ''): array
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(dirname(__DIR__, 3).'/util/kernelModuleAllowlist.php').' --root='.escapeshellarg($dir)
            .' --modprobe='.escapeshellarg($dir.'/modprobe').' '.$extra.' -q -- '.escapeshellarg($name).' 2>&1', $out, $rc);
        $this->assertFalse((bool) preg_match('/\\b(Warning|Notice|Deprecated|Fatal error|Parse error)\\b/', implode("\n", $out)), 'the helper ran without a PHP diagnostic: '.implode(' ', $out));
        $calls = is_file($dir.'/calls.log') ? trim((string) file_get_contents($dir.'/calls.log')) : '';
        return ['rc' => $rc, 'calls' => $calls === '' ? [] : explode("\n", $calls), 'log' => (string) file_get_contents($dir.'/dev/kmsg'), 'out' => implode("\n", $out)];
    }

    public function testListedModuleIsLoadedByItsResolvedName(): void
    {
        $dir = $this->host(['fs-ext4' => ['ext4']]);
        $r = $this->request($dir, 'fs-ext4');
        $this->assertSame(0, $r['rc']);
        $this->assertSame(['-R -- fs-ext4', '-q -a -- ext4'], $r['calls']);
        $this->assertSame('', $r['log'], 'a normal load writes nothing to the kernel log');
    }

    public function testUnlistedModuleIsRefusedAndLoggedAndNeverLoaded(): void
    {
        $dir = $this->host(['tcp-ulp-tls' => ['tls'], 'rtnl-link-bond' => ['bonding']]);
        foreach (['tcp-ulp-tls' => 'tls', 'rtnl-link-bond' => 'bonding'] as $request => $module) {
            $r = $this->request($dir, $request);
            $this->assertSame(1, $r['rc']);
            $this->assertStringContainsString('refused '.$request.': resolves to '.$module, $r['log']);
        }
        $this->assertSame(['-R -- tcp-ulp-tls', '-R -- rtnl-link-bond'], explode("\n", trim((string) file_get_contents($dir.'/calls.log'))), 'modprobe was asked to resolve, never to load');
    }

    public function testAliasLoadsOnlyTheListedModulesAndLogsTheRest(): void
    {
        $dir = $this->host(['crypto-aes' => ['aesni_intel', 'padlock_aes', 'wireguard']], "aesni_intel\nwireguard\n");
        $r = $this->request($dir, 'crypto-aes');
        $this->assertSame(0, $r['rc']);
        $this->assertSame('-q -a -- aesni_intel wireguard', $r['calls'][1]);
        $this->assertStringContainsString('not allowed: padlock_aes', $r['log']);
    }

    public function testConfigAliasOffAndBuiltInAndUnknownNames(): void
    {
        $dir = $this->host(['rtnl-link-bond' => ['off'], 'net-pf-10' => ['ipv6']]);
        $off = $this->request($dir, 'rtnl-link-bond');
        $this->assertSame(1, $off['rc']);
        $this->assertStringContainsString('not allowed: off', $off['log']);
        $builtin = $this->request($dir, 'net-pf-10');
        $this->assertSame(0, $builtin['rc'], 'a built-in module needs no list entry');
        $this->assertSame(['-R -- rtnl-link-bond', '-R -- net-pf-10'], $builtin['calls'], 'and is not loaded either');
        $unknown = $this->request($dir, 'netdev-eth0');
        $this->assertSame(1, $unknown['rc']);
        $this->assertSame(1, substr_count($unknown['log'], "\n"), 'a name no module has is what plain modprobe answers, not a refusal');
    }

    public function testHostileNamesNeverReachModprobeOrAShell(): void
    {
        $dir = $this->host(['ext4' => ['ext4']]);
        $marker = $dir.'/pwned';
        $names = ['a;touch '.$marker, 'x$(touch '.$marker.')', '`touch '.$marker.'`', "a\ntouch ".$marker, 'a b', '', str_repeat('a', 121), '../etc/passwd', 'a|b', "a'b", 'a"b', 'é'];
        foreach ($names as $name) {
            $r = $this->request($dir, $name);
            $this->assertSame(1, $r['rc'], 'refused: '.json_encode($name));
            $this->assertSame([], $r['calls'], 'modprobe never saw '.json_encode($name));
        }
        $this->assertFalse(file_exists($marker), 'no shell command ran');
        $log = (string) file_get_contents($dir.'/dev/kmsg');
        $this->assertSame(count($names), substr_count($log, "\n"), 'one log line per refusal, no raw newline from a name');
        $this->assertMatches('/^[\x20-\x7e\n]+$/', $log, 'only printable characters reach the kernel log');
    }

    public function testNamesWithRealRequestShapesAreAccepted(): void
    {
        $map = ['ip_set_hash:ip' => ['wireguard'], 'binfmt-0000' => ['wireguard'], 'char-major-10-229' => ['fuse'], 'x86cpu:vendor:0000:family:0006' => ['wireguard'], 'net-pf-16-proto-9' => ['wireguard'], 'ipt_REJECT' => ['wireguard']];
        $dir = $this->host($map);
        foreach (array_keys($map) as $name) $this->assertSame(0, $this->request($dir, $name)['rc'], $name);
    }

    public function testNamesThatLookLikeOptionsTravelOnlyAfterTheEndOfOptionsMarker(): void
    {
        $dir = $this->host([]);
        foreach (['-n', '--version', '-a'] as $name) $this->assertSame(1, $this->request($dir, $name)['rc'], $name);
        $this->assertSame(['-R -- -n', '-R -- --version', '-R -- -a'], explode("\n", trim((string) file_get_contents($dir.'/calls.log'))), 'modprobe got each as data, after the end-of-options marker');
    }

    public function testMissingBaseListAllowsOnlyTheEmergencySetAndSaysSoEveryTime(): void
    {
        $dir = $this->host(['fs-ext4' => ['ext4'], 'md-personality-3' => ['raid1'], 'tcp-ulp-tls' => ['tls'], 'wg' => ['wireguard']]);
        unlink($dir.'/etc/seedbox/config/kernel-modules.allow');
        $this->assertSame(0, $this->request($dir, 'fs-ext4')['rc'], 'the boot set still loads');
        $this->assertSame(0, $this->request($dir, 'md-personality-3')['rc']);
        $this->assertSame(1, $this->request($dir, 'wg')['rc'], 'a runtime module is not boot critical');
        $r = $this->request($dir, 'tcp-ulp-tls');
        $this->assertSame(1, $r['rc']);
        $this->assertSame(4, substr_count($r['log'], 'ERROR base allowlist'), 'loud on every request');
    }

    public function testLocalListAddsAndRemovesAndAnUnsafeOneIsIgnored(): void
    {
        $dir = $this->host(['tcp-ulp-tls' => ['tls'], 'fs-ext4' => ['ext4']]);
        $local = $dir.'/etc/seedbox/config/kernel-modules.allow.local';
        $this->pmssWriteFile($local, "# this server\n+tls\n-ext4\n");
        chmod($local, 0644);
        $this->assertSame(0, $this->request($dir, 'tcp-ulp-tls')['rc'], '+tls lets tls load');
        $this->assertSame(1, $this->request($dir, 'fs-ext4')['rc'], '-ext4 removes a base entry');
        chmod($local, 0666);
        $r = $this->request($dir, 'tcp-ulp-tls');
        $this->assertSame(1, $r['rc'], 'a world writable list is not trusted');
        $this->assertStringContainsString('ignored '.$local, $r['log']);
        chmod($local, 0644);
        unlink($local);
        symlink($dir.'/etc/seedbox/config/kernel-modules.allow', $local);
        file_put_contents($dir.'/dev/kmsg', '');
        $this->assertStringContainsString('ignored '.$local, $this->request($dir, 'tcp-ulp-tls')['log'], 'a symlink is not trusted');
    }

    public function testBadArgumentsAreRefusedAndLogged(): void
    {
        $dir = $this->host(['ext4' => ['ext4']]);
        $two = [];
        exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(dirname(__DIR__, 3).'/util/kernelModuleAllowlist.php').' --root='.escapeshellarg($dir).' --modprobe='.escapeshellarg($dir.'/modprobe').' -q -- ext4 fuse', $two, $rc);
        $this->assertSame(1, $rc);
        $this->assertSame(1, $this->request($dir, 'ext4', '--bogus')['rc']);
        $this->assertSame(0, $this->request($dir, 'ext4')['rc'], 'the same name with kernel arguments loads');
        $this->assertSame(2, substr_count((string) file_get_contents($dir.'/dev/kmsg'), 'unexpected arguments'));
    }

    public function testModprobeFailureIsPassedBack(): void
    {
        $dir = $this->host(['fs-ext4' => ['ext4']]);
        touch($dir.'/load-fails');
        $this->assertSame(1, $this->request($dir, 'fs-ext4')['rc']);
    }

    public function testLogLinesAreCappedPerMinuteAndTheDropCountIsReported(): void
    {
        $dir = $this->host(['rtnl-link-bond' => ['bonding']]);
        for ($i = 0; $i < 25; $i++) $this->request($dir, 'rtnl-link-bond');
        $this->assertSame(20, substr_count((string) file_get_contents($dir.'/dev/kmsg'), "\n"), 'a flood of requests writes 20 lines a minute');
        $this->pmssWriteFile($dir.'/run/pmss-kmod-allowlist.state', (time() - 120).' 20 5');
        $this->request($dir, 'rtnl-link-bond');
        $this->assertStringContainsString('(the previous minute dropped 5 lines) refused rtnl-link-bond', (string) file_get_contents($dir.'/dev/kmsg'));
    }

    public function testParallelRequestsStayWithinTheLogCap(): void
    {
        $dir = $this->host(['rtnl-link-bond' => ['bonding']]);
        $this->runParallel($dir, 'rtnl-link-bond', 40);
        $this->assertSame(20, substr_count((string) file_get_contents($dir.'/dev/kmsg'), "\n"), 'forty parallel requests still write only 20 lines a minute');
    }

    /** Start $count helpers for one request name at the same time and wait for all of them. */
    private function runParallel(string $dir, string $name, int $count): void
    {
        $command = escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(dirname(__DIR__, 3).'/util/kernelModuleAllowlist.php').' --root='.escapeshellarg($dir)
            .' --modprobe='.escapeshellarg($dir.'/modprobe').' -q -- '.escapeshellarg($name);
        $null = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $running = [];
        for ($i = 0; $i < $count; $i++) $running[] = proc_open($command, $null, $pipes);
        foreach ($running as $process) proc_close($process);
    }

    /** The refusals every rootless Docker daemon start and every root HTTPS stream repeats: refused as ever, but the budget is not theirs. */
    public function testExpectedRefusalIsLoggedOncePerBootAndCountedAfterThat(): void
    {
        $dir = $this->host(['net-pf-16-proto-6' => ['xfrm_user']]);
        for ($i = 0; $i < 30; $i++) $this->assertSame(1, $this->request($dir, 'net-pf-16-proto-6')['rc'], 'every request is still refused');
        $log = (string) file_get_contents($dir.'/dev/kmsg');
        $this->assertSame(1, substr_count($log, "\n"), 'thirty requests, one log line');
        $this->assertStringContainsString('refused net-pf-16-proto-6: resolves to xfrm_user, not allowed: xfrm_user', $log);
        $this->assertStringContainsString('expected', $log, 'the line says why it is the only one');
        $this->assertSame("net-pf-16-proto-6 30\n", (string) file_get_contents($dir.'/run/pmss-kmod-allowlist.expected'), 'the other 29 are counted');
        $this->assertSame(0, substr_count((string) file_get_contents($dir.'/calls.log'), '-q -a'), 'and never loaded');
    }

    public function testExpectedRefusalsDoNotUseTheBudgetOfAnUnexpectedOne(): void
    {
        $dir = $this->host(['net-pf-16-proto-6' => ['xfrm_user'], 'tcp-ulp-tls' => ['off'], 'rtnl-link-bond' => ['bonding'], 'fs-xfs' => ['xfs'], 'sctp' => ['sctp']]);
        for ($i = 0; $i < 30; $i++) { $this->request($dir, 'net-pf-16-proto-6'); $this->request($dir, 'tcp-ulp-tls'); }
        foreach (['rtnl-link-bond', 'fs-xfs', 'sctp'] as $name) $this->request($dir, $name);
        $log = (string) file_get_contents($dir.'/dev/kmsg');
        foreach (['rtnl-link-bond', 'fs-xfs', 'sctp'] as $name) $this->assertStringContainsString('refused '.$name.': resolves to', $log, $name.' is logged after sixty expected refusals');
        $this->assertSame(5, substr_count($log, "\n"), 'two expected lines and three unexpected ones');
        $this->assertSame("net-pf-16-proto-6 30\ntcp-ulp-tls 30\n", (string) file_get_contents($dir.'/run/pmss-kmod-allowlist.expected'));
    }

    public function testAnExpectedNameThatResolvesToAnythingElseIsLoggedEveryTime(): void
    {
        $dir = $this->host(['net-pf-16-proto-6' => ['xfrm_user', 'bonding'], 'tcp-ulp-tls' => ['sctp']]);
        for ($i = 0; $i < 3; $i++) { $this->request($dir, 'net-pf-16-proto-6'); $this->request($dir, 'tcp-ulp-tls'); }
        $this->assertSame(6, substr_count((string) file_get_contents($dir.'/dev/kmsg'), "\n"), 'a name that is expected only for its own modules is a surprise for any other');
        $this->assertFalse(is_file($dir.'/run/pmss-kmod-allowlist.expected'), 'nothing was counted as expected');
    }

    public function testAnExpectedRefusalIsLoggedAgainAfterABootAndEveryTimeWithoutAState(): void
    {
        $dir = $this->host(['tcp-ulp-tls' => ['tls']]);
        for ($i = 0; $i < 3; $i++) $this->request($dir, 'tcp-ulp-tls');
        $this->assertSame(1, substr_count((string) file_get_contents($dir.'/dev/kmsg'), "\n"));
        unlink($dir.'/run/pmss-kmod-allowlist.expected');
        $this->request($dir, 'tcp-ulp-tls');
        $this->assertSame(2, substr_count((string) file_get_contents($dir.'/dev/kmsg'), "\n"), 'a boot starts the counts again');
        $bare = $this->host(['tcp-ulp-tls' => ['tls']]);
        rmdir($bare.'/run');
        for ($i = 0; $i < 3; $i++) $this->request($bare, 'tcp-ulp-tls');
        $this->assertSame(3, substr_count((string) file_get_contents($bare.'/dev/kmsg'), "\n"), 'with no state to count in, the line is written every time');
    }

    public function testParallelExpectedRefusalsWriteOneLineAndCountAll(): void
    {
        $dir = $this->host(['net-pf-16-proto-6' => ['xfrm_user']]);
        $this->runParallel($dir, 'net-pf-16-proto-6', 40);
        $this->assertSame(1, substr_count((string) file_get_contents($dir.'/dev/kmsg'), "\n"), 'forty parallel daemon starts, one line');
        $this->assertSame("net-pf-16-proto-6 40\n", (string) file_get_contents($dir.'/run/pmss-kmod-allowlist.expected'), 'none of them lost from the count');
    }

    public function testSelftestPassesOnAUsableHostAndFailsWithoutAList(): void
    {
        $dir = $this->host(['ext4' => ['ext4']]);
        $r = $this->request($dir, 'x', '--selftest');
        $this->assertMatches('/^OK allow=4$/m', $r['out']);
        $this->assertSame(0, $r['rc']);
        unlink($dir.'/etc/seedbox/config/kernel-modules.allow');
        $r = $this->request($dir, 'x', '--selftest');
        $this->assertSame(1, $r['rc']);
        $this->assertStringContainsString('FAIL base list usable=0', $r['out']);
    }

    public function testSelftestFailsWhenModprobeCannotResolveAnything(): void
    {
        $r = $this->request($this->host([]), 'x', '--selftest');
        $this->assertSame(1, $r['rc']);
        $this->assertStringContainsString('resolves nothing or unusable', $r['out']);
    }

    public function testTheUpdaterPermissionSweepModeStillCountsAsTrusted(): void
    {
        // The updater sweeps /etc/seedbox/config to files 0664 and the directory 0775: group root is the only group writer there.
        $dir = $this->host(['fs-ext4' => ['ext4']]);
        chmod($dir.'/etc/seedbox/config/kernel-modules.allow', 0664);
        chmod($dir.'/etc/seedbox/config', 0775);
        $r = $this->request($dir, 'fs-ext4');
        $this->assertSame(0, $r['rc']);
        $this->assertSame('', $r['log'], 'no warning: the list was used, not the emergency set');
    }

    public function testWorldWritableDirectoryCannotHoldATrustedList(): void
    {
        $dir = $this->host(['wg' => ['wireguard']]);
        $config = $dir.'/etc/seedbox/config';
        chmod($config, 0777);
        $this->assertSame(1, $this->request($dir, 'wg')['rc'], 'a world writable directory can swap the list');
        chmod($config, 0755);
        $this->assertSame(0, $this->request($dir, 'wg')['rc']);
    }

    public function testForeignGroupWritableListIsIgnored(): void
    {
        $dir = $this->host(['wg' => ['wireguard']]);
        $config = $dir.'/etc/seedbox/config';
        $foreign = array_values(array_diff(function_exists('posix_getgroups') ? posix_getgroups() : [], [posix_getgid()]));
        if ($foreign === [] || !@chgrp($config.'/kernel-modules.allow', $foreign[0])) throw new SkipTest('no second group to test a foreign group writer with');
        chmod($config.'/kernel-modules.allow', 0664);
        file_put_contents($dir.'/dev/kmsg', '');
        $r = $this->request($dir, 'wg');
        $this->assertSame(1, $r['rc'], 'a list another group can write is not trusted');
        $this->assertStringContainsString('ERROR base allowlist', $r['log']);
    }
}
