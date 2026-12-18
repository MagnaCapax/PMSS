<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachine.php';

/**
 * The mini machine reports what a real command did to it: each kind of change, and nothing when nothing changed. Everything
 * runs through real namespaces; a host that refuses them skips these cases (and every case built on the machine).
 */
class MiniMachineTest extends TestCase
{
    private function machine(?string $repoRoot = null): MiniMachine
    {
        $reason = MiniMachine::unavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        return new MiniMachine($this->pmssMakeTempDir('pmss-mini-'), $repoRoot);
    }

    public function testEveryKindOfChangeIsListed(): void
    {
        $m = $this->machine();
        $m->put('/etc/gone', "old\n");
        $m->put('/etc/edited', "old\n");
        $m->put('/etc/secret', "same\n", 0644);
        $m->put('/etc/same', "same\n");
        $m->symlink('/etc/pointer', '/etc/a');
        $run = $m->run(['/bin/sh', '-c', 'echo new > /etc/added; rm /etc/gone; echo changed > /etc/edited; chmod 600 /etc/secret; ln -sfn /etc/b /etc/pointer; mkdir /opt/dir; touch /usr/local/x']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(['added /etc/added', 'content /etc/edited', 'removed /etc/gone', 'link /etc/pointer /etc/a -> /etc/b', 'mode /etc/secret 0644 -> 0600',
            'added /opt/dir/', 'added /usr/local/x'], $run['changes']);
        $this->assertSame("new\n", $m->read('/etc/added'));
    }

    public function testNothingChangedIsAnEmptyList(): void
    {
        $m = $this->machine();
        $m->put('/etc/kept', "kept\n");
        $run = $m->run(['/bin/sh', '-c', 'cat /etc/kept; ls /etc /var /usr/bin > /dev/null; touch -r /etc/kept /etc/kept']);
        $this->assertSame([0, "kept"], [$run['rc'], $run['output']]);
        $this->assertSame([], $run['changes']);
        $this->assertSame([], $run['calls']);
    }

    public function testOwnerAndTypeChangesAreListedBetweenSnapshots(): void
    {
        $file = ['type' => 'f', 'mode' => 0644, 'sum' => 'a', 'uid' => 0, 'gid' => 0];
        $changes = MiniMachine::difference(['/a' => $file, '/b' => $file, '/c' => $file], ['/a' => ['uid' => 7, 'gid' => 8] + $file, '/b' => ['type' => 'd'] + $file, '/c' => $file]);
        $this->assertSame(['owner /a 0:0 -> 7:8', 'type /b f -> d'], $changes);
    }

    public function testAWriteOutsideTheWritablePlacesFails(): void
    {
        $m = $this->machine();
        $run = $m->run(['/bin/sh', '-c', 'echo x > /usr/zz || echo usr refused; echo x > /usr/bin/zz || echo bin refused; echo y > /etc/inside || echo etc refused']);
        $this->assertStringContainsString('Read-only file system', $run['output']);
        $this->assertStringContainsAllStrings(['usr refused', 'bin refused'], $run['output']);
        $this->assertStringNotContainsString('etc refused', $run['output']);
        $this->assertSame(['added /etc/inside'], $run['changes']);
        $this->assertTrue(!file_exists('/usr/zz') && !file_exists('/usr/bin/zz'), 'the host was written');
        $this->assertThrows(\InvalidArgumentException::class, function () use ($m): void { $m->put('/usr/share/x', 'x'); });
    }

    public function testToolsThatReachOutsideAreRecordedStandIns(): void
    {
        $m = $this->machine();
        $m->standIn('dpkg', 3, 'dpkg: stand-in');
        $run = $m->run(['/bin/sh', '-c', 'apt-get install -y "two words"; /usr/bin/systemctl enable --now cron.service; /usr/sbin/reboot; dpkg --configure -a; echo "dpkg rc=$?"']);
        $this->assertSame([['apt-get', 'install', '-y', 'two words'], ['systemctl', 'enable', '--now', 'cron.service'], ['reboot'], ['dpkg', '--configure', '-a']], $run['calls']);
        $this->assertStringContainsString("dpkg: stand-in\ndpkg rc=3", $run['output']);
        $this->assertSame([], $run['changes']);
    }

    public function testThereIsNoNetworkAndTheProcessesAreItsOwn(): void
    {
        $m = $this->machine();
        $script = '$s = @fsockopen("192.0.2.1", 80, $n, $e, 3); echo $s ? "connected" : "no route: ".$n, "\n";'
            .'echo "uid ", posix_geteuid(), " pid ", getmypid(), " procs ", count(preg_grep("/^\d+$/", scandir("/proc"))), "\n";'
            .'file_put_contents("/tmp/own", "x"); echo "owner ", fileowner("/tmp/own"), "\n"; unlink("/tmp/own");';
        $run = $m->run(['php', '-r', $script]);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertMatches('/^no route: 101\n/', $run['output']);
        $this->assertMatches('/uid 0 pid \d{1,2} procs [1-9]\n/', $run['output']);
        $this->assertStringContainsString("owner 0", $run['output']);
    }

    public function testHomeIsAMountOfItsOwnFilledBeforeTheRunAndComparedAfterIt(): void
    {
        $m = $this->machine(dirname(__DIR__, 4));
        $m->put('/home/fixtur01/data/edited', "old\n");
        $m->put('/home/fixtur01/data/kept', "kept\n");
        $script = 'require "/scripts/lib/homeMount.php"; pmssRequireHomeMounted("test"); echo pmssIsHomeMounted() ? "mounted" : "not mounted", "\n";'
            .'file_put_contents("/home/fixtur01/data/edited", "new\n"); touch("/home/fixtur01/data/added");';
        $run = $m->run(['php', '-r', $script]);
        $this->assertSame([0, 'mounted'], [$run['rc'], $run['output']]);
        $this->assertSame(['added /home/fixtur01/data/added', 'content /home/fixtur01/data/edited'], $run['changes']);
    }

    public function testWhatTheCommandClosedIsLookedIntoAndTheMachineCanStillBeRemoved(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-mini-');
        $reason = MiniMachine::unavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $m = new MiniMachine($dir);
        $run = $m->run(['/bin/sh', '-c', 'mkdir -p /etc/closed/deeper && echo x > /etc/closed/deeper/inner && chmod 0000 /etc/closed/deeper /etc/closed && echo y > /etc/hidden && chmod 0000 /etc/hidden']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(['added /etc/closed/', 'added /etc/closed/deeper/', 'added /etc/closed/deeper/inner', 'added /etc/hidden'], $run['changes'], 'what lies below a closed directory');
        $this->assertSame("x\n", $m->read('/etc/closed/deeper/inner'), 'a closed directory is open to the test after the run');
        $again = $m->run(['/bin/sh', '-c', 'stat -c "%a %n" /etc/closed /etc/closed/deeper /etc/hidden']);
        $this->assertSame("0 /etc/closed\n0 /etc/closed/deeper\n0 /etc/hidden", $again['output'], 'the next run starts as the command left the machine');
        $this->assertSame([], $again['changes']);
        exec('rm -rf '.escapeshellarg($dir).' 2>&1');
        $this->assertFalse(file_exists($dir), 'the machine could not be removed');
    }

    public function testSysIsTheMachinesOwnDirectoryAndDevFdWorks(): void
    {
        $m = $this->machine();
        $m->put('/sys/fs/cgroup/blkio/knob', "100\n");
        $run = $m->run(['bash', '-c', 'echo 200 > /sys/fs/cgroup/blkio/knob; cat <(echo through-dev-fd)']);
        $this->assertSame([0, 'through-dev-fd'], [$run['rc'], $run['output']]);
        $this->assertSame(['content /sys/fs/cgroup/blkio/knob'], $run['changes']);
    }

    public function testSecondOwnersAreSeenByTheCommandTheListAndSurviveBetweenRuns(): void
    {
        $reason = MiniMachine::ownersUnavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $dir = $this->pmssMakeTempDir('pmss-mini-');
        $m = new MiniMachine($dir);
        $m->put('/home/fixtur01/a', "a\n");
        $m->put('/home/fixtur02/b', "b\n");
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $m->owner('/home/fixtur02', 1002, 1002, true);
        $run = $m->run(['/bin/sh', '-c', 'stat -c "%u:%g %n" /home/fixtur01 /home/fixtur01/a /home/fixtur02/b; chown 1002:1002 /home/fixtur01/a; echo c > /home/fixtur02/new; chown 1001:1001 /home/fixtur02/new; chown 7 /etc/passwd']);
        $this->assertSame(['1001:1001 /home/fixtur01', '1001:1001 /home/fixtur01/a', '1002:1002 /home/fixtur02/b'], array_slice(explode("\n", $run['output']), 0, 3), $run['output']);
        $this->assertSame(['owner /etc/passwd 0:0 -> 7:0', 'owner /home/fixtur01/a 1001:1001 -> 1002:1002', 'added /home/fixtur02/new 1001:1001'], $run['changes'], 'the list');
        $this->assertSame("b\n", $m->read('/home/fixtur02/b'), 'the test can read the files after the run');
        $again = $m->run(['/bin/sh', '-c', 'stat -c "%u:%g %n" /home/fixtur01/a /home/fixtur02/new']);
        $this->assertSame("1002:1002 /home/fixtur01/a\n1001:1001 /home/fixtur02/new", $again['output'], 'the owners stay for the next run');
        $this->assertSame([], $again['changes']);
        exec('rm -rf '.escapeshellarg($dir).' 2>&1');
        $this->assertFalse(file_exists($dir), 'the machine could not be removed');
    }

    public function testTheCommandCanRunAsAnAccountOfTheMachine(): void
    {
        $reason = MiniMachine::ownersUnavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $m = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'), dirname(__DIR__, 4));
        $m->account('fixtur01', 1001);
        $m->put('/home/fixtur01/note', "old\n");
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $run = $m->run(['/bin/sh', '-c', 'runuser -u fixtur01 -- sh -c "id -u; echo new > /home/fixtur01/note"; getent passwd fixtur01; getent group fixtur01; grep -c ^fixtur01: /etc/shadow; runuser -u fixtur01 -- sh -c "test -r /scripts/update.php && test -r /etc/skel/bin/dockerInstallLsio.php && echo repository-readable"']);
        $this->assertSame([0, "1001\nfixtur01:x:1001:1001::/home/fixtur01:/bin/bash\nfixtur01:x:1001:\n1\nrepository-readable"], [$run['rc'], $run['output']]);
        $this->assertSame(['content /home/fixtur01/note'], $run['changes']);
    }

    public function testOwnRootMountListsTheRootAndLetsAnAccountMakeANamespace(): void
    {
        $reason = MiniMachine::ownersUnavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $plain = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'));
        $m = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'));
        foreach ([$plain, $m] as $machine) {
            $machine->account('fixtur01', 1001);
            $machine->put('/home/fixtur01/note', "x\n");
            $machine->owner('/home/fixtur01', 1001, 1001, true);
        }
        $m->ownRootMount();
        $script = 'findmnt -nro TARGET -R / | head -1; runuser -u fixtur01 -- unshare -U sh -c "echo nested"; echo > /etc/written';
        $run = $m->run(['/bin/sh', '-c', $script]);
        $this->assertSame([0, "/\nnested"], [$run['rc'], $run['output']], 'the machine with its own root mount: '.json_encode($run));
        $this->assertSame(['added /etc/written'], $run['changes']);
        // The same account cannot make a namespace from inside a chroot, which is why the mode exists.
        $chroot = $plain->run(['/bin/sh', '-c', 'runuser -u fixtur01 -- unshare -U sh -c "echo nested"']);
        $this->assertTrue($chroot['rc'] !== 0, 'a user namespace was made inside a chroot: '.$chroot['output']);
    }
    public function testAProcFileCanBeMadeReadableInsideTheMachine(): void
    {
        $m = $this->machine();
        $m->procFile('/proc/sys/fs/protected_symlinks', "1\n");
        $run = $m->run(['/bin/sh', '-c', 'cat /proc/sys/fs/protected_symlinks; cat /proc/self/status | head -1']);
        $this->assertSame([0, "1\nName:\tcat"], [$run['rc'], $run['output']], 'the file is not what the test gave it; the rest of /proc is the machine\'s own');
        $this->assertSame([], $run['changes']);
        $this->assertThrows(\InvalidArgumentException::class, function () use ($m): void { $m->procFile('/etc/passwd', 'x'); });
    }
    public function testAStandInCanAnswerByItsArgumentsAndAnAccountCanCallIt(): void
    {
        $reason = MiniMachine::ownersUnavailable();
        if ($reason !== '') {
            throw new SkipTest($reason);
        }
        $m = new MiniMachine($this->pmssMakeTempDir('pmss-mini-'));
        $m->account('fixtur01', 1001);
        $m->put('/home/fixtur01/note', "x\n");
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $m->standInScript('curl', 'case "$1" in first) echo one ;; second) echo two; exit 3 ;; esac');
        $run = $m->run(['/bin/sh', '-c', 'curl first; runuser -u fixtur01 -- curl second; echo "rc=$?"']);
        $this->assertSame([0, "one\ntwo\nrc=3"], [$run['rc'], $run['output']], 'the answers');
        $this->assertSame([['curl', 'first'], ['curl', 'second']], $run['calls'], 'the call made as the account is recorded too');
    }
    public function testAGitSourceCanBeClonedInsideAndTheRepoIsInstalledWhereAnInstallationHasIt(): void
    {
        $m = $this->machine(dirname(__DIR__, 4));
        $m->gitSource('/srv/source', ['scripts/update.php' => "<?php echo 'new';\n", 'etc/seedbox/config/marker' => "1\n"]);
        $run = $m->run(['/bin/sh', '-c', 'git clone -q /srv/source /tmp/c && cat /tmp/c/etc/seedbox/config/marker && test -f /scripts/update.php && test -d /etc/skel && test -d /etc/seedbox/config && rm -rf /tmp/c']);
        $this->assertSame([0, "1"], [$run['rc'], $run['output']]);
        $this->assertSame([], $run['changes']);
    }
}
