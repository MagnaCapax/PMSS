<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once dirname(__DIR__, 2).'/runtime.php';

class UserConfigFilesystemTest extends TestCase
{
    use MiniMachineCaseTrait;

    public function testReadSerializedArrayFileReturnsArrayForValidPayload(): void
    {
        $path = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/resources.serialized';
        $this->pmssWriteSerializedFixture($path, ['ramBlock' => 256, 'uploadSlots' => 4]);

        $this->assertEquals(['ramBlock' => 256, 'uploadSlots' => 4], \pmssReadSerializedArrayFile($path));
    }

    public function testReadSerializedArrayFileReturnsNullForMissingPath(): void
    {
        $this->assertSame(null, \pmssReadSerializedArrayFile('/nonexistent/pmss-user-config-fs'));
    }

    public function testReadSerializedArrayFileReturnsNullForMalformedPayload(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/bad.serialized', 'not-a-serialized-array');

        $this->assertSame(null, \pmssReadSerializedArrayFile($path));
    }

    public function testReadSerializedArrayFileReturnsNullForSerializedObject(): void
    {
        $path = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/object.serialized';
        $this->pmssWriteSerializedFixture($path, (object) ['ramBlock' => 256]);

        $this->assertSame(null, \pmssReadSerializedArrayFile($path));
    }

    public function testReadSerializedArrayFileRejectsSymlinkPayloads(): void
    {
        $root = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700);
        [, $link] = $this->pmssCreateSymlinkedFileOrSkip($root.'/target.serialized', $root.'/link.serialized', serialize(['ramBlock' => 128]), 0700);

        $this->assertSame(null, \pmssReadSerializedArrayFile($link));
    }

    public function testReadRtorrentResourcesReturnsEmptyArrayWhenMissing(): void
    {
        $this->assertSame([], \pmssReadOptionalSerializedArrayFile('/nonexistent/pmss-rtorrent-resources', 'rTorrent resource configuration'));
    }

    public function testReadRtorrentResourcesThrowsForInvalidPayload(): void
    {
        $path = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/invalid-resources';
        $this->pmssWriteSerializedFixture($path, 'nope');

        $this->assertThrowsRuntime(static function () use ($path): void {
            \pmssReadOptionalSerializedArrayFile($path, 'rTorrent resource configuration');
        }, 'Invalid rTorrent resource configuration:');
    }

    public function testReadRequiredFileReturnsContents(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/defaults.conf', "enabled = yes\n");

        $this->assertSame("enabled = yes\n", \pmssReadRequiredRegularFile($path, 'demo defaults'));
    }

    public function testReadRequiredFileThrowsWhenPathMissing(): void
    {
        $this->assertThrowsRuntime(static function (): void {
            \pmssReadRequiredRegularFile('/nonexistent/pmss-required-file', 'demo defaults');
        }, 'Missing demo defaults:');
    }

    public function testReadRequiredFileThrowsForSymlink(): void
    {
        $root = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700);
        [, $link] = $this->pmssCreateSymlinkedFileOrSkip($root.'/target.conf', $root.'/link.conf', "enabled = no\n", 0700);

        $this->assertThrowsRuntime(static function () use ($link): void {
            \pmssReadRequiredRegularFile($link, 'demo defaults');
        }, 'Missing demo defaults:');
    }

    public function testReadRegularFileContentsPreservesWhitespace(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/content.txt', "  enabled = yes\n");

        $this->assertSame("  enabled = yes\n", \pmssReadRegularFileContents($path));
    }

    public function testFilesystemReadersRejectNulBytePathsFailSoft(): void
    {
        $root = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700);
        $config = $this->pmssWriteFile($root.'/content.txt', "enabled = yes\n");
        $serialized = $this->pmssWriteFile($root.'/resources.serialized', serialize(['ramBlock' => 256]));
        $passwd = $this->pmssWriteFile($root.'/passwd', "fixtur01:x:1001:1001::/home/fixtur01:/bin/bash\n");

        $this->assertTrue(\pmssFilesystemPathHasNulByte($config."\0suffix"));
        $this->assertSame(null, \pmssReadRegularFileContents($config."\0suffix"));
        $this->assertSame([], \pmssReadOptionalSerializedArrayFile($serialized."\0suffix", 'demo resources'));
        $this->assertSame(null, \pmssColonRecordFieldsLookup($passwd."\0suffix", 'fixtur01', 7, false));
        $this->assertSame('fallback-host', \pmssHostnameRead('fallback-host', $config."\0suffix"));
    }

    public function testFilesystemDirectoryHelpersRejectNulBytePathsFailSoft(): void
    {
        $logs = [];
        $root = $this->pmssMakeTempDir('pmss-user-config-fs-', 0700);

        $this->assertFalse(\pmssDirEnsureExists($root."\0suffix", 0755));
        $this->assertSame(null, \pmssPrivateTempDirRealpath($root."\0suffix", 'pmss-user-config-fs-', $this->pmssMakeArrayLogger($logs)));
        $this->pmssAssertMessagesContain($logs, 'Refusing temporary directory cleanup for unsafe path');
    }

    /** Octal permission bits of a path, e.g. '700'. */
    private function pmssModeOctal(string $path): string
    {
        clearstatcache(true, $path);
        return substr(sprintf('%o', fileperms($path)), -3);
    }

    public function testDirEnsureExistsCreatesMissingDirectoryAndParentsAtRequestedMode(): void
    {
        $root = $this->pmssMakeTempDir('pmss-dir-ensure-', 0700);
        $oldUmask = umask(0022);
        try {
            $this->assertTrue(\pmssDirEnsureExists($root.'/parent/child', 0700));
        } finally {
            umask($oldUmask);
        }

        $this->assertSame('700', $this->pmssModeOctal($root.'/parent/child'));
        $this->assertSame('700', $this->pmssModeOctal($root.'/parent'));
    }

    public function testDirEnsureExistsNeverWidensAnExistingDirectory(): void
    {
        // The hourly sweep owns the runtime trees at 0700; a 0755 request must not reopen one.
        $root = $this->pmssMakeTempDir('pmss-dir-ensure-', 0700);
        $existing = $root.'/runtime';
        $this->assertTrue(mkdir($existing, 0700));
        chmod($existing, 0700);

        $this->assertTrue(\pmssDirEnsureExists($existing, 0755));
        $this->assertSame('700', $this->pmssModeOctal($existing));
    }

    public function testDirEnsureExistsNeverTightensAnExistingDirectory(): void
    {
        $root = $this->pmssMakeTempDir('pmss-dir-ensure-', 0700);
        $existing = $root.'/shared';
        $this->assertTrue(mkdir($existing, 0755));
        chmod($existing, 0755);

        $this->assertTrue(\pmssDirEnsureExists($existing, 0700));
        $this->assertSame('755', $this->pmssModeOctal($existing));
    }

    public function testDirEnsureExistsRequestedModeIsFilteredByUmask(): void
    {
        $root = $this->pmssMakeTempDir('pmss-dir-ensure-', 0700);
        $oldUmask = umask(0077);
        try {
            $this->assertTrue(\pmssDirEnsureExists($root.'/narrowed', 0750));
        } finally {
            umask($oldUmask);
        }

        $this->assertSame('700', $this->pmssModeOctal($root.'/narrowed'));
    }

    /** The mode of a path as a fresh mini machine has it after the command ran (the command's own output and errors are dropped). */
    private function modeAfter(array $argv, string $path): string
    {
        $m = $this->miniMachine(false);
        $m->mkdir('/var/lib/pmss');
        $quoted = implode(' ', array_map('escapeshellarg', $argv));
        // The lock helper creates /run/pmss itself (0755, ADR 0049) before a cron reaches its own directory call: the locks go elsewhere here,
        // so what is read is the mode the command's own call creates.
        $run = $m->run(['sh', '-c', 'PMSS_RUNTIME_LOCK_DIR=/run/locks-fixture '.$quoted.' >/dev/null 2>&1; stat -c %a '.escapeshellarg($path).' 2>&1']);
        return $run['output'];
    }

    public function testRuntimeCreationLiteralsAgreeWithTheSweepOwnerOfTheirPath(): void
    {
        // The hourly sweep sets every path of its list to one mode. A command that creates such a path with another mode makes the path
        // change mode each hour, so each creator, run on a fresh machine, must leave its path in the mode the sweep leaves it in.
        $paths = ['/var/run/pmss/trafficLimits', '/var/log/pmss', '/var/run/pmss'];
        $sweep = [];
        foreach ($paths as $path) {
            $sweep[$path] = $this->modeAfter(['php', '/scripts/cron/checkDirectories.php'], $path);
        }
        $this->assertSame(['/var/run/pmss/trafficLimits' => '700', '/var/log/pmss' => '700', '/var/run/pmss' => '700'], $sweep, 'the sweep did not run to its end');
        foreach ([
            'traffic limits cron' => [['php', '/scripts/cron/trafficLimits.php'], '/var/run/pmss/trafficLimits'],
            'system stats cron' => [['php', '/scripts/cron/systemStatsLog.php'], '/var/log/pmss'],
            'rtorrent check cron' => [['php', '/scripts/cron/checkRtorrent.php'], '/var/run/pmss'],
            'shaping policy publisher' => [['php', '-r', 'require "/scripts/lib/network/fireqosApply.php"; networkApplyFireqos("policy");'], '/var/log/pmss'],
        ] as $label => [$argv, $path]) {
            $mode = $this->modeAfter($argv, $path);
            $this->assertSame($sweep[$path], $mode, $label.' creates '.$path.' as '.$mode.', the sweep as '.$sweep[$path]);
        }
        // WireGuard's directory holds the private key and is on no sweep list: it must be created closed.
        $this->assertSame('700', $this->modeAfter(['php', '-r', 'require "/scripts/lib/wireguard.php"; pmssWireguardConfigure();'], '/etc/wireguard'), 'the WireGuard directory is not private');
    }
    public function testRequiredFileRejectsNulBytePathBeforeFilesystemCall(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-user-config-fs-', 0700).'/defaults.conf', "enabled = yes\n");

        $this->assertThrowsRuntime(static function () use ($path): void {
            \pmssReadRequiredRegularFile($path."\0suffix", 'demo defaults');
        }, 'Missing demo defaults:');
    }

}
