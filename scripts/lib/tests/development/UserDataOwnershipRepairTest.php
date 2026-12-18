<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once dirname(__DIR__, 2).'/user/dataOwnershipRepair.php';

/** Explicit data repair stays confined to safe payload entries, even with hostile names. */
class UserDataOwnershipRepairTest extends LibraryFixtureTestCase
{
    use MiniMachineCaseTrait;

    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-data-ownership-']; }

    private function home(): string
    {
        $home = $this->tempDir.'/fixtur01';
        $this->pmssEnsureDir($home.'/data/nested');
        return $home;
    }

    /** Exercise the real find selection, substituting a harmless fixture-only action. */
    private function select(string $home, int $uid, array $ranges = []): void
    {
        $command = \pmssUserDataOwnershipRepairCommand($home, $uid, 100001, $ranges);
        $this->assertTrue(is_string($command));
        $action = '-execdir /usr/bin/chown -h '.escapeshellarg($uid.':100001').' {} +';
        $this->assertStringContainsString($action, $command);
        $command = str_replace($action, '-execdir /usr/bin/touch -h -d @1 {} +', $command);
        $this->assertSame(0, $this->pmssExecShellCommand($command)['rc']);
        clearstatcache();
    }

    public function testMismatchSelectionIsDataOnlyAndDoesNotFollowLinks(): void
    {
        $home = $this->home();
        $outside = $this->tempDir.'/outside';
        $this->pmssWriteFile($outside, 'kept');
        $this->pmssWriteFile($home.'/watch', 'kept');
        $files = ['ordinary', '-option', "quote' name", "line\nbreak", 'nested/payload'];
        foreach ($files as $name) $this->pmssWriteFile($home.'/data/'.$name, 'payload');
        $this->pmssWriteSymlinks($home.'/data', ['link' => $outside, 'directory-link' => $this->tempDir]);
        $this->assertTrue(link($outside, $home.'/data/hard-link'));
        $before = [filemtime($outside), filemtime($home.'/watch'), filemtime($home)];

        $this->select($home, posix_geteuid() + 100001);

        foreach ($files as $name) $this->assertSame(1, filemtime($home.'/data/'.$name), $name);
        $this->assertSame(1, filemtime($home.'/data/nested'));
        $this->assertSame(1, filemtime($home.'/data'));
        $this->assertSame($before, [filemtime($outside), filemtime($home.'/watch'), filemtime($home)]);
        $this->assertTrue(is_link($home.'/data/link') && is_link($home.'/data/directory-link'));
        $this->assertSame('kept', file_get_contents($outside));
    }

    public function testPrimaryAndSubordinateOwnersAreNotSelected(): void
    {
        $home = $this->home();
        $path = $home.'/data/nested/payload';
        $this->pmssWriteFile($path, 'kept');
        $before = filemtime($path);
        $currentUid = posix_geteuid();
        if ($currentUid === 0) {
            $currentUid = 100001;
            foreach ([$home.'/data', $home.'/data/nested', $path] as $entry) {
                $this->assertTrue(chown($entry, $currentUid));
            }
        }
        $this->select($home, $currentUid);
        $this->assertSame($before, filemtime($path));
        // A one-ID interval proves both find bounds include the allocated owner.
        $this->select($home, $currentUid + 100001, [[$currentUid, 1]]);
        $this->assertSame($before, filemtime($path));
    }

    public function testMissingRedirectedAndMalformedTreesAreRefused(): void
    {
        $home = $this->home();
        $this->pmssCreateSymlinkOrSkip($home, $this->tempDir.'/linked-home');
        $other = $this->pmssEnsureDir($this->tempDir.'/other');
        $this->pmssCreateSymlinkOrSkip($home.'/data', $other.'/data');
        $regular = $this->pmssEnsureDir($this->tempDir.'/regular');
        $this->pmssWriteFile($regular.'/data', 'not a directory');
        foreach (['', '/', 'relative', $home.'/../fixtur01', $home."\0", $home.'//',
            $this->tempDir.'/missing', $this->tempDir.'/linked-home', $other, $regular] as $path) {
            $this->assertSame(null, \pmssUserDataOwnershipRepairCommand($path, 100001, 100001), $path);
        }
        foreach ([[0, 100001], [-1, 100001], [100001, 0], [100001, -1]] as [$uid, $gid]) {
            $this->assertSame(null, \pmssUserDataOwnershipRepairCommand($home, $uid, $gid));
        }
    }

    public function testRootCanRepairExistingRootOwnedPayloadAndRepeatSafely(): void
    {
        // Root-owned payload in the account's data directory becomes the account's, with modes and content kept. Container owners
        // (the account's subordinate range), links and multiply linked files stay as they are, and a second run changes nothing.
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        $m->put('/home/fixtur01/data/nested/payload', 'kept', 0750);
        $m->put('/home/fixtur01/data/container', 'kept', 0644);
        $m->put('/home/fixtur01/data/shared', 'kept', 0644);
        $m->put('/home/fixtur01/data/stranger', 'kept', 0644);
        $m->put('/home/fixtur01/watch', 'kept', 0644);
        $m->symlink('/home/fixtur01/data/link', '/etc/hostname');
        $m->owner('/home/fixtur01', 1001, 1001);
        $m->owner('/home/fixtur01/data/container', 2005, 2005);
        $m->owner('/home/fixtur01/data/stranger', 1500, 1500);
        $code = 'require "/scripts/lib/user/dataOwnershipRepair.php"; $c = pmssUserDataOwnershipRepairCommand("/home/fixtur01", 1001, 1001, [[2000, 100]]);'
            .'if ($c === null) { echo "RESULT null\n"; exit(1); }'
            .'link("/home/fixtur01/data/shared", "/home/fixtur01/data/shared-second-name");'
            .'passthru($c, $rc); echo "RESULT ", json_encode([$rc]), "\n";';
        $run = $this->phpIn($m, $code);
        $this->assertSame([0], $this->resultOf($run), 'the repair ran to its end');
        $this->assertSame([
            'owner /home/fixtur01/data 0:0 -> 1001:1001',
            'owner /home/fixtur01/data/nested 0:0 -> 1001:1001',
            'owner /home/fixtur01/data/nested/payload 0:0 -> 1001:1001',
            'owner /home/fixtur01/data/stranger 1500:1500 -> 1001:1001',
        ], array_values(array_filter($run['changes'], static function (string $change): bool { return strpos($change, 'owner ') === 0; })),
            'what the repair changed: '.implode(' | ', $run['changes']));
        $this->assertSame('kept', $m->read('/home/fixtur01/data/nested/payload'));
        $again = $m->run(['sh', '-c', 'sleep 1; cd /home/fixtur01/data && stat -c %Z nested/payload container; php -r '
            .escapeshellarg('require "/scripts/lib/user/dataOwnershipRepair.php"; passthru(pmssUserDataOwnershipRepairCommand("/home/fixtur01", 1001, 1001, [[2000, 100]]), $rc); exit($rc);')
            .'; echo "rc=$?"; stat -c %Z nested/payload container']);
        $lines = explode("\n", $again['output']);
        $this->assertSame(['rc=0'], [$lines[2] ?? ''], 'the second run did not reach its end: '.$again['output']);
        $this->assertSame([], array_values(array_filter($again['changes'], static function (string $change): bool { return strpos($change, 'owner ') === 0; })), 'a healthy home is changed');
        $this->assertSame(array_slice($lines, 0, 2), array_slice($lines, 3, 2), 'a healthy rerun touched files: '.$again['output']);
    }
    /** The repair finds files with the system's own find whatever PATH the caller holds. */
    public function testCommandKeepsFilesystemAndEnvironmentGuards(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/data/ordinary', 'payload');
        $command = $this->stampingCommand($home);

        // A find and a chown planted first in PATH must not run.
        $planted = $this->pmssMakeTempDir('pmss-planted-path-');
        foreach (['find', 'chown'] as $tool) $this->pmssWriteFile($planted.'/'.$tool, "#!/bin/sh\ntouch ".escapeshellarg($planted.'/ran')."\n");
        foreach (['find', 'chown'] as $tool) chmod($planted.'/'.$tool, 0755);
        $run = $this->pmssExecShellCommand($command, ['PATH' => $planted.':/usr/bin:/bin']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertFalse(file_exists($planted.'/ran'), 'a tool from the caller\'s PATH ran');
        clearstatcache();
        $this->assertSame(1, filemtime($home.'/data/ordinary'));
    }

    /** A second filesystem mounted inside the data directory (a private mount namespace stands in for it) keeps its files. */
    public function testRepairNeverWalksIntoAnotherFilesystem(): void
    {
        if ($this->pmssExecArgvCommand(['unshare', '-rm', 'true'])['rc'] !== 0) {
            throw new SkipTest('needs unprivileged mount namespaces (unshare -rm) to mount a second filesystem');
        }
        $home = $this->home();
        $this->pmssEnsureDir($home.'/data/mnt');
        $this->pmssWriteFile($home.'/data/ordinary', 'payload');
        $command = $this->stampingCommand($home);
        $script = 'mount -t tmpfs tmpfs "$1/data/mnt" && echo kept > "$1/data/mnt/inner" && touch -d @5000 "$1/data/mnt/inner" "$1/data/ordinary" && sh -c "$2" && stat -c %Y "$1/data/mnt/inner" "$1/data/ordinary"';
        $run = $this->pmssExecArgvCommand(['unshare', '-rm', 'sh', '-c', $script, 'sh', $home, $command]);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(['5000', '1'], array_slice($run['lines'], -2), 'files on the other filesystem are left alone');
    }

    /** The repair command for a foreign owner, with an action that only stamps the files the real selection hands it. */
    private function stampingCommand(string $home): string
    {
        $uid = posix_geteuid() + 100001;
        $command = (string) \pmssUserDataOwnershipRepairCommand($home, $uid, 100002);
        $action = '-execdir /usr/bin/chown -h '.escapeshellarg($uid.':100002').' {} +';
        $this->assertStringContainsString($action, $command);
        return str_replace($action, '-execdir /usr/bin/touch -h -d @1 {} +', $command);
    }

    /** Run the repair CLI in the root case with fixed answers for the account, its home, the lock and the command it would run. */
    private function runRepairCli(array $answers, array $env = []): array
    {
        $util = $this->pmssRepoPath('scripts/util/userDataOwnershipRepair.php');
        // The script starts with a shebang line and ends in its entry point, so it is evaluated here, inside the fixture namespace, without that last call.
        $load = 'eval("namespace OwnershipCliFixture;".str_replace("__DIR__", '.var_export(var_export(dirname($util), true), true)
            .', substr(preg_replace("/\A#![^\n]*\n|^pmssRunCliEntrypointWithArgv.*\n/m", "", file_get_contents('.var_export($util, true).')), 5)));';
        $script = 'namespace OwnershipCliFixture;'.<<<'PHP'
function posix_geteuid() { return $GLOBALS['answers']['euid']; }
function pmssUserAccountLookup($user) { return $GLOBALS['answers']['account']; }
function fileowner($path) { return $GLOBALS['answers']['owner']; }
function pmssSubordinateIdRanges($user, $uid, $kind) { return [[100000, 65536]]; }
function pmssUserDataOwnershipRepairCommand($home, $uid, $gid, $ranges = []) { return 'repair '.$home.' '.$uid.':'.$gid.' '.json_encode($ranges); }
function pmssLockFileAcquire($path, $wait, $mode) { $GLOBALS['locks'][] = basename($path); return $GLOBALS['answers']['locked'] ? false : fopen('php://memory', 'r+'); }
function runStep($label, $command) { $GLOBALS['ran'][] = $command; return 0; }
$GLOBALS['answers'] = json_decode(getenv('ANSWERS'), true); $GLOBALS['ran'] = $GLOBALS['locks'] = [];
PHP
            .$load.'$rc = pmssUserDataOwnershipRepairCli(["tool", "fixtur01"]); echo json_encode([$rc, $GLOBALS["ran"], $GLOBALS["locks"]]);';
        $run = $this->pmssExecInlinePhpWithTempStderr($script, $env + ['ANSWERS' => json_encode($answers)]);
        $lines = $run['result']['lines'];
        $stderr = (string) file_get_contents($run['stderrPath']);
        return [$this->pmssDecodeJsonArray((string) end($lines), $run['result']['output'].' | '.$stderr), $stderr];
    }

    public function testCliRejectsMalformedAndReservedRequestsBeforeAccountWork(): void
    {
        foreach ([[], ['tool'], ['tool', '../x'], ['tool', ''], ['tool', 'root'],
            ['tool', "fixtur01\n"], ['tool', 'fixtur01', 'extra']] as $argv) {
            $run = $this->pmssExecInlinePhpWithTempStderr('require '.var_export($this->pmssRepoPath('scripts/util/userDataOwnershipRepair.php'), true).'; '
                .'exit(pmssUserDataOwnershipRepairCli('.var_export($argv, true).'));');
            $this->assertSame(1, $run['result']['rc']);
            $this->assertStringContainsString('Usage: userDataOwnershipRepair.php', file_get_contents($run['stderrPath']));
        }

        // Only a root run for a real, unshared account whose home it owns reaches the repair; everything else stops before any change.
        $good = ['euid' => 0, 'account' => ['uid' => 1234, 'gid' => 1234, 'dir' => '/home/fixtur01'], 'owner' => 1234, 'locked' => false];
        $refused = [
            'not root' => [['euid' => 1000] + $good, 'must be invoked as root'],
            'no account' => [['account' => null] + $good, 'Missing or unsafe account home or identity'],
            'root account' => [['account' => ['uid' => 0] + $good['account'], 'owner' => 0] + $good, 'Missing or unsafe account home or identity'],
            'no group' => [['account' => ['gid' => 0] + $good['account']] + $good, 'Missing or unsafe account home or identity'],
            'other home' => [['account' => ['dir' => '/home/fixtur02'] + $good['account']] + $good, 'Missing or unsafe account home or identity'],
            'home of another owner' => [['owner' => 1235] + $good, 'Missing or unsafe account home or identity'],
            'repair already running' => [['locked' => true] + $good, 'Unable to lock account permissions'],
        ];
        foreach ($refused as $name => [$answers, $message]) {
            [$result, $stderr] = $this->runRepairCli($answers);
            $this->assertSame([1, []], [$result[0], $result[1]], $name);
            $this->assertStringContainsString($message, $stderr, $name);
        }
        $command = 'repair /home/fixtur01 1234:1234 [[100000,65536]]';
        $this->assertSame([[0, [$command], ['pmss-userPermissions-fixtur01.lock']], ''], $this->runRepairCli($good));
        // A preview needs no lock, so a running repair does not stop it.
        $this->assertSame([[0, [$command], []], ''], $this->runRepairCli(['locked' => true] + $good, ['PMSS_DRY_RUN' => '1']));
    }
}
