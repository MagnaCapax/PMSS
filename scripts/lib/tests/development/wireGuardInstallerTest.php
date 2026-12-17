<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

require_once dirname(__DIR__, 2).'/wireguard.php';

class WireGuardInstallerTest extends TestCase
{
    public function testGuideEndpointWithoutStoreRecordKeepsHostEndpoint(): void
    {
        $user = 'wg'.bin2hex(random_bytes(3));
        $this->pmssWithEnv(['PMSS_WG_DNS_IP' => '198.51.100.10'], function () use ($user): void {
            // No root store record exists for this account, so the host endpoint stays.
            $this->assertSame('seed.example.com', \wgUserGuideEndpoint($user, 'seed.example.com'));
            $this->assertSame('seed.example.com', \wgUserGuideEndpoint('../bad', 'seed.example.com'));
        });
    }

    public function testResolveEndpointSourcePriority(): void
    {
        $cases = [
            [['PMSS_WG_DNS_IP' => '198.51.100.10', 'PMSS_WG_EXTERNAL_IP' => null, 'PMSS_WG_INTERFACE_IP' => null], '198.51.100.10', 'hostname'],
            [['PMSS_WG_DNS_IP' => '10.0.0.1', 'PMSS_WG_EXTERNAL_IP' => '203.0.113.5', 'PMSS_WG_INTERFACE_IP' => '10.0.0.2'], '203.0.113.5', 'external'],
            [['PMSS_WG_DNS_IP' => '10.0.0.2', 'PMSS_WG_EXTERNAL_IP' => '10.0.0.5', 'PMSS_WG_INTERFACE_IP' => '198.51.100.20'], '198.51.100.20', 'interface'],
            [['PMSS_WG_DNS_IP' => '10.0.0.3', 'PMSS_WG_EXTERNAL_IP' => '', 'PMSS_WG_INTERFACE_IP' => '10.0.0.4'], '10.0.0.4', 'interface_private'],
            [['PMSS_WG_DNS_IP' => 'seed.example.com', 'PMSS_WG_EXTERNAL_IP' => '', 'PMSS_WG_INTERFACE_IP' => ''], '', 'unknown'],
        ];

        foreach ($cases as [$env, $expectedIp, $expectedSource]) {
            $this->pmssWithEnv($env, function () use ($expectedIp, $expectedSource): void {
                [$ip, $source] = \wgResolveEndpoint('seed.example.com');
                $this->assertEquals($expectedIp, $ip);
                $this->assertEquals($expectedSource, $source);
            });
        }
    }

    public function testResolveClientEndpointPrefersResolvableHostname(): void
    {
        $this->pmssWithEnv([
            'PMSS_WG_DNS_IP'       => '198.51.100.10',
            'PMSS_WG_INTERFACE_IP' => '10.0.0.2',
            'PMSS_WG_EXTERNAL_IP'  => '',
        ], function (): void {
            [$endpoint, $source] = \wgResolveClientEndpoint('seed.example.com');

            $this->assertSame('seed.example.com', $endpoint);
            $this->assertSame('hostname', $source);
            $guide = \wgBuildClientGuide('server-pub', $endpoint, 51820);
            $this->assertStringContainsString('Endpoint = seed.example.com:51820', $guide);
        });
    }

    public function testResolveClientEndpointFallsBackToIpWhenHostnameCannotResolve(): void
    {
        $this->pmssWithEnv([
            'PMSS_WG_DNS_IP'       => 'seed.example.com',
            'PMSS_WG_INTERFACE_IP' => '198.51.100.20',
            'PMSS_WG_EXTERNAL_IP'  => '',
        ], function (): void {
            [$endpoint, $source] = \wgResolveClientEndpoint('seed.example.com');

            $this->assertSame('198.51.100.20', $endpoint);
            $this->assertSame('interface', $source);
        });
    }

    public function testExternalEndpointUrlCandidatesIncludePrimaryAndBackup(): void
    {
        $urls = \wgExternalEndpointUrlCandidates();
        $this->assertTrue(is_array($urls) && count($urls) >= 2, 'Expected at least two external endpoint URL candidates');
    }

    public function testValidatePublicIpRejectsPrivateRanges(): void
    {
        foreach (['10.0.0.1', '127.0.0.1'] as $ip) {
            $this->assertEquals(null, \wgValidatePublicIp($ip));
        }
    }

    public function testValidatePublicKeyAcceptsBase64Key(): void
    {
        // Base64-encoded 32-byte zero buffer.
        $key = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $this->assertTrue(\wgValidatePublicKey($key));
    }

    public function testValidatePublicKeyRejectsInvalidKey(): void
    {
        foreach (['not-a-key', 'AAAA'] as $key) {
            $this->assertEquals(false, \wgValidatePublicKey($key));
        }
    }

    public function testWriteConfigOverwritesExisting(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $config = $dir.'/wg0.conf';
        $this->pmssWriteFile($config, 'existing');

        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

	        $this->pmssWithEnv([
	            'PMSS_WG_CONFIG_DIR' => $dir,
	            'PMSS_WG_HOME_BASE'  => $homeBase,
	            'PMSS_WG_USER_LIST'  => 'dummy',
	        ], function (): void {
	            \wireguardWriteConfig('dummy', 12345);
	        });

        $contents = (string) file_get_contents($config);
        $this->assertStringContainsAllStrings(['PrivateKey = dummy', 'ListenPort = 12345'], $contents);
    }

    public function testWriteConfigIncludesPeersFromUserKeys(): void
    {
        $dir      = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

        // Base64-encoded 32-byte buffers as dummy public keys.
        $aliceKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $bobKey   = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';

        $this->pmssWriteFile($homeBase.'/fixtur01/.wireguard-public-key', $aliceKey."\n");
        $this->pmssWriteFile($homeBase.'/fixtur02/.wireguard-public-key', $bobKey."\n");

        $this->pmssWithEnv([
            'PMSS_WG_CONFIG_DIR' => $dir,
            'PMSS_WG_HOME_BASE'  => $homeBase,
            'PMSS_WG_USER_LIST'  => 'fixtur01,fixtur02',
        ], function () use ($dir, $aliceKey, $bobKey): void {
            \wireguardWriteConfig('dummy', 12345);
            $config = $dir.'/wg0.conf';
            $contents = $this->pmssAssertFileContainsAllStrings($config, [
                'PrivateKey = dummy',
                'PublicKey = '.$aliceKey,
                'PublicKey = '.$bobKey,
            ]);
            $this->assertMatches('/AllowedIPs = 10\\.90\\.90\\.[0-9]+\\/32/', $contents);
        });
    }

    public function testWriteConfigReturnsFalseWhenConfigPathCannotBeWritten(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

        $this->pmssWithEnv([
            'PMSS_WG_CONFIG_DIR' => $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700).'/missing/config',
            'PMSS_WG_HOME_BASE'  => $homeBase,
            'PMSS_WG_USER_LIST'  => 'dummy',
        ], function (): void {
            $this->assertFalse(\wireguardWriteConfig('dummy', 12345));
        });
    }

    public function testEnsureKeysReusesExisting(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $this->pmssWriteFile($dir.'/server_private.key', "priv\n");
        $this->pmssWriteFile($dir.'/server_public.key', "pub\n");

        $this->pmssWithEnv([], function () use ($dir): void {
            [$priv, $pub] = \wgEnsureKeys($dir);
            $this->assertEquals('priv', $priv);
            $this->assertEquals('pub', $pub);
        });
    }

    public function testEnsureKeysUsesEnvOverridesWhenGenerating(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

        $this->pmssWithEnv([
            'PMSS_WG_PRIVATE_KEY' => 'env-priv',
            'PMSS_WG_PUBLIC_KEY'  => 'env-pub',
        ], function () use ($dir): void {
            [$priv, $pub] = \wgEnsureKeys($dir);
            $this->assertEquals('env-priv', $priv);
            $this->assertEquals('env-pub', $pub);
            $this->assertEquals("env-priv\n", (string) file_get_contents($dir.'/server_private.key'));
            $this->assertEquals("env-pub\n", (string) file_get_contents($dir.'/server_public.key'));
        });
    }

    public function testEnsureKeysHandlesGenerationFailure(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

        $this->pmssWithEnv([
            'PMSS_WG_PRIVATE_KEY' => '',
        ], function () use ($dir): void {
            [$priv, $pub] = \wgEnsureKeys($dir);
            $this->assertEquals('', $priv);
            $this->assertEquals('', $pub);
            $this->assertTrue(!file_exists($dir.'/server_private.key'));
            $this->assertTrue(!file_exists($dir.'/server_public.key'));
        });
    }

    public function testEnsureKeysReturnsEmptyWhenPersistFails(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700).'/missing';

        $this->pmssWithEnv([
            'PMSS_WG_PRIVATE_KEY' => 'env-priv',
            'PMSS_WG_PUBLIC_KEY'  => 'env-pub',
        ], function () use ($dir): void {
            [$priv, $pub] = \wgEnsureKeys($dir);
            $this->assertEquals('', $priv);
            $this->assertEquals('', $pub);
            $this->assertFalse(file_exists($dir.'/server_private.key'));
            $this->assertFalse(file_exists($dir.'/server_public.key'));
        });
    }

    public function testBootstrapUserGuideSeedsTemplateWhenPublicKeyAlreadyRegistered(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $publicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $this->pmssWriteFile($homeBase.'/fixtur01/.wireguard-public-key', $publicKey."\n");

        $guide = \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE' => $homeBase,
        ], function () use ($guide): void {
            \wgBootstrapUserGuide('fixtur01', $guide);
        });

        $file = $homeBase.'/fixtur01/wireguard.txt';
        $this->assertTrue(file_exists($file), 'registered-key user missing wireguard.txt');
        $this->assertEquals($guide, (string) file_get_contents($file));
        $this->assertEquals($publicKey."\n", (string) file_get_contents($homeBase.'/fixtur01/.wireguard-public-key'));
        $this->assertEquals('600', substr(sprintf('%o', fileperms($file)), -3));
    }

    public function testBootstrapUserGuideKeepsExistingReadyImportGuideForRegisteredKey(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $this->pmssWriteFile($homeBase.'/fixtur01/.wireguard-public-key', "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\n");
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', "[Interface]\nPrivateKey = keep-me\n");

        $guide = \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE' => $homeBase,
        ], function () use ($guide): void {
            \wgBootstrapUserGuide('fixtur01', $guide);
        });

        $this->assertEquals("[Interface]\nPrivateKey = keep-me\n", (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt'));
    }

    public function testBuildClientGuideCreatesReadyImportTemplate(): void
    {
        $guide = \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820);

        $this->assertStringContainsAllStrings(["PrivateKey = <client private key>\n", "PublicKey = server-pub\n", "Endpoint = vpn.example.com:51820\n"], $guide);
        $this->assertTrue(strpos($guide, 'WireGuard server ready') === false, 'client guide should be importable without prose');
    }

    public function testBootstrapUserGuideGeneratesKeypairAndGuide(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $this->pmssEnsureDir($homeBase.'/fixtur01');

        $guide = \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820);
        $publicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'           => $homeBase,
            'PMSS_WG_CLIENT_PRIVATE_KEY'  => 'client-private',
            'PMSS_WG_CLIENT_PUBLIC_KEY'   => $publicKey,
        ], function () use ($guide): void {
            \wgBootstrapUserGuide('fixtur01', $guide);
        });

        $guidePath = $homeBase.'/fixtur01/wireguard.txt';
        $keyPath   = $homeBase.'/fixtur01/.wireguard-public-key';

        $guideContents = $this->pmssAssertFileContainsAllStrings($guidePath, ["PrivateKey = client-private\n"], 'wireguard.txt should be created for bootstrap users');
        $this->assertTrue(file_exists($keyPath), '.wireguard-public-key should be created for bootstrap users');
        $this->assertTrue(strpos($guideContents, '<client private key>') === false, 'bootstrap guide should not keep the placeholder');
        $this->assertEquals($publicKey."\n", (string) file_get_contents($keyPath));
        $this->assertEquals('600', substr(sprintf('%o', fileperms($guidePath)), -3));
        $this->assertEquals('600', substr(sprintf('%o', fileperms($keyPath)), -3));
    }

    public function testBootstrapUserGuideNeverCopiesALinkedKeyFileTarget(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $this->pmssEnsureDir($homeBase.'/fixtur01');
        $outside = $this->pmssMakeTempDir('pmss-wireguard-outside-', 0700).'/root-only.txt';
        $this->pmssWriteFile($outside, "outside-marker-line\n");
        symlink($outside, $homeBase.'/fixtur01/.wireguard-public-key');

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'           => $homeBase,
            'PMSS_WG_CLIENT_PRIVATE_KEY'  => 'client-private',
            'PMSS_WG_CLIENT_PUBLIC_KEY'   => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        ], function (): void {
            \wgBootstrapUserGuide('fixtur01', \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820));
        });

        foreach (['.wireguard-public-key', 'wireguard.txt'] as $name) {
            $path = $homeBase.'/fixtur01/'.$name;
            $contents = is_link($path) ? false : @file_get_contents($path);
            $this->assertTrue($contents === false || strpos($contents, 'outside-marker-line') === false, $name.' must not receive the link target');
        }
        $this->assertTrue(is_link($homeBase.'/fixtur01/.wireguard-public-key'), 'a linked key file is left untouched');
        $this->assertFalse(file_exists($homeBase.'/fixtur01/wireguard.txt'), 'no guide is written while the key file cannot be read');
        $this->assertEquals("outside-marker-line\n", (string) file_get_contents($outside));
    }

    /**
     * Root reads the account's guide and key file: a file with a second hard link, a pipe and a file over the size bound are
     * refused unread, so the run changes nothing and creates nothing.
     */
    public function testGuideCodeReadsAccountFilesOnlyThroughTheVerifiedReader(): void
    {
        $managed = \wgApplyPrivateKeyToGuide(\wgBuildClientGuide('server-pub', 'vpn.example.com', 51820), 'client-private');
        $managed = str_replace('Address = 10.90.90.X/32', 'Address = 10.90.90.7/32', $managed);
        $oversize = $managed.str_repeat("# padding\n", 7000);
        $env = ['PMSS_WG_CLIENT_PRIVATE_KEY' => 'client-private', 'PMSS_WG_CLIENT_PUBLIC_KEY' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='];
        $this->assertTrue(strlen($oversize) > 65536);

        // account file name, how it is made unusable, text it holds, the call run over it
        $cases = [];
        foreach (['link' => $managed, 'oversize' => $oversize] as $kind => $text) {
            $cases[] = ['wireguard.txt', $kind, $text, 'bootstrap'];
            $cases[] = ['wireguard.txt', $kind, $text, 'sync'];
        }
        $cases[] = ['.wireguard-public-key', 'link', "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\n", 'bootstrap'];
        $cases[] = ['.wireguard-public-key', 'oversize', str_repeat('A', 70000), 'bootstrap'];
        $cases[] = ['.wireguard-public-key', 'pipe', '', 'bootstrap']; // last: an unbounded read of a pipe never returns

        foreach ($cases as [$name, $kind, $text, $call]) {
            $label = $name.' '.$kind.' '.$call;
            $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
            $home = $this->pmssEnsureDir($homeBase.'/fixtur01');
            $outside = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-wireguard-outside-', 0700).'/other-file', $text);
            if ($kind === 'link') {
                $this->assertTrue(link($outside, $home.'/'.$name), $label);
            } elseif ($kind === 'oversize') {
                $this->pmssWriteFile($home.'/'.$name, $text);
            } else {
                $this->assertTrue(function_exists('posix_mkfifo') && posix_mkfifo($home.'/'.$name, 0600), $label);
            }
            $this->pmssWithEnv($env + ['PMSS_WG_HOME_BASE' => $homeBase], function () use ($call, $managed): void {
                if ($call === 'bootstrap') {
                    \wgBootstrapUserGuide('fixtur01', \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820));
                    return;
                }
                \wgSyncUserGuideAddresses([['user' => 'fixtur01', 'key' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', 'ip' => '10.90.90.42']]);
            });

            if ($kind === 'pipe') {
                $this->assertSame('fifo', filetype($home.'/'.$name), $label.': the pipe is left in place');
            } else {
                $this->assertSame($text, (string) file_get_contents($home.'/'.$name), $label.': the file is left as it was');
                $this->assertSame($text, (string) file_get_contents($outside), $label.': the other name of the file is untouched');
            }
            $other = $name === 'wireguard.txt' ? '.wireguard-public-key' : 'wireguard.txt';
            $this->assertFalse(file_exists($home.'/'.$other), $label.': nothing is created beside a file that could not be read safely');
        }
    }

    public function testBootstrapUserGuideSkipsExistingManualGuide(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', "[Interface]\nPrivateKey = manual-key\n");

        $guide = \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'           => $homeBase,
            'PMSS_WG_CLIENT_PRIVATE_KEY'  => 'client-private',
            'PMSS_WG_CLIENT_PUBLIC_KEY'   => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        ], function () use ($guide): void {
            \wgBootstrapUserGuide('fixtur01', $guide);
        });

        $this->assertEquals("[Interface]\nPrivateKey = manual-key\n", (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt'));
        $this->assertTrue(!file_exists($homeBase.'/fixtur01/.wireguard-public-key'), 'manual guides should not be replaced automatically');
    }

    public function testBootstrapUserGuideRepairsManagedGuideMissingPublicKeyFile(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

        $guide = \wgApplyPrivateKeyToGuide(
            \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820),
            'client-private'
        );
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $publicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $publicKey,
        ], function () use ($guide): void {
            \wgBootstrapUserGuide('fixtur01', $guide);
        });

        $this->assertEquals($guide, (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt'));
        $this->assertEquals($publicKey."\n", (string) file_get_contents($homeBase.'/fixtur01/.wireguard-public-key'));
    }

    public function testBootstrapUserGuideRestoresOriginalGuideWhenPublicKeyWriteFails(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);

        $guide = \wgBuildClientGuide('server-pub', 'vpn.example.com', 51820);
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);
        $this->pmssEnsureDir($homeBase.'/fixtur01/.wireguard-public-key');

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'           => $homeBase,
            'PMSS_WG_CLIENT_PRIVATE_KEY'  => 'client-private',
            'PMSS_WG_CLIENT_PUBLIC_KEY'   => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        ], function () use ($guide): void {
            \wgBootstrapUserGuide('fixtur01', $guide);
        });

        $this->assertEquals($guide, (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt'));
        $this->assertTrue(is_dir($homeBase.'/fixtur01/.wireguard-public-key'), 'failed public key target should remain untouched');
    }

    public function testApplyAssignedIpToGuideReplacesPlaceholderAddress(): void
    {
        $guide = "[Interface]\nAddress = 10.90.90.X/32\n"
            ."[Peer]\nAllowedIPs = 10.90.90.X/32\n";

        $updated = \wgApplyAssignedIpToGuide($guide, '10.90.90.42');

        $this->assertStringContainsAllStrings(["Address = 10.90.90.42/32\n", "AllowedIPs = 10.90.90.42/32\n"], $updated);
        $this->assertTrue(strpos($updated, '10.90.90.X/32') === false, 'placeholder should be removed from the guide');
    }

    public function testApplyAssignedIpToGuideRefreshesExistingAddress(): void
    {
        $guide = "[Interface]\nAddress = 10.90.90.9/32\n"
            ."[Peer]\nAllowedIPs = 10.90.90.9/32\n";

        $updated = \wgApplyAssignedIpToGuide($guide, '10.90.90.77');

        $this->assertStringContainsAllStrings(["Address = 10.90.90.77/32\n", "AllowedIPs = 10.90.90.77/32\n"], $updated);
        $this->assertTrue(strpos($updated, '10.90.90.9/32') === false, 'stale assigned IP should be replaced');
    }

    public function testApplyAssignedIpToGuideLeavesUnrelatedContentUntouched(): void
    {
        $guide = "WireGuard server ready\nDNS = 1.1.1.1\n";

        $updated = \wgApplyAssignedIpToGuide($guide, '10.90.90.88');

        $this->assertEquals($guide, $updated);
    }

    public function testSyncUserGuideAddressesUpdatesExistingGuide(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $publicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

        $guide = "[Interface]\nPrivateKey = client-private\nAddress = 10.90.90.X/32\n"
            ."[Peer]\nAllowedIPs = 10.90.90.X/32\n";
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $publicKey,
        ], function () use ($guide, $publicKey): void {
            \wgSyncUserGuideAddresses([
                ['user' => 'fixtur01', 'key' => $publicKey, 'ip' => '10.90.90.42'],
            ], $guide);
        });

        $updated = (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt');
        $this->assertStringContainsAllStrings(["Address = 10.90.90.42/32\n", "AllowedIPs = 10.90.90.42/32\n"], $updated);
    }

    public function testSyncUserGuideAddressesCreatesGuideFromFallback(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $this->pmssEnsureDir($homeBase.'/fixtur01');
        $publicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

        $guide = "[Interface]\nPrivateKey = client-private\nAddress = 10.90.90.X/32\n"
            ."[Peer]\nAllowedIPs = 10.90.90.X/32\n";

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $publicKey,
        ], function () use ($guide, $publicKey): void {
            \wgSyncUserGuideAddresses([
                ['user' => 'fixtur01', 'key' => $publicKey, 'ip' => '10.90.90.55'],
            ], $guide);
        });

        $file = $homeBase.'/fixtur01/wireguard.txt';
        $this->pmssAssertFileContainsAllStrings($file, [
            "Address = 10.90.90.55/32\n",
            "AllowedIPs = 10.90.90.55/32\n",
        ], 'wireguard.txt should be created from the fallback guide');
    }

    public function testSyncUserGuideAddressesUsesEntryMatchingGuidePrivateKey(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $matchingKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $otherKey = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';
        $guide = "[Interface]\nPrivateKey = client-private\nAddress = 10.90.90.X/32\n"
            ."[Peer]\nAllowedIPs = 10.90.90.X/32\n";
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $matchingKey,
        ], function () use ($matchingKey, $otherKey): void {
            \wgSyncUserGuideAddresses([
                ['user' => 'fixtur01', 'key' => $otherKey, 'ip' => '10.90.90.41'],
                ['user' => 'fixtur01', 'key' => $matchingKey, 'ip' => '10.90.90.42'],
            ]);
        });

        $updated = (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt');
        $this->assertStringContainsString("Address = 10.90.90.42/32\n", $updated);
        $this->assertTrue(strpos($updated, '10.90.90.41/32') === false, 'guide used the non-matching key address');
    }

    public function testSyncUserGuideAddressesLeavesGuideWhenNoEntryMatches(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $matchingKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $otherKey = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';
        $guide = "[Interface]\nPrivateKey = client-private\nAddress = 10.90.90.9/32\n";
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $matchingKey,
        ], function () use ($otherKey): void {
            \wgSyncUserGuideAddresses([
                ['user' => 'fixtur01', 'key' => $otherKey, 'ip' => '10.90.90.42'],
            ]);
        });

        $this->assertSame($guide, (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt'));
    }

    public function testSyncUserGuideAddressesReconcilesMigratedPeer(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $clientPublicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $guide = \wgApplyPrivateKeyToGuide(
            \wgBuildClientGuide('old-server-public', 'old.example.com', 12345),
            'client-private'
        );
        $this->pmssWriteFile($homeBase.'/fixtur01/.wireguard-public-key', $clientPublicKey."\n");
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $clientPublicKey,
        ], function () use ($clientPublicKey): void {
            \wgSyncUserGuideAddresses(
                [['user' => 'fixtur01', 'key' => $clientPublicKey, 'ip' => '10.90.90.42']],
                '',
                'current-server-public',
                '198.51.100.10',
                51820
            );
        });

        $updated = (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt');
        $this->assertStringContainsAllStrings([
            "PrivateKey = client-private\n",
            "PublicKey = current-server-public\n",
            "Endpoint = 198.51.100.10:51820\n",
        ], $updated);
        $this->assertStringNotContainsString('old-server-public', $updated);
        $this->assertStringNotContainsString('old.example.com:12345', $updated);
    }

    public function testSyncUserGuideAddressesIgnoresLegacyHomeBillingMarker(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $clientPublicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $guide = \wgApplyPrivateKeyToGuide(
            \wgBuildClientGuide('old-server-public', 'old.example.com', 12345),
            'client-private'
        );
        $this->pmssWriteFile($homeBase.'/fixtur01/.billingId', "696\n");
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $clientPublicKey,
            'PMSS_WG_DNS_IP'            => '198.51.100.10',
        ], function () use ($clientPublicKey): void {
            \wgSyncUserGuideAddresses(
                [['user' => 'fixtur01', 'key' => $clientPublicKey, 'ip' => '10.90.90.42']],
                '',
                'current-server-public',
                '198.51.100.10',
                51820
            );
        });

        // The home marker is not a billing identity source; the host endpoint stays.
        $this->assertStringContainsString(
            "Endpoint = 198.51.100.10:51820\n",
            (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt')
        );
    }

    public function testSyncUserGuideAddressesKeepsHostEndpointWithoutMatchingServiceDns(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $clientPublicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $guide = \wgApplyPrivateKeyToGuide(
            \wgBuildClientGuide('old-server-public', 'old.example.com', 12345),
            'client-private'
        );
        foreach (['fixtur01', 'fixtur02'] as $user) {
            $this->pmssWriteFile($homeBase.'/'.$user.'/wireguard.txt', $guide);
        }
        $this->pmssWriteFile($homeBase.'/fixtur01/.billingId', "696\n");

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $clientPublicKey,
            'PMSS_WG_DNS_IP'            => '203.0.113.20',
        ], function () use ($clientPublicKey): void {
            \wgSyncUserGuideAddresses([
                ['user' => 'fixtur01', 'key' => $clientPublicKey, 'ip' => '10.90.90.42'],
                ['user' => 'fixtur02', 'key' => $clientPublicKey, 'ip' => '10.90.90.43'],
            ], '', 'current-server-public', '198.51.100.10', 51820);
        });

        foreach (['fixtur01', 'fixtur02'] as $user) {
            $this->assertStringContainsString(
                "Endpoint = 198.51.100.10:51820\n",
                (string) file_get_contents($homeBase.'/'.$user.'/wireguard.txt')
            );
        }
    }

    public function testSyncUserGuideAddressesUpdatesInterfaceOnlyAddressWithoutAddingPeer(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $clientPublicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $guide = "[Interface]\nPrivateKey = client-private\nAddress = 10.90.90.X/32\n";
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $clientPublicKey,
        ], function () use ($clientPublicKey): void {
            \wgSyncUserGuideAddresses(
                [['user' => 'fixtur01', 'key' => $clientPublicKey, 'ip' => '10.90.90.42']],
                '',
                'current-server-public',
                '198.51.100.10',
                51820
            );
        });

        $updated = (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt');
        $this->assertSame(
            "[Interface]\nPrivateKey = client-private\nAddress = 10.90.90.42/32\n",
            $updated
        );
        $this->assertStringNotContainsString('[Peer]', $updated);
        $this->assertStringNotContainsString('PublicKey =', $updated);
        $this->assertStringNotContainsString('Endpoint =', $updated);
    }

    public function testSyncUserGuideAddressesSecondRunDoesNotWrite(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $clientPublicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $guide = \wgApplyPrivateKeyToGuide(
            \wgBuildClientGuide('old-server-public', 'old.example.com', 12345),
            'client-private'
        );
        $file = $homeBase.'/fixtur01/wireguard.txt';
        $this->pmssWriteFile($file, $guide);
        $assigned = [['user' => 'fixtur01', 'key' => $clientPublicKey, 'ip' => '10.90.90.42']];

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $clientPublicKey,
        ], function () use ($assigned, $file): void {
            \wgSyncUserGuideAddresses($assigned, '', 'current-server-public', '198.51.100.10', 51820);
            $first = (string) file_get_contents($file);
            $this->assertTrue(touch($file, 946684800), 'Failed to set idempotence sentinel timestamp');
            clearstatcache(true, $file);

            \wgSyncUserGuideAddresses($assigned, '', 'current-server-public', '198.51.100.10', 51820);
            clearstatcache(true, $file);

            $this->assertSame($first, (string) file_get_contents($file));
            $this->assertSame(946684800, filemtime($file), 'Second reconciliation rewrote an unchanged guide');
        });
    }

    public function testSyncUserGuideAddressesLeavesGuideWithoutPrivateKey(): void
    {
        $homeBase = $this->pmssMakeTempDir('pmss-wireguard-tests-', 0700);
        $publicKey = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
        $guide = "[Interface]\nAddress = 10.90.90.X/32\n";
        $this->pmssWriteFile($homeBase.'/fixtur01/wireguard.txt', $guide);

        $this->pmssWithEnv([
            'PMSS_WG_HOME_BASE'         => $homeBase,
            'PMSS_WG_CLIENT_PUBLIC_KEY' => $publicKey,
        ], function () use ($publicKey): void {
            \wgSyncUserGuideAddresses([
                ['user' => 'fixtur01', 'key' => $publicKey, 'ip' => '10.90.90.42'],
            ]);
        });

        $this->assertSame($guide, (string) file_get_contents($homeBase.'/fixtur01/wireguard.txt'));
    }
}
