<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachine.php';

/**
 * The installers and the transfer command that take --dry-run, each run for real in a machine: the dry run reaches its end and
 * changes nothing but the files it names (its log); the same command without --dry-run reaches out or changes the machine.
 * The remote end of a transfer and the Docker daemon are stand-ins, so the real runs show what the command would do.
 */
class DryRunInstallCommandsMachineTest extends TestCase
{
    private function machine(?string $repoRoot): MiniMachine
    {
        $reason = MiniMachine::unavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $m = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'), $repoRoot);
        $m->mkdir('/var/log/pmss');
        $m->mkdir('/var/lib/pmss');
        return $m;
    }

    private function account(MiniMachine $m): void
    {
        $m->put('/etc/passwd', (string) $m->read('/etc/passwd')."fixtur01:x:1001:1001::/home/fixtur01:/bin/bash\n");
        $m->put('/etc/seedbox/config/users/fixtur01.json', "{}\n");
        $m->put('/home/fixtur01/.rtorrent.rc', "x\n");
    }

    public function testUserTransferDryRunPlansTheStepsAndTheRealRunReachesForTheRemoteEnd(): void
    {
        $env = ['PMSS_USER_TRANSFER_PASSWORD' => 'dummy-password'];
        $argv = ['php', '/scripts/util/userTransfer.php', 'fixtur01', 'node.example.invalid', '--no-sleep'];
        $dry = $this->machine(dirname(__DIR__, 4));
        $this->account($dry);
        $run = $dry->run(array_merge($argv, ['--dry-run']), $env);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('[SKIP] Dry run complete', $run['output'], 'the dry run did not reach its end');
        $this->assertSame([[], ['added /var/log/pmss/userTransfer.log']], [$run['calls'], $run['changes']], 'what the dry run did: '.json_encode($run['changes']));

        $real = $this->machine(dirname(__DIR__, 4));
        $this->account($real);
        foreach (['expect', 'ssh', 'rsync'] as $tool) {
            $real->standIn($tool, 1);
        }
        $done = $real->run($argv, $env);
        // Whether the host has /usr/bin/expect (the wrapper's interpreter) decides if the stand-in sees the call, so the step itself is checked:
        // the real run starts the authentication step in a scratch directory of its own and stops when it fails.
        $this->assertMatches('~\[START\] Validating remote SSH authentication :: /root/pmss-userTransfer-[0-9a-f]+/transfer\.expect~', $done['output'], 'the real run does not reach for the remote end: '.$done['output']);
        $this->assertMatches('~\[ERR\] Aborting user transfer: remote authentication pre-flight failed \(rc=\d+\)~', $done['output'], 'the real run does not stop at the failed step: '.$done['output']);
    }

    public function testDockerInstallDryRunPrintsTheStepsAndTheRealRunAsksDocker(): void
    {
        $argv = ['/etc/skel/bin/docker-install-lsio', 'sonarr'];
        $env = ['HOME' => '/home/fixtur01'];
        $dry = $this->machine(dirname(__DIR__, 4));
        $this->account($dry);
        $run = $dry->run(array_merge($argv, ['--dry-run']), $env);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('[dry-run] Phase 1: docker run -d --name sonarr', $run['output'], 'the plan');
        $this->assertSame([[], []], [$run['calls'], $run['changes']], 'what the dry run did: '.json_encode($run['changes']));

        $real = $this->machine(dirname(__DIR__, 4));
        $this->account($real);
        $real->standIn('docker');
        $done = $real->run($argv, $env);
        $this->assertSame([['docker', 'info'], ['docker', 'container', 'inspect', 'sonarr']], $done['calls'], 'the real run asks Docker first');
    }

    public function testInstallerDryRunReportsThePlanAndTheRealRunChangesTheHost(): void
    {
        $installer = (string) file_get_contents(dirname(__DIR__, 4).'/install.sh');
        $dry = $this->machine(null);
        $dry->put('/srv/install.sh', $installer, 0755);
        $run = $dry->run(['bash', '/srv/install.sh', '--dry-run']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('--> Dry-run: yes', $run['output'], 'the plan');
        $this->assertSame([[['wget', '-q', '--spider', 'https://github.com']], ['added /var/log/pmss-install.log']], [$run['calls'], $run['changes']],
            'what the dry run did: '.json_encode($run['changes']).json_encode($run['calls']));

        $real = $this->machine(null);
        $real->put('/srv/install.sh', $installer, 0755);
        $done = $real->run(['bash', '/srv/install.sh']);
        $this->assertStringContainsString('--> Dry-run: no', $done['output']);
        $this->assertTrue(in_array('added /etc/fstab', $done['changes'], true), 'the real run leaves /etc/fstab alone: '.json_encode($done['changes']));
        $this->assertTrue(in_array(['apt-get', 'full-upgrade', '-yqq'], $done['calls'], true), 'the real run does not upgrade the packages');
    }
}
