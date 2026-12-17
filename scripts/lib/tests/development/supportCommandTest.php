<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/request.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';

class SupportCommandTest extends TestCase
{
    private $homeRoot;
    private $configDir;
    private $skelDir;
    private $user;

    protected function setUp(): void
    {
        $this->pmssAssignTempDirProperty('homeRoot', 'pmss-support-home-');
        $this->pmssAssignTempDirProperty('configDir', 'pmss-support-config-');
        $this->pmssAssignTempDirProperty('skelDir', 'pmss-support-skel-');
        $this->user = 'user'.bin2hex(random_bytes(2));

        $this->pmssEnsureDir($this->homeRoot.'/'.$this->user);
        $this->pmssEnsureDir($this->skelDir.'/bin');
        $this->pmssWriteFile($this->configDir.'/support.php', "<?php\nreturn ".var_export([
            'targetEmail' => 'support@example.com',
            'snapshotDirectory' => '.support/requests',
            'smtpPort' => 25,
            'connectTimeout' => 5,
            'relayHost' => 'mx.example.com',
        ], true).";\n");
        $this->pmssWriteFile($this->configDir.'/version', "main@test\n");

        $this->pmssTrackEnvKeys(['PMSS_SUPPORT_CONFIG_PATH']);
        $this->pmssTrackEnvOverrides([
            'HOME' => $this->homeRoot.'/'.$this->user,
            'USER' => $this->user,
            'PMSS_CONFIG_DIR' => $this->configDir,
            'PMSS_VERSION_FILE' => $this->configDir.'/version',
            'PMSS_HOME_DIR' => $this->homeRoot,
            'PMSS_SKEL_DIR' => $this->skelDir,
        ]);
    }

    public function testMessageNormalizeRejectsEmptyInput(): void
    {
        $this->assertThrows(\InvalidArgumentException::class, static function (): void {
            \pmssSupportMessageNormalize(" \n ");
        });
    }

    public function testConfigReadHonorsExplicitConfigPathOverride(): void
    {
        $customPath = $this->configDir.'/support-custom.php';
        $this->pmssWriteFile($customPath, "<?php\nreturn ".var_export([
            'targetEmail' => 'override@example.com',
            'snapshotDirectory' => '.support/requests',
            'smtpPort' => 26,
            'connectTimeout' => 6,
            'relayHost' => 'mx-override.example.com',
        ], true).";\n");
        putenv('PMSS_SUPPORT_CONFIG_PATH='.$customPath);

        $config = \pmssSupportConfigRead();

        $this->pmssAssertArraySubsetSame(['targetEmail' => 'override@example.com', 'smtpPort' => 26], $config);
    }

    public function testConfigReadRejectsUnreadableOverridePath(): void
    {
        $customPath = $this->configDir.'/support-unreadable.php';
        $this->pmssWriteFile($customPath, "<?php\nreturn ".var_export([
            'targetEmail' => 'override@example.com',
            'snapshotDirectory' => '.support/requests',
            'smtpPort' => 26,
            'connectTimeout' => 6,
            'relayHost' => 'mx-override.example.com',
        ], true).";\n");
        // A path that is not a readable regular file is refused for every user, root included.
        $directory = $this->configDir.'/support-directory.php';
        $this->pmssEnsureDir($directory);
        putenv('PMSS_SUPPORT_CONFIG_PATH='.$directory);
        $this->assertThrowsRuntime(static function (): void {
            \pmssSupportConfigRead();
        }, 'Support command config is missing or unreadable.');
        // A file its own account cannot read is refused too; root reads any file, so this half runs for other users only.
        if (posix_geteuid() === 0) {
            return;
        }
        chmod($customPath, 0000);
        putenv('PMSS_SUPPORT_CONFIG_PATH='.$customPath);

        try {
            $this->assertThrowsRuntime(static function (): void {
                \pmssSupportConfigRead();
            }, 'Support command config is missing or unreadable.');
        } finally {
            chmod($customPath, 0600);
        }
    }

    public function testIdentityReadRejectsUnsafeEnvironmentUsername(): void
    {
        putenv('USER=../escape');
        putenv('HOME=/home/../escape');

        $identity = \pmssSupportIdentityRead();

        $this->assertTrue($identity['username'] !== '../escape');
        $this->assertTrue($identity['home'] !== '/home/../escape');
    }

    public function testDiagnosticsBuildUsesRunnerOutputs(): void
    {
        $outputs = [];
        $diagnostics = \pmssSupportDiagnosticsBuild('Need help', $this->pmssCommandEchoRunner($outputs));

        $this->assertEquals($this->user, $diagnostics['username']);
        $this->assertStringContainsString('Need help', $diagnostics['body']);
        $this->assertSame([
            ['uptime'],
            ['df', '-P', '-h', $this->homeRoot.'/'.$this->user],
            ['pgrep', '-a', '-u', $this->user, '-x', 'rtorrent'],
            ['pgrep', '-a', '-u', $this->user, '-x', 'deluged'],
            ['pgrep', '-a', '-u', $this->user, '-x', 'deluge-web'],
            ['pgrep', '-a', '-u', $this->user, '-x', 'qbittorrent-nox'],
        ], $outputs);
    }

    public function testDiagnosticsBuildCarriesBillingIdentifiers(): void
    {
        // Identity comes from the root-owned store record; home markers are ignored.
        $record = $this->pmssWriteFile($this->configDir.'/users/'.$this->user.'.json',
            json_encode(['billingServiceId' => 42, 'billingClientId' => 99]));
        $this->pmssWriteFiles($this->homeRoot.'/'.$this->user, ['.billingServiceId' => "7\n", '.billingClientId' => "8\n"]);

        // The store read itself, whoever runs the suite: the record is trusted for its owner and for no other uid.
        $owner = (int) fileowner($record);
        $this->assertSame('42', \pmssSupportLocalUserBillingIdentityRead($this->user, 'billingServiceId', $this->configDir, $owner));
        $this->assertSame('99', \pmssSupportLocalUserBillingIdentityRead($this->user, 'billingClientId', $this->configDir, $owner));
        $this->assertSame(null, \pmssSupportLocalUserBillingIdentityRead($this->user, 'billingServiceId', $this->configDir, $owner + 1));

        // The diagnostics trust only a root-owned record: this process wrote it, so it counts when root runs the suite and never otherwise.
        $diagnostics = \pmssSupportDiagnosticsBuild('Need help', $this->pmssCommandEchoRunner());

        $serviceId = posix_geteuid() === 0 ? 42 : 0;
        $clientId = posix_geteuid() === 0 ? 99 : 0;
        $this->pmssAssertArraySubsetSame(['billingServiceId' => $serviceId, 'billingClientId' => $clientId], $diagnostics);
        $this->assertStringContainsAllStrings(['billing_service_id='.$serviceId, 'billing_client_id='.$clientId], $diagnostics['body']);
    }

    public function testDiagnosticsBuildUsesOwnMarkersWhenStoreHasNoValue(): void
    {
        // The account cannot read the store; its own root-owned marker copy is reported.
        $servicePath = $this->pmssWriteFile($this->homeRoot.'/'.$this->user.'/.billingId', "42\n");
        $clientPath = $this->pmssWriteFile($this->homeRoot.'/'.$this->user.'/.billingClientId', "99\n");
        $linkTarget = $this->pmssWriteFile($this->homeRoot.'/'.$this->user.'/billing-id-target', "41\n");
        symlink($linkTarget, $this->homeRoot.'/'.$this->user.'/.billingServiceId');

        // The marker read, whoever runs the suite: a regular file of the required owner is read; another owner or a link is not.
        $owner = (int) fileowner($servicePath);
        $this->assertSame("42\n", \pmssSupportLocalReadRegularFileContentsVerified($servicePath, $owner, 256));
        $this->assertSame(null, \pmssSupportLocalReadRegularFileContentsVerified($servicePath, $owner + 1, 256));
        $this->assertSame(null, \pmssSupportLocalReadRegularFileContentsVerified($this->homeRoot.'/'.$this->user.'/.billingServiceId', $owner, 256));

        // The diagnostics accept root-owned markers only: these were written by this process, so they count when root runs the suite.
        $diagnostics = \pmssSupportDiagnosticsBuild('Need help', $this->pmssCommandEchoRunner());

        $this->pmssAssertArraySubsetSame(['billingServiceId' => posix_geteuid() === 0 ? 42 : 0,
            'billingClientId' => posix_geteuid() === 0 ? 99 : 0], $diagnostics);
    }

    public function testSnapshotWriteCreatesPrivateFile(): void
    {
        $diagnostics = \pmssSupportDiagnosticsBuild('Please investigate', $this->pmssCommandEchoRunner());
        $config = \pmssSupportConfigRead();

        $path = \pmssSupportSnapshotWrite($diagnostics, $config);

        $this->assertTrue(is_file($path));
        $this->assertEquals(0600, fileperms($path) & 0777);
        $this->assertStringContainsString('Please investigate', (string) file_get_contents($path));
    }

    public function testSnapshotWriteTightensExistingDirectoryPermissions(): void
    {
        $snapshotDir = $this->homeRoot.'/'.$this->user.'/.support/requests';
        mkdir($snapshotDir, 0755, true);
        chmod($snapshotDir, 0755);

        $diagnostics = \pmssSupportDiagnosticsBuild('Please investigate', $this->pmssCommandEchoRunner());
        $config = \pmssSupportConfigRead();

        $path = \pmssSupportSnapshotWrite($diagnostics, $config);

        clearstatcache(true, $snapshotDir);
        $this->assertTrue(is_file($path));
        $this->assertEquals(0700, fileperms($snapshotDir) & 0777);
    }

    /** @return array<string,mixed> what the snapshot writer left behind, from a child process run under umask 000 */
    private function snapshotWriteUnderFault(string $mode, ?int $existingDirMode): array
    {
        $result = $this->pmssRunRepoPhpScriptCommand('scripts/lib/tests/fixtures/supportSnapshotFault.php', [json_encode([
            'mode' => $mode, 'home' => $this->pmssMakeTempDir('pmss-support-snapshot-'), 'bytes' => 300000, 'dirMode' => $existingDirMode,
        ])]);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $this->pmssDecodeJsonArray($result['output']);
    }

    public function testSnapshotWriteIsPrivateAndWholeUnderPermissiveUmask(): void
    {
        $case = $this->snapshotWriteUnderFault('ok', 0777);

        $this->assertSame(null, $case['error']);
        $this->assertSame(1, count($case['files']));
        $this->assertSame(0700, $case['dirMode']);
        $this->assertSame(0600, $case['fileMode']);
        $this->assertTrue($case['sameBody'], 'the snapshot holds the whole body of '.$case['bodyBytes'].' bytes');
    }

    public function testSnapshotWriteFailureIsAnErrorAndLeavesNoPartialFile(): void
    {
        foreach (['write' => 'Unable to write support snapshot file.', 'flush' => 'Unable to flush support snapshot file.'] as $mode => $message) {
            $case = $this->snapshotWriteUnderFault($mode, null);

            $this->assertSame($message, $case['error'], $mode);
            $this->assertSame([], $case['files'], $mode.': no partial snapshot is left');
        }
    }

    public function testSnapshotWriteRejectsSymlinkedSupportPathAncestor(): void
    {
        $target = $this->homeRoot.'/'.$this->user.'/support-target';
        mkdir($target, 0700, true);
        symlink($target, $this->homeRoot.'/'.$this->user.'/.support');

        $diagnostics = \pmssSupportDiagnosticsBuild('Please investigate', $this->pmssCommandEchoRunner());
        $config = \pmssSupportConfigRead();

        $this->assertThrowsRuntime(static function () use ($diagnostics, $config): void {
            \pmssSupportSnapshotWrite($diagnostics, $config);
        });
    }

    public function testRequestSubmitWritesSnapshotAndUsesTransport(): void
    {
        $deliveries = [];

        $result = \pmssSupportRequestSubmit(
            'rtorrent is stuck',
            $this->pmssCommandEchoRunner(),
            function (array $config, array $envelope) use (&$deliveries): void {
                $deliveries[] = ['config' => $config, 'envelope' => $envelope];
            }
        );

        $this->assertTrue(is_file($result['snapshotPath']));
        $this->assertEquals('support@example.com', $deliveries[0]['config']['targetEmail']);
        $this->assertStringContainsAllStrings(['Subject: [PMSS Support] billing_service=0',
            'Snapshot: '.$result['snapshotPath']], $deliveries[0]['envelope']['data']);
    }

    public function testApplySkeletonFilesCopiesSupportCommandForExistingUsers(): void
    {
        $this->pmssWriteFile($this->skelDir.'/bin/support', "#!/usr/bin/env bash\necho support\n");
        $helpers = glob($this->pmssRepoPath('etc/skel/bin/pmssSupport').'/*.php');
        foreach ($helpers as $helper) {
            $this->pmssWriteFile($this->skelDir.'/bin/pmssSupport/'.basename($helper), (string) file_get_contents($helper));
        }

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertTrue(is_file($this->homeRoot.'/'.$this->user.'/bin/support'));
        foreach ($helpers as $helper) {
            $target = $this->homeRoot.'/'.$this->user.'/bin/pmssSupport/'.basename($helper);
            $this->assertSame(file_get_contents($helper), file_get_contents($target), basename($helper));
        }
    }

    public function testShippedSkeletonSupportWrapperTargetsAccountCopy(): void
    {
        $this->pmssAssertRepoFileContainsString('etc/skel/bin/support', '/pmssSupport/supportCommand.php" "$@"');
    }
}
