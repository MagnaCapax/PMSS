<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class UserMaintenancePartialCompletionGuardTest extends TestCase
{
    public function testRunAndLogRejectsInvalidUsernameBeforeShellExecution(): void
    {
        $repoRoot = $this->pmssRepoRoot();
        $marker = $this->pmssMakeTempPath('pmss-user-maintenance-marker-');
        $result = $this->pmssRunInlinePhpJson(sprintf(
            <<<'PHP'
$repoRoot = %s;
$marker = %s;
putenv('PMSS_TEST_MODE=1');
require $repoRoot.'/scripts/lib/update/userMaintenance.php';
require $repoRoot.'/scripts/lib/testing/outputFixture.php';
[$rc, $output] = pmssTestingStdoutCapture('pmssRunAndLog', ["bad;name", 'boundary guard', 'printf ran > '.escapeshellarg($marker)]);
echo json_encode([
    'rc' => $rc,
    'marker_exists' => file_exists($marker),
    'output' => $output,
]);
PHP,
            var_export($repoRoot, true),
            var_export($marker, true)
        ));

        $this->assertEquals(127, $result['rc']);
        $this->assertFalse($result['marker_exists']);
        $this->assertStringContainsString('pmssRunAndLog refused invalid username', $result['output']);
    }

    public function testDockerHelpersRefuseAnInvalidUsernameBeforeAnyCommand(): void
    {
        // The three Docker helpers take a name that may reach a shell: an invalid one is refused with a log line and no command starts.
        $repoRoot = $this->pmssRepoRoot();
        $bin = $this->pmssMakeTempDir('pmss-user-maintenance-bin-');
        $calls = $bin.'/calls';
        foreach (['loginctl', 'systemctl', 'usermod', 'sudo', 'runuser', 'su', 'machinectl', 'dockerd-rootless-setuptool.sh', 'curl', 'docker'] as $tool) {
            $this->pmssWriteExecutableFile($bin.'/'.$tool, "#!/usr/bin/env bash\necho ".$tool." \"\$*\" >> ".escapeshellarg($calls)."\n");
        }
        $result = $this->pmssRunInlinePhpJson(sprintf(
            <<<'PHP'
$repoRoot = %s;
putenv('PMSS_TEST_MODE=1');
require $repoRoot.'/scripts/lib/update/userMaintenance.php';
require $repoRoot.'/scripts/lib/testing/outputFixture.php';
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['pmssEnsureLingerAndDocker', 'pmssEnsureRootlessDockerInstalled', 'pmssEnsureDockerDependencies'] as $helper) {
    [, $rows[$helper]] = pmssTestingStdoutCapture($helper, ['bad;name']);
}
PHP),
            var_export($repoRoot, true)
        ), ['PATH' => $bin.':'.getenv('PATH')]);

        foreach (['pmssEnsureLingerAndDocker', 'pmssEnsureRootlessDockerInstalled', 'pmssEnsureDockerDependencies'] as $helper) {
            $this->assertStringContainsString($helper.' refused invalid username', $result[$helper], $helper);
        }
        $this->assertFalse(file_exists($calls), 'a command started for an invalid name: '.(string) @file_get_contents($calls));
    }
}
