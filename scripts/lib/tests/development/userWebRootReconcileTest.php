<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FileModeTestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** Hermetic coverage for scripts/lib/update/users/webRootReconcileCopy.php and web-root recovery. */
class UserWebRootReconcileTest extends FileModeTestCase
{
    private $homeRoot;
    private $home;
    private $skeleton;
    private $config;
    private $user = 'reconcileuser';
    protected function setUp(): void
    {
        // Root must chown to a real account; keep the fixture hermetic by using
        // the existing root account instead of creating a system user.
        $this->user = $this->pmssFixtureUserForCurrentUid($this->user);
        $this->homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-web-reconcile-');
        $this->home = $this->pmssUserHomePath($this->homeRoot, $this->user);
        $this->pmssEnsureDir($this->home.'/data');
        $this->skeleton = $this->pmssMakeTempDir('pmss-web-reconcile-skel-').'/www';
        $this->config = $this->pmssMakeTempDir('pmss-web-reconcile-config-');
        $this->pmssWriteFiles($this->skeleton, [
            'index.php' => 'panel', 'rutorrent/index.html' => 'rutorrent',
            'rutorrent/conf/config.php' => 'skeleton-config',
        ]);
        $this->pmssCreateSymlinkOrSkip('../data', $this->skeleton.'/data');
        $this->pmssWriteFiles($this->config, [
            'template.rutorrent.config' => '$scgi_host = "";', 'template.rutorrent.access' => 'access',
        ]);
        $this->pmssTrackEnvOverrides([
            // Plan the external repair; its execution has separate ownership fixtures.
            'PMSS_DRY_RUN' => '1',
            'PMSS_SKEL_DIR' => dirname($this->skeleton),
            'PMSS_CONFIG_DIR' => $this->config,
            'PMSS_USER_WEB_ROOT_LOCK_DIR' => $this->pmssMakeTempDir('pmss-web-reconcile-lock-'),
        ]);
    }
    public function testFullRestoreInstallsSkeletonLinksAndGeneratedConfig(): void
    {
        $this->pmssEnsureDir($this->home.'/www');
        $this->pmssWriteFile($this->home.'/.local/share/pmss/rutorrent/share/state.ini', 'durable');
        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)), implode('|', $messages));
        $this->assertTrue(is_dir($this->home.'/www'));
        $this->assertEquals('panel', file_get_contents($this->home.'/www/index.php'));
        $this->assertSame(posix_geteuid(), fileowner($this->home.'/www/index.php'));
        $this->assertSame(fileperms($this->skeleton.'/index.php') & 07777,
            fileperms($this->home.'/www/index.php') & 07777);
        $this->assertEquals('rutorrent', file_get_contents($this->home.'/www/rutorrent/index.html'));
        $this->assertTrue(is_link($this->home.'/www/data'), 'data link missing');
        $this->assertSame('../data', readlink($this->home.'/www/data'));
        $this->assertSame('../../.local/share/pmss/rutorrent/share', readlink($this->home.'/www/rutorrent/share'));
        $this->assertStringContainsString('unix://'.$this->home.'/.rtorrent.socket', file_get_contents($this->home.'/www/rutorrent/conf/config.php'));
        $this->pmssAssertMessagesContain($messages, 'Restored complete web root', implode('|', $messages));
        $this->assertMatches(
            '/web_root_reconcile reason=missing-or-empty-web-root mode=full-restore files_restored=[1-9][0-9]* duration_ms=[0-9]+ preserved_conflict=0/',
            $this->pmssReconcileSummary($messages)
        );
    }
    public function testFullRestorePreservesCustomerStateAfterWebRootDeletion(): void
    {
        $this->pmssWriteFiles($this->home, [
            'data/keep.bin' => 'data-state', 'watch/keep.torrent' => 'watch-state',
            'session/keep.state' => 'session-state', '.rtorrent.rc.custom' => 'rtorrent-state',
            '.lighttpd/custom' => 'lighttpd-state', '.lighttpd/custom.d/override.conf' => 'override-state',
            'www/public/index.html' => 'public-state', 'www/rutorrent/share/users/profile.ini' => 'user-override',
        ]);

        pmssUserMigrateWebRootState($this->context(), self::pmssMakeCallbacks(['log' => null])['log']);
        // Observe the same ordered paths before deletion and after recovery.
        $paths = [
            'data' => $this->home.'/data/keep.bin',
            'watch' => $this->home.'/watch/keep.torrent',
            'session' => $this->home.'/session/keep.state',
            'public' => $this->home.'/www/public/index.html',
            'share' => $this->home.'/www/rutorrent/share/users/profile.ini',
            'rtorrent' => $this->home.'/.rtorrent.rc.custom',
            'lighttpd' => $this->home.'/.lighttpd/custom',
            'lighttpd_override' => $this->home.'/.lighttpd/custom.d/override.conf',
        ];
        $before = array_map('file_get_contents', $paths);

        $this->pmssRemoveTree($this->home.'/www');
        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));

        $after = array_map('file_get_contents', $paths);
        $this->assertSame($before, $after);
        $this->assertTrue(is_link($this->home.'/www/public'));
        $this->assertTrue(is_link($this->home.'/www/rutorrent/share'));
    }
    public function testHealthyRootIsIdempotent(): void
    {
        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)), implode('|', $messages));
        $before = $this->pmssTreeSnapshot($this->home);
        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
        $after = $this->pmssTreeSnapshot($this->home);
        $this->assertSame($before, $after);
        $this->assertFalse($this->pmssMessagesContain($messages, 'Restored complete web root'));
        $this->assertMatches(
            '/web_root_reconcile reason=managed-entry-check mode=partial-merge files_restored=0 duration_ms=[0-9]+ preserved_conflict=[0-9]+/',
            $this->pmssReconcileSummary($messages)
        );
    }
    public function testPartialMergeAddsMissingEntriesWithoutOverwritingCustomerFiles(): void
    {
        $this->pmssWriteFiles($this->home.'/www', ['index.php' => 'customer-panel',
            'customer.txt' => 'customer-data', 'managed-dir' => 'customer-path']);
        $this->pmssWriteFile($this->skeleton.'/managed-dir/child.php', 'managed-child');
        $outside = $this->pmssMakeTempDir('pmss-web-reconcile-outside-');
        [$outsideContent] = $this->pmssCreateSymlinkedFileOrSkip(
            $outside.'/secret.txt', $this->skeleton.'/unsafe.php', 'must-not-change');
        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
        $this->assertEquals('customer-panel', file_get_contents($this->home.'/www/index.php'));
        $this->assertEquals('customer-data', file_get_contents($this->home.'/www/customer.txt'));
        $this->assertEquals('customer-path', file_get_contents($this->home.'/www/managed-dir'));
        $this->assertEquals('rutorrent', file_get_contents($this->home.'/www/rutorrent/index.html'));
        $this->assertEquals('must-not-change', file_get_contents($outsideContent));
        $this->assertFalse(is_link($this->home.'/www/unsafe.php'));
        $this->pmssAssertMessagesContain($messages, 'Refusing unsafe skeleton symlink: unsafe.php');
        $this->assertFalse($this->pmssMessagesContain($messages, 'Restored complete web root'));
        $this->assertMatches(
            '/web_root_reconcile reason=managed-entry-check mode=partial-merge files_restored=[1-9][0-9]* duration_ms=[0-9]+ preserved_conflict=[1-9][0-9]*/',
            $this->pmssReconcileSummary($messages)
        );
    }
    public function testPartialMergeUsesOneTraversalForExistingAndNewDirectories(): void
    {
        $this->pmssWriteFiles($this->skeleton, ['existing/new/managed.php' => 'managed-existing',
            'fresh/nested/managed.php' => 'managed-fresh', 'fresh/nested/second.php' => 'second']);
        $this->pmssWriteFiles($this->home.'/www', ['existing/customer.php' => 'customer', 'index.php' => 'customer-panel']);

        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
        $this->assertSame('customer', file_get_contents($this->home.'/www/existing/customer.php'));
        $this->assertSame('customer-panel', file_get_contents($this->home.'/www/index.php'));
        $this->assertSame('managed-existing', file_get_contents($this->home.'/www/existing/new/managed.php'));
        $this->assertSame('managed-fresh', file_get_contents($this->home.'/www/fresh/nested/managed.php'));
        $this->assertSame('second', file_get_contents($this->home.'/www/fresh/nested/second.php'));
        $this->assertMatches(
            '/web_root_reconcile reason=managed-entry-check mode=partial-merge files_restored=5 duration_ms=[0-9]+ preserved_conflict=1/',
            $this->pmssReconcileSummary($messages)
        );
    }
    public function testPartialMergeKeepsExistingDirectoryModeWhileAddingNestedFiles(): void
    {
        $this->pmssWriteFile($this->skeleton.'/managed/nested/new.php', 'managed');
        $this->pmssWriteFile($this->home.'/www/managed/customer.txt', 'customer');
        chmod($this->home.'/www/managed', 0700);

        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
        $this->assertSame(0700, fileperms($this->home.'/www/managed') & 07777);
        $this->assertSame('customer', file_get_contents($this->home.'/www/managed/customer.txt'));
        $this->assertSame('managed', file_get_contents($this->home.'/www/managed/nested/new.php'));
    }
    public function testPartialMergeDoesNotWalkSkeletonLinkIntoExistingDirectory(): void
    {
        $outside = $this->pmssMakeTempDir('pmss-web-reconcile-linked-');
        $this->pmssWriteFile($outside.'/secret.txt', 'outside');
        $this->pmssCreateSymlinkOrSkip($outside, $this->skeleton.'/linked');
        $this->pmssWriteFile($this->home.'/www/linked/customer.txt', 'customer');

        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
        $this->assertSame('customer', file_get_contents($this->home.'/www/linked/customer.txt'));
        $this->assertFalse(file_exists($this->home.'/www/linked/secret.txt'));
        $this->pmssAssertMessagesContain($messages, 'Refusing unsafe skeleton symlink: linked');
    }

    public function testPartialMergeRefusesLinkedTenantDirectoryWithoutChangingOutside(): void
    {
        $outside = $this->pmssMakeTempDir('pmss-web-reconcile-tenant-outside-');
        $this->pmssWriteFile($outside.'/keep.txt', 'outside-content');
        $this->pmssWriteFile($this->home.'/www/index.php', 'customer-panel');
        $this->pmssCreateSymlinkOrSkip($outside, $this->home.'/www/rutorrent');

        $messages = [];
        $this->assertTrue(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
        $this->assertSame('customer-panel', file_get_contents($this->home.'/www/index.php'));
        $this->assertSame('outside-content', file_get_contents($outside.'/keep.txt'));
        $this->assertFalse(file_exists($outside.'/index.html'));
        $this->assertTrue(is_link($this->home.'/www/rutorrent'));
    }

    public function testOwnershipCheckDoesNotChangeLinkedTarget(): void
    {
        $outside = $this->pmssWriteFile($this->homeRoot.'/outside.txt', 'outside');
        chmod($outside, 0600);
        $link = $this->home.'/linked';
        $this->pmssCreateSymlinkOrSkip($outside, $link);
        $before = lstat($outside);

        $this->assertTrue(pmssUserWebRootReconcileApplyOwnership($link, $this->user));
        $this->pmssAssertPathOwnerAndModeSame($before, $outside);
    }
    public function testUnreadableSkeletonDirectoryRefusesRestoreAndMerge(): void
    {
        $blocked = $this->skeleton.'/blocked';
        $this->pmssWriteFile($blocked.'/managed.php', 'managed');
        $this->pmssWithFileMode($blocked, 0000, 0755, function () use ($blocked): void {
            // Root may still scan a mode-0000 directory; the fixture needs a real scan failure, so say so instead of passing.
            if (pmssDirectoryEntriesRead($blocked) !== false) {
                throw new SkipTest('this account can read a mode-0000 directory (root or a DAC capability); run as an unprivileged user');
            }
            $this->assertFalse(pmssUserWebRootReconcileTreeIsSafe($this->skeleton, $this->home, false));
            $this->assertFalse(pmssUserWebRootReconcileApplyOwnership($blocked, $this->user));
            $messages = [];
            $this->assertFalse(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
            $this->assertFalse(is_dir($this->home.'/www'));

            $this->pmssWriteFile($this->home.'/www/customer.php', 'customer');
            $messages = [];
            $this->assertFalse(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
            $this->assertSame('customer', file_get_contents($this->home.'/www/customer.php'));
            $this->assertFalse(file_exists($this->home.'/www/blocked/managed.php'));
            $this->assertStringContainsString('reason=restore-failed', $this->pmssReconcileSummary($messages));
        });
    }
    public function testPerUserLockSkipsWithoutChangingRoot(): void
    {
        $lockDir = getenv('PMSS_USER_WEB_ROOT_LOCK_DIR');
        $this->assertTrue(is_string($lockDir) && $lockDir !== '');
        $lockPath = $lockDir.'/pmss-user-web-root-'.$this->user.'.lock';
        $handle = pmssLockFileAcquire($lockPath, true);
        $this->assertTrue(is_resource($handle));
        try {
            $messages = [];
            $this->assertFalse(pmssUserReconcileWebRoot($this->context(), $this->pmssMakeArrayLogger($messages)));
            $this->assertFalse(is_dir($this->home.'/www'));
            $this->pmssAssertMessagesContain($messages, 'per-user lock is busy');
        } finally {
            pmssLockHandleRelease($handle);
        }
    }
    private function context(): array { return $this->pmssUserHomeContext($this->homeRoot, $this->user); }

    private function pmssReconcileSummary(array $messages): string
    {
        foreach ($messages as $message) {
            if (strpos($message, 'web_root_reconcile ') !== false) {
                return $message;
            }
        }
        $this->fail('Expected a web-root reconciliation summary log line');
        return '';
    }

    private function pmssTreeSnapshot(string $path, string $relative = ''): array
    {
        if (is_link($path)) {
            return [$relative => ['type' => 'link', 'target' => (string) readlink($path)]];
        }
        if (is_file($path)) {
            return [$relative => ['type' => 'file', 'content' => (string) file_get_contents($path)]];
        }
        if (!is_dir($path)) {
            return [$relative => ['type' => 'missing']];
        }

        $snapshot = [$relative => ['type' => 'dir']];
        foreach (scandir($path) ?: [] as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }
            $childRelative = $relative === '' ? $child : $relative.'/'.$child;
            $snapshot += $this->pmssTreeSnapshot($path.'/'.$child, $childRelative);
        }
        ksort($snapshot);
        return $snapshot;
    }

}
