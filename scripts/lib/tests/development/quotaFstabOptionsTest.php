<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/services/quota.php';

class QuotaFstabOptionsTest extends TestCase
{
    public function testMountPoliciesPreserveMessagesDefaultsAndReruns(): void
    {
        foreach (['quota' => 'usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1', 'journal' => 'commit=60', 'nofail' => 'defaults,nofail'] as $policy => $options) {
            ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-', "UUID=abc /home ext4 defaults 0 0\n");
            $apply = function (callable $logger) use ($policy, $fstab): void {
                if ($policy === 'quota') \pmssEnsureQuotaOptions('/home', null, $logger, $fstab);
                elseif ($policy === 'journal') \pmssEnsureJournalCommitOption('/home', 60, $logger, $fstab);
                else \pmssEnsureMountNofailOption('/home', $logger, $fstab);
            };
            $messages = $this->pmssArrayLoggerMessages($apply);
            $expected = "UUID=abc\t/home\text4\t{$options}\t0\t0\n";
            $this->assertSame($expected, file_get_contents($fstab));
            $labels = ['quota' => ['Updated quota options', 'Quota options'], 'journal' => ['Updated journal commit option', 'Journal commit option'], 'nofail' => ['Added nofail option', 'nofail option']][$policy];
            $added = $policy === 'nofail' ? 'nofail' : $options;
            $this->assertSame('[WARN] '.$labels[0].' for /home (added '.str_replace(',', ', ', $added).')', $messages[0]);
            $this->assertSame(['[SKIP] '.$labels[1].' already present for /home'], $this->pmssArrayLoggerMessages($apply));
            $this->assertSame($expected, file_get_contents($fstab));
            $this->assertSame(1, count(glob($fstab.'.pmss-backup-*') ?: []));
            $this->pmssWriteFile($fstab, "UUID=abc /srv ext4 defaults 0 0\n");
            $missing = ['quota' => 'quota updates', 'journal' => 'journal commit update', 'nofail' => 'nofail update'][$policy];
            $this->assertSame(['[WARN] Mount point /home not found in '.$fstab.'; skipping '.$missing.'.'], $this->pmssArrayLoggerMessages($apply));
        }
    }

    private function ensureQuotaOptions(string $fstab): array
    {
        return $this->pmssArrayLoggerMessages(function (callable $logger) use ($fstab): void {
            \pmssEnsureQuotaOptions('/home', null, $logger, $fstab);
        });
    }

    private function warnUnexpectedQuotaFiles(string $dir): array
    {
        return $this->pmssArrayLoggerMessages(function (callable $logger) use ($dir): void {
            \pmssWarnUnexpectedQuotaFiles($dir, $logger);
        });
    }

    private function removeStaleQuotaCheckFiles(string $path): array
    {
        return $this->pmssArrayLoggerCapture(function (callable $logger) use ($path): int {
            return \pmssRemoveStaleQuotaCheckFiles($path, $logger);
        });
    }

    public function testNoChangeWhenQuotaOptionsPresent(): void
    {
        $original = "UUID=abc /home ext4 defaults,noatime,usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1 0 0\n";
        ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-', $original);

        $messages = $this->ensureQuotaOptions($fstab);

        $this->assertEquals($original, (string)file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'Quota options already present', 'expected skip log');
    }

    public function testAddsQuotaOptionsAndCreatesBackup(): void
    {
        $original = "UUID=abc /home ext4 defaults,noatime 0 0\n";
        ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-', $original);

        $messages = $this->ensureQuotaOptions($fstab);

        $updated = $this->pmssAssertFileContainsAllStrings($fstab, [
            'usrjquota=aquota.user',
            'grpjquota=aquota.group',
            'jqfmt=vfsv1',
            'defaults,noatime',
        ]);
        $this->assertEquals(1, preg_match_all('/\s\/home\s/', $updated), 'expected existing /home line updated in place');

        $backups = glob($fstab.'.pmss-backup-*') ?: [];
        $this->assertEquals(1, count($backups), 'expected exactly one backup');
        $this->assertEquals($original, (string)file_get_contents($backups[0]));
        $this->pmssAssertMessagesContain($messages, 'Updated quota options', 'expected update log');
    }

    public function testDefaultsOnlyLineDropsDefaultsToken(): void
    {
        ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-', "UUID=abc /home ext4 defaults 0 0\n");

        $this->ensureQuotaOptions($fstab);

        $updated = $this->pmssAssertFileContainsAllStrings($fstab, [
            'usrjquota=aquota.user',
            'grpjquota=aquota.group',
            'jqfmt=vfsv1',
        ]);
        $this->assertStringNotContainsString('defaults,', $updated, 'expected defaults token removed');
    }

    public function testMountPointMissingDoesNotTouchFile(): void
    {
        $original = "UUID=abc /srv ext4 defaults,noatime 0 0\n";
        ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-', $original);

        $messages = $this->ensureQuotaOptions($fstab);

        $this->assertEquals($original, (string)file_get_contents($fstab));
        $this->pmssAssertMessagesContain($messages, 'not found', 'expected not-found log');
    }

    /** File modes only bind accounts other than uid 0: as root these fixtures are neither unreadable nor unwritable. */
    private function pmssRequireModesToBind(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new SkipTest('file modes do not restrict uid 0; run as an unprivileged user');
        }
    }
    public function testUnreadableFstabSkipsConfiguration(): void
    {
        $this->pmssRequireModesToBind();
        ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-', "UUID=abc /home ext4 defaults 0 0\n");
        chmod($fstab, 0000);
        try {
            $messages = $this->ensureQuotaOptions($fstab);

            $this->pmssAssertMessagesContain($messages, 'not readable', 'expected not-readable log');
        } finally {
            chmod($fstab, 0600);
        }
    }

    public function testWarnUnexpectedQuotaFilesNoUnexpectedEntries(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-files-', 0700);
        $this->pmssWriteFiles($dir, ['aquota.user' => 'x', 'aquota.group' => 'x'], 0700);

        $messages = $this->warnUnexpectedQuotaFiles($dir);
        $this->assertEquals([], $messages);
    }

    public function testWarnUnexpectedQuotaFilesEscapesGarbageNames(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-files-', 0700);

        $garbage = 'aquota.gro'.chr(3);
        if (@file_put_contents($dir.'/'.$garbage, 'x') === false) {
            throw new SkipTest('filesystem does not support control character filenames');
        }

        $messages = $this->warnUnexpectedQuotaFiles($dir);
        $this->assertTrue(count($messages) === 1, 'expected exactly one warning');
        $this->assertStringContainsString('aquota.gro\\003', $messages[0]);
    }

    public function testRemoveStaleQuotaCheckFilesLogsNoStaleEntries(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-clean-', 0700);

        [$removed, $messages] = $this->removeStaleQuotaCheckFiles($dir);

        $this->assertEquals(0, $removed);
        $this->pmssAssertMessagesContain($messages, 'No stale files found', 'expected no-stale log');
    }

    public function testRemoveStaleQuotaCheckFilesDeletesRegularFiles(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-clean-', 0700);
        $stale = $dir.'/aquota.user.new';
        $this->pmssWriteFile($stale, 'stale');

        [$removed, $messages] = $this->removeStaleQuotaCheckFiles($dir);

        $this->assertEquals(1, $removed);
        $this->assertFalse(file_exists($stale), 'expected stale file removed');
        $this->pmssAssertMessagesContain($messages, 'Removed stale file', 'expected removal log');
    }

    public function testRemoveStaleQuotaCheckFilesSkipsMatchedDirectories(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-clean-', 0700);
        $staleDir = $dir.'/aquota.user.new';
        mkdir($staleDir, 0700);

        [$removed, $messages] = $this->removeStaleQuotaCheckFiles($dir);

        $this->assertEquals(0, $removed);
        $this->assertTrue(is_dir($staleDir), 'expected matched directory to remain');
        $this->pmssAssertMessagesContain($messages, 'skipped unsafe stale quota path', 'expected unsafe-path log');
    }

    public function testRemoveStaleQuotaCheckFilesRejectsRawControlBytes(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-clean-', 0700);
        $stale = $dir.'/aquota.user.new';
        $this->pmssWriteFile($stale, 'stale');

        // Prefix/suffix controls used to disappear during trim(), authorizing deletion.
        foreach (["\0", "\r", "\n", "\r\n"] as $control) {
            foreach ([$control.$dir, $dir.$control, $dir.'/'.$control, $dir.$control.'/child'] as $path) {
                [$removed, $messages] = $this->removeStaleQuotaCheckFiles($path);
                $this->assertSame(0, $removed);
                $this->assertSame('stale', file_get_contents($stale));
                $this->assertSame(['[quotaFix] WARNING: refusing unsafe quota cleanup path: '
                    .\pmssQuotaEscapePathForLog($path)], $messages);
            }
        }
    }

    public function testRemoveStaleQuotaCheckFilesKeepsOrdinaryPathNormalization(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-clean-', 0700);
        $stale = $dir.'/aquota.user.new';
        foreach ([$dir, $dir.'/', '  '.$dir.'//  ', "\t".$dir."\t"] as $path) {
            $this->pmssWriteFile($stale, 'stale');
            [$removed, $messages] = $this->removeStaleQuotaCheckFiles($path);
            $this->assertSame(1, $removed);
            $this->assertFalse(file_exists($stale));
            $this->assertSame(['[quotaFix] Removed stale file: '.\pmssQuotaEscapePathForLog($stale)], $messages);
        }
    }

    public function testRemoveStaleQuotaCheckFilesRejectsRelativeMountPoint(): void
    {
        [$removed, $messages] = $this->removeStaleQuotaCheckFiles('relative/home');

        $this->assertEquals(0, $removed);
        $this->pmssAssertMessagesContain($messages, 'refusing unsafe quota cleanup path', 'expected unsafe mount log');
    }

    public function testRemoveStaleQuotaCheckFilesRejectsSymlinkMountPoint(): void
    {
        $target = $this->pmssMakeTempDir('pmss-quota-target-', 0700);
        $link = $this->pmssMakeTempPath('pmss-quota-link-');
        $this->pmssCreateSymlinkOrSkip($target, $link);

        [$removed, $messages] = $this->removeStaleQuotaCheckFiles($link);

        $this->assertEquals(0, $removed);
        $this->pmssAssertMessagesContain($messages, 'refusing quota cleanup outside stable mount point', 'expected symlink mount log');
    }

    public function testRemoveStaleQuotaCheckFilesEscapesRemovedPath(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-clean-', 0700);
        $stale = $dir.'/aquota.gro'.chr(3).'new';
        if (@file_put_contents($stale, 'stale') === false) {
            throw new SkipTest('filesystem does not support control character filenames');
        }

        [$removed, $messages] = $this->removeStaleQuotaCheckFiles($dir);

        $this->assertEquals(1, $removed);
        $this->assertTrue(count($messages) === 1, 'expected one removal log');
        $this->assertStringContainsString('aquota.gro\\003new', $messages[0]);
    }

}
