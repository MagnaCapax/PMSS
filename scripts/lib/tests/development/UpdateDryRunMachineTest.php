<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachine.php';

/**
 * `php /scripts/update.php <source> --dry-run`, the real command, on a machine that an update would change: an old
 * /etc/cron.d/updateQuotas and a package sources file that still names Debian 10 on a Debian 12 host. The dry run must reach
 * its end and change nothing but its log, its JSON event log and its lock; the same command without --dry-run, on the same
 * machine, does change it (so a quiet dry run is not just a command that died early).
 */
class UpdateDryRunMachineTest extends TestCase
{
    private function oldHost(): MiniMachine
    {
        $reason = MiniMachine::unavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $repo = dirname(__DIR__, 4);
        $m = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'), $repo);
        $m->put('/etc/apt/sources.list', "deb http://deb.debian.org/debian buster main\n");
        $m->put('/etc/cron.d/updateQuotas', "*/5 * * * * root /scripts/cron/updateQuotas.php\n");
        $m->mkdir('/var/log/pmss');
        $m->mkdir('/var/lib/pmss');
        $m->gitSource('/srv/pmss-source', [
            'scripts/update.php' => (string) file_get_contents($repo.'/scripts/update.php'),
            'scripts/util/update-step2.php' => "<?php\nexit(0);\n",
            'etc/seedbox/config/marker' => "from the source\n",
        ]);
        return $m;
    }

    /** The events the update wrote to its JSON log, in order. "update_complete" is written when the run reached its end. */
    private function events(MiniMachine $m): array
    {
        $names = [];
        foreach (array_filter(explode("\n", (string) $m->read('/var/log/pmss-update.jsonl'))) as $line) {
            $event = json_decode($line, true);
            $names[] = is_array($event) ? (string) ($event['event'] ?? '') : '?';
        }
        return $names;
    }

    /** @param string[] $flags */
    private function assertDryRunChangesOnlyItsLogsAndLock(array $flags): void
    {
        $m = $this->oldHost();
        $run = $m->run(array_merge(['php', '/scripts/update.php', '--repo=/srv/pmss-source', '--dry-run'], $flags));
        $label = ' [update.php --dry-run '.implode(' ', $flags).']';
        $this->assertSame(0, $run['rc'], 'exit code'.$label.': '.$run['output']);
        $this->assertStringContainsString('[DRY RUN] Update completed', $run['output'], 'the run did not reach its end'.$label);
        $this->assertTrue(in_array('update_complete', $this->events($m), true) && !in_array('fatal', $this->events($m), true),
            'events: '.implode(' ', $this->events($m)).$label);
        $this->assertSame([], $run['calls'], 'a dry run calls no package or service tool'.$label);
        $this->assertSame([
            'added /var/lib/pmss/update.lock',   // the update lock
            'added /var/log/pmss-update.jsonl',  // the JSON event log
            'added /var/log/pmss/update.log',    // the text log
        ], $run['changes'], 'what the dry run changed'.$label);
        $this->assertStringContainsString('buster', (string) $m->read('/etc/apt/sources.list'), 'package sources'.$label);
    }

    public function testDryRunReachesItsEndAndChangesNothingButItsLogsAndLock(): void
    {
        $this->assertDryRunChangesOnlyItsLogsAndLock([]);
    }

    public function testDryRunWithDistUpgradeStartsNoUpgrade(): void
    {
        $this->assertDryRunChangesOnlyItsLogsAndLock(['--dist-upgrade=13']);
    }

    public function testTheSameRunWithoutDryRunChangesTheMachine(): void
    {
        $m = $this->oldHost();
        $run = $m->run(['php', '/scripts/update.php', '--repo=/srv/pmss-source']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertTrue(in_array('update_complete', $this->events($m), true), 'the real run did not reach its end: '.$run['output']);
        $this->assertTrue(in_array('removed /etc/cron.d/updateQuotas', $run['changes'], true), 'the old cron file stays');
        $this->assertTrue(in_array('content /etc/apt/sources.list', $run['changes'], true), 'the package sources stay');
        $this->assertTrue(in_array('added /etc/seedbox/config/marker', $run['changes'], true), 'the source is not staged');
        $this->assertStringContainsString('bookworm', (string) $m->read('/etc/apt/sources.list'));
    }
}
