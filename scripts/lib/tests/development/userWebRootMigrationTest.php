<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users/context.php';
require_once dirname(__DIR__, 2).'/update/users/filesystem.php';
require_once dirname(__DIR__, 2).'/update/users/webRoot.php';

/** Hermetic coverage for the customer-owned web-root migration contract. */
class UserWebRootMigrationTest extends TestCase
{
    private $homeRoot;
    private $home;
    private $user = 'webrootuser';

    protected function setUp(): void
    {
        // Root can chown fixture copies; use a real account so ownership
        // assertions exercise the same path production takes.
        $this->user = $this->pmssFixtureUserForCurrentUid($this->user);
        $this->homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-web-root-');
        $this->home = $this->pmssEnsureUserWebHome($this->homeRoot, $this->user);
        $this->pmssEnsureDir($this->home.'/www/rutorrent');
    }

    public function testMovesPublicAndShareWithMetadataAndRelativeLinks(): void
    {
        $public = $this->home.'/www/public';
        $share = $this->home.'/www/rutorrent/share';
        $this->pmssWriteFile($public.'/index.html', 'public-payload');
        $this->pmssWriteFile($share.'/users/'.$this->user.'/settings.ini', 'share-payload');
        chmod($public, 0711);
        chmod($public.'/index.html', 0640);
        chmod($share, 0700);

        $publicStat = stat($public);
        $shareStat = stat($share);
        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertTrue(is_link($this->home.'/www/public'));
        $this->assertSame('../.local/share/pmss/public', readlink($this->home.'/www/public'));
        $this->assertTrue(is_link($this->home.'/www/rutorrent/share'));
        $this->assertSame('../../.local/share/pmss/rutorrent/share', readlink($this->home.'/www/rutorrent/share'));
        $this->assertEquals('public-payload', file_get_contents($this->home.'/.local/share/pmss/public/index.html'));
        $this->assertEquals('share-payload', file_get_contents($this->home.'/.local/share/pmss/rutorrent/share/users/'.$this->user.'/settings.ini'));
        $this->assertSame($publicStat['mode'] & 07777, fileperms($this->home.'/.local/share/pmss/public') & 07777);
        $this->assertSame($shareStat['mode'] & 07777, fileperms($this->home.'/.local/share/pmss/rutorrent/share') & 07777);
        $this->pmssAssertMessagesContain($messages, 'Migrated www/public');
        $this->pmssAssertMessagesContain($messages, 'Migrated www/rutorrent/share');
    }

    public function testAccountRenameKeepsDirectoryInodeAndNestedContent(): void
    {
        $source = $this->home.'/www/public';
        $target = $this->home.'/.local/share/pmss/public';
        $this->pmssWriteFile($source.'/nested/index.html', 'customer-content');
        $this->pmssEnsureDir(dirname($target));
        $before = \pmssUserWebRootMigrationSnapshot($source, true);

        $this->assertTrue(\pmssUserWebRootMigrationRenameAsAccount($this->pmssCurrentOwner(), $this->home, $source, $target));
        $this->assertSame($before, \pmssUserWebRootMigrationSnapshot($target, true));
        $this->assertSame('customer-content', file_get_contents($target.'/nested/index.html'));
        $this->assertFalse(file_exists($source));
    }

    public function testSameAccountRenameReplacesEmptyDirectoryWithoutShellMv(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // As root the account branch is a different one; the root branch has its own test below.
            throw new SkipTest('covers the unprivileged same-account branch; run as an unprivileged user');
        }
        $source = $this->home.'/www/public';
        $target = $this->home.'/.local/share/pmss/public';
        $this->pmssWriteFile($source.'/nested/index.html', 'customer-content');
        $this->pmssEnsureDir($target);
        $before = \pmssUserWebRootMigrationSnapshot($source, true);
        $this->pmssTrackEnvOverrides(['PATH' => $this->pmssMakeTempDir('pmss-web-root-empty-path-')]);

        $this->assertTrue(\pmssUserWebRootMigrationRenameAsAccount($this->user, $this->home, $source, $target));
        $this->assertSame($before, \pmssUserWebRootMigrationSnapshot($target, true));
        $this->assertSame('customer-content', file_get_contents($target.'/nested/index.html'));
        $this->assertFalse(file_exists($source));
    }

    public function testAccountRenameRefusesLinkedDestinationParentAndPreservesOutside(): void
    {
        $source = $this->home.'/www/public';
        $outside = $this->homeRoot.'/outside-rename';
        $this->pmssWriteFile($source.'/index.html', 'customer-content');
        $this->pmssWriteFile($outside.'/public/index.html', 'outside-content');
        $this->pmssWriteSymlinks($this->home, ['.local/share/pmss' => $outside]);

        $this->assertFalse(\pmssUserWebRootMigrationRenameAsAccount(
            $this->pmssCurrentOwner(), $this->home, $source, $this->home.'/.local/share/pmss/public'
        ));
        $this->assertSame('customer-content', file_get_contents($source.'/index.html'));
        $this->assertSame('outside-content', file_get_contents($outside.'/public/index.html'));
    }

    /** A linked source is not the account's web directory: the link and what it points to stay as they are. */
    public function testAccountRenameRefusesLinkedSourceInsideTheHome(): void
    {
        $this->pmssWriteFile($this->home.'/data/index.html', 'customer-content');
        $source = $this->home.'/www/public';
        $target = $this->home.'/.local/share/pmss/public';
        $this->pmssEnsureDir(dirname($target));
        symlink($this->home.'/data', $source);
        $this->assertFalse(\pmssUserWebRootMigrationRenameAsAccount($this->pmssCurrentOwner(), $this->home, $source, $target));
        $this->assertTrue(is_link($source));
        $this->assertFalse(file_exists($target) || is_link($target));
        $this->assertSame('customer-content', file_get_contents($this->home.'/data/index.html'));
    }

    public function testRootFixtureRenameRefusesWritableParent(): void
    {
        $source = $this->home.'/www/public';
        $target = $this->home.'/.local/share/pmss/public';
        $this->pmssWriteFile($source.'/index.html', 'customer-content');
        $this->pmssEnsureDir(dirname($target));
        // The root branch needs uid 0 over root-owned parents. An unprivileged run gets both inside a user namespace
        // that maps its own user to root; with a group-writable parent the move must be refused, with a tight one it happens.
        chmod($this->home.'/www', 0777);
        try {
            $this->assertSame('refused', $this->pmssRenameAsRoot($source, $target));
            $this->assertSame('customer-content', file_get_contents($source.'/index.html'));
            $this->assertFalse(file_exists($target));
            chmod($this->home.'/www', 0755);
            $this->assertSame('moved', $this->pmssRenameAsRoot($source, $target));
            $this->assertSame('customer-content', file_get_contents($target.'/index.html'));
        } finally {
            chmod($this->home.'/www', 0755);
        }
    }

    /** Run the rename with root's authority (as root, or as the mapped root of a user namespace) and return its outcome. */
    private function pmssRenameAsRoot(string $source, string $target): string
    {
        $script = 'foreach (["update.php", "update/users/context.php", "update/users/filesystem.php", "update/users/webRoot.php"] as $f) require '
            .var_export(dirname(__DIR__, 2).'/', true).'.$f; echo pmssUserWebRootMigrationRenameAsAccount("root", '
            .var_export($this->home, true).', '.var_export($source, true).', '.var_export($target, true).') ? "moved" : "refused";';
        $argv = [PHP_BINARY, '-r', $script];
        if (posix_geteuid() !== 0) {
            $probe = $this->pmssExecShellCommand($this->pmssBuildArgvCommand(['unshare', '--user', '--map-root-user', 'true']));
            if ($probe['rc'] !== 0) {
                throw new SkipTest('needs root or unprivileged user namespaces (unshare --user --map-root-user)');
            }
            $argv = array_merge(['unshare', '--user', '--map-root-user'], $argv);
        }
        $run = $this->pmssExecShellCommand($this->pmssBuildArgvCommand($argv));
        $this->assertTrue($run['output'] === 'moved' || $run['output'] === 'refused', $run['output']);
        return $run['output'];
    }

    public function testExistingMigrationIsIdempotent(): void
    {
        $target = $this->home.'/.local/share/pmss/public';
        $this->pmssWriteFile($target.'/index.html', 'durable');
        chmod($target, 0710);
        $this->pmssCreateSymlinkOrSkip('../.local/share/pmss/public', $this->home.'/www/public');
        $beforeMode = fileperms($target) & 07777;

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertSame('../.local/share/pmss/public', readlink($this->home.'/www/public'));
        $this->assertSame('durable', file_get_contents($target.'/index.html'));
        $this->assertSame($beforeMode, fileperms($target) & 07777);
        $this->assertEquals([], $messages);
    }

    public function testDestinationConflictPreservesBothTrees(): void
    {
        $source = $this->home.'/www/public';
        $target = $this->home.'/.local/share/pmss/public';
        $this->pmssWriteFile($source.'/source.txt', 'source');
        $this->pmssWriteFile($target.'/destination.txt', 'destination');

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertTrue(is_dir($source) && !is_link($source));
        $this->assertTrue(is_dir($target) && !is_link($target));
        $this->assertEquals('source', file_get_contents($source.'/source.txt'));
        $this->assertEquals('destination', file_get_contents($target.'/destination.txt'));
        $this->pmssAssertMessagesContain($messages, 'Preserving destination conflict for www/public');
    }

    public function testUnexpectedSourceSymlinkRemainsUntouched(): void
    {
        $outside = $this->homeRoot.'/outside-public';
        $this->pmssWriteFile($outside.'/index.html', 'outside');
        $this->pmssCreateSymlinkOrSkip($outside, $this->home.'/www/public');

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertTrue(is_link($this->home.'/www/public'));
        $this->assertSame($outside, readlink($this->home.'/www/public'));
        $this->assertEquals('outside', file_get_contents($outside.'/index.html'));
        $this->assertFalse(file_exists($this->home.'/.local/share/pmss/public'));
        $this->pmssAssertMessagesContain($messages, 'Refusing unexpected symlink at www/public');
    }

    public function testIdentitySnapshotMatchesNestedTreeAfterRename(): void
    {
        $source = $this->home.'/www/public';
        $target = $this->home.'/.local/share/pmss/public';
        $file = $source.'/nested/deeper/index.html';
        $this->pmssWriteFile($file, 'identity-payload');

        $before = \pmssUserWebRootMigrationSnapshot($source, true);
        $this->pmssEnsureDir(dirname($target));
        $this->assertTrue(rename($source, $target));
        $after = \pmssUserWebRootMigrationSnapshot($target, true);

        $this->assertTrue(is_array($before));
        $this->assertSame($before, $after);
        $this->assertFalse(array_key_exists('ctime', $before['']));
        $this->assertFalse(array_key_exists('sha256', $before['nested/deeper/index.html']));
    }

    public function testIdentitySnapshotDetectsFileMetadataChange(): void
    {
        $target = $this->home.'/www/public';
        $file = $target.'/index.html';
        $this->pmssWriteFile($file, 'before');
        $before = \pmssUserWebRootMigrationSnapshot($target, true);

        $this->pmssWriteFile($file, 'after-with-a-different-size');
        touch($file, time() + 5);
        clearstatcache(true, $file);
        $after = \pmssUserWebRootMigrationSnapshot($target, true);

        $this->assertFalse($before === $after);
    }

    public function testIdentitySnapshotDetectsSameContentReplacement(): void
    {
        $target = $this->home.'/www/public';
        $file = $target.'/index.html';
        $replacement = $target.'/replacement';
        $this->pmssWriteFile($file, 'same-payload');
        $before = \pmssUserWebRootMigrationSnapshot($target, true);

        $this->pmssWriteFile($replacement, 'same-payload');
        $this->assertTrue(rename($replacement, $file));
        clearstatcache(true, $file);
        $after = \pmssUserWebRootMigrationSnapshot($target, true);

        $this->assertEquals('same-payload', file_get_contents($file));
        $this->assertFalse($before === $after);
    }

    public function testNestedSymlinkIsRefusedByBothSnapshotModes(): void
    {
        $target = $this->home.'/www/public';
        $outside = $this->homeRoot.'/outside-snapshot';
        $this->pmssWriteFile($outside.'/index.html', 'outside');
        $this->pmssWriteSymlinks($target, ['nested/link' => $outside]);

        $this->assertSame(null, \pmssUserWebRootMigrationSnapshot($target));
        $this->assertSame(null, \pmssUserWebRootMigrationSnapshot($target, true));
    }

    public function testCopyRefusesLinkedDestinationWithoutChangingTarget(): void
    {
        $source = $this->home.'/www/public';
        $outside = $this->pmssEnsureDir($this->homeRoot.'/outside-copy', 0700);
        chmod($outside, 0700);
        $target = $this->home.'/www/copy';
        $this->pmssCreateSymlinkOrSkip($outside, $target);
        $before = lstat($outside);

        $this->assertFalse(\pmssUserWebRootMigrationCopyTree($this->user, $this->home, $source, $target));
        $this->pmssAssertPathOwnerAndModeSame($before, $outside);
        $this->assertTrue(is_link($target));
    }

    public function testCopyRefusesLinkedDestinationParentWithoutChangingTarget(): void
    {
        $outside = $this->pmssEnsureDir($this->homeRoot.'/outside-copy-parent', 0700);
        $before = lstat($outside);
        $this->pmssCreateSymlinkOrSkip($outside, $this->home.'/www/linked');

        $this->assertFalse(\pmssUserWebRootMigrationCopyTree(
            $this->user, $this->home, $this->home.'/www/public', $this->home.'/www/linked/copy'
        ));
        $this->pmssAssertPathOwnerAndModeSame($before, $outside);
        $this->assertFalse(file_exists($outside.'/copy'));
    }

    public function testCopyRefusesLinkedSourceWithoutChangingTarget(): void
    {
        $outside = $this->pmssEnsureDir($this->homeRoot.'/outside-copy-source', 0700);
        $before = lstat($outside);
        $this->pmssCreateSymlinkOrSkip($outside, $this->home.'/linked-source');
        $target = $this->home.'/www/copied-source';

        $this->assertFalse(\pmssUserWebRootMigrationCopyTree(
            $this->user, $this->home, $this->home.'/linked-source', $target
        ));
        $this->pmssAssertPathOwnerAndModeSame($before, $outside);
        $this->assertFalse(file_exists($target));
    }

    public function testExistingDurableTreeGetsLinkBackWhenSourceIsMissing(): void
    {
        $target = $this->home.'/.local/share/pmss/rutorrent/share';
        $this->pmssWriteFile($target.'/users/'.$this->user.'/settings.ini', 'durable-share');

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertTrue(is_link($this->home.'/www/rutorrent/share'));
        $this->assertSame('../../.local/share/pmss/rutorrent/share', readlink($this->home.'/www/rutorrent/share'));
        $this->assertEquals('durable-share', file_get_contents($target.'/users/'.$this->user.'/settings.ini'));
        $this->pmssAssertMessagesContain($messages, 'Restored symlink for www/rutorrent/share');
    }

    public function testCopiesMisfiledBasenameTreesIntoAbsentDurableTargets(): void
    {
        $shareSource = $this->home.'/share';
        $shareFile = $shareSource.'/users/'.$this->user.'/settings/profile.ini';
        $publicSource = $this->home.'/public';
        $publicFile = $publicSource.'/index.html';
        $this->pmssWriteFile($shareFile, 'legacy-rtorrent-profile');
        $this->pmssWriteFile($publicFile, 'legacy-public');
        chmod($shareSource, 0701);
        chmod($shareFile, 0640);
        chmod($publicSource, 0711);
        $shareMtime = time() - 3600;
        touch($shareFile, $shareMtime);
        $shareOwner = fileowner($shareFile);
        $shareGroup = filegroup($shareFile);

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $durableShare = $this->home.'/.local/share/pmss/rutorrent/share';
        $durablePublic = $this->home.'/.local/share/pmss/public';
        $durableShareFile = $durableShare.'/users/'.$this->user.'/settings/profile.ini';
        $this->assertEquals('legacy-rtorrent-profile', file_get_contents($durableShareFile));
        $this->assertEquals('legacy-public', file_get_contents($durablePublic.'/index.html'));
        $this->assertEquals('legacy-rtorrent-profile', file_get_contents($shareFile));
        $this->assertEquals('legacy-public', file_get_contents($publicFile));
        $this->assertSame(0701, fileperms($durableShare) & 07777);
        $this->assertSame(0640, fileperms($durableShareFile) & 07777);
        $this->assertSame($shareMtime, filemtime($durableShareFile));
        $this->assertSame($shareOwner, fileowner($durableShareFile));
        $this->assertSame($shareGroup, filegroup($durableShareFile));
        $this->assertTrue(is_link($this->home.'/www/rutorrent/share'));
        $this->assertSame('../../.local/share/pmss/rutorrent/share', readlink($this->home.'/www/rutorrent/share'));
        $this->assertTrue(is_link($this->home.'/www/public'));
        $this->assertSame('../.local/share/pmss/public', readlink($this->home.'/www/public'));
        $this->pmssAssertMessagesContain($messages, 'Copied misfiled share');
        $this->pmssAssertMessagesContain($messages, 'Copied misfiled public');
    }

    public function testMisfiledShareDoesNotClobberPopulatedDurableTarget(): void
    {
        $misfile = $this->home.'/share/users/'.$this->user.'/settings/profile.ini';
        $target = $this->home.'/.local/share/pmss/rutorrent/share/users/'.$this->user.'/settings/profile.ini';
        $this->pmssWriteFile($misfile, 'misfiled-profile');
        $this->pmssWriteFile($target, 'durable-profile');

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertEquals('misfiled-profile', file_get_contents($misfile));
        $this->assertEquals('durable-profile', file_get_contents($target));
        $this->pmssAssertMessagesContain($messages, 'Preserving destination conflict for www/rutorrent/share');
    }

    public function testMissingBasenameMisfileLeavesNormalMigrationUnchanged(): void
    {
        $source = $this->home.'/www/rutorrent/share/users/'.$this->user.'/settings/profile.ini';
        $this->pmssWriteFile($source, 'ordinary-profile');

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $target = $this->home.'/.local/share/pmss/rutorrent/share/users/'.$this->user.'/settings/profile.ini';
        $this->assertFalse(file_exists($this->home.'/share'));
        $this->assertEquals('ordinary-profile', file_get_contents($target));
        $this->assertTrue(is_link($this->home.'/www/rutorrent/share'));
        $this->pmssAssertMessagesContain($messages, 'Migrated www/rutorrent/share');
        $this->assertFalse($this->pmssMessagesContain($messages, 'Copied misfiled share'));
    }

    public function testUnsafeMisfiledShareSymlinkIsRefused(): void
    {
        $outside = $this->homeRoot.'/outside-share';
        $this->pmssWriteFile($outside.'/users/'.$this->user.'/settings/profile.ini', 'outside-profile');
        $this->pmssCreateSymlinkOrSkip($outside, $this->home.'/share');

        $messages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($messages));

        $this->assertTrue(is_link($this->home.'/share'));
        $this->assertSame($outside, readlink($this->home.'/share'));
        $this->assertEquals('outside-profile', file_get_contents($outside.'/users/'.$this->user.'/settings/profile.ini'));
        $this->assertFalse(file_exists($this->home.'/.local/share/pmss/rutorrent/share'));
        $this->assertFalse(file_exists($this->home.'/www/rutorrent/share'));
        $this->pmssAssertMessagesContain($messages, 'Refusing unsafe symlink or unreadable tree at share');
    }

    public function testMisfiledShareRepairIsIdempotent(): void
    {
        $misfile = $this->home.'/share/users/'.$this->user.'/settings/profile.ini';
        $this->pmssWriteFile($misfile, 'legacy-profile');

        $firstMessages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($firstMessages));
        $target = $this->home.'/.local/share/pmss/rutorrent/share';
        $beforeTarget = \pmssUserWebRootMigrationSnapshot($target);
        $beforeMisfile = \pmssUserWebRootMigrationSnapshot($this->home.'/share');

        $secondMessages = [];
        \pmssUserMigrateWebRootState($this->pmssUserHomeContext($this->homeRoot, $this->user), $this->pmssMakeArrayLogger($secondMessages));

        $this->assertEquals($beforeTarget, \pmssUserWebRootMigrationSnapshot($target));
        $this->assertEquals($beforeMisfile, \pmssUserWebRootMigrationSnapshot($this->home.'/share'));
        $this->assertEquals('legacy-profile', file_get_contents($target.'/users/'.$this->user.'/settings/profile.ini'));
        $this->assertEquals('legacy-profile', file_get_contents($misfile));
        $this->assertTrue(is_link($this->home.'/www/rutorrent/share'));
        $this->pmssAssertMessagesContain($firstMessages, 'Copied misfiled share');
        $this->pmssAssertMessagesContain($secondMessages, 'Preserving destination conflict for www/rutorrent/share');
        $this->assertFalse($this->pmssMessagesContain($secondMessages, 'Copied misfiled share'));
    }

}
