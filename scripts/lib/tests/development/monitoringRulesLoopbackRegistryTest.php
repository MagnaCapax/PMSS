<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/loopbackOwnerGuard.php';

/**
 * Root-registry fixtures live in temporary directories. The registry must belong to root, so the reader runs as root: the
 * suite's own user mapped to root inside a user namespace (a root run needs no namespace). Entries the user created
 * are then root-owned from the reader's point of view.
 */
class MonitoringRulesLoopbackRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        $this->tempDir = $this->pmssMakeTempDir('pmss-loopback-registry-');
    }

    /** The ports the registry holds for the accounts; the lines the reader logged are left in $messages. */
    private function readInto(array $accounts, ?array &$messages): array
    {
        $result = $this->read($accounts);
        $messages = $result['messages'];
        return $result['ports'];
    }

    /** @return array{ports:array, messages:array} The registry read for the accounts, with the log lines it wrote. */
    private function read(array $accounts): array
    {
        $script = 'require '.var_export(dirname(__DIR__, 2).'/network/loopbackOwnerGuard.php', true).'; $messages = []; $ports = networkQbittorrentWebUiPortsRead('
            .var_export($accounts, true).', '.var_export($this->tempDir, true).', static function ($line) use (&$messages) { $messages[] = $line; });'
            .' echo json_encode(["ports" => $ports, "messages" => $messages]);';
        $argv = [PHP_BINARY, '-r', $script];
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            if ($this->pmssExecShellCommand($this->pmssBuildArgvCommand(['unshare', '--user', '--map-root-user', 'true']))['rc'] !== 0) {
                throw new SkipTest('needs root or unprivileged user namespaces (unshare --user --map-root-user)');
            }
            $argv = array_merge(['unshare', '--user', '--map-root-user'], $argv);
        }
        $run = $this->pmssExecShellCommand($this->pmssBuildArgvCommand($argv));
        $this->assertSame(0, $run['rc'], $run['output']);
        return $this->pmssDecodeJsonArray($run['output']);
    }

    public function testRegistryReadsNativeAndSeparateDockerReservations(): void
    {
        $this->pmssWriteFiles($this->tempDir, ['qbittorrent-fixtur01' => "22001\n", 'media-stack-qbittorrent-fixtur01' => "32001\n"]);
        $messages = [];
        $ports = $this->readInto(['fixtur01' => 1001], $messages);
        $this->assertSame(['fixtur01' => [22001, 32001]], $ports);
        // No host marker is created: registered ports must still produce owner rules.
        $rules = \networkMonitoringRulesRender(['fixtur01' => 1001], [], $ports);
        $this->assertStringContainsAllStrings(['--dport 22001 ', '--dport 32001 ',
            '--uid-owner 1001 -m owner ! --uid-owner 0 -j REJECT'], $rules);
        $this->assertSame([], $messages);
    }

    public function testAbsentRegistryEntrySkipsOnlyThatAccountSilently(): void
    {
        // Accounts without qBittorrent have no reservation; the five-minute rebuild must not log for them.
        $this->pmssWriteFile($this->tempDir.'/qbittorrent-fixtur02', '22002');
        $messages = [];
        $this->assertSame(['fixtur02' => [22002]], $this->readInto(['fixtur01' => 1001, 'fixtur02' => 1002], $messages));
        $this->assertSame([], $messages);
    }

    public function testInvalidRegistryPortsAreSkippedWithoutStoppingOtherAccounts(): void
    {
        foreach (['', '1023', '65536', '-22001', '22001junk', "22001\0", '1e4', str_repeat('9', 40)] as $raw) {
            $this->pmssWriteFiles($this->tempDir, ['qbittorrent-fixtur01' => $raw, 'qbittorrent-fixtur02' => '65535']);
            $messages = [];
            $this->assertSame(['fixtur02' => [65535]], $this->readInto(['fixtur01' => 1001, 'fixtur02' => 1002], $messages));
            $this->assertSame(1, count($messages));
        }
        $this->pmssWriteFile($this->tempDir.'/qbittorrent-fixtur01', '1024');
        $messages = [];
        $this->assertSame(['fixtur01' => [1024]], $this->readInto(['fixtur01' => '1001'], $messages));
    }

    public function testHomeDisplayPortIsIgnoredWithAndWithoutReservation(): void
    {
        $homeRoot = $this->pmssMakeTempDir('pmss-loopback-home-');
        $this->pmssTrackHomeRoot($homeRoot);
        $this->pmssWriteFiles($homeRoot, ['fixtur01/.qbittorrentPort' => '28001', 'fixtur02/.qbittorrentPort' => '28002']);
        $this->pmssWriteFile($this->tempDir.'/qbittorrent-fixtur01', '22001');
        $messages = [];
        $this->assertSame(['fixtur01' => [22001]], $this->readInto(['fixtur01' => 1001, 'fixtur02' => 1002], $messages));
        $this->assertSame([], $messages);
    }

    public function testLinkedAndNonRegularRegistryEntriesAreRefused(): void
    {
        $target = $this->pmssMakeTempFile('pmss-loopback-port-');
        $this->pmssWriteFile($target, '22001');
        $this->pmssCreateSymlinkOrSkip($target, $this->tempDir.'/qbittorrent-fixtur01');
        $this->pmssEnsureDir($this->tempDir.'/qbittorrent-fixtur02');
        $messages = [];
        $this->assertSame([], $this->readInto(['fixtur01' => 1001, 'fixtur02' => 1002], $messages));
        $this->assertSame(2, count($messages));
    }

    public function testWritableOrForeignOwnedRegistryFilesAreRefused(): void
    {
        $this->pmssWriteFiles($this->tempDir, ['qbittorrent-fixtur01' => '22001', 'qbittorrent-fixtur02' => '22002']);
        $this->assertTrue(chmod($this->tempDir.'/qbittorrent-fixtur01', 0666));
        // A second owner needs a second uid, which only a root run has; the writable file is refused in any run.
        $foreignOwner = posix_geteuid() === 0;
        if ($foreignOwner) {
            $this->assertTrue(chown($this->tempDir.'/qbittorrent-fixtur02', 65534));
        }
        $messages = [];
        $ports = $this->readInto(['fixtur01' => 1001, 'fixtur02' => 1002], $messages);
        // The writable entry never counts; the foreign-owned one is refused too when this run could create it.
        $this->assertSame($foreignOwner ? [] : ['fixtur02' => [22002]], $ports);
        $this->assertSame($foreignOwner ? 2 : 1, count($messages));
    }

    public function testUnsafeRegistryDirectoryAndInvalidUidAreRefused(): void
    {
        $this->pmssWriteFile($this->tempDir.'/qbittorrent-fixtur01', '22001');
        $messages = [];
        $this->assertSame([], $this->readInto(['fixtur01' => '1001;id'], $messages));
        $this->assertSame(1, count($messages));
        $this->assertStringContainsString('invalid uid', $messages[0]);
        $this->assertTrue(chmod($this->tempDir, 0777));
        $messages = [];
        $this->assertSame([], $this->readInto(['fixtur01' => 1001], $messages));
        $this->assertSame(1, count($messages));
        $this->assertStringContainsString('registry directory', $messages[0]);
    }

    public function testInvalidDockerReservationKeepsNativeGuard(): void
    {
        $this->pmssWriteFiles($this->tempDir, ['qbittorrent-fixtur01' => '22001', 'media-stack-qbittorrent-fixtur01' => 'invalid']);
        $messages = [];
        $this->assertSame(['fixtur01' => [22001]], $this->readInto(['fixtur01' => 1001], $messages));
        $this->assertSame(1, count($messages));
    }
}
