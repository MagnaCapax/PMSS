<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/userTransfer.php';

/** Payload snapshots only: never execute SSH, rsync, Expect, Docker or namespace tools. */
class UserTransferPayloadCharacterizationTest extends TestCase
{
    private const CONFIG = ['localUser' => 'fixtur01', 'remoteUser' => 'fixtur02', 'hostname' => 'transfer.example'];
    private const HEADER = "#!/bin/bash\nset -e\n";
    private const SSH = "ssh -F /dev/null -o Compression=no -o UserKnownHostsFile=/dev/null -o StrictHostKeyChecking=no -o ConnectTimeout=20 -o NumberOfPasswordPrompts=1 -l 'fixtur02' 'transfer.example' ";

    /**
     * Run a generated transfer script with a stub ssh on PATH: it records its arguments and runs the remote
     * command locally under a fixture HOME, with the runtime directory moved into the fixture.
     *
     * @return array{rc:int,ssh:array,root:string,home:string}
     */
    private function runTransferScript(string $script, array $env = []): array
    {
        $root = $this->pmssMakeTempDir('pm-tr-');
        $this->pmssEnsureDir($root.'/home');
        $this->pmssEnsureDir($root.'/run');
        $this->pmssWriteExecutableFiles($root.'/bin', [
            'ssh' => "#!/bin/sh\nprintf '%s\\0' \"\$@\" > \"\$PROBE_ARGV\"\nfor last; do :; done\n"
                ."exec sh -c \"\$(printf '%s' \"\$last\" | sed \"s#/run/user/\\\$(id -u)#\$PROBE_RUN#g\")\"\n",
            'unshare' => "#!/bin/sh\nprintf '%s\\0' \"\$@\" > \"\$PROBE_UNSHARE\"\nexit \"\${PROBE_UNSHARE_RC:-0}\"\n",
            'docker' => "#!/bin/sh\ncase \"\$1\" in\n  ps) cat \"\$PROBE_IDS\"; exit 0 ;;\n"
                ."  stop) printf '%s\\0' \"\$@\" > \"\$PROBE_STOP\"; exit \"\${PROBE_STOP_RC:-0}\" ;;\n"
                ."  start) printf '%s\\0' \"\$@\" > \"\$PROBE_START\"; printf '%s' \"\$DOCKER_HOST\" > \"\$PROBE_HOST\"; exit 0 ;;\nesac\n",
        ], 0777);
        $this->pmssWriteFile($root.'/script.sh', $script);
        $env += ['HOME' => $root.'/home', 'PATH' => $root.'/bin:'.getenv('PATH'), 'PROBE_ARGV' => $root.'/ssh.argv', 'PROBE_RUN' => $root.'/run',
            'PROBE_UNSHARE' => $root.'/unshare.argv', 'PROBE_STOP' => $root.'/stop.argv', 'PROBE_START' => $root.'/start.argv',
            'PROBE_HOST' => $root.'/docker.host', 'PROBE_IDS' => $root.'/ids.in'];
        $rc = $this->pmssExecShellCommand('bash '.escapeshellarg($root.'/script.sh'), $env)['rc'];
        $argv = is_file($root.'/ssh.argv') ? explode("\0", rtrim((string) file_get_contents($root.'/ssh.argv'), "\0")) : [];
        return ['rc' => $rc, 'ssh' => $argv, 'root' => $root, 'home' => $root.'/home'];
    }

    /** A recorded argument vector, or null when the stub never ran. */
    private function recordedArgv(string $path): ?array
    {
        return is_file($path) ? explode("\0", rtrim((string) file_get_contents($path), "\0")) : null;
    }

    public function testPublicProbeBytes(): void
    {
        $auth = $this->runTransferScript(\pmssUserTransferBuildAuthProbe(self::CONFIG));
        $this->assertSame(0, $auth['rc']);
        $argv = $auth['ssh'];
        $this->assertSame(['-F', '/dev/null'], array_slice($argv, 0, 2), 'the account-controlled ssh config is never read');
        $this->assertSame(['-l', 'fixtur02', 'transfer.example', '/bin/true'], array_slice($argv, -4));
        $this->assertTrue(in_array('NumberOfPasswordPrompts=1', $argv, true) && in_array('ConnectTimeout=20', $argv, true), 'one password attempt, bounded connect');
        $this->assertTrue($this->runTransferScript(\pmssUserTransferBuildAuthProbe(self::CONFIG), ['PATH' => '/nonexistent'])['rc'] !== 0, 'no ssh, no success');
        $namespace = $this->runTransferScript(\pmssUserTransferBuildNamespaceProbe(self::CONFIG));
        $this->assertSame(0, $namespace['rc']);
        $this->assertSame(['--map-auto', '--map-root-user', 'true'], $this->recordedArgv($namespace['root'].'/unshare.argv'));
        $this->assertTrue($this->runTransferScript(\pmssUserTransferBuildNamespaceProbe(self::CONFIG), ['PROBE_UNSHARE_RC' => '1'])['rc'] !== 0, 'a refused namespace fails the probe');
        // The hold is released, never created, by the clearing command.
        $hold = $this->pmssWriteFile($this->pmssMakeTempDir('pm-tr-hold-').'/home/.mcxPikkumies/pikkumies/local/eternals.hold', 'held');
        $this->assertSame(0, $this->runTransferScript(\pmssUserTransferBuildEternalSourceCommand(self::CONFIG, null), ['HOME' => dirname($hold, 5).'/home'])['rc']);
        $this->assertFalse(file_exists($hold), 'the hold file is removed');
        // The off marker is written only into an existing local directory, and privately.
        $withDir = $this->pmssMakeTempDir('pm-tr-off-');
        $this->pmssEnsureDir($withDir.'/.mcxPikkumies/pikkumies/local');
        $this->assertSame(0, $this->runTransferScript(\pmssUserTransferBuildEternalSourceOffCommand(self::CONFIG), ['HOME' => $withDir])['rc']);
        $this->assertSame(0600, fileperms($withDir.'/.mcxPikkumies/pikkumies/local/eternals.off') & 0777);
        $without = $this->pmssMakeTempDir('pm-tr-off-none-');
        $this->assertSame(0, $this->runTransferScript(\pmssUserTransferBuildEternalSourceOffCommand(self::CONFIG), ['HOME' => $without])['rc']);
        $this->assertFalse(file_exists($without.'/.mcxPikkumies'), 'nothing is created on an account without the directory');
        // A hold stops the account's Hermes install and, where the release flag is shipped, holds the eternals.
        $home = $this->pmssMakeTempDir('pm-tr-hold-run-');
        $record = $home.'/calls';
        $this->pmssWriteExecutableFile($home.'/.mcxPikkumies/pikkumies/bin/pikkumies', "#!/bin/sh\nprintf 'pikkumies %s\\n' \"\$*\" >> ".escapeshellarg($record)."\n");
        $this->pmssWriteExecutableFile($home.'/bin/install-hermes', "#!/bin/sh\nprintf 'hermes %s\\n' \"\$*\" >> ".escapeshellarg($record)."\n");
        $this->pmssWriteFile($home.'/.hermes/pmss-install.status', 'installing');
        $this->assertSame(0, $this->runTransferScript(\pmssUserTransferBuildEternalSourceCommand(self::CONFIG, 1800000000), ['HOME' => $home])['rc']);
        $expected = (is_file('/etc/seedbox/config/pikkumiesEternals.enabled') ? "pikkumies eternal hold --until 1800000000\n" : '')."hermes stop\n";
        $this->assertSame($expected, file_get_contents($record));
    }

    public function testSharedFramingPreservesCallerPolicyAndQuotedBytes(): void
    {
        foreach ([['', "\n", false], ['printf "a b"', '', false],
            ["printf '%s' 'quoted'", " >/dev/null 2>&1\n", false],
            ['docker ps', "\n", true], ["printf 'first\nsecond'", '', true],
        ] as [$command, $suffix, $private]) {
            $this->assertSame(self::HEADER.($private ? "umask 077\n" : '').self::SSH.escapeshellarg($command).$suffix,
                \pmssUserTransferBuildSshProbeScript(self::CONFIG, $command, $suffix, $private));
        }
    }

    public function testDockerPipelineAndPrivateStartBytes(): void
    {
        $id = str_repeat('a', 64);
        $ids = static function (int $count): string {
            $lines = [];
            for ($index = 0; $index < $count; ++$index) $lines[] = str_pad((string) $index, 64, 'b', STR_PAD_LEFT);
            return implode("\n", $lines)."\n";
        };
        $run = function (string $input, array $env = []) use ($id): array {
            $dir = $this->pmssMakeTempDir('pm-dq-');
            $this->pmssEnsureDir($dir.'/run');
            $server = stream_socket_server('unix://'.$dir.'/run/docker.sock', $errno, $error);
            $this->assertTrue($server !== false, 'fixture docker socket: '.$error);
            $this->pmssWriteFile($dir.'/ids.in', $input);
            $script = \pmssUserTransferBuildDockerQuiesce(self::CONFIG, $dir.'/ids.out');
            $result = $this->runTransferScript($script, $env + ['PROBE_RUN' => $dir.'/run', 'PROBE_IDS' => $dir.'/ids.in']);
            fclose($server);
            return $result + ['out' => (string) @file_get_contents($dir.'/ids.out'), 'dir' => $dir];
        };
        // The running containers are stopped and listed for the restart, nothing else is.
        $small = $run($ids(3), ['PROBE_STOP' => '/dev/null']);
        $this->assertSame(0, $small['rc']);
        $this->assertSame(3, count(\pmssUserTransferValidDockerIds($small['out'])));
        // A very large container set is capped at 500 ids and the list file at 64 KiB.
        $stopFile = $this->pmssMakeTempDir('pm-dq-stop-').'/stop.argv';
        $big = $run($ids(600), ['PROBE_STOP' => $stopFile]);
        $this->assertSame(0, $big['rc']);
        $this->assertSame(500, count(array_slice($this->recordedArgv($stopFile), 3)), 'at most 500 containers are stopped');
        $wide = $run(implode("\n", array_fill(0, 400, str_repeat('c', 200)))."\n", ['PROBE_STOP' => '/dev/null']);
        $this->assertTrue(strlen($wide['out']) <= 65536, 'the id list never exceeds 64 KiB');
        // A failing stop must fail the script, not vanish behind the capped copy that follows it.
        $this->assertTrue($run($ids(2), ['PROBE_STOP' => '/dev/null', 'PROBE_STOP_RC' => '1'])['rc'] !== 0, 'a failed docker stop is not masked');
        // Only validated 64-hex ids are ever started, on the account's own daemon.
        $start = $this->runTransferScript(\pmssUserTransferBuildDockerStartScript(self::CONFIG, [$id]));
        $this->assertSame(0, $start['rc']);
        $this->assertSame(['start', $id], $this->recordedArgv($start['root'].'/start.argv'));
        $this->assertSame('unix://'.$start['root'].'/run/docker.sock', file_get_contents($start['root'].'/docker.host'));
        foreach ([[], ['abc'], [$id.'x'], ["$id'; touch /tmp/x; '"], [strtoupper($id)], array_fill(0, 501, $id)] as $invalid) {
            $this->assertThrows(\RuntimeException::class, static function () use ($invalid): void {
                \pmssUserTransferBuildDockerStartScript(self::CONFIG, $invalid);
            });
        }
    }

    public function testRsyncCommandBytesBeforeReceiverWrapping(): void
    {
        // Export the real builder; only the receiver wrapper is replaced with a string recorder.
        eval(\pmssTestingFunctionExport('pmssUserTransferBuildRsyncCommand', 'PMSS\\Tests\\TransferPayloadFixture'));
        $ssh = "ssh -F /dev/null -o Compression=no -o UserKnownHostsFile=/dev/null -o StrictHostKeyChecking=no -l 'fixtur02'";
        foreach ([
            [[], [], " --usermap='2200:0' --groupmap='2300:0'", '', '/home/fixtur01/'],
            [['namespaceRsync' => true], [], " --rsync-path='unshare --map-auto --map-root-user rsync'", '', '/home/fixtur01/'],
            [['bwlimit' => 50], ['-R'], " --usermap='2200:0' --groupmap='2300:0'", " '-R' '--bwlimit=50'", '/home/fixtur01/'],
            [['into' => 'old-copy'], [], " --usermap='2200:0' --groupmap='2300:0'", " '--ignore-existing' '--compare-dest=/home/fixtur01/'", '/home/fixtur01/old-copy/'],
            [['namespaceRsync' => true, 'into' => 'old-copy', 'bwlimit' => 0], ['--ignore-missing-args'],
                " --rsync-path='unshare --map-auto --map-root-user rsync'",
                " '--ignore-missing-args' '--bwlimit=0' '--ignore-existing' '--compare-dest=/home/fixtur01/'", '/home/fixtur01/old-copy/'],
        ] as [$overrides, $options, $mapping, $expectedOptions, $destination]) {
            $cfg = $overrides + self::CONFIG + ['receiver' => ['sourceUid' => 2200, 'sourceGid' => 2300]];
            $expected = self::HEADER.'rsync -aHAX --numeric-ids --stats --one-file-system --sparse'.$mapping
                ." --filter='-x user.rsync.*' --filter='-x! user.*'".$expectedOptions.' -e '.escapeshellarg($ssh)
                ." --exclude='www' --exclude='session' 'fixtur02@transfer.example:/home/fixtur02/' ".escapeshellarg($destination)."\n";
            $this->assertSame($expected, \PMSS\Tests\TransferPayloadFixture\pmssUserTransferBuildRsyncCommand(
                $cfg, ['/home/fixtur02/'], ['www', 'session'], $options));
        }
    }

    public function testIdMapRangeConsumptionBytesAndUnmodifiedInputs(): void
    {
        foreach ([
            [[], [], "0 3000 1\n"],
            [[[110000, 2]], [[200000, 2]], "0 3000 1\n110000 200000 2\n"],
            [[[110000, 4]], [[200000, 2], [300000, 2]], "0 3000 1\n110000 200000 2\n110002 300000 2\n"],
            [[[120000, 2], [110000, 1]], [[300000, 2], [200000, 2]], "0 3000 1\n110000 200000 1\n120000 200001 1\n120001 300000 1\n"],
            [[[110000, 1], [120000, 1]], [[200000, 2]], "0 3000 1\n110000 200000 1\n120000 200001 1\n"],
            [[[110000, 1]], [[200000, 0], [300000, 1]], "0 3000 1\n110000 200000 0\n110000 300000 1\n"],
            [[['0110000', 1]], [['0200000', 2]], "0 3000 1\n0110000 200000 1\n"],
        ] as [$source, $target, $expected]) {
            $before = [$source, $target];
            $this->assertSame($expected, \pmssUserTransferIdMap($source, $target, 3000));
            $this->assertSame($before, [$source, $target]);
        }
    }

    public function testIdMapFailureMessagesAndCodes(): void
    {
        foreach ([
            [[[110000, 1]], [], 'Target subordinate ID allocation is too small'],
            [[[110000, 3]], [[200000, 2]], 'Target subordinate ID allocation is too small'],
            [[], [[200000, 2], [200001, 2]], 'Target subordinate ID allocation overlaps'],
            [[], [[2999, 2]], 'Target subordinate ID allocation overlaps'],
            [[[110000, 1]], [[3000, 1]], 'Target subordinate ID allocation overlaps'],
        ] as [$source, $target, $message]) {
            [, $exception] = \pmssTestingOperationCapture('pmssUserTransferIdMap', [$source, $target, 3000]);
            $this->assertTrue($exception instanceof \RuntimeException, 'Expected an ID-map refusal');
            $this->assertSame($message, $exception->getMessage());
            $this->assertSame(1, $exception->getCode());
        }
    }
}

namespace PMSS\Tests\TransferPayloadFixture;

/** Expose command bytes without executing or duplicating the receiver implementation. */
function pmssUserTransferBuildReceiver(array $cfg, string $rsync): string
{
    return $rsync."\n";
}
