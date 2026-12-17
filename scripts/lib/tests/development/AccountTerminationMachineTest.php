<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachine.php';

/**
 * The real termination command on a machine with two accounts: the named account goes, with its files, entries and route, and
 * the other account, its files and its entries stay exactly as they were. All files belong to one user id here (see
 * MiniMachine), so these cases show which paths the command touches, not whether file ownership would have stopped it.
 */
class AccountTerminationMachineTest extends TestCase
{
    private function machine(): MiniMachine
    {
        $reason = MiniMachine::unavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $m = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'), dirname(__DIR__, 4));
        $m->standIn('nginx');
        $m->put('/etc/hosts', "127.0.0.1 localhost node.example.invalid\n");
        foreach (['/var/spool/cron/crontabs', '/etc/systemd/system', '/run/systemd/system', '/var/log/pmss', '/var/lib/pmss'] as $directory) {
            $m->mkdir($directory);
        }
        $passwd = (string) $m->read('/etc/passwd');
        $group = (string) $m->read('/etc/group');
        $shadow = "root:*:19000:0:99999:7:::\n";
        foreach (['fixtur01' => 1001, 'fixtur02' => 1002] as $name => $uid) {
            $passwd .= "$name:x:$uid:$uid::/home/$name:/bin/bash\n";
            $group .= "$name:x:$uid:\n";
            $shadow .= "$name:*:19000:0:99999:7:::\n";
            $m->put("/home/$name/.rtorrent.rc", "network.port_range.set = 4$uid-4$uid\n");
            $m->put("/home/$name/data/movie.bin", "payload of $name");
            $m->put("/home/$name/www/public/index.html", "public page of $name\n");
        }
        $m->put('/etc/passwd', $passwd);
        $m->put('/etc/group', $group);
        $m->put('/etc/shadow', $shadow, 0640);
        // The route files as the product writes them, so that a rewrite with the same content is no change.
        $routes = $m->run(['php', '/scripts/util/createNginxConfig.php']);
        $this->assertSame(0, $routes['rc'], 'the routes were not written: '.$routes['output']);
        $this->assertStringContainsString('fixtur01', (string) $m->read('/etc/nginx/users/fixtur01'), 'the route of the account');
        return $m;
    }

    public function testTerminationRemovesTheNamedAccountAndLeavesTheOtherAsItWas(): void
    {
        $m = $this->machine();
        $run = $m->run(['php', '/scripts/terminateUser.php', '--confirm', 'fixtur01']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('## Done. User termination verified.', $run['output'], 'the command did not reach its end');

        $outsideLogs = array_values(array_filter($run['changes'], static function (string $change): bool {
            return strpos($change, ' /var/log/') === false;
        }));
        $this->assertSame([], array_values(array_filter($outsideLogs, static function (string $change): bool {
            return strpos($change, 'fixtur02') !== false;
        })), 'the other account was touched');
        $this->assertSame([
            'removed /etc/nginx/users/fixtur01',
            'removed /etc/seedbox/runtime/ports/lighttpd-fixtur01',    // its reserved ports
            'removed /etc/seedbox/runtime/ports/qbittorrent-fixtur01',
            'removed /etc/seedbox/runtime/ports/rclone-fixtur01',
            'removed /home/fixtur01/',
            'removed /home/fixtur01/.rtorrent.rc',
            'removed /home/fixtur01/data/',
            'removed /home/fixtur01/data/movie.bin',
            'removed /home/fixtur01/www/',
            'removed /home/fixtur01/www/public/',
            'removed /home/fixtur01/www/public/index.html',
        ], array_values(array_filter($outsideLogs, static function (string $change): bool {
            return strpos($change, 'removed ') === 0;
        })), 'what the termination removed');
        foreach (['/etc/passwd', '/etc/group', '/etc/shadow'] as $file) {
            $content = (string) $m->read($file);
            $this->assertFalse(strpos($content, 'fixtur01') !== false, $file.' still names the removed account');
            $this->assertStringContainsString('fixtur02', $content, $file.' lost the other account');
        }
    }

    public function testDryRunOfATerminationChangesNothingButItsLogs(): void
    {
        $m = $this->machine();
        $run = $m->run(['php', '/scripts/terminateUser.php', '--dry-run', '--confirm', 'fixtur01']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('## Done. User termination flow completed (dry run).', $run['output'], 'the dry run did not reach its end');
        $this->assertSame([], array_values(array_filter($run['changes'], static function (string $change): bool {
            // Its logs, and the directory the lock files live in.
            return strpos($change, ' /var/log/pmss/') === false && strpos($change, ' /run/pmss/') === false;
        })), 'what the dry run changed: '.$run['output']);
        $this->assertSame([], $run['calls'], 'a dry run calls no service tool');
    }
}
