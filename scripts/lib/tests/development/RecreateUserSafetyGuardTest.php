<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../user/recreateRestore.php';
require_once __DIR__.'/RecreateUserFixture.php';

class RecreateUserSafetyGuardTest extends TestCase
{
    use RecreateUserFixture;

    protected function pmssTempDirFixtureArguments(): array
    {
        return ['tempDir', 'recreate-restore', 0700, getenv('PMSS_TEST_TEMP_ROOT') ?: sys_get_temp_dir()];
    }

    private function fixture(string $name): array
    {
        $base = $this->tempDir.'/'.$name;
        $this->pmssEnsureDir($base.'/home');
        $this->pmssEnsureDir($base.'/backup');
        $this->assertTrue(chmod($base.'/home', 0700));
        $this->assertTrue(chmod($base.'/backup', 0700));
        return [$base.'/home', $base.'/backup', $base];
    }

    private function restore(string $home, string $backup, bool $hadHome = true, ?int $identityUid = null): array
    {
        $uid = posix_geteuid();
        return \pmssRecreateRestoreHome($home, $backup, $hadHome, $uid, posix_getegid(), $identityUid ?? $uid, $uid);
    }

    public function testWritablePreflightLeavesNoProbeFiles(): void
    {
        $directories = [$this->tempDir.'/write-home', $this->tempDir.'/write-runtime', $this->tempDir.'/write-etc'];
        foreach ($directories as $directory) {
            $this->pmssEnsureDir($directory);
        }
        $beforeUmask = umask();

        \pmssRecreateRequireWritableDirectories($directories);

        $this->assertSame($beforeUmask, umask());
        foreach ($directories as $directory) {
            $this->assertSame(['.', '..'], scandir($directory));
        }
    }

    public function testWritablePreflightRefusesUnwritableDirectoryWithoutResidue(): void
    {
        // /proc refuses new files for every uid, root included, so the refusal does not depend on who runs the test.
        $directories = [$this->tempDir.'/refuse-home', '/proc', $this->tempDir.'/refuse-etc'];
        $this->pmssEnsureDir($directories[0]);
        $this->pmssEnsureDir($directories[2]);
        $this->assertThrowsRuntime(function () use ($directories): void {
            \pmssRecreateRequireWritableDirectories($directories);
        }, '/proc');
        foreach ([$directories[0], $directories[2]] as $directory) {
            $this->assertSame(['.', '..'], scandir($directory));
        }
    }

    public function testWritablePreflightPrecedesBackupAndProcessChanges(): void
    {
        $blocked = $this->observeRecreate(['unwritable' => true, 'backup' => true]);
        $this->assertSame(1, $blocked['exit']);
        $this->assertSame(['writable'], $this->recreateSteps($blocked), 'nothing is moved, killed or run before the preflight passes');
        $this->assertSame(['/home', '/etc'], [$blocked['events'][0][1][0], $blocked['events'][0][1][2]]);
        $this->assertTrue(strpos($blocked['stderr'][0], 'not writable') !== false, $blocked['stderr'][0]);

        $steps = $this->recreateSteps($this->observeRecreate(['backup' => true]));
        $this->assertSame(0, $this->recreateStepIndex($steps, 'writable'));
        foreach (['run pkill', 'move /home/fixtur01 '] as $change) {
            $this->assertTrue($this->recreateStepIndex($steps, $change) > 0, $change.' must come after the preflight');
        }
    }

    public function testTopLevelRecreateMoveKeepsEveryByteAndOriginalInode(): void
    {
        $base = $this->tempDir.'/top-real';
        $this->pmssWriteFile($base.'/home/data/movie', "movie\0bytes");
        $this->pmssWriteFile($base.'/home/session/lock', 'session');
        $before = lstat($base.'/home');
        \pmssRecreateMoveTopDirectory($base.'/home', $base.'/backup');
        $this->assertFalse(file_exists($base.'/home'));
        $this->assertSame("movie\0bytes", file_get_contents($base.'/backup/data/movie'));
        $this->assertSame('session', file_get_contents($base.'/backup/session/lock'));
        $this->assertSame($before['ino'], lstat($base.'/backup')['ino']);
    }

    public function testTopLevelRecreateMoveRefusesLinkedPathsAndPreservesBothTrees(): void
    {
        $base = $this->tempDir.'/top-linked';
        $this->pmssWriteFile($base.'/outside/payload', 'outside');
        $this->pmssWriteFile($base.'/home/data/payload', 'tenant');
        symlink($base.'/outside', $base.'/backup');
        $this->assertThrowsRuntime(static function () use ($base): void {
            \pmssRecreateMoveTopDirectory($base.'/home', $base.'/backup');
        });
        $this->assertSame('tenant', file_get_contents($base.'/home/data/payload'));
        $this->assertSame('outside', file_get_contents($base.'/outside/payload'));
        unlink($base.'/backup');
        rename($base.'/home', $base.'/saved-home');
        symlink($base.'/outside', $base.'/home');
        $this->assertThrowsRuntime(static function () use ($base): void {
            \pmssRecreateMoveTopDirectory($base.'/home', $base.'/backup');
        });
        $this->assertSame('tenant', file_get_contents($base.'/saved-home/data/payload'));
        $this->assertSame('outside', file_get_contents($base.'/outside/payload'));
    }

    public function testRecreateSupersededPurgeRemovesRealTreeAndRefusesLinkedRoot(): void
    {
        $base = $this->tempDir.'/superseded';
        $this->pmssWriteFile($base.'/archive/nested/payload', 'customer');
        $this->assertTrue(\pmssRecreatePurgeSupersededDirectory($base.'/archive'));
        $this->assertFalse(file_exists($base.'/archive'));
        $this->pmssWriteFile($base.'/outside/payload', 'outside');
        $this->pmssWriteFile($base.'/saved/payload', 'tenant');
        symlink($base.'/outside', $base.'/archive');
        $this->assertFalse(\pmssRecreatePurgeSupersededDirectory($base.'/archive'));
        $this->assertSame('outside', file_get_contents($base.'/outside/payload'));
        $this->assertSame('tenant', file_get_contents($base.'/saved/payload'));
    }

    public function testRestoreMovesCustomerDirectoriesWithoutDoublingData(): void
    {
        [$home, $backup] = $this->fixture('complete');
        $this->pmssEnsureDir($home.'/data');
        $this->pmssWriteFile($backup.'/data/movie', 'movie');
        $this->pmssWriteFile($backup.'/session/lock', 'session');
        $this->pmssWriteFile($backup.'/.local/share/pmss/public/index', 'public');
        $this->pmssWriteFile($backup.'/.local/share/pmss/rutorrent/share/state', 'share');
        $this->pmssWriteFile($backup.'/.config/pmss/override', 'override');
        $this->pmssWriteFile($backup.'/.rtorrent.rc.custom', 'custom');
        $dataInode = fileinode($backup.'/data');
        $shareInode = fileinode($backup.'/.local/share/pmss');

        $left = $this->restore($home, $backup);

        $this->assertSame($dataInode, fileinode($home.'/data'));
        $this->assertSame($shareInode, fileinode($home.'/.local/share/pmss'));
        foreach (['data', 'session', '.local/share/pmss'] as $relative) {
            $this->assertFalse(file_exists($backup.'/'.$relative));
        }
        $this->assertSame('movie', file_get_contents($home.'/data/movie'));
        $this->assertSame('session', file_get_contents($home.'/session/lock'));
        $this->assertSame('public', file_get_contents($home.'/.local/share/pmss/public/index'));
        $this->assertSame('share', file_get_contents($home.'/.local/share/pmss/rutorrent/share/state'));
        $this->assertSame([$backup.'/.config/pmss', $backup.'/.rtorrent.rc.custom'], $left);
        $this->assertFalse(file_exists($home.'/.config/pmss'));
        $this->assertSame('override', file_get_contents($backup.'/.config/pmss/override'));
    }

    public function testRestoreCopyRefusesSymlinkedFinalDestination(): void
    {
        [$home, $backup, $base] = $this->fixture('copy-final-link');
        $source = $backup.'/.billingServiceId';
        $outside = $base.'/outside';
        $this->pmssWriteFile($source, "123\n");
        $this->pmssWriteFile($outside, 'keep');
        $this->assertTrue(symlink($outside, $home.'/.billingServiceId'));

        $this->assertThrowsRuntime(static function () use ($source, $home): void {
            \pmssRecreateCopyFile($source, $home.'/.billingServiceId');
        }, 'Unsafe restore file');
        $this->assertSame('keep', file_get_contents($outside));
        $this->assertSame("123\n", file_get_contents($source));
    }

    public function testRestoreCopyPreservesRealFileBytes(): void
    {
        [$home, $backup] = $this->fixture('copy-real-file');
        $source = $backup.'/.billingServiceId';
        $destination = $home.'/.billingServiceId';
        $this->pmssWriteFile($source, "123\n");

        $this->assertTrue(\pmssRecreateCopyFile($source, $destination));
        $this->assertSame("123\n", file_get_contents($destination));
        $this->assertSame("123\n", file_get_contents($source));
    }

    public function testRepositorySkeletonAllowsRestoreOfExistingData(): void
    {
        [$home, $backup] = $this->fixture('repository-skeleton');
        $skel = dirname(__DIR__, 4).'/etc/skel';
        $result = $this->pmssExecShellCommand('cp -Rp '.escapeshellarg($skel.'/.').' '.escapeshellarg($home), [], '');
        $this->assertSame(0, $result['rc'], 'Unable to copy repository skeleton into test home');
        $this->assertTrue(is_file($home.'/data/.gitkeep'), 'Repository skeleton must exercise the data placeholder');
        $this->assertTrue(chmod($home, 0700));

        $this->pmssWriteFile($backup.'/data/movie', 'movie');
        $this->pmssWriteFile($backup.'/session/lock', 'session');
        $this->pmssWriteFile($backup.'/.local/share/pmss/public/index', 'public');
        $dataInode = fileinode($backup.'/data');

        $this->restore($home, $backup);

        $this->assertSame($dataInode, fileinode($home.'/data'));
        $this->assertSame('movie', file_get_contents($home.'/data/movie'));
        $this->assertSame('session', file_get_contents($home.'/session/lock'));
        $this->assertSame('public', file_get_contents($home.'/.local/share/pmss/public/index'));
        $this->assertFalse(file_exists($home.'/data/.gitkeep'));
        $this->assertFalse(file_exists($backup.'/data'));
        $this->assertFalse(file_exists($backup.'/session'));
        $this->assertFalse(file_exists($backup.'/.local/share/pmss'));
    }

    public function testBillingAndCredentialCopyPreservesIdentityMetadata(): void
    {
        [$home, $backup] = $this->fixture('identity');
        $names = ['.billingServiceId', '.billingId', '.billingClientId', '.notifyEmail'];
        foreach ($names as $name) {
            $this->pmssWriteFile($backup.'/'.$name, $name);
        }
        $this->pmssWriteFile($backup.'/.lighttpd/.htpasswd', 'hash');

        $this->restore($home, $backup);

        foreach ($names as $name) {
            $this->assertSame($name, file_get_contents($home.'/'.$name));
            $this->assertSame(posix_geteuid(), fileowner($home.'/'.$name));
            $this->assertSame(posix_getegid(), filegroup($home.'/'.$name));
            $this->assertSame(0640, fileperms($home.'/'.$name) & 0777);
        }
        $this->assertSame('hash', file_get_contents($home.'/.lighttpd/.htpasswd'));
    }

    public function testCredentialRestoreIsAccountOwnedAndLeavesNoStagingFile(): void
    {
        [$home, $backup] = $this->fixture('credential-owner');
        $this->pmssWriteFile($backup.'/.lighttpd/.htpasswd', "account:hash\nextra:hash\n");

        $this->restore($home, $backup);

        $restored = $home.'/.lighttpd/.htpasswd';
        $this->assertFalse(is_link($restored));
        $this->assertSame("account:hash\nextra:hash\n", file_get_contents($restored));
        $this->assertSame(posix_geteuid(), fileowner($restored));
        $this->assertSame(posix_getegid(), filegroup($restored));
        $this->assertSame(0640, fileperms($restored) & 0777);
        $this->assertSame(['.', '..', '.htpasswd'], scandir($home.'/.lighttpd'));
        $this->assertSame("account:hash\nextra:hash\n", file_get_contents($backup.'/.lighttpd/.htpasswd'));
    }

    public function testCredentialSourceThatIsNotTheCheckedRegularFileStopsRestore(): void
    {
        foreach (['link', 'parent-link', 'hardlink', 'directory', 'fifo'] as $kind) {
            [$home, $backup, $base] = $this->fixture('credential-'.$kind);
            $this->pmssWriteFile($base.'/outside/.htpasswd', 'outside');
            $source = $backup.'/.lighttpd/.htpasswd';
            if ($kind === 'parent-link') {
                $this->assertTrue(symlink($base.'/outside', $backup.'/.lighttpd'));
            } else {
                $this->pmssEnsureDir($backup.'/.lighttpd');
            }
            if ($kind === 'link') {
                $this->assertTrue(symlink($base.'/outside/.htpasswd', $source));
            } elseif ($kind === 'hardlink') {
                $this->assertTrue(link($base.'/outside/.htpasswd', $source));
            } elseif ($kind === 'directory') {
                $this->pmssEnsureDir($source);
            } elseif ($kind === 'fifo') {
                if (!function_exists('posix_mkfifo') || !posix_mkfifo($source, 0600)) {
                    throw new SkipTest('FIFO creation unavailable');
                }
            }

            $this->assertThrowsRuntime(function () use ($home, $backup): void {
                $this->restore($home, $backup);
            }, 'Refusing unverified credential file');

            $this->assertFalse(file_exists($home.'/.lighttpd/.htpasswd') || is_link($home.'/.lighttpd/.htpasswd'), $kind);
            $this->assertSame(['.', '..'], scandir($home.'/.lighttpd'), $kind);
            $this->assertSame('outside', file_get_contents($base.'/outside/.htpasswd'), $kind);
        }
    }

    public function testCopyRefusesSourceWithAnotherOwnerAndKeepsDestination(): void
    {
        [$home, $backup] = $this->fixture('credential-foreign-owner');
        $source = $backup.'/.htpasswd';
        $destination = $home.'/.htpasswd';
        $this->pmssWriteFile($source, 'source');
        $this->pmssWriteFile($destination, 'existing');

        $this->assertFalse(\pmssRecreateCopyFile($source, $destination, posix_geteuid() + 1, posix_geteuid(), posix_getegid()));

        $this->assertSame('existing', file_get_contents($destination));
        $this->assertSame(['.', '..', '.htpasswd'], scandir($home));
        $this->assertTrue(\pmssRecreateCopyFile($source, $destination, posix_geteuid(), posix_geteuid(), posix_getegid()));
        $this->assertSame('source', file_get_contents($destination));
        $this->assertSame(['.', '..', '.htpasswd'], scandir($home));
    }

    public function testLinkedRestoreDestinationsLeaveTargetsUntouched(): void
    {
        $locations = ['data', 'session', '.local/share/pmss', '.lighttpd/.htpasswd',
            '.billingServiceId', '.billingId', '.billingClientId', '.notifyEmail'];
        foreach ($locations as $index => $relative) {
            [$home, $backup, $base] = $this->fixture('link-'.$index);
            $target = $base.'/outside';
            $directory = in_array($relative, ['data', 'session', '.local/share/pmss'], true);
            $this->pmssWriteFile($directory ? $target.'/sentinel' : $target, 'untouched');
            $this->pmssWriteFile($backup.'/'.$relative.($directory ? '/payload' : ''), 'payload');
            $this->pmssEnsureDir(dirname($home.'/'.$relative));
            $this->assertTrue(symlink($target, $home.'/'.$relative));

            $this->assertThrowsRuntime(function () use ($home, $backup): void {
                $this->restore($home, $backup);
            });

            $this->assertTrue(is_link($home.'/'.$relative));
            $this->assertSame('untouched', file_get_contents($directory ? $target.'/sentinel' : $target));
            $this->assertTrue(file_exists($backup.'/'.$relative));
        }
    }

    public function testLinkedParentsAndSourcesAreRejected(): void
    {
        [$home, $backup, $base] = $this->fixture('parent');
        $this->pmssWriteFile($base.'/outside/sentinel', 'untouched');
        $this->assertTrue(symlink($base.'/outside', $home.'/.local'));
        $this->pmssWriteFile($backup.'/.local/share/pmss/file', 'original');
        $this->assertThrowsRuntime(function () use ($home, $backup): void {
            $this->restore($home, $backup);
        });
        $this->assertSame('untouched', file_get_contents($base.'/outside/sentinel'));

        [$home2, $backup2] = $this->fixture('source');
        $this->assertTrue(symlink($base.'/outside', $backup2.'/data'));
        $this->assertThrowsRuntime(function () use ($home2, $backup2): void {
            $this->restore($home2, $backup2);
        });
    }

    public function testOccupiedDestinationPreservesBothTrees(): void
    {
        [$home, $backup] = $this->fixture('occupied');
        $this->pmssWriteFile($home.'/data/existing', 'existing');
        $this->pmssWriteFile($backup.'/data/new', 'new');
        $this->assertThrowsRuntime(function () use ($home, $backup): void {
            $this->restore($home, $backup);
        });
        $this->assertSame('existing', file_get_contents($home.'/data/existing'));
        $this->assertSame('new', file_get_contents($backup.'/data/new'));
    }

    public function testPlaceholderMustBeARegularFileAndOnlyEntry(): void
    {
        foreach (['link', 'directory', 'extra-file'] as $kind) {
            [$home, $backup, $base] = $this->fixture('placeholder-'.$kind);
            $this->pmssEnsureDir($home.'/data');
            $this->pmssWriteFile($backup.'/data/new', 'new');
            if ($kind === 'link') {
                $this->pmssWriteFile($base.'/outside', 'untouched');
                $this->assertTrue(symlink($base.'/outside', $home.'/data/.gitkeep'));
            } elseif ($kind === 'directory') {
                $this->pmssEnsureDir($home.'/data/.gitkeep');
            } else {
                $this->pmssWriteFile($home.'/data/.gitkeep', 'placeholder');
                $this->pmssWriteFile($home.'/data/existing', 'existing');
            }

            $this->assertThrowsRuntime(function () use ($home, $backup): void {
                $this->restore($home, $backup);
            });
            $this->assertSame('new', file_get_contents($backup.'/data/new'));
            $this->assertTrue(file_exists($home.'/data/.gitkeep') || is_link($home.'/data/.gitkeep'));
            if ($kind === 'link') {
                $this->assertSame('untouched', file_get_contents($base.'/outside'));
            }
        }
    }

    public function testRestoreRefusesAccessibleHomeOrArchive(): void
    {
        [$home, $backup] = $this->fixture('accessible');
        $this->pmssWriteFile($backup.'/data/sole-copy', 'keep');
        $this->assertTrue(chmod($home, 0755));
        $this->assertThrowsRuntime(function () use ($home, $backup): void {
            $this->restore($home, $backup);
        });
        $this->assertTrue(chmod($home, 0700));
        $this->assertTrue(chmod($backup, 0755));
        $this->assertThrowsRuntime(function () use ($home, $backup): void {
            $this->restore($home, $backup);
        });
        $this->assertSame('keep', file_get_contents($backup.'/data/sole-copy'));
    }

    public function testPrivateDirectoryRechecksModeAfterShellChmod(): void
    {
        [$home] = $this->fixture('shell-chmod');
        $this->assertTrue(chmod($home, 0770));
        $this->assertFalse(is_link($home));
        $stat = lstat($home);
        $this->assertTrue(is_array($stat));
        $this->assertSame(0770, $stat['mode'] & 0777);

        // Shell changes do not invalidate PHP's cached lstat for this path.
        $result = $this->pmssExecShellCommand('chmod 0700 '.escapeshellarg($home), [], '');
        $this->assertSame(0, $result['rc']);
        \pmssRecreateRequirePrivateDirectory($home, $stat['uid']);
    }

    public function testInvalidBillingSourceIsLeftBehindWithoutAborting(): void
    {
        [$home, $backup, $base] = $this->fixture('bad-identity');
        $this->pmssWriteFile($backup.'/.billingServiceId', 'value');
        $this->assertSame([$backup.'/.billingServiceId'], $this->restore($home, $backup, true, posix_geteuid() + 1));
        $this->assertFalse(file_exists($home.'/.billingServiceId'));

        $this->assertTrue(unlink($backup.'/.billingServiceId'));
        $this->pmssWriteFile($base.'/outside', 'untouched');
        $this->assertTrue(symlink($base.'/outside', $backup.'/.billingServiceId'));
        $this->assertSame([$backup.'/.billingServiceId'], $this->restore($home, $backup));
        $this->assertFalse(file_exists($home.'/.billingServiceId'));
        $this->assertTrue(is_link($backup.'/.billingServiceId'));
        $this->assertSame('untouched', file_get_contents($base.'/outside'));
    }

    public function testPasswordCredentialPathRejectsLinksAfterConfiguration(): void
    {
        [$home, , $base] = $this->fixture('password');
        $credential = $home.'/.lighttpd/.htpasswd';
        $this->pmssEnsureDir(dirname($credential));
        $this->assertTrue(\pmssRecreateCredentialPathIsSafe($credential));
        $this->pmssWriteFile($credential, 'hash');
        $this->assertTrue(\pmssRecreateCredentialPathIsSafe($credential));
        $this->assertTrue(unlink($credential));
        $this->pmssWriteFile($base.'/outside', 'untouched');
        $this->assertTrue(symlink($base.'/outside', $credential));
        $this->assertFalse(\pmssRecreateCredentialPathIsSafe($credential));
        $this->assertSame('untouched', file_get_contents($base.'/outside'));
    }

    public function testBackupHandoffWaitsForSuccessfulPasswordAndRefusesLinks(): void
    {
        $backup = "'/home/backup-fixtur01'";
        $steps = $this->recreateSteps($this->observeRecreate(['backup' => true]));
        $order = [$this->recreateStepIndex($steps, 'password'), $this->recreateStepIndex($steps, "run chown -h 'fixtur01:fixtur01' ".$backup),
            $this->recreateStepIndex($steps, 'run chmod 0700 '.$backup), $this->recreateStepIndex($steps, 'purge')];
        $this->assertTrue($order[0] >= 0 && $order[0] < $order[1] && $order[1] < $order[2] && $order[2] < $order[3], implode(' | ', $steps));

        $failed = $this->observeRecreate(['backup' => true, 'passwordRc' => 7]);
        $this->assertSame(7, $failed['exit']);
        $this->assertSame(-1, $this->recreateStepIndex($this->recreateSteps($failed), 'run chown -h'), 'no handoff after a failed password step');

        $swapped = $this->observeRecreate(['backup' => true, 'swapBackup' => true]);
        $this->assertSame(1, $swapped['exit']);
        $this->assertTrue(strpos(implode(' ', $swapped['stderr']), 'symlinked backup path') !== false);
        $this->assertSame(-1, $this->recreateStepIndex($this->recreateSteps($swapped), 'run chown -h'), 'a backup turned into a link is never chowned');
        $this->assertSame(-1, $this->recreateStepIndex($this->recreateSteps($swapped), 'run chmod 0700 '.$backup));
    }

    public function testRecreateRunsOneEnvironmentPassAfterConfiguration(): void
    {
        $steps = $this->recreateSteps($this->observeRecreate([]));
        $this->assertSame(1, count(array_keys($steps, 'environment', true)));
        $environment = array_search('environment', $steps, true);
        foreach (['run /scripts/util/userConfig.php', 'run /scripts/util/userConfigLighttpd.php', 'advisory /scripts/util/userPermissions.php', 'password'] as $before) {
            $at = $this->recreateStepIndex($steps, $before);
            $this->assertTrue($at >= 0 && $at < $environment, $before.' must run before the environment pass');
        }
    }

    public function testEnvironmentPassFollowsPasswordAndBackupHandoffWithoutAborting(): void
    {
        foreach (['converge failed' => 'converge failed', 'none' => 'unknown reason'] as $given => $shown) {
            $result = $this->observeRecreate(['backup' => true, 'environmentOk' => false, 'environmentReason' => $given === 'none' ? null : $given]);
            $message = '[!] Non-fatal: user environment pass failed ('.$shown.'); the next PMSS update converges this account';
            $this->assertSame(0, $result['exit']);
            $this->assertTrue(in_array($message, $result['stderr'], true), implode(' | ', $result['stderr']));
            $this->assertTrue(in_array(['userLog', $message], $result['events'], true));
            $steps = $this->recreateSteps($result);
            $order = [$this->recreateStepIndex($steps, 'password'), $this->recreateStepIndex($steps, 'run chmod 0700 '."'/home/backup-fixtur01'"),
                $this->recreateStepIndex($steps, 'environment'), $this->recreateStepIndex($steps, 'purge')];
            $this->assertTrue($order[0] >= 0 && $order[0] < $order[1] && $order[1] < $order[2] && $order[2] < $order[3], implode(' | ', $steps));
        }
    }

    public function testMissingHomeLeavesPossibleSoleCopyInBackup(): void
    {
        [$home, $backup] = $this->fixture('fresh');
        $this->pmssWriteFile($backup.'/data/sole-copy', 'keep');
        $this->assertTrue(chmod($backup, 0755));
        $this->assertSame([], $this->restore($home, $backup, false));
        foreach (['data', 'session', '.lighttpd'] as $dir) {
            $this->assertTrue(is_dir($home.'/'.$dir));
        }
        $this->assertSame('keep', file_get_contents($backup.'/data/sole-copy'));
    }
}
