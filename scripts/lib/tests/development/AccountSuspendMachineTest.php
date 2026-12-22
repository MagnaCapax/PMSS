<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

/**
 * The real suspend and unsuspend commands on a machine with two accounts whose files belong to two different owners (ids 1001 and
 * 1002 inside the machine): the named account is locked, its web root is swapped for the suspended notice and its files stay,
 * unsuspending puts the original page back and unlocks the account, and nothing of the other account changes. The machine runs no
 * per-user web server, so unsuspend ends, after everything else is done, with its own "web stack failed to start" error.
 */
class AccountSuspendMachineTest extends TestCase
{
    use MiniMachineCaseTrait;

    const ENV = ['PMSS_SKIP_HOME_MOUNT_CHECK' => '1'];

    private function machine(): MiniMachine
    {
        $m = $this->miniMachine();
        $m->standIn('nginx');
        foreach (['/var/spool/cron/crontabs', '/var/log/pmss', '/var/lib/pmss'] as $directory) {
            $m->mkdir($directory);
        }
        $passwd = (string) $m->read('/etc/passwd');
        $group = (string) $m->read('/etc/group');
        $shadow = "root:*:19000:0:99999:7:::\n";
        foreach (['fixtur01' => 1001, 'fixtur02' => 1002] as $name => $uid) {
            $passwd .= "$name:x:$uid:$uid::/home/$name:/bin/bash\n";
            $group .= "$name:x:$uid:\n";
            $shadow .= "$name:\$6\$dummysalt\$dummyhash$uid:19000:0:99999:7:::\n";
            $m->put("/home/$name/data/movie.bin", "payload of $name");
            $m->put("/home/$name/www/index.php", "<?php echo 'original page of $name';\n");
            $m->put("/home/$name/www/public/index.html", "original public page of $name\n");
            $m->owner("/home/$name", $uid, $uid, true);
        }
        $m->put('/etc/passwd', $passwd);
        $m->put('/etc/group', $group);
        $m->put('/etc/shadow', $shadow, 0640);
        return $m;
    }

    /** The /etc/shadow line of an account. */
    private function shadowLine(MiniMachine $m, string $name): string
    {
        foreach (explode("\n", (string) $m->read('/etc/shadow')) as $line) {
            if (strpos($line, $name.':') === 0) {
                return $line;
            }
        }
        return '';
    }

    public function testSuspendLocksTheAccountSwapsThePageAndKeepsTheFiles(): void
    {
        $m = $this->machine();
        $other = $this->shadowLine($m, 'fixtur02');
        $run = $m->run(['php', '/scripts/suspend.php', 'fixtur01'], self::ENV);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('User suspended', (string) $m->read('/var/log/pmss/users.jsonl'), 'the command did not reach its end: '.$run['output']);
        $this->assertTrue(strpos($this->shadowLine($m, 'fixtur01'), 'fixtur01:!$6$') === 0, 'the account is not locked');
        $this->assertStringContainsString(':1:', $this->shadowLine($m, 'fixtur01'), 'the account does not expire at once');
        $this->assertStringContainsString('Account Suspended', (string) $m->read('/home/fixtur01/www/public/index.html'), 'the page is not the suspended notice');
        $this->assertSame("<?php echo 'original page of fixtur01';\n", $m->read('/home/fixtur01/www-disabled/index.php'), 'the original page is kept aside');
        $this->assertSame('payload of fixtur01', $m->read('/home/fixtur01/data/movie.bin'), 'a data file of the account');
        $this->assertTrue(in_array('added /home/fixtur01/www/index.html 1001:1001', $run['changes'], true), 'the notice belongs to the account: '.implode(' | ', $this->touching($run['changes'], '/home/')));
        $this->assertSame([], $this->touching($run['changes'], 'movie.bin'), 'a data file changed');
        $this->assertSame([], $this->touching($run['changes'], 'fixtur02'), 'the other account was touched');
        $this->assertSame($other, $this->shadowLine($m, 'fixtur02'), 'the password entry of the other account');
    }

    /** An existing www-disabled does not change the lock: it comes before the web-root decisions. */
    public function testSuspendLocksTheAccountWhenWwwDisabledAlreadyExists(): void
    {
        $m = $this->machine();
        $m->mkdir('/home/fixtur01/www-disabled');
        $m->owner('/home/fixtur01/www-disabled', 1001, 1001);
        $run = $m->run(['php', '/scripts/suspend.php', 'fixtur01'], self::ENV);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('User already suspended', $run['output']);
        $this->assertTrue(strpos($this->shadowLine($m, 'fixtur01'), 'fixtur01:!$6$') === 0, 'the account is not locked');
        $this->assertStringContainsString(':1:', $this->shadowLine($m, 'fixtur01'), 'the account does not expire at once');
    }

    /** A refusal on an unsafe web root is a failure for the caller, and it leaves the account locked. */
    public function testSuspendRefusalExitsNonZeroAndLeavesTheAccountLocked(): void
    {
        $m = $this->machine();
        $m->symlink('/home/fixtur01/www-disabled', '/home/fixtur01/data');
        $run = $m->run(['php', '/scripts/suspend.php', 'fixtur01'], self::ENV);
        $this->assertTrue($run['rc'] !== 0, 'a refusal must not report success: '.$run['output']);
        $this->assertStringContainsString('Refusing unsafe suspended web root', $run['output']);
        $this->assertTrue(strpos($this->shadowLine($m, 'fixtur01'), 'fixtur01:!$6$') === 0, 'the account is not locked');
        $this->assertStringContainsString(':1:', $this->shadowLine($m, 'fixtur01'), 'the account does not expire at once');
        $this->assertSame('payload of fixtur01', $m->read('/home/fixtur01/data/movie.bin'), 'a data file of the account');
    }

    public function testUnsuspendPutsTheOriginalPageBackUnlocksAndLeavesTheOtherAccountAlone(): void
    {
        $m = $this->machine();
        $other = $this->shadowLine($m, 'fixtur02');
        $locked = $m->run(['php', '/scripts/suspend.php', 'fixtur01'], self::ENV);
        $this->assertSame(0, $locked['rc'], 'suspend: '.$locked['output']);
        $run = $m->run(['php', '/scripts/unsuspend.php', 'fixtur01'], self::ENV);
        // The machine runs no per-user web server, so the last step, the check that lighttpd and php-cgi run, is the only one that fails.
        $this->assertSame(1, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('Error: per-user web stack failed to start', $run['output'], 'it stopped earlier than the web stack: '.$run['output']);
        $this->assertSame("original public page of fixtur01\n", $m->read('/home/fixtur01/www/public/index.html'), 'the original page is not back');
        $this->assertSame("<?php echo 'original page of fixtur01';\n", $m->read('/home/fixtur01/www/index.php'));
        $this->assertTrue(in_array('removed /home/fixtur01/www-disabled/ 1001:1001', $run['changes'], true), 'the suspended marker stays');
        $this->assertTrue(strpos($this->shadowLine($m, 'fixtur01'), 'fixtur01:$6$') === 0, 'the account is still locked');
        $this->assertStringNotContainsString(':1:', $this->shadowLine($m, 'fixtur01'), 'the account still expires at once');
        $this->assertSame('payload of fixtur01', $m->read('/home/fixtur01/data/movie.bin'));
        $this->assertSame([], $this->touching($run['changes'], 'fixtur02'), 'the other account was touched');
        $this->assertSame($other, $this->shadowLine($m, 'fixtur02'), 'the password entry of the other account');
    }
}
