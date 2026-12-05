<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/pathSafety.php';

/** Executable, unprivileged proof of the checked-inode writer versus a bare pathname chown. */
final class AccountPathSymlinkProofTest extends TestCase
{
    public function testSafeHelperRefusesPlantedLinksAndPreservesTheOutsideInode(): void
    {
        $root = $this->pmssMakeTempDir('pmss-account-path-proof-');
        $home = $root.'/home/fakeacct';
        $outside = $this->pmssWriteFile($root.'/outside/state', 'outside sentinel');
        $this->pmssWriteFile($home.'/regular', 'inside');
        $this->assertTrue(symlink($outside, $home.'/absolute'));
        $this->assertTrue(symlink('../../outside/state', $home.'/relative'));
        $this->assertTrue(symlink($root.'/outside', $home.'/parent'));
        $this->assertTrue(symlink($root.'/missing', $home.'/dangling'));
        $this->assertTrue(symlink($home.'/regular', $home.'/inside-link'));
        $before = stat($outside);
        foreach (['absolute', 'relative', 'parent/state', 'dangling', 'inside-link'] as $entry) {
            $called = false;
            $this->assertFalse(\pmssInodeSafeRewriteRegularFile($home, $home.'/'.$entry,
                static function ($raw) use (&$called) { $called = true; return 'corrupted'; }));
            $this->assertFalse($called, 'Symlink must be rejected before the callback');
            $this->assertSame('outside sentinel', file_get_contents($outside));
            clearstatcache(true, $outside);
            $after = stat($outside);
            foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'size', 'mtime', 'ctime', 'nlink'] as $field) {
                $this->assertSame($before[$field], $after[$field], $field);
            }
        }
        $this->assertTrue(\pmssInodeSafeRewriteRegularFile($home, $home.'/regular', static function ($raw) { return $raw.' updated'; }));
        $this->assertSame('inside updated', file_get_contents($home.'/regular'));
    }

    public function testBareChownFollowsTheSameKindOfLinkWithoutRequiringRoot(): void
    {
        if (!function_exists('posix_geteuid')) throw new SkipTest('POSIX ownership observations required');
        $root = $this->pmssMakeTempDir('pmss-account-path-chown-proof-');
        $target = $this->pmssWriteFile($root.'/outside/sentinel', 'sentinel');
        $this->pmssWriteFile($root.'/home/fakeacct/regular', 'inside');
        $link = $root.'/home/fakeacct/planted';
        $this->assertTrue(symlink($target, $link));
        // Linux clears setuid on chown, even to our own UID. This observes following without foreign ownership.
        $this->assertTrue(chmod($target, 04750));
        clearstatcache(true, $target);
        $this->assertSame(04000, fileperms($target) & 04000);
        $before = stat($target);
        $linkBefore = lstat($link);
        $called = false;
        $this->assertFalse(\pmssInodeSafeRewriteRegularFile($root.'/home/fakeacct', $link,
            static function ($raw) use (&$called) { $called = true; return 'corrupted'; }));
        $this->assertFalse($called);
        clearstatcache(true, $target);
        $this->assertSame(04000, fileperms($target) & 04000, 'Safe helper must leave the target mode intact');
        $this->assertTrue(chown($link, posix_geteuid()));
        clearstatcache();
        $after = stat($target);
        $this->assertSame(0, $after['mode'] & 04000, 'Bare chown must reach the outside target inode');
        foreach (['dev', 'ino', 'uid', 'gid'] as $field) $this->assertSame($before[$field], $after[$field]);
        $linkAfter = lstat($link);
        foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'size', 'mtime', 'ctime', 'nlink'] as $field) {
            $this->assertSame($linkBefore[$field], $linkAfter[$field], 'Link '.$field);
        }
        $this->assertSame('sentinel', file_get_contents($target));
    }
}
