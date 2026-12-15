<?php
/** Render Welcome throttle status as separate account UIDs using only an isolated chroot's fixed ring paths. */
namespace PMSS\Tests;

require_once __DIR__.'/WelcomeViewFixture.php';
require_once dirname(__DIR__, 2).'/liveStats.php';

class WelcomeTrafficRingUidTest extends TestCase
{
    use WelcomeViewFixture;

    public function testOwnUidRendersItsThrottleAndCannotReadAnotherAccountsRing(): void
    {
        if (!function_exists('chroot') || !function_exists('posix_setuid') || posix_geteuid() !== 0) {
            throw new SkipTest('Account UID acceptance requires a root testing VM with chroot and POSIX');
        }
        $root = $this->pmssMakeTempDir('pmss-throttle-uid-');
        $this->assertTrue(chmod($root, 0755));
        foreach (['etc', 'var', 'var/lib', 'var/lib/pmss', 'var/lib/pmss/live'] as $dir) {
            $this->assertTrue(chmod($this->pmssEnsureDir($root.'/'.$dir, 0755), 0755));
        }
        $this->assertTrue(chmod($root.'/var/lib/pmss/live', 0711));
        $this->pmssWriteFile($root.'/etc/passwd',
            "fixtur01:x:61001:61001::/:/bin/false\nfixtur02:x:61002:61002::/:/bin/false\n");
        $this->pmssWriteFile($root.'/etc/nsswitch.conf', "passwd: files\ngroup: files\n");
        $this->assertTrue(chmod($root.'/etc/passwd', 0644) && chmod($root.'/etc/nsswitch.conf', 0644));
        $now = time();
        foreach ([61001 => ['thr' => 25, 'thr_mtime' => $now - 3600], 61002 => []] as $uid => $fact) {
            $name = $uid === 61001 ? 'fixtur01' : 'fixtur02';
            $sample = \pmssLiveStatsUserSample($name, $now, $root.'/logs') + $fact;
            $path = $this->pmssWriteFile($root.'/var/lib/pmss/live/'.$name.'.json', \pmssLiveStatsRingEncode([], $sample));
            $this->assertTrue(chown($path, 0) && chgrp($path, $uid) && chmod($path, 0640));
        }
        foreach ([61001, 61002] as $uid) {
            $result = $this->pmssRunInlinePhpJson($this->welcomeTrafficFixtureSource().<<<'PHP'
function pmssWelcomeTrafficDefaultCapMbitRead() { return 100; }
function pmssCustomerPositiveIntegerFileRead($path) { return 999; }
function pmssCustomerHtmlAttr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
PHP
                .'$root = '.var_export($root, true).'; $uid = '.$uid.';'.<<<'PHP'
// Warm up libc's files lookup before entering the private fixture filesystem.
posix_getpwnam('root');
if (!chroot($root) || !chdir('/') || !posix_setgid($uid) || !posix_setuid($uid)) exit(2);
// Request and environment claims must never select another account's ring.
$_GET['user'] = 'fixtur01';
putenv('USER=fixtur01');
$state = pmssWelcomeTrafficBandwidthStateBuild('/home/fixtur01/.throttle');
echo json_encode([posix_geteuid(), pmssWelcomeTrafficEffectiveHtmlBuild($state, 0),
    @file_get_contents('/var/lib/pmss/live/fixtur01.json') !== false]);
PHP);
            $this->assertSame($uid, $result[0]);
            $this->assertStringContainsString($uid === 61001 ? '25 Mbps (reduced)' : 'full plan port speed', $result[1]);
            $this->assertSame($uid === 61001, $result[2]);
        }
    }
}
