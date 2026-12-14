<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/shadow.php';
require_once dirname(__DIR__, 2).'/lighttpd/htpasswd.php';

class userPasswordShadowSyncTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-user-password-shadow-sync-']; }

    public function testReadShadowPasswordHashReturnsEntryForManagedUser(): void
    {
        $shadowPath = $this->tempDir.'/shadow';
        file_put_contents($shadowPath, 'fixtur01:$6$hash$abc:20000:0:99999:7:::'."\n");

        $this->assertEquals('$6$hash$abc', \pmssUserShadowPasswordHashRead('fixtur01', $shadowPath));
    }

    public function testReadShadowPasswordHashReturnsEmptyForLockedEntry(): void
    {
        $shadowPath = $this->tempDir.'/shadow';
        file_put_contents($shadowPath, 'fixtur01:!$6$hash$abc:20000:0:99999:7:::'."\n");

        $this->assertEquals('', \pmssUserShadowPasswordHashRead('fixtur01', $shadowPath));
    }

    public function testReadShadowPasswordHashReturnsEmptyForMissingUser(): void
    {
        $shadowPath = $this->tempDir.'/shadow';
        file_put_contents($shadowPath, 'fixtur02:$6$hash$abc:20000:0:99999:7:::'."\n");

        $this->assertEquals('', \pmssUserShadowPasswordHashRead('fixtur01', $shadowPath));
    }

    public function testReadShadowPasswordHashReturnsEmptyForMalformedEntry(): void
    {
        $shadowPath = $this->tempDir.'/shadow';
        file_put_contents($shadowPath, "fixtur01\n");

        $this->assertEquals('', \pmssUserShadowPasswordHashRead('fixtur01', $shadowPath));
    }

    public function testHtpasswdHashWriteReplacesDuplicateUserEntries(): void
    {
        $path = $this->tempDir.'/home/fixtur01/.lighttpd/.htpasswd';
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, "fixtur01:old-hash\nfixtur02:keep-me\nfixtur01:older-hash\n");

        $this->assertTrue(\pmssUserHtpasswdHashWrite($path, 'fixtur01', '$6$new$hash', $this->pmssCurrentOwner()));
        $contents = (string) file_get_contents($path);

        $this->assertEquals('fixtur01:$6$new$hash'."\n".'fixtur02:keep-me'."\n", $contents);
    }

    public function testHtpasswdHashWriteRejectsTraversalTarget(): void
    {
        $managedDir = $this->tempDir.'/home/fixtur01/.lighttpd';
        $outsideDir = $this->tempDir.'/home/fixtur01/outside';
        @mkdir($managedDir, 0755, true);
        @mkdir($outsideDir, 0755, true);

        $this->assertFalse(\pmssUserHtpasswdHashWrite($managedDir.'/../outside/.htpasswd', 'fixtur01', '$6$new$hash', $this->pmssCurrentOwner()));
        $this->assertFalse(file_exists($outsideDir.'/.htpasswd'));
    }

    public function testHtpasswdSyncFromShadowKeepsExistingWebHash(): void
    {
        $username = $this->pmssCurrentOwner();
        $homeRoot = $this->pmssTrackHomeRoot($this->tempDir.'/home');
        $shadowPath = $this->tempDir.'/shadow';
        $htpasswdPath = $homeRoot.'/'.$username.'/.lighttpd/.htpasswd';
        @mkdir(dirname($htpasswdPath), 0755, true);
        file_put_contents($shadowPath, $username.':$6$shadow$hash:20000:0:99999:7:::'."\n");
        file_put_contents($htpasswdPath, $username.':$apr1$legacy$hash'."\n");

        $this->assertTrue(\pmssUserHtpasswdSyncFromShadow($username, $shadowPath, null, $outcome));
        $this->assertSame('kept', $outcome);
        $this->assertEquals($username.':$apr1$legacy$hash'."\n", (string) file_get_contents($htpasswdPath));
    }

    public function testUnsuspendRequiresPasswordSyncLibraryAndHook(): void
    {
        $this->pmssAssertRepoFileContract('scripts/unsuspend.php', [
            'required' => [
                "require_once __DIR__.'/lib/lighttpd/htpasswd.php';",
                "'unlock_account'",
                "pmssUserHtpasswdSyncFromShadow(\$username, '/etc/shadow', null, \$htpasswdOutcome)",
                'Kept existing per-user htpasswd entry; shadow hash is not portable across web readers',
                "'start_rtorrent'",
                'Unable to resync per-user htpasswd from unlocked shadow hash',
            ],
            'ordered' => [[
                'needles' => [
                    "'unlock_account'",
                    "pmssUserHtpasswdSyncFromShadow(\$username, '/etc/shadow', null, \$htpasswdOutcome)",
                    "'start_rtorrent'",
                ],
                'orderPrefix' => 'unsuspend password sync order changed near: ',
            ]],
        ]);
    }
}
