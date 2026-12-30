<?php
namespace PMSS\Tests\Development;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/agentDiagnostics.php';

use PMSS\Tests\TestCase;

/**
 * agentDiagnostics.php --support and the account_support / host_support sections (ADR 0418), run whole against stub
 * commands and a fixture system root holding another account and a customer file name that must never come out.
 */
final class AgentDiagnosticsSupportTest extends TestCase
{
    private const FILE_NAME = 'Secret.Movie.2021.mkv';

    public function testSupportViewNamesNoOtherAccountOrFile(): void
    {
        $out = $this->runSupport(['--json', '--support', '--user=fixtur01']);
        foreach (['otheracct', 'fixtur02', 'fixtur010', self::FILE_NAME, 'Secret', 'motd words', 'sample_user=otheracct', 'bigproc'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $out);
        }
        $s = $this->pmssDecodeJsonArray($out)['sections'];
        $this->assertSame(['count' => 3], $s['users']);
        $this->assertSame([['user' => 'fixtur01', 'ramMiB' => 4096]], $s['resources']);
        $this->assertSame([['user' => 'fixtur01', 'limitMiB' => 1024]], $s['traffic']['users']);
        $this->assertSame(['ramMiB' => 4096, 'suspended' => true], $s['user_settings']);
        $this->assertSame([['name' => 'nginx', 'status' => 'OK']], $s['system_test']['checks']);
        foreach (['motd', 'user_processes', 'user_disk', 'user_identity'] as $gone) $this->assertTrue(!array_key_exists($gone, $s), $gone);
        $this->assertSame([['name' => 'fixtur01', 'codes' => ['lossy_json']]], $s['cgroup']['docker_daemon_config']['findings']);
    }

    public function testAFailedProbeKeepsItsLabelButNotItsOutput(): void
    {
        $s = \pmssAgentDiagnosticsSupportProject(['system_test' => ['error' => 'systemTest.php failed', 'rc' => 1, 'stderr' => '/home/otheracct/x']], 'fixtur01');
        $this->assertSame(['error' => 'systemTest.php failed', 'rc' => 1], $s['system_test']);
    }

    public function testAccountFactsReportLoginHomeProcessAndTransferState(): void
    {
        $a = $this->pmssDecodeJsonArray($this->runSupport(['--json', '--support', '--user=fixtur01']))['sections']['account_support'];
        $this->assertSame(['exists' => true, 'shell' => 'bash', 'password' => 'locked', 'expired' => true, 'suspended_marker' => true], $a['login']);
        $this->pmssAssertArraySubsetSame(['exists' => true, 'htpasswd_present' => true, 'nginx_user_config_present' => true], $a['home']);
        // Only this account's failures: the longer name fixtur010 and otheracct are not counted.
        $this->assertSame(['ssh' => 2, 'ftp' => 1], $a['auth_failures_24h']);
        $this->assertSame(true, $a['transfer_running']);
        $this->assertSame(1, $a['processes']['rtorrent']['count']);
        $this->assertSame(1, $a['processes']['sonarr']['count']);
        $this->assertSame(1, $a['processes']['other']['count']);
        $this->assertSame(2048, $a['processes']['rtorrent']['rss_kib']);
        $this->assertSame(900, $a['processes']['rtorrent']['oldest_s']);
        $this->assertSame(['open_files' => 3, 'open_files_limit' => 1024, 'control_socket_answers' => 'yes'], $a['rtorrent']);
        $this->assertSame('active', $a['user_manager']);
        $this->assertSame(200, $a['rutorrent_http']['code']);
        // The stub parser fails unless it is run from the account's home, as a real include_shell config does.
        $this->assertSame('ok', $a['lighttpd_config']);
    }

    public function testAConfigThatDoesNotParseIsReportedInvalid(): void
    {
        $out = $this->runSupport(['--json', '--support', '--user=fixtur01'], "BROKEN\n");
        $this->assertSame('invalid', $this->pmssDecodeJsonArray($out)['sections']['account_support']['lighttpd_config']);
    }

    public function testAbsentAccountAndAPrefixNameAreReportedHonestly(): void
    {
        $a = $this->pmssDecodeJsonArray($this->runSupport(['--json', '--support', '--user=fixtur02']))['sections']['account_support'];
        $this->assertSame(false, $a['login']['exists']);
        $this->assertSame(null, $a['login']['shell']);
        $this->assertSame(false, $a['home']['exists']);
        // The transfer list names fixtur01 only.
        $this->assertSame(false, $a['transfer_running']);
        $this->assertTrue(!array_key_exists('processes', $a));
    }

    public function testHostFactsReportMountsListenersUnitsAndUpdates(): void
    {
        $h = $this->pmssDecodeJsonArray($this->runSupport(['--json', '--support']))['sections']['host_support'];
        $this->assertSame([
            'home_mounted' => true, 'home_read_only' => true,
            'listening' => ['ftp' => false, 'ssh' => true, 'http' => true, 'https' => true],
            'nginx_config_ok' => false,
            'failed_units' => 2, 'reboot_required' => true, 'transfers_running' => 1, 'update_running' => false,
            'vpn' => ['wireguard' => 'active', 'openvpn' => 'inactive'],
        ], $h);
    }

    public function testDefaultViewKeepsItsExistingSectionsAndAddsTheTwoNewOnes(): void
    {
        $s = $this->pmssDecodeJsonArray($this->runSupport(['--json', '--user=fixtur01']))['sections'];
        $this->assertSame(['fixtur01', 'fixtur02', 'otheracct'], $s['users']['list']);
        $this->assertTrue(array_key_exists('user_processes', $s));
        $this->assertTrue(array_key_exists('motd', $s));
        $this->assertSame('locked', $s['account_support']['login']['password']);
        $this->assertSame(true, $s['host_support']['home_mounted']);
    }

    private function runSupport(array $arguments, string $lighttpdConfig = "x\n"): string
    {
        [$root, $socket] = $this->systemRoot();
        $this->pmssWriteFile($root.'/home/fixtur01/.lighttpd.conf', $lighttpdConfig);
        $motd = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-support-motd-'), "motd words\n");
        try {
            return $this->pmssRunRepoPhpScript('scripts/util/agentDiagnostics.php', $arguments, $this->pmssPathPrefixedEnvironment($this->commandStubs(), $this->pmssTestModeEnv([
                'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $this->scriptRoot(),
                'PMSS_AGENT_DIAGNOSTICS_SUPPORT_ROOT' => $root,
                'PMSS_AGENT_DIAGNOSTICS_MOTD_PATH' => $motd,
            ])), '');
        } finally {
            fclose($socket);
        }
    }

    /** A system root with procfs, logs, panel files, a customer file and a listening control socket. */
    private function systemRoot(): array
    {
        $root = $this->pmssMakeNamedTempDir('pmss-sup-');
        $now = date('Y-m-d\TH:i:s', time() - 600);
        $old = date('Y-m-d\TH:i:s', time() - 172800);
        $files = [
            'etc/nginx/users/fixtur01' => "conf\n",
            'home/fixtur01/.lighttpd/.htpasswd' => "fixture\n",
            'home/fixtur01/www-disabled/index.html' => "x\n",
            'home/fixtur01/'.self::FILE_NAME => "x\n",
            'var/run/reboot-required' => "\n",
            'proc/mounts' => "/dev/md0 /home ext4 ro,relatime 0 0\n",
            'proc/uptime' => "1000.00 900.00\n",
            'var/log/auth.log' => "$now h sshd[1]: Failed password for fixtur01 from 192.0.2.1 port 1 ssh2\n"
                ."$now h sshd[2]: Failed password for invalid user fixtur01 from 192.0.2.1 port 1 ssh2\n"
                ."$now h sshd[3]: Failed password for fixtur010 from 192.0.2.1 port 1 ssh2\n"
                ."$now h sshd[4]: Failed password for otheracct from 192.0.2.1 port 1 ssh2\n"
                ."$old h sshd[5]: Failed password for fixtur01 from 192.0.2.1 port 1 ssh2\n",
            'var/log/proftpd/proftpd.log' => date('Y-m-d H:i:s', time() - 60)." h proftpd[9] h (c[192.0.2.2]): USER fixtur01 (Login failed): Incorrect password\n",
        ];
        foreach ([100 => ['fixtur', 'rtorrent main', 2048, 1001], 101 => ['fixtur', 'Sonarr', 10, 1001], 102 => ['fixtur', 'bigproc', 10, 1001], 200 => ['x', 'rtorrent main', 10, 1002]] as $pid => $p) {
            $files["proc/$pid/status"] = "Name:\t{$p[1]}\nUid:\t{$p[3]}\t{$p[3]}\t{$p[3]}\t{$p[3]}\nVmRSS:\t{$p[2]} kB\n";
            $files["proc/$pid/comm"] = $p[1]."\n";
            // Field 22 (starttime) is 10000 ticks: age 1000 - 100 = 900 s.
            $files["proc/$pid/stat"] = "$pid ({$p[1]}) S ".implode(' ', array_fill(0, 18, '0'))." 10000 0 0\n";
            $files["proc/$pid/limits"] = "Max open files            1024                 4096                 files\n";
            foreach ([0, 1, 2] as $fd) $files["proc/$pid/fd/$fd"] = '';
        }
        $this->pmssWriteFiles($root, $files);
        // Bound by a relative name: a socket path is limited to 108 bytes and the temp root is long.
        $previous = getcwd();
        chdir($root.'/home/fixtur01');
        $socket = stream_socket_server('unix://.rtorrent.socket');
        chdir($previous);
        return [$root, $socket];
    }

    private function scriptRoot(): string
    {
        $root = $this->pmssMakeNamedTempDir('pmss-sup-scripts-');
        $json = static function ($value): string { return 'echo '.var_export(json_encode($value), true).';'; };
        foreach ([
            'listUsers.php' => 'echo "fixtur01\nfixtur02\notheracct\n";',
            'userSetting.php' => $json(['ramMiB' => 4096, 'suspended' => true, 'label' => self::FILE_NAME]),
            'util/checkUsers.php' => $json(['db_users' => ['otheracct']]),
            'util/accountIntegrity.php' => $json(['uid0_nonroot' => ['otheracct']]),
            'util/dockerDaemonConfigCheck.php' => $json(['enumerated' => 2, 'findings' => [['name' => 'otheracct', 'codes' => ['invalid_json']], ['name' => 'fixtur01', 'codes' => ['lossy_json']]]]),
            'util/systemTest.php' => $json(['checks' => [['name' => 'nginx', 'status' => 'OK', 'detail' => '/home/otheracct/'.self::FILE_NAME]], 'summary' => ['ok' => 1]]),
            'util/userResourcesList.php' => $json([['user' => 'fixtur01', 'ramMiB' => 4096], ['user' => 'otheracct', 'ramMiB' => 1]]),
            'showTraffic.php' => $json(['users' => [['user' => 'fixtur01', 'limitMiB' => 1024], ['user' => 'otheracct', 'limitMiB' => 1]]]),
        ] as $path => $body) {
            $this->pmssWriteExecutablePhpFile($root.'/'.$path, $body);
        }
        return $root;
    }

    private function commandStubs(): string
    {
        $uid = 1001;
        $owner = posix_geteuid();
        return $this->pmssWriteExecutableFiles($this->pmssMakeNamedTempDir('pmss-sup-bin-'), [
            // The home fixture is owned by the test runner; the account reports the uid the procfs fixture uses.
            'getent' => "#!/bin/sh\n[ \"\$2\" = fixtur01 ] && echo 'fixtur01:x:$uid:$uid::/home/fixtur01:/bin/bash' && exit 0\nexit 2\n",
            'passwd' => "#!/bin/sh\necho \"\$2 L 01/01/2026 0 99999 7 -1\"\n",
            'chage' => "#!/bin/sh\nprintf 'Account expires\\t\\t\\t\\t\\t\\t: Jan 02, 1970\\n'\n",
            'systemctl' => "#!/bin/sh\ncase \"\$*\" in\n  *--failed*) printf 'a.mount loaded failed\\nb.service loaded failed\\n' ;;\n  *openvpn*) echo inactive; exit 3 ;;\n  *) echo active ;;\nesac\n",
            'ss' => "#!/bin/sh\nprintf 'LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\\nLISTEN 0 128 [::]:80 [::]:*\\nLISTEN 0 128 *:443 *:*\\nLISTEN 0 128 0.0.0.0:2121 0.0.0.0:*\\n'\n",
            'pgrep' => "#!/bin/sh\ncase \"\$1\" in\n  -af) echo '4242 php /scripts/util/userTransfer.php fixtur01 192.0.2.9' ;;\n  -cf) case \"\$2\" in *serTransfer*) echo 1 ;; *) echo 0; exit 1 ;; esac ;;\n  -u) echo '100 rtorrent /home/fixtur01/".self::FILE_NAME."' ;;\n  *) echo 0 ;;\nesac\n",
            'curl' => "#!/bin/sh\nprintf '200 0.012'\n",
            // su -s /bin/bash <user> -c <command>: the parse command is run for real, the socket probe is answered.
            'su' => "#!/bin/sh\ncase \"\$5\" in *lighttpd*) exec /bin/sh -c \"\$5\" ;; *) echo yes ;; esac\n",
            'lighttpd' => "#!/bin/sh\n[ \"\$(pwd -P)\" = \"\$(dirname \"\$(readlink -f \"\$3\")\")\" ] || exit 9\ngrep -q BROKEN \"\$3\" && exit 255\nexit 0\n",
            'nginx' => "#!/bin/sh\nexit 1\n",
            'getconf' => "#!/bin/sh\necho 100\n",
            'id' => "#!/bin/sh\necho $uid\n",
            'quota' => "#!/bin/sh\necho 'Disk quotas for user fixtur01'\n",
            'du' => "#!/bin/sh\necho '12G /home/fixtur01'\n",
            'df' => "#!/bin/sh\necho '/dev/md0 1 1 0 50% /home'\n",
            'quotaon' => "#!/bin/sh\necho 'user quota on /home (/dev/md0) is on'\n",
        ]);
    }
}
