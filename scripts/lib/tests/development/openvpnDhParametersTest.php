<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/openvpn/dhParameters.php';

/** An empty or undecodable pki/dh.pem must be found and replaced on every configureOpenvpn run. */
class OpenvpnDhParametersTest extends TestCase
{
    /** Build a command runner that records its calls and answers with one exit code. */
    private function runnerReturning(int $rc, array &$calls): callable
    {
        return static function (string $command, int $timeoutSeconds) use ($rc, &$calls): array {
            $calls[] = [$command, $timeoutSeconds];
            return ['rc' => $rc, 'stdout' => '', 'stderr' => ''];
        };
    }

    /** Write an EasyRSA tree fixture whose stub `easyrsa` writes a marker DH file. */
    private function pmssWriteEasyRsaFixture(string $dhContent, string $easyRsaBody): string
    {
        $dir = $this->pmssMakeTempDir('pmss-openvpn-dh-');
        $this->pmssWriteFile($dir.'/pki/ca.crt', "ca\n");
        $this->pmssWriteFile($dir.'/pki/dh.pem', $dhContent);
        $this->pmssWriteExecutableFile($dir.'/easyrsa', "#!/bin/bash\n".$easyRsaBody."\n");

        return $dir;
    }

    public function testMissingFileIsMissingAndNeverRunsOpenssl(): void
    {
        $calls = [];
        $state = \pmssOpenvpnDhParametersState($this->pmssMakeTempPath('pmss-openvpn-dh-missing-'), $this->runnerReturning(0, $calls));

        $this->assertSame('missing', $state);
        $this->assertSame([], $calls);
    }

    public function testEmptyFileIsEmptyWithoutAskingOpenssl(): void
    {
        $calls = [];
        $path = $this->pmssWriteFile($this->pmssMakeTempPath('pmss-openvpn-dh-empty-', '.pem'), '');

        $this->assertSame('empty', \pmssOpenvpnDhParametersState($path, $this->runnerReturning(0, $calls)));
        $this->assertSame([], $calls);
    }

    public function testDecodedFileIsValidAndTheCommandIsBoundedAndQuoted(): void
    {
        $calls = [];
        $path = $this->pmssWriteFile($this->pmssMakeTempPath('pmss-openvpn-dh-quote-', ' x.pem'), "pem bytes\n");

        $this->assertSame('valid', \pmssOpenvpnDhParametersState($path, $this->runnerReturning(0, $calls)));
        $this->assertSame(1, count($calls));
        $this->assertSame(
            'openssl dhparam -in '.escapeshellarg($path).' -noout 2>&1',
            $calls[0][0]
        );
        $this->assertSame(PMSS_OPENVPN_DH_PARSE_TIMEOUT_SECONDS, $calls[0][1]);
    }

    public function testOnlyOpensslExitOneMeansInvalid(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempPath('pmss-openvpn-dh-rc-', '.pem'), "garbage\n");
        foreach ([1 => 'invalid', 125 => 'unknown', 127 => 'unknown', 124 => 'unknown', 137 => 'unknown', 2 => 'unknown'] as $rc => $expected) {
            $calls = [];
            $this->assertSame($expected, \pmssOpenvpnDhParametersState($path, $this->runnerReturning($rc, $calls)), 'rc '.$rc);
        }
        $this->assertSame('unknown', \pmssOpenvpnDhParametersState($path, static function (string $command, int $timeout) { return null; }));
    }

    public function testUnsafeOrDirectoryPathsAreUnknown(): void
    {
        $calls = [];
        $runner = $this->runnerReturning(1, $calls);

        $this->assertSame('unknown', \pmssOpenvpnDhParametersState('', $runner));
        $this->assertSame('unknown', \pmssOpenvpnDhParametersState("/tmp/pmss\0dh.pem", $runner));
        $this->assertSame('unknown', \pmssOpenvpnDhParametersState($this->pmssMakeTempDir('pmss-openvpn-dh-dir-'), $runner));
        $this->assertSame([], $calls);
    }

    public function testRepairPlanRepairsOnlyUnusableFilesUnderAnExistingCa(): void
    {
        $dir = $this->pmssWriteEasyRsaFixture('', 'exit 0');
        $calls = [];

        $plan = \pmssOpenvpnDhParametersRepairPlan($dir, $this->runnerReturning(0, $calls));
        $this->pmssAssertArraySubsetSame(['repair' => true, 'reason' => 'empty'], $plan);

        $this->pmssWriteFile($dir.'/pki/dh.pem', "pem bytes\n");
        $this->pmssAssertArraySubsetSame(['repair' => false, 'reason' => 'valid'], \pmssOpenvpnDhParametersRepairPlan($dir, $this->runnerReturning(0, $calls)));
        $this->pmssAssertArraySubsetSame(['repair' => true, 'reason' => 'invalid'], \pmssOpenvpnDhParametersRepairPlan($dir, $this->runnerReturning(1, $calls)));
        $this->pmssAssertArraySubsetSame(['repair' => false, 'reason' => 'unknown'], \pmssOpenvpnDhParametersRepairPlan($dir, $this->runnerReturning(127, $calls)));

        unlink($dir.'/pki/dh.pem');
        $this->pmssAssertArraySubsetSame(['repair' => true, 'reason' => 'missing'], \pmssOpenvpnDhParametersRepairPlan($dir, $this->runnerReturning(0, $calls)));
    }

    public function testRepairPlanLeavesAFreshPkiToTheInitialBuild(): void
    {
        $dir = $this->pmssWriteEasyRsaFixture('', 'exit 0');
        unlink($dir.'/pki/ca.crt');
        $calls = [];

        $this->pmssAssertArraySubsetSame(['repair' => false, 'reason' => 'empty'], \pmssOpenvpnDhParametersRepairPlan($dir, $this->runnerReturning(0, $calls)));
        $this->assertFalse(\pmssOpenvpnDhParametersRepairPlan($this->pmssMakeTempPath('pmss-openvpn-dh-nodir-'), $this->runnerReturning(0, $calls))['repair']);
    }

    public function testRepairCommandBacksUpFirstThenRegeneratesOnlyDhParameters(): void
    {
        $command = \pmssOpenvpnDhParametersRepairCommand('/etc/openvpn/easy-rsa', '/var/backups/pmss/config/openvpn');

        $this->assertStringContainsAllStrings([
            'tar -C',
            '__etc_openvpn_easy-rsa_pki.tgz',
            ' && bash -lc ',
            'rm -f pki/dh.pem',
            './easyrsa --batch gen-dh',
        ], $command);
        $this->assertTrue(strpos($command, 'tar -C') < strpos($command, 'rm -f pki/dh.pem'), 'backup precedes removal');
        $this->assertSame('', \pmssOpenvpnDhParametersRepairCommand('relative/easy-rsa'));
        $this->assertSame('', \pmssOpenvpnDhParametersRepairCommand("/etc/openvpn/bad\0path"));
    }

    public function testRepairCommandReplacesAnEmptyFileAndKeepsAPkiBackup(): void
    {
        $dir = $this->pmssWriteEasyRsaFixture('', 'test "$1 $2" = "--batch gen-dh" && printf "GENERATED\n" > pki/dh.pem');
        $backupRoot = $this->pmssMakeTempDir('pmss-openvpn-dh-backup-');

        $result = $this->pmssExecShellCommand(\pmssOpenvpnDhParametersRepairCommand($dir, $backupRoot), [], '2>&1');

        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame("GENERATED\n", file_get_contents($dir.'/pki/dh.pem'));
        $backups = glob($backupRoot.'/*__etc_openvpn_easy-rsa_pki.tgz') ?: [];
        $this->assertSame(1, count($backups));
        $this->assertStringContainsString('pki/ca.crt', $this->pmssRunShellCommand('tar -tzf '.escapeshellarg($backups[0])));
    }

    public function testFailedBackupLeavesTheFileAloneAndFailedGenerationFailsTheStep(): void
    {
        $dir = $this->pmssWriteEasyRsaFixture("old bytes\n", 'printf "GENERATED\n" > pki/dh.pem');
        $blocker = $this->pmssWriteFile($this->pmssMakeTempPath('pmss-openvpn-dh-blocker-'), "a file, not a directory\n");

        $result = $this->pmssExecShellCommand(\pmssOpenvpnDhParametersRepairCommand($dir, $blocker.'/backups'), [], '2>&1');
        $this->assertTrue($result['rc'] !== 0, 'a failed backup must fail the chain');
        $this->assertSame("old bytes\n", file_get_contents($dir.'/pki/dh.pem'));

        $this->pmssWriteExecutableFile($dir.'/easyrsa', "#!/bin/bash\nexit 3\n");
        $result = $this->pmssExecShellCommand(\pmssOpenvpnDhParametersRepairCommand($dir, $this->pmssMakeTempDir('pmss-openvpn-dh-backup-')), [], '2>&1');
        $this->assertTrue($result['rc'] !== 0, 'a failed generation must fail the step');
        $this->assertFalse(file_exists($dir.'/pki/dh.pem'), 'the next run sees a missing file and tries again');
    }

    public function testRealOpensslDecodesGeneratedParametersAndRejectsGarbage(): void
    {
        $path = $this->pmssMakeTempPath('pmss-openvpn-dh-real-', '.pem');
        $generated = $this->pmssExecShellCommand('openssl dhparam -dsaparam -out '.escapeshellarg($path).' 1024', [], '2>&1');
        if ($generated['rc'] !== 0 || !is_file($path) || filesize($path) === 0) {
            throw new SkipTest('openssl cannot generate a DH fixture here');
        }

        $this->assertSame('valid', \pmssOpenvpnDhParametersState($path));
        $this->assertSame('invalid', \pmssOpenvpnDhParametersState($this->pmssWriteFile($this->pmssMakeTempPath('pmss-openvpn-dh-bad-', '.pem'), "not a dh file\n")));
    }

    public function testConfigureOpenvpnChecksDhParametersBeforeTheFastPath(): void
    {
        $source = $this->pmssReadRepoFile('scripts/util/configureOpenvpn.php');

        $this->assertStringContainsAllStrings([
            "require_once __DIR__.'/../lib/openvpn/dhParameters.php';",
            "\$dhRepairPlan = pmssOpenvpnDhParametersRepairPlan(\$easyRsaDir);",
            "    && !\$dhRepairPlan['repair']\n",
            'pmssOpenvpnDhParametersRepairCommand($easyRsaDir)',
        ], $source);
        $this->assertTrue(strpos($source, '$dhRepairPlan = pmssOpenvpnDhParametersRepairPlan') < strpos($source, '$alreadyConfigured = '), 'plan before the fast path');
        $this->assertTrue(strpos($source, '// 5c) ') > strpos($source, '// 5b) ') && strpos($source, '// 5c) ') < strpos($source, '// 6) '), 'repair runs before the config sync and restart');
    }
}
