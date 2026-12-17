<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/accountPathRatchet/repository.php';

/** Keep account-path operations on the established user or managed-file paths. */
final class AccountPathOperationStaticTest extends TestCase
{
    /**
     * ADRs 0092/0121: pmssAccountPathRun() drops to account authority; pmssWriteUserFile(),
     * pmssReplaceAccountFile() and pmssRootStageFileWrite() publish through managed boundaries.
     * pmssInodeSafeRewriteRegularFile() uses lstat/fstat identity; immutableClear.pl uses O_NOFOLLOW.
     */
    public function testNewRootAccountPathOperationsHaveNoUnreviewedOccurrences(): void
    {
        $root = dirname(__DIR__, 4);
        $baseline = AccountPathRatchet\baseline((string) file_get_contents(__DIR__.'/accountPathOperations.baseline.tsv'));
        $findings = AccountPathRatchet\repositoryFindings($root);
        $new = AccountPathRatchet\unreviewed($findings, $baseline);
        $locations = array_map(static function (array $finding): string {
            return $finding['file'].':'.$finding['line'].' '.$finding['function'].' '.$finding['operation'];
        }, $new);
        $this->assertSame([], $new, "New root-run account-path operations need a safe helper:\n".implode("\n", $locations));
    }

    public function testAccountPathOperationsUseManagedBoundaries(): void
    {
        $operations = [];
        foreach (['scripts/cron', 'scripts/lib', 'scripts/util'] as $directory) {
            foreach ($this->pmssRepoFiles($directory, '/\.(?:php|sh)$/') as $path => $entry) {
                if (preg_match('~/(?:tests|testing|devristo|vendor)/~', $path)) continue;
                foreach ($this->scanFile($entry->getPathname()) as $line => $operation) $operations[] = [$path, $line, $operation];
            }
        }
        [$offenders, $stale] = $this->legacyReview($operations,
            AccountPathRatchet\legacyBaseline((string) file_get_contents(__DIR__.'/accountPathOperations.baseline.tsv')));
        $this->assertSame([], $offenders, "Account path operations need a managed boundary:\n".implode("\n", $offenders));
        $this->assertSame([], $stale, "Reviewed operation list has stale entries:\n".implode("\n", $stale));
    }

    public function testLegacyReviewFollowsAMovedLineButNotAChangedOrExtraOne(): void
    {
        $hash = sha1('id -u');
        $rows = ['a.php:3' => [$hash, 'reviewed']];
        $this->assertSame([[], []], $this->legacyReview([['a.php', 30, 'id -u']], $rows));
        $this->assertSame([['a.php:30 id -v'], ["a.php\t".$hash]], $this->legacyReview([['a.php', 30, 'id -v']], $rows));
        $this->assertSame([['a.php:31 id -u'], []], $this->legacyReview([['a.php', 30, 'id -u'], ['a.php', 31, 'id -u']], $rows));
        $this->assertSame([['b.php:3 id -u'], ["a.php\t".$hash]], $this->legacyReview([['b.php', 3, 'id -u']], $rows));
        $this->assertSame([[], ["a.php\t".$hash]], $this->legacyReview([], $rows));
    }

    public function testDetectorRecognizesDirectOperationsAndManagedPaths(): void
    {
        $cases = [
            "chown('/home/'.\$user.'/file', 'root');" => true,
            "file_put_contents(\$homeDir.'/file', 'value');" => true,
            "exec('lighttpd -t -f '.\$home.'/config');" => true,
            "exec(pmssBuildUserShellCommand(\$user, 'lighttpd -t -f '.\$home.'/config'));" => false,
            "pmssWriteUserFile(\$homeDir.'/file', 'value', \$user, 0640);" => false,
            "pmssAccountPathRun(\$user, \$homeDir, [\$homeDir.'/bin'], 'mkdir -- '.escapeshellarg(\$homeDir.'/bin'));" => false,
            "include \$home.'/extra.php';" => true,
            "chown root:root /home/\$user/file" => true,
            "runStep('mode', 'find /home/\$user -not -type l -exec chmod 750 {} +');" => false,
        ];
        foreach ($cases as $source => $expected) {
            $this->assertSame($expected, $this->operationOnLine($source), $source);
        }
    }

    public function testRecreateCopyRetainsFinalNodeChecks(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/recreateRestore.php', [
            'clearstatcache(true, $source)',
            'pmssPathTargetIsSafe($source, false, true)',
            'clearstatcache(true, $destination)',
            'pmssPathTargetIsSafe($destination, false, true)',
            'is_link($destination)',
        ]);
    }

    public function testConfigAndSkeletonWritesKeepSharedWriterRouting(): void
    {
        $forbidden = ['tempnam(', 'rename(', 'copy('];
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/user/deluge.php', [
            "pmssDelugeConfigFileWrite(\$configFile, \$updated, 'upload throttle')",
        ], $forbidden);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/user/delugeProvisioning.php', [
            'pmssWriteUserFile($path, $content, $owner, $mode)',
            'pmssReplaceUserFilePreservingMetadata($path, $content, 0644)',
        ], $forbidden);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/lighttpd/userFileReplace.php', [
            'function pmssReplaceUserFilePreservingMetadata(',
            "pmssRootStageFileWrite(\$path, \$content, \$group['name'], \$mode)",
            'pmssReplaceAccountFile($user, $home, $path, $content, $mode, true)',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update.php', [
            'pmssReadRegularFileContents((string) $sourceFile)',
            'pmssReplaceAccountFile((string) $user, $homeDir, $targetFile, $content, 0755, true)',
        ], $forbidden);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/user/rootlessDockerConfig.php', [
            'pmssAccountHomeIdentity($configFile)',
            '$identity[2] === $uid',
            'pmssReplaceAccountFile($identity[1], $identity[0], $configFile, $json, 0600, true)',
            'pmssReplaceUserFile($configFile, $json, static function (string $openedPath): bool',
            '@chmod($openedPath, 0600)',
        ], $forbidden);
    }

    public function testTransferSessionRewriteUsesVerifiedOpenInode(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/userTransfer/sessionRewrite.php', [
            'clearstatcache(true, $sessionFile)',
            'pmssPathTargetIsSafe($sessionFile, false, true)',
            'pmssInodeSafeRewriteRegularFile($home, $sessionFile',
        ]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/pathSafety.php', [
            "@fopen(\$path, 'r+b')",
            '@fstat($handle)',
            '@lstat($path)',
            '!pmssFilesystemStatSameInode($opened, $named)',
        ]);
        // The shared helper must keep the strict device and inode comparison the rewrite depends on.
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/runtime/filesystem.php', [
            "(\$left['dev'] ?? null) === (\$right['dev'] ?? null)",
            "(\$left['ino'] ?? null) === (\$right['ino'] ?? null)",
        ]);
    }

    public function testTransferShareRenameRunsUnderAccountAndChecksBothFinalNodes(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/userTransfer/postSetup.php', [
            'clearstatcache(true, $src)',
            'clearstatcache(true, $dst)',
            "@readlink(\$share) !== '../../.local/share/pmss/rutorrent/share'",
            "\$share = \$home.'/.local/share/pmss/rutorrent/share'",
            'pmssPathTargetIsSafe($src, true, true)',
            'pmssPathTargetIsSafe($dst, true, true)',
            'pmssAccountPathRun($localUser, $home, [$src, $dst], $command)',
        ]);
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/userTransfer/postSetup.php',
            ["'Normalising user permissions'", 'pmssUserTransferRenameRutorrentShare($home, $remoteUser, $localUser)'], '',
            'Imported source ownership must be normalised before account rename: ');
    }

    public function testWebRootDirectoryMovesRunUnderAccount(): void
    {
        foreach ([
            'webRootAccount.php' => ['pmssAccountPathRun($user, $home, $paths, $command, $input)',
                'if ($input !== null) return false;'],
            'webRootMutation.php' => ['pmssPathTargetIsSafe($source, true, true)',
                'pmssPathTargetIsSafe($target, true, true)', '&& @rename($source, $target)'],
            'webRootMisfile.php' => ['pmssUserWebRootMigrationRenameAsAccount($user, $home, $temporary, $target)'],
            'webRootMigration.php' => ['pmssUserWebRootMigrationRenameAsAccount($user, $home, $source, $target)',
                'pmssUserWebRootMigrationRenameAsAccount($user, $home, $target, $source)',
                "pmssUserWebRootMigrationRun(\$user, \$home, [\$source],"],
        ] as $file => $required) $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/update/users/'.$file, $required);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/users/webRootReconcileRestore.php', [
            'pmssUserWebRootMigrationRenameAsAccount($user, $home, $stage, $www)',
            'pmssUserWebRootMigrationRun($user, $home, [$target]',
            'pmssReadRegularFileContents($source)',
            'strlen($content)',
        ], ['@rename($stage, $www)']);
    }

    public function testTerminationPurgeUsesPinnedSymlinkRefusingTree(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/termination/commands.php', [
            'pmssPinnedTreePurgeCommand($path, false)',
            'pmssPinnedTreePurgeCommand($path, true)',
        ]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/pathSafety.php', [
            "[ ! -L '.\$arg",
            'cd -P --',
            'find -P . -xdev -depth',
            'rm -rf --one-file-system --preserve-root=all -- ./* ./.[!.]* ./..?*',
        ]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/pathSafety/immutableClear.pl', [
            'O_NOFOLLOW',
            'sysopen(my $handle',
            '$inode[1] != $named[1]',
            'ioctl($handle, 0x80086601, $flags)',
            'ioctl($handle, 0x40086602, $updated)',
        ]);
    }

    public function testRecreateTopLevelMoveAndCleanupUseCheckedInodes(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/recreateUser.php', [
            'pmssRecreateMoveTopDirectory($backupDir, $supersededBackup)',
            'pmssRecreateMoveTopDirectory($homeDir, $backupDir)',
            'pmssRecreatePurgeSupersededDirectory($supersededBackup)',
        ]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/recreateRestore.php', [
            'clearstatcache(true, $source)',
            'clearstatcache(true, $destination)',
            'pmssPathTargetIsSafe($source, true, true)',
            'pmssPathTargetIsSafe($destination, true, true)',
            'pmssPinnedTreePurgeCommand($path, $clearImmutable)',
        ]);
    }

    /**
     * Match found [path, line, trimmed text] operations to the reviewed legacy rows by file and SHA1 of the trimmed line;
     * the row's line number is informational. A reviewed line may move; a changed line or an extra identical one is
     * unreviewed; a reviewed row that nothing matches is stale.
     * @return array{0: string[], 1: string[]} unreviewed "path:line text" rows, stale "path<TAB>sha1" keys
     */
    private function legacyReview(array $operations, array $legacyRows): array
    {
        $left = [];
        foreach ($legacyRows as $location => [$hash]) {
            $key = substr($location, 0, (int) strrpos($location, ':'))."\t".$hash;
            $left[$key] = ($left[$key] ?? 0) + 1;
        }
        $unreviewed = [];
        foreach ($operations as [$path, $line, $text]) {
            $key = $path."\t".sha1($text);
            if (($left[$key] ?? 0) > 0) $left[$key]--;
            else $unreviewed[] = $path.':'.$line.' '.$text;
        }
        return [$unreviewed, array_keys(array_filter($left))];
    }

    /** @return array<int,string> */
    private function scanFile(string $path): array
    {
        $source = (string) file_get_contents($path);
        if (substr($path, -4) === '.php') {
            // Drop comments while retaining line numbers for the failure report.
            $result = '';
            foreach (token_get_all($source) as $token) {
                if (!is_array($token)) {
                    $result .= $token;
                } elseif ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    $result .= str_repeat("\n", substr_count($token[1], "\n"));
                } else {
                    $result .= $token[1];
                }
            }
            $source = $result;
        }
        $findings = [];
        foreach (explode("\n", $source) as $index => $line) {
            if (preg_match('/^\s*(?:#|\/\/)/', $line)) continue;
            if ($this->operationOnLine($line)) {
                $findings[$index + 1] = trim($line);
            }
        }
        return $findings;
    }

    private function operationOnLine(string $line): bool
    {
        if (preg_match('/pmss(?:AccountPathRun|BuildUser(?:Service)?ShellCommand|WriteUserFile|ReplaceUserFile)/', $line)) return false;
        if (preg_match('/\bfind\b.*-not -type l.*(?:-exec chown -h|-exec chmod)/', $line)
            || preg_match('/\bfind\b.*-type f -links 1.*-exec (?:chmod|chown -h)/', $line)) return false;
        if (preg_match('/\b(?:chown|chmod|chgrp|cp|mv|rm|touch|mkdir|lighttpd)\s+/', $line)
            && $this->hasAccountPath($line)
            && !preg_match('/\b(?:runStep|runProvisionStep|runUserStep|pmssRun)\s*\(/', $line)) return true;
        if (preg_match('/\b(?:runStep|runProvisionStep|runUserStep|pmssRun)\s*\(/', $line)
            && preg_match('/\b(?:chown|chmod|chgrp|cp|mv|rm|find|lighttpd)\b/', $line)
            && $this->hasAccountPath($line)) return true;
        if (preg_match('/(?<!\$)\b(?:include|require)(?:_once)?\s+([^;]+);/', $line, $included)) {
            return $this->hasAccountPath($included[1]);
        }
        if (!preg_match('/\b(chown|chmod|chgrp|file_put_contents|fopen|copy|rename|unlink|touch|mkdir|exec|shell_exec|system|popen|proc_open|passthru)\s*\(([^;]*)/', $line, $call)) return false;
        $firstArg = explode(',', $call[2], 2)[0];
        return $this->hasAccountPath($firstArg)
            || (in_array($call[1], ['exec', 'shell_exec', 'system', 'popen', 'proc_open', 'passthru'], true)
                && preg_match('/\$(?:user|username|thisUser)\b/', $firstArg) === 1);
    }

    private function hasAccountPath(string $text): bool
    {
        return preg_match('~(?:/home/|\$home(?:Dir)?\b|\$userHome\b)~', $text) === 1;
    }
}
