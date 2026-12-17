<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/services/mountHardening.php';

class TempMountNoexecTest extends TestCase
{
    private function runNoexecHardening(string $fstab, string $mounts, ?string $flag = '1'): array
    {
        return $this->pmssArrayLoggerMessages(function (callable $logger) use ($fstab, $mounts, $flag): void {
            $this->pmssTrackEnvOverrides(['PMSS_HARDEN_TMP_NOEXEC' => $flag, 'PMSS_DRY_RUN' => '1']);
            \pmssConfigureTempMountNoexec($logger, $fstab, $mounts);
        });
    }

    public function testSkipsWhenFlagDisabled(): void
    {
        foreach ([
            [null, 'disabled', 'pmss-noexec-skip-'],
            ['FALSE', 'disabled via PMSS_HARDEN_TMP_NOEXEC', 'pmss-noexec-false-'],
        ] as [$flag, $needle, $prefix]) {
            $original = "tmpfs /tmp tmpfs defaults,nosuid,nodev 0 0\n";
            $original .= "tmpfs /dev/shm tmpfs defaults,nosuid,nodev 0 0\n";
            ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
                $prefix,
                $original,
                "tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n"
            );

            $messages = $this->runNoexecHardening($fstab, $mounts, $flag);
            $this->assertEquals($original, (string) file_get_contents($fstab));
            $this->pmssAssertMessagesContain($messages, $needle, 'expected disabled log');
        }
    }

    public function testAddsNoexecOptionsToFstab(): void
    {
        $original = "tmpfs /tmp tmpfs defaults,nosuid,nodev 0 0\n";
        $original .= "tmpfs /dev/shm tmpfs defaults,nosuid,nodev 0 0\n";
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-add-',
            $original,
            "tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n".
            "tmpfs /dev/shm tmpfs rw,nosuid,nodev 0 0\n"
        );

        $messages = $this->runNoexecHardening($fstab, $mounts);

        $updated = (string)file_get_contents($fstab);
        $this->assertStringContainsAllStrings(['/tmp', '/dev/shm', 'noexec'], $updated);
        $this->pmssAssertMessagesContain($messages, 'Updated /tmp mount options', 'expected /tmp update log');
    }

    public function testRemovesConflictingOptions(): void
    {
        $original = "tmpfs /tmp tmpfs defaults,exec,suid,dev 0 0\n";
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-conflict-',
            $original,
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\n"
        );

        $this->runNoexecHardening($fstab, $mounts);

        $this->pmssAssertFstabOptions($fstab, '/tmp', ['noexec', 'nosuid', 'nodev'], ['exec', 'suid', 'dev']);
    }

    public function testAlreadyHardenedSkips(): void
    {
        $original = "tmpfs /tmp tmpfs defaults,noexec,nosuid,nodev 0 0\n";
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-skip-hardened-',
            $original,
            "tmpfs /tmp tmpfs rw,noexec,nosuid,nodev 0 0\n"
        );

        $messages = $this->runNoexecHardening($fstab, $mounts);

        $this->assertEquals($original, (string)file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'already hardened', 'expected already hardened log');
    }

    public function testMountMissingLeavesFstabUntouched(): void
    {
        $original = "UUID=abc /home ext4 defaults 0 0\n";
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-missing-',
            $original,
            "tmpfs /dev/shm tmpfs rw,nosuid,nodev 0 0\n"
        );

        $messages = $this->runNoexecHardening($fstab, $mounts);

        $this->assertEquals($original, (string)file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'not found', 'expected not found log');
    }

    /** File modes only bind accounts other than uid 0: as root these fixtures are neither unreadable nor unwritable. */
    private function pmssRequireModesToBind(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new SkipTest('file modes do not restrict uid 0; run as an unprivileged user');
        }
    }
    public function testUnreadableFstabWarns(): void
    {
        $this->pmssRequireModesToBind();
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-unreadable-',
            "tmpfs /tmp tmpfs defaults 0 0\n",
            "tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n"
        );
        chmod($fstab, 0000);
        try {
            $messages = $this->runNoexecHardening($fstab, $mounts);

            $this->pmssAssertMessagesContain($messages, 'not readable', 'expected not readable log');
        } finally {
            chmod($fstab, 0600);
        }
    }

    public function testUnsafeFstabPathWarnsAndSkips(): void
    {
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-unsafe-fstab-',
            "tmpfs /tmp tmpfs defaults 0 0\n",
            "tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n"
        );

        $messages = $this->runNoexecHardening($fstab."\0bad", $mounts);

        $this->assertEquals("tmpfs /tmp tmpfs defaults 0 0\n", (string) file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'Unsafe fstab path', 'expected unsafe fstab path log');
    }

    public function testUnsafeMountsPathWarnsWithoutFilesystemWarning(): void
    {
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-unsafe-mounts-',
            "tmpfs /tmp tmpfs defaults,nosuid,nodev 0 0\n",
            "tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n"
        );

        $messages = $this->runNoexecHardening($fstab, $mounts."\0bad");

        $this->assertStringContainsString('noexec', (string) file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'not readable', 'expected mounts path warning');
    }

    public function testUnreadableFstabStillProfilesLiveRemounts(): void
    {
        $this->pmssRequireModesToBind();
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-unreadable-remount-',
            "tmpfs /tmp tmpfs defaults 0 0\n",
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\n"
        );
        chmod($fstab, 0000);
        try {
            $this->pmssResetRuntimeProfile();
            $messages = $this->runNoexecHardening($fstab, $mounts);

            $this->assertEquals(["mount '-o' 'remount,noexec,nosuid,nodev' '/tmp'"], $this->pmssProfileCommands());
            $this->pmssAssertMessagesContain($messages, 'not readable', 'expected not readable log');
        } finally {
            chmod($fstab, 0600);
        }
    }

    public function testSymlinkedFstabWarnsAndSkips(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-noexec-symlinked-', 0700);
        $fstabTarget = $dir.'/fstab-target';
        $fstab = $dir.'/fstab';
        $mounts = $dir.'/mounts';

        $this->pmssWriteFile($fstabTarget, "tmpfs /tmp tmpfs defaults 0 0\n");
        $this->pmssCreateSymlinkOrSkip($fstabTarget, $fstab);
        $this->pmssWriteFile($mounts, "tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n");

        $messages = $this->runNoexecHardening($fstab, $mounts);

        $this->assertEquals("tmpfs /tmp tmpfs defaults 0 0\n", (string) file_get_contents($fstabTarget));
        $this->pmssAssertMessagesContain($messages, 'not a regular file', 'expected regular-file guard log');
    }

    public function testWriteFailureSkipsRemountsWhenFstabUpdateCannotPersist(): void
    {
        $this->pmssRequireModesToBind();
        ['dir' => $dir, 'fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-write-fail-',
            "tmpfs /tmp tmpfs defaults 0 0\nshm /dev/shm tmpfs defaults 0 0\n",
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\nshm /dev/shm tmpfs rw,exec,suid,dev 0 0\n"
        );
        chmod($dir, 0500);
        try {
            $this->pmssResetRuntimeProfile();
            $messages = $this->runNoexecHardening($fstab, $mounts);

            $this->assertEquals([], $this->pmssProfileCommands());
            $this->pmssAssertMessagesContain($messages, 'Failed writing updated '.$fstab, 'expected write failure log');
            $this->pmssAssertMessagesContain($messages, 'Skipping live mount hardening because '.$fstab.' could not be updated', 'expected remount skip log');
        } finally {
            chmod($dir, 0700);
        }
    }

    public function testDryRunProfilesRemountCommandsInStableOrder(): void
    {
        ['fstab' => $fstab, 'mounts' => $mounts] = $this->pmssMountFixtureCreate(
            'pmss-noexec-profile-',
            "tmpfs /tmp tmpfs defaults 0 0\nshm /dev/shm tmpfs defaults 0 0\n",
            "tmpfs /tmp tmpfs rw,exec,suid,dev 0 0\nshm /dev/shm tmpfs rw,exec,suid,dev 0 0\n"
        );

        $this->pmssResetRuntimeProfile();
        $this->runNoexecHardening($fstab, $mounts);

        $this->assertEquals([
            "mount '-o' 'remount,noexec,nosuid,nodev' '/tmp'",
            "mount '-o' 'remount,noexec,nosuid,nodev' '/dev/shm'",
        ], $this->pmssProfileCommands());
    }

}
