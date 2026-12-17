<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/opensslSsh2Compat.php';

class OpenSslSsh2CompatTest extends TestCase
{
    /**
     * Each repair runs with its package, service and file effects replaced by a recording boundary. For every case it must
     * issue exactly these commands in this order (apt, dpkg, holds, systemd, the sshd_config copies, the cache cleanup) and end
     * with this failure, or none.
     */
    public function testRepairCommandAndFailureTracesRemainStable(): void
    {
        $hold = ['function' => 'pmssHoldLibssl3ForPeclSsh2Compat'];
        $heal = ['function' => 'pmssHealOpensshServerIfMissing'];
        $downgrade = ['function' => 'pmssEnsureOpensshCompatibleWithHeldLibssl3'];
        $cases = [
            'hold dry' => $hold + ['dry' => true],
            'hold distro' => $hold + ['distro' => 11],
            'hold absent' => $hold + ['versions' => ['']],
            'hold unchanged' => $hold + ['held' => "libssl3\nopenssl\n"],
            'hold upgrade' => $hold + ['versions' => ['3.0.16', '3.0.17-1~deb12u2']],
            'hold downgrade' => $hold + ['versions' => ['3.0.18', '3.0.17-1~deb12u2']],
            'hold failed convergence' => $hold + ['versions' => ['3.0.18']],
            'hold upgrade failed' => $hold + ['versions' => ['3.0.16'], 'fail' => 'Upgrading'],
            'hold downgrade failed' => $hold + ['versions' => ['3.0.18'], 'fail' => 'Converging'],
            'hold failed query' => $hold + ['versions' => ['3.0.17-1~deb12u2', '']],
            'hold failed hold' => $hold + ['fail' => 'Holding'],
            'hold no listener' => $hold + ['versions' => ['3.0.18', '3.0.17-1~deb12u2'], 'noListener' => true],
            'heal healthy' => $heal + ['binary' => true],
            'heal missing' => $heal,
            'heal deleted' => $heal + ['binary' => true, 'deleted' => true, 'legacyMac' => true],
            'heal fallback' => $heal + ['binary' => true, 'deleted' => true, 'fallbackPid' => true],
            'heal mixed fallback' => $heal + ['binary' => true, 'deleted' => true, 'fallbackPid' => true, 'links' => ['/proc/43/exe' => '/usr/sbin/sshd']],
            'heal unreadable link' => $heal + ['binary' => true, 'fallbackPid' => true, 'links' => ['/proc/42/exe' => false, '/proc/43/exe' => false]],
            'heal empty fallback' => $heal + ['binary' => true, 'fallbackPid' => true, 'pids' => ''],
            'heal malformed fallback' => $heal + ['binary' => true, 'fallbackPid' => true, 'pids' => 'bad -42'],
            'heal no temp' => $heal + ['noTemp' => true],
            'heal download failed' => $heal + ['fail' => 'Downloading'],
            'heal incomplete' => $heal + ['debs' => ['openssh-server.deb']],
            'heal install failed' => $heal + ['fail' => 'Installing openssh'],
            'heal prerequisite failed' => $heal + ['fail' => 'Installing runit'],
            'heal hold failed' => $heal + ['fail' => 'Holding'],
            'heal invalid config' => $heal + ['invalidConfig' => true],
            'heal listener failed' => $heal + ['deleted' => true, 'noListener' => true],
            'heal template missing' => $heal + ['noTemplate' => true],
            'heal no runit' => $heal + ['debs' => ['openssh-server.deb', 'openssh-client.deb', 'openssh-sftp-server.deb']],
            'heal dry' => $heal + ['dry' => true],
            'heal distro' => $heal + ['distro' => 10],
            'downgrade success' => $downgrade,
            'downgrade dry' => $downgrade + ['dry' => true],
            'downgrade distro' => $downgrade + ['distro' => 13],
            'downgrade wrong ssl' => $downgrade + ['versions' => ['3.0.18']],
            'downgrade no temp' => $downgrade + ['noTemp' => true],
            'downgrade download failed' => $downgrade + ['fail' => 'Downloading'],
            'downgrade incomplete' => $downgrade + ['debs' => ['openssh-server.deb']],
            'downgrade install failed' => $downgrade + ['fail' => 'Installing openssh'],
            'downgrade unhold failed' => $downgrade + ['fail' => 'Unholding'],
            'downgrade invalid config' => $downgrade + ['invalidConfig' => true],
            'downgrade listener failed' => $downgrade + ['noListener' => true],
        ];

        // libssl3 and openssl are held at 3.0.17: an older pair is upgraded, a newer one is downgraded together with openssh.
        $upgrade = 'apt-get install -y libssl3=3.0.17-1~deb12u2 openssl=3.0.17-1~deb12u2';
        $converge = 'apt-get install -y --allow-downgrades --allow-change-held-packages libssl3=3.0.17-1~deb12u2 openssl=3.0.17-1~deb12u2 '
            .'openssh-server=1:9.2p1-2+deb12u7 openssh-client=1:9.2p1-2+deb12u7 openssh-sftp-server=1:9.2p1-2+deb12u7';
        $holdSsl = 'apt-mark hold libssl3 openssl';
        $restartSsh = '/usr/bin/systemctl restart ssh';
        $converged = 'libssl3 convergence failed: expected 3.0.17-1~deb12u2, got 3.0.18';

        // A missing openssh is downloaded with runit-helper, installed over the held libssl3 (a dpkg failure is tolerated), its config redeployed, held and enabled.
        $dpkg = "dpkg --force-confdef --force-confold -i ";
        $debs = static function (string ...$names): string { return implode(' ', array_map(static function (string $name): string { return "'/fixture/cache/".$name.".deb'"; }, $names)); };
        $trio = $debs('openssh-client', 'openssh-server', 'openssh-sftp-server');
        $healFetch = ["cd '/fixture/cache' && ENV apt-get download openssh-server openssh-client openssh-sftp-server runit-helper 2>&1"];
        $healInstall = array_merge($healFetch, [$dpkg.$debs('runit-helper'), $dpkg.$trio, 'cleanup /fixture/cache']);
        $redeploy = static function (string $when): array {
            return ["cp '/etc/ssh/sshd_config' '/etc/ssh/sshd_config.".$when."-20000101-000000'", "cp '/etc/seedbox/config/template.sshd_config' '/etc/ssh/sshd_config'", "chmod 644 '/etc/ssh/sshd_config'"];
        };
        $holdSsh = 'ENV apt-mark hold openssh-server openssh-client openssh-sftp-server';
        $enableSsh = 'systemctl daemon-reload && systemctl enable ssh';
        $restartDeleted = 'systemctl daemon-reload && systemctl enable ssh && systemctl restart ssh';
        $healToHold = array_merge($healInstall, $redeploy('pre-heal'), [$holdSsh]);
        $healDone = array_merge($healToHold, ['mkdir /run/sshd']);
        $healSwapped = array_merge($healDone, [$restartDeleted]);
        $healEnabled = array_merge($healDone, [$enableSsh]);
        $stripMac = "sed -i 's/,hmac-ripemd160,hmac-ripemd160@openssh.com//g; s/,hmac-ripemd160//g; s/hmac-ripemd160@openssh.com,//g; s/hmac-ripemd160,//g' /etc/ssh/sshd_config";
        $healTemp = 'pmssHealOpensshServerIfMissing: ';

        // A newer openssh than the held libssl3 supports is replaced by the pinned version from the repository.
        $downFetch = ['ENV apt-mark unhold openssh-server openssh-client openssh-sftp-server 2>/dev/null || true',
            "cd '/fixture/cache' && ENV apt-get download openssh-server='1:9.2p1-2+deb12u7' openssh-client='1:9.2p1-2+deb12u7' openssh-sftp-server='1:9.2p1-2+deb12u7' 2>&1"];
        $downInstall = array_merge($downFetch, [$dpkg.$debs('openssh-client', 'openssh-server', 'openssh-sftp-server', 'runit-helper'), 'cleanup /fixture/cache']);
        $downToConfig = array_merge($downInstall, $redeploy('pre-downgrade'));
        $downDone = array_merge($downToConfig, ['systemctl daemon-reload && systemctl restart ssh']);
        $downTemp = 'pmssEnsureOpensshCompatibleWithHeldLibssl3: ';

        // [commands in order, failure message]
        $expected = [
            'hold dry' => [[], ''], 'hold distro' => [[], ''], 'hold absent' => [[], ''], 'hold unchanged' => [[], ''],
            'hold upgrade' => [[$upgrade, $holdSsl], ''],
            'hold downgrade' => [[$converge, $holdSsl, $restartSsh], ''],
            'hold failed convergence' => [[$converge], $converged],
            'hold upgrade failed' => [[$upgrade], 'Unable to upgrade libssl3/openssl to 3.0.17-1~deb12u2'],
            'hold downgrade failed' => [[$converge], 'Unable to converge libssl3/openssl/openssh to the 3.0.17-1~deb12u2-compatible set'],
            'hold failed query' => [[], 'Unable to read libssl3 version after convergence'],
            'hold failed hold' => [[$holdSsl], 'Unable to hold libssl3/openssl after convergence'],
            'hold no listener' => [[$converge, $holdSsl], ''],
            'heal healthy' => [[], ''],
            'heal missing' => [$healEnabled, ''],
            'heal deleted' => [array_merge($healToHold, [$stripMac, 'mkdir /run/sshd', $restartDeleted]), ''],
            'heal fallback' => [$healSwapped, ''],
            'heal mixed fallback' => [[], ''],
            'heal unreadable link' => [$healSwapped, ''],
            'heal empty fallback' => [[], ''],
            'heal malformed fallback' => [[], ''],
            'heal no temp' => [[], $healTemp.'temp dir creation failed'],
            'heal download failed' => [array_merge($healFetch, ['cleanup /fixture/cache']), $healTemp.'download failed'],
            'heal incomplete' => [array_merge($healFetch, ['cleanup /fixture/cache']), $healTemp.'incomplete deb set'],
            'heal install failed' => [$healEnabled, ''],
            'heal prerequisite failed' => [$healEnabled, ''],
            'heal hold failed' => [$healToHold, $healTemp.'hold failed'],
            'heal invalid config' => [$healDone, $healTemp.'sshd -t failed after install'],
            'heal listener failed' => [$healSwapped, $healTemp.'sshd not listening after restart'],
            'heal template missing' => [array_merge($healInstall, [$holdSsh, 'mkdir /run/sshd', $enableSsh]), ''],
            'heal no runit' => [array_merge($healFetch, [$dpkg.$trio, 'cleanup /fixture/cache'], $redeploy('pre-heal'), [$holdSsh, 'mkdir /run/sshd', $enableSsh]), ''],
            'heal dry' => [[], ''], 'heal distro' => [[], ''],
            'downgrade success' => [$downDone, ''],
            'downgrade dry' => [[], ''], 'downgrade distro' => [[], ''], 'downgrade wrong ssl' => [[], ''],
            'downgrade no temp' => [[], $downTemp.'temp dir creation failed'],
            'downgrade download failed' => [array_merge($downFetch, ['cleanup /fixture/cache']), $downTemp.'download failed'],
            'downgrade incomplete' => [array_merge($downFetch, ['cleanup /fixture/cache']), $downTemp.'incomplete debs'],
            'downgrade install failed' => [$downInstall, $downTemp.'dpkg -i failed'],
            'downgrade unhold failed' => [$downDone, ''],
            'downgrade invalid config' => [$downToConfig, $downTemp.'sshd -t failed'],
            'downgrade listener failed' => [$downDone, $downTemp.'sshd not listening after restart'],
        ];
        $this->assertSame(array_keys($cases), array_keys($expected));

        foreach ($cases as $name => $case) {
            $trace = $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/tests/fixtures/opensslSsh2Trace.php', '', [
                'PMSS_OPENSSL_TRACE_CASE' => json_encode($case),
            ]);
            $commands = [];
            $failure = '';
            foreach ($trace as $row) {
                if ($row[0] === 'step') $commands[] = $row[2];
                if ($row[0] === 'mkdir') $commands[] = 'mkdir '.$row[1];
                if ($row[0] === 'cleanup') $commands[] = 'cleanup '.$row[1];
                if ($row[0] === 'exception') $failure = str_replace('OpenSslSsh2Trace\\', '', $row[2]);
            }
            $this->assertSame($expected[$name], [$commands, $failure], $name);
        }
    }

    public function testOpenSshPackageSpecsPreserveInstallAndDownloadShapes(): void
    {
        $version = '1:9.2p1-2+deb12u7';

        $this->assertSame('openssh-server openssh-client openssh-sftp-server', \pmssOpenSslSsh2CompatOpenSshPackages());
        $this->assertSame('openssh-server=1:9.2p1-2+deb12u7 openssh-client=1:9.2p1-2+deb12u7 openssh-sftp-server=1:9.2p1-2+deb12u7', \pmssOpenSslSsh2CompatOpenSshPackages($version));
        $this->assertSame("openssh-server='1:9.2p1-2+deb12u7' openssh-client='1:9.2p1-2+deb12u7' openssh-sftp-server='1:9.2p1-2+deb12u7'", \pmssOpenSslSsh2CompatOpenSshPackages($version, true));
    }

    public function testPackageHoldMatchingRequiresExactLines(): void
    {
        $held = "libssl3\nopenssl\nnot-openssh-server\n";

        $this->assertTrue(\pmssOpenSslSsh2CompatPackageHeld($held, 'libssl3'));
        $this->assertTrue(\pmssOpenSslSsh2CompatPackageHeld($held, 'openssl'));
        $this->assertFalse(\pmssOpenSslSsh2CompatPackageHeld($held, 'openssh-server'));
    }

    public function testDebFilteringPreservesDeterministicPrefixSelection(): void
    {
        $debs = [
            '/tmp/runit-helper_2.16.2_all.deb',
            '/tmp/openssh-client_1%3a9.2p1-2+deb12u7_amd64.deb',
            '/tmp/openssh-server_1%3a9.2p1-2+deb12u7_amd64.deb',
            '/tmp/other_1.0_amd64.deb',
        ];

        $this->assertSame([
            '/tmp/runit-helper_2.16.2_all.deb',
        ], \pmssOpenSslSsh2CompatDebsByPrefix($debs, 'runit-helper'));
        $this->assertSame([], \pmssOpenSslSsh2CompatDebsByPrefix($debs, 'missing'));
        $this->assertSame([
            '/tmp/openssh-client_1%3a9.2p1-2+deb12u7_amd64.deb',
            '/tmp/openssh-server_1%3a9.2p1-2+deb12u7_amd64.deb',
        ], \pmssOpenSslSsh2CompatDebsByPrefix($debs, 'openssh'));
    }

    public function testDpkgInstallCommandKeepsConfPreserveFlagsAndDebOrder(): void
    {
        $command = \pmssOpenSslSsh2CompatDpkgInstallCommand([
            '/tmp/openssh-client.deb',
            '/tmp/openssh-server.deb',
        ]);

        $this->assertStringContainsAllStrings(['dpkg --force-confdef --force-confold -i',
            "'/tmp/openssh-client.deb' '/tmp/openssh-server.deb'"], $command);
    }

    public function testVersionQueryCommandUsesPayloadOnlyDpkgFormat(): void
    {
        $this->assertSame("dpkg-query -W -f='\${Version}' 'libssl3' 2>/dev/null", \pmssOpenSslSsh2CompatVersionQueryCommand('libssl3'));
    }

    public function testDpkgBaselineIsTheOnlyDeclarativeCompatibilityAuthority(): void
    {
        $baseline = $this->pmssReadRepoFile('scripts/lib/update/dpkg/selections-debian12.txt');
        foreach (['libssl3:amd64', 'openssl', 'openssh-client', 'openssh-server', 'openssh-sftp-server'] as $package) {
            $this->assertStringContainsString($package."\thold\n", $baseline);
        }
    }
}
