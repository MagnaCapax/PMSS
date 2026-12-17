<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/services/mountHardening.php';

class TempTmpfsMountTest extends TestCase
{
    private function runTmpfsHardening(string $fstab, string $mounts, ?string $flag = '1', ?string $size = null): array
    {
        return $this->pmssArrayLoggerMessages(function (callable $logger) use ($fstab, $mounts, $flag, $size): void {
            $this->pmssTrackEnvOverrides(['PMSS_HARDEN_TMP_TMPFS' => $flag, 'PMSS_DRY_RUN' => '1']);
            if ($size !== null) $this->pmssTrackEnvOverrides(['PMSS_TMPFS_TMP_SIZE' => $size]);
            \pmssConfigureTempTmpfsMount($logger, $fstab, $mounts);
        });
    }

    public function testSkipsWhenFlagDisabled(): void
    {
        foreach ([
            [null, 'disabled', 'pmss-tmpfs-skip-'],
            ['FALSE', 'disabled via PMSS_HARDEN_TMP_TMPFS', 'pmss-tmpfs-false-'],
        ] as [$flag, $needle, $prefix]) {
            $original = "UUID=abc / ext4 defaults 0 0\n";
            ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate($prefix, $original);

            $messages = $this->runTmpfsHardening($fstab, $mounts, $flag);
            $this->assertEquals($original, (string) file_get_contents($fstab));
            $this->pmssAssertMessagesContain($messages, $needle, 'expected disabled log');
        }
    }

    public function testAddsTmpfsEntryWhenMissing(): void
    {
        foreach ([[null, '2G'], ['512M', '512M']] as [$override, $expectedSize]) {
            $original = "UUID=abc / ext4 defaults 0 0\n";
            ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate('pmss-tmpfs-add-', $original);

            $messages = $this->runTmpfsHardening($fstab, $mounts, '1', $override);

            $this->assertStringContainsString('tmpfs /tmp tmpfs defaults,noexec,nosuid,nodev,size='.$expectedSize.' 0 0', (string)file_get_contents($fstab));
            $this->pmssAssertMessagesContain($messages, $override === null ? 'Added /tmp tmpfs entry' : 'size='.$expectedSize);
        }
    }

    public function testSkipsWhenNonTmpfsEntryExists(): void
    {
        $original = "UUID=abc /tmp ext4 defaults 0 0\n";
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate('pmss-tmpfs-nontmp-', $original);

        $messages = $this->runTmpfsHardening($fstab, $mounts);

        $this->assertEquals($original, (string)file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'non-tmpfs', 'expected non-tmpfs log');
    }

    public function testUpdatesTmpfsEntryOptions(): void
    {
        $original = "tmpfs /tmp tmpfs defaults,exec,suid,dev,size=1G 0 0\n";
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-update-',
            $original,
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\n"
        );

        $messages = $this->runTmpfsHardening($fstab, $mounts);

        $this->pmssAssertFstabOptions($fstab, '/tmp', ['noexec', 'nosuid', 'nodev', 'size=2G'], ['exec', 'suid', 'dev']);
        $this->pmssAssertMessagesContain($messages, 'Updated /tmp tmpfs options', 'expected update log');
    }

    /** File modes only bind accounts other than uid 0: as root these fixtures are neither unreadable nor unwritable. */
    private function pmssRequireModesToBind(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new SkipTest('file modes do not restrict uid 0; run as an unprivileged user');
        }
    }
    public function testUnreadableMountsWarns(): void
    {
        $this->pmssRequireModesToBind();
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-mounts-unreadable-',
            "tmpfs /tmp tmpfs defaults 0 0\n",
            "tmpfs /tmp tmpfs rw 0 0\n"
        );
        chmod($mounts, 0000);
        try {
            $messages = $this->runTmpfsHardening($fstab, $mounts);

            $this->pmssAssertMessagesContain($messages, 'not readable', 'expected not readable log');
        } finally {
            chmod($mounts, 0600);
        }
    }

    public function testUnavailableMountStateSkipsLiveMount(): void
    {
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-mounts-missing-',
            "UUID=abc / ext4 defaults 0 0\n"
        );

        $this->pmssResetRuntimeProfile();
        $messages = $this->runTmpfsHardening($fstab, $mounts.'-missing');

        $this->assertStringContainsString('tmpfs /tmp tmpfs', (string) file_get_contents($fstab));
        $this->assertEquals([], $this->pmssProfileCommands());
        $this->pmssAssertMessagesContain($messages, 'Skipping live /tmp mount because mount state is unavailable');
    }

    public function testFailedMountReadSkipsLiveMount(): void
    {
        ['dir' => $dir, 'fstab' => $fstab] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-mounts-directory-',
            "tmpfs /tmp tmpfs defaults,noexec,nosuid,nodev,size=2G 0 0\n"
        );

        $this->pmssResetRuntimeProfile();
        $messages = $this->runTmpfsHardening($fstab, $dir);

        $this->assertEquals([], $this->pmssProfileCommands());
        $this->pmssAssertMessagesContain($messages, 'Skipping live /tmp mount because mount state is unavailable');
    }

    public function testUnsafeInputPathsWarnAndSkipUnsafeReads(): void
    {
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-unsafe-fstab-',
            "UUID=abc / ext4 defaults 0 0\n",
            "tmpfs /tmp tmpfs rw 0 0\n"
        );

        $fstabMessages = $this->runTmpfsHardening($fstab."\0bad", $mounts);

        $this->assertEquals("UUID=abc / ext4 defaults 0 0\n", (string) file_get_contents($fstab));
        $this->pmssAssertMessagesContain($fstabMessages, 'Unsafe fstab path', 'expected unsafe fstab warning');

        ['fstab' => $mountsFstab, 'mounts' => $mountsPath] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-unsafe-mounts-',
            "tmpfs /tmp tmpfs defaults,noexec,nosuid,nodev,size=2G 0 0\n",
            "tmpfs /tmp tmpfs rw 0 0\n"
        );

        $mountsMessages = $this->runTmpfsHardening($mountsFstab, $mountsPath."\0bad");

        $this->assertEquals("tmpfs /tmp tmpfs defaults,noexec,nosuid,nodev,size=2G 0 0\n", (string) file_get_contents($mountsFstab));
        $this->pmssAssertMessagesContain($mountsMessages, 'not readable', 'expected mounts path warning');
    }

    public function testWriteFailureSkipsTmpfsRemountWhenFstabUpdateCannotPersist(): void
    {
        $this->pmssRequireModesToBind();
        ['dir' => $dir, 'fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-write-fail-',
            "tmpfs /tmp tmpfs defaults,exec,suid,dev,size=1G 0 0\n",
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\n"
        );
        chmod($dir, 0500);
        try {
            $this->pmssResetRuntimeProfile();
            $messages = $this->runTmpfsHardening($fstab, $mounts);

            $this->assertEquals([], $this->pmssProfileCommands());
            $this->pmssAssertMessagesContain($messages, 'Failed writing updated '.$fstab, 'expected write failure log');
            $this->pmssAssertMessagesContain($messages, 'Skipping live mount hardening because '.$fstab.' could not be updated', 'expected remount skip log');
        } finally {
            chmod($dir, 0700);
        }
    }

    public function testDryRunProfilesTmpfsRemountCommand(): void
    {
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-tmpfs-profile-',
            "tmpfs /tmp tmpfs defaults,exec,suid,dev,size=1G 0 0\n",
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\n"
        );

        $this->pmssResetRuntimeProfile();
        $this->runTmpfsHardening($fstab, $mounts);

        $this->assertEquals([
            "mount '-o' 'remount,noexec,nosuid,nodev,size=2G' '/tmp'",
        ], $this->pmssProfileCommands());
    }

}
