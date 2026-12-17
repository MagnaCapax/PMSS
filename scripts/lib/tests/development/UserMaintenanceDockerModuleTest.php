<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/users/docker.php';

class UserMaintenanceDockerModuleTest extends TestCase
{
    public function testStaleLingerPruneKeepsLiveNamesAndUnsafeEntries(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-linger-');
        $outside = $this->pmssMakeTempFile('pmss-linger-outside-');
        $this->pmssWriteFiles($dir, array_fill_keys(['fixtur01', 'fixtur02', 'fixtur03', 'backup-fixtur01'], ''));
        mkdir($dir.'/fixtur04');
        symlink($outside, $dir.'/fixtur05');
        $seen = [];
        $lookup = static function (string $name) use (&$seen) {
            $seen[] = $name;
            return $name === 'fixtur02' ? ['uid' => 1234] : false;
        };
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '0'], function () use ($dir, $lookup): void {
            $this->assertSame(0, \pmssUserMaintenancePruneStaleLinger($dir, $lookup, true, posix_getuid()));
            $this->assertTrue(is_file($dir.'/fixtur01'));
            $this->assertSame(3, \pmssUserMaintenancePruneStaleLinger($dir, $lookup, false, posix_getuid()));
        });
        $this->assertFalse(file_exists($dir.'/fixtur01'));
        $this->assertTrue(is_file($dir.'/fixtur02'));
        $this->assertFalse(file_exists($dir.'/fixtur03'));
        $this->assertFalse(is_link($dir.'/fixtur05'));
        $this->assertTrue(is_file($outside), 'symlink target must remain');
        $this->assertTrue(is_dir($dir.'/fixtur04'));
        $this->assertTrue(is_file($dir.'/backup-fixtur01'));
        $this->assertFalse(in_array('backup-fixtur01', $seen, true));
    }

    public function testStaleLingerPruneSkipsTestModeAndLinkedDirectory(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-linger-');
        $this->pmssWriteFile($dir.'/fixtur01', '');
        $lookup = self::pmssMakeCallbacks(['lookup' => false])['lookup'];
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1'], function () use ($dir, $lookup): void {
            $this->assertSame(0, \pmssUserMaintenancePruneStaleLinger($dir, $lookup, false, posix_getuid()));
        });
        $link = $this->pmssMakeTempPath('pmss-linger-link-');
        symlink($dir, $link);
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '0'], function () use ($link, $lookup): void {
            $this->assertSame(0, \pmssUserMaintenancePruneStaleLinger($link, $lookup, false, posix_getuid()));
        });
        $this->assertTrue(is_file($dir.'/fixtur01'));
    }

    public function testDockerUnitExecBinaryParsingStaysStable(): void
    {
        foreach ([
            ["[Service]\nExecStart=/usr/bin/dockerd-rootless.sh --experimental\n", '/usr/bin/dockerd-rootless.sh', 'plain ExecStart binary'],
            [";ignored\n# ExecStart=/bad\nExecStart=-/usr/local/bin/dockerd-rootless.sh --flag\n", '/usr/local/bin/dockerd-rootless.sh', 'systemd dash prefix'],
            ["[Service]\nEnvironment=FOO=bar\n", null, 'missing ExecStart'],
            ["[Service]\nExecStart=\n", null, 'empty ExecStart'],
            ["[Service]\nExecStart=-\n", null, 'dash-only ExecStart'],
        ] as $case) {
            $unit = $this->pmssWriteFile($this->pmssMakeTempPath('pmss-docker-unit-'), $case[0]);
            $this->assertSame($case[1], \pmssUserDockerUnitExecBinary($unit), $case[2]);
        }
    }

    public function testDockerUnitKeptFunctionalAndPriorMaskReverted(): void
    {
        // GH#873 correction: the per-user docker.service unit is the customer-usable start path and must stay functional.
        // A unit a prior release masked (symlink -> /dev/null) is un-masked so the real unit is restored by the reinstall.
        $masked = $this->observeDockerInstall('masked');
        $this->assertFalse($masked['unitIsLink'], 'the masked unit is removed');
        $this->assertSame([['rootless Docker setuptool install', true]], $masked['runs'], 'and the setup tool reinstalls it as the account');
        $valid = $this->observeDockerInstall('valid');
        $this->assertSame([], $valid['runs'], 'a working unit is left as it is');
        $this->assertTrue($valid['unitIsFile']);
        // A mask that sits behind a link leaving the home is not touched.
        $outside = $this->observeDockerInstall('outside');
        $this->assertTrue($outside['outsideUnitStillLinked'], 'a unit reached through a link out of the home is never removed');
    }

    /** Run the rootless Docker unit repair for fixtur01 with the unit masked, valid, or masked behind a link out of the home. */
    private function observeDockerInstall(string $kind): array
    {
        $root = $this->pmssMakeTempDir('pmss-docker-unit-');
        $home = $root.'/home/fixtur01';
        $outside = $root.'/outside';
        mkdir($outside.'/systemd/user', 0755, true);
        mkdir($home, 0755, true);
        $unit = $home.'/.config/systemd/user/docker.service';
        if ($kind === 'outside') {
            mkdir($home.'/.config', 0755);
            symlink($outside.'/systemd', $home.'/.config/systemd');
            symlink('/dev/null', $outside.'/systemd/user/docker.service');
        } else {
            mkdir(dirname($unit), 0755, true);
            if ($kind === 'masked') symlink('/dev/null', $unit);
            else $this->pmssWriteFile($unit, "[Service]\nExecStart=".PHP_BINARY." --version\n");
        }
        $script = 'namespace { require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/config.php'), true).'; } namespace DockerUnitFixture { $GLOBALS["home"] = '.var_export($home, true).';'.<<<'PHP'
function pmssUserMaintenanceUsernameAllowed($user, $context) { return true; }
function pmssUserAccountLookup($user) { return ['dir' => $GLOBALS['home']]; }
function pmssUserLog($user, $message) {}
function pmssRunAndLog($user, $label, $command, $asUser = false) { $GLOBALS['runs'][] = [$label, $asUser]; return 0; }
$GLOBALS['runs'] = [];
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/users/dockerInstall.php', 'DockerUnitFixture')
            .'pmssEnsureRootlessDockerInstalled("fixtur01"); echo json_encode($GLOBALS["runs"]); }';
        $run = $this->pmssExecInlinePhp($script);
        $runs = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($runs), 'docker unit fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1000)));
        clearstatcache();
        return ['runs' => $runs, 'unitIsLink' => is_link($unit), 'unitIsFile' => is_file($unit),
            'outsideUnitStillLinked' => is_link($outside.'/systemd/user/docker.service') && readlink($outside.'/systemd/user/docker.service') === '/dev/null'];
    }
}
