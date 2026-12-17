<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/add/postProvision.php';

final class AddUserPostProvisionTest extends TestCase
{
    public function testOpenClawProfileRequiresRamQuotaHeadroomAndAbsentState(): void
    {
        $home = $this->tempDir.'/fixtur01';
        $this->pmssWriteFile($home.'/bin/install-openclaw', '<?php', 0700);
        $user = array('name' => 'fixtur01', 'memory' => 2048, 'appProfile' => 'openclaw');
        $files = array('used' => 100, 'soft' => 60100, 'hard' => 75125);
        $this->assertSame(null, \pmssAddUserOpenClawGate($user, $home, $files));
        $small = $user;
        $small['memory'] = 2047;
        $this->assertStringContainsString('RAM', \pmssAddUserOpenClawGate($small, $home, $files));
        $this->assertStringContainsString('quota', \pmssAddUserOpenClawGate($user, $home, null));
        $files['used']++;
        $this->assertStringContainsString('quota', \pmssAddUserOpenClawGate($user, $home, $files));
        $files['used']--;
        mkdir($home.'/.openclaw');
        $this->assertStringContainsString('existing', \pmssAddUserOpenClawGate($user, $home, $files));
        rmdir($home.'/.openclaw');
        symlink($home.'/absent', $home.'/.openclaw');
        $this->assertStringContainsString('existing', \pmssAddUserOpenClawGate($user, $home, $files));
        unlink($home.'/.openclaw');
        unlink($home.'/bin/install-openclaw');
        $this->assertStringContainsString('installer', \pmssAddUserOpenClawGate($user, $home, $files));
        $this->assertSame(['message' => 'off; preinstall skipped'], \pmssAddUserOpenClawSwitch(false, $user, $home));
    }

    /** A node without the skeleton installer still creates ordinary accounts: a missing or linked installer is not loaded. */
    public function testOpenClawSkeletonInstallerIsLoadedOnlyWhenTheProfileIsUsed(): void
    {
        $stub = "<?php\nfile_put_contents(__DIR__.'/loaded', 'yes');\ndefine('OC_REQUIRED_FILES', 60000);\nfunction ocQuotaFileHeadroom(\$q) { return null; }\n";
        $results = [];
        foreach (['missing', 'symlink', 'regular'] as $case) {
            // The loader finds the installer relative to its own file, so it runs from a copy at the same depth.
            $root = $this->pmssMakeTempDir('pmss-openclaw-loader-');
            $copy = $this->pmssWriteFile($root.'/scripts/lib/user/add/openclaw.php', $this->pmssReadRepoFile('scripts/lib/user/add/openclaw.php'));
            $this->pmssWriteFile($root.'/scripts/lib/user/serviceLaunch.php', '<?php');
            if ($case === 'regular') $this->pmssWriteFile($root.'/etc/skel/bin/install-openclaw', $stub);
            if ($case === 'symlink') {
                $this->pmssWriteFile($root.'/elsewhere/install-openclaw', $stub);
                $this->pmssEnsureDir($root.'/etc/skel/bin');
                $this->assertTrue(symlink($root.'/elsewhere/install-openclaw', $root.'/etc/skel/bin/install-openclaw'));
            }
            $loaded = $this->pmssRunInlinePhpJson('require '.var_export($copy, true).'; echo json_encode([pmssAddUserOpenClawInstallerLoad()]);');
            $results[$case] = [$loaded[0], file_exists($root.'/etc/skel/bin/loaded') || file_exists($root.'/elsewhere/loaded')];
        }
        $this->assertSame(['missing' => [false, false], 'symlink' => [false, false], 'regular' => [true, true]], $results);
    }

    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-add-user-bonus-']; }

    /** Provisioning seeds the quota file through the shared refresher and runs no find, chmod or chown over the account. */
    public function testQuotaMetadataStepsSelectRegularFileEntry(): void
    {
        $steps = $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/user/add/postProvision.php',
            'function runProvisionStep($label, $command) { $GLOBALS["steps"][] = [$label, $command]; return 0; }'
            .' function logProvisionMessage($message) {}'
            .' pmssAddUserPostProvision(["name" => "fixtur01"], getenv("TEST_HOME")); echo json_encode($steps);',
            ['TEST_HOME' => $this->tempDir.'/fixtur01', 'PMSS_RUNTIME_DIR' => $this->tempDir.'/runtime', 'PMSS_CONFIG_DIR' => $this->tempDir.'/config']);

        $this->assertSame(['Queue permissions fix', 'Seed quota file'], array_column($steps, 0));
        $this->assertStringContainsString('/cron/updateQuotas.php', $steps[1][1]);
        foreach ($steps as $step) {
            $this->assertSame(0, preg_match('/\b(?:chmod|chown|find)\b/', $step[1]), $step[0].': '.$step[1]);
        }
    }

    public function testBonusQuotaPersistenceIsOptionalAtomicAndSymlinkSafe(): void
    {
        $home = $this->tempDir.'/fixtur01';
        $this->pmssEnsureDir($home);

        $this->assertTrue(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01'], $home));
        $this->assertFalse(file_exists($home.'/.bonusQuota'));
        $this->assertTrue(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01', 'bonusQuotaGiB' => 0], $home));
        $this->assertFalse(file_exists($home.'/.bonusQuota'));
        $this->assertFalse(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01', 'bonusQuotaGiB' => -1], $home));
        $this->assertFalse(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01', 'bonusQuotaGiB' => '25'], $home));

        $this->assertTrue(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01', 'bonusQuotaGiB' => 25], $home));
        $this->assertSame('25', trim((string) file_get_contents($home.'/.bonusQuota')));
        $this->assertSame(0640, fileperms($home.'/.bonusQuota') & 0777);

        // Reconfigures must replace the old figure for both addon increases and decreases.
        foreach ([100, 10] as $quota) {
            $this->assertTrue(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01', 'bonusQuotaGiB' => $quota], $home));
            $this->assertSame((string) $quota, file_get_contents($home.'/.bonusQuota'));
        }
        foreach ([['name' => 'fixtur01'], ['name' => 'fixtur01', 'bonusQuotaGiB' => 0]] as $unchanged) {
            $this->assertTrue(\pmssAddUserBonusQuotaPersist($unchanged, $home));
            $this->assertSame('10', file_get_contents($home.'/.bonusQuota'));
        }

        unlink($home.'/.bonusQuota');
        $outside = $this->tempDir.'/outside';
        $this->pmssWriteFile($outside, 'unchanged');
        symlink($outside, $home.'/.bonusQuota');
        $this->assertFalse(\pmssAddUserBonusQuotaPersist(['name' => 'fixtur01', 'bonusQuotaGiB' => 50], $home));
        $this->assertSame('unchanged', file_get_contents($outside));
    }

    public function testPikkumiesPreinstallNeedsTheRamFloorAndTheSkeletonInstaller(): void
    {
        // The slice launcher resolves the uid with `id -u`; a stub keeps the test independent of the host's users.
        $name = 'fixtur01';
        $this->pmssWriteExecutableFile($this->tempDir.'/stub/id', "#!/bin/sh\necho 4321\n");
        $home = $this->tempDir.'/home';
        $this->pmssEnsureDir($home.'/bin');
        $floor = \pmssUserPikkumiesPreinstallMinRamMiB();
        $this->assertSame(400, $floor);
        $this->pmssWithPathPrefix($this->tempDir.'/stub', function () use ($name, $home, $floor, &$noInstaller, &$belowFloor, &$command): void {
            $openclaw = \pmssAddUserOpenClawPreinstallCommand($name);
            $this->assertStringContainsAllStrings(array('systemd-run', '--slice=user-4321.slice', 'su', 'fixtur01',
                'php "$HOME/bin/install-openclaw" install --yes', 'umask 077', '.install-openclaw.log'), $openclaw);
            $noInstaller = \pmssAddUserPikkumiesPreinstallCommand(['name' => $name, 'memory' => (string) $floor], $home);
            $this->pmssWriteFile($home.'/bin/install-pikkumies.sh', "#!/usr/bin/env bash\n");
            $belowFloor = \pmssAddUserPikkumiesPreinstallCommand(['name' => $name, 'memory' => (string) ($floor - 1)], $home);
            $command = (string) \pmssAddUserPikkumiesPreinstallCommand(['name' => $name, 'memory' => (string) $floor], $home);
        });

        $this->assertTrue($noInstaller === null, 'no installer in ~/bin');
        $this->assertTrue($belowFloor === null, 'below the RAM floor');
        foreach (['nohup sh -c ', 'systemd-run', '--slice=user-', 'PIKKUMIES_SKIP_HERMES=1', 'install-pikkumies.sh', "' >/dev/null 2>&1 &"] as $part) {
            $this->assertStringContainsString($part, $command, "preinstall command lacks $part: $command");
        }
        $this->assertStringContainsAndOmitsStrings(['--slice=user-4321.slice' => 'not the new user\'s slice: '.$command],
            ['--accept-terms' => 'the terms are the person\'s to accept at the first session'], $command);
    }
}
