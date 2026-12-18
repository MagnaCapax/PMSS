<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

require_once dirname(__DIR__, 4).'/scripts/util/checkUserHtpasswd.php';

class CheckUserHtpasswdTest extends TestCase
{
    use MiniMachineCaseTrait;

    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-check-user-htpasswd-']; }

    public function testUserEntryLookupReturnsExpectedResultForSimpleCases(): void
    {
        foreach ([
            'missing file' => ['missing.htpasswd', null, 'alice', false],
            'matching user' => ['matching.htpasswd', "alice:hash\n", 'alice', true],
            'absent user' => ['absent.htpasswd', "bob:hash\n", 'alice', false],
            'empty username' => ['empty-username.htpasswd', "alice:hash\n", '', false],
            'unsafe username' => ['unsafe-username.htpasswd', "alice:hash\n", '../alice', false],
            'empty file' => ['empty.htpasswd', '', 'alice', false],
        ] as $label => $case) {
            $path = $this->tempDir.'/'.$case[0];
            if ($case[1] !== null) {
                file_put_contents($path, $case[1]);
            }

            $this->assertSame($case[3], \pmssCheckUserHtpasswdHasUserEntry($path, $case[2]) === true, $label);
        }
    }

    public function testUnreadableFileReturnsNullWhenReadFails(): void
    {
        $path = $this->tempDir.'/locked.htpasswd';
        file_put_contents($path, "alice:hash\n");
        chmod($path, 0000);

        $result = \pmssCheckUserHtpasswdHasUserEntry($path, 'alice');

        chmod($path, 0600);
        if ($result !== null && $result !== true) {
            $this->fail('Unreadable htpasswd should return null when file reads fail');
        }
        if ($result === true && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $this->fail('Unreadable htpasswd unexpectedly remained readable');
        }
    }

    public function testAppendOwnsTheAccountFileWithoutExtraMetadataCommand(): void
    {
        $owner = $this->pmssCurrentOwner();
        $home = $this->pmssEnsureDir($this->tempDir.'/account');
        $path = $this->pmssWriteFile($this->pmssEnsureDir($home.'/.lighttpd').'/.htpasswd', "old:hash\n");
        chmod($path, 0640);
        // An account-owned file gets the line appended as the account, with its mode kept.
        $this->assertTrue(\pmssCheckUserHtpasswdAppend($owner, $home, $path, "new:hash\n"));
        $this->assertSame("old:hash\nnew:hash\n", file_get_contents($path));
        $this->assertSame(0640, fileperms($path) & 0777);
        // The same append through a linked .lighttpd must not write into the directory it points at.
        $outside = $this->pmssWriteFile($this->pmssEnsureDir($this->tempDir.'/outside').'/.htpasswd', "protected\n");
        $this->assertTrue(rename($home.'/.lighttpd', $home.'/.lighttpd-real'));
        $this->assertTrue(symlink($this->tempDir.'/outside', $home.'/.lighttpd'));
        $this->assertFalse(\pmssCheckUserHtpasswdAppend($owner, $home, $path, "evil:hash\n"));
        $this->assertSame("protected\n", file_get_contents($outside));
        $this->assertSame(['.htpasswd'], array_values(array_diff(scandir($this->tempDir.'/outside'), ['.', '..'])));
    }

    /** A machine with a legacy htpasswd: the file belongs to root, its directory and the home to the account. */
    private function legacyMachine(): MiniMachine
    {
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        $m->put('/home/fixtur01/.lighttpd/.htpasswd', "old:hash\n", 0640);
        $m->mkdir('/root/outside', 0700);
        $m->put('/root/outside/.htpasswd', "protected\n");
        $m->owner('/home/fixtur01', 1001, 1001);
        $m->owner('/home/fixtur01/.lighttpd', 1001, 1001);
        $m->owner('/home/fixtur01/.lighttpd/.htpasswd', 0, 1001);
        return $m;
    }

    /** What the real append returns for the legacy file, and what the file is afterwards: [result, content, owner, mode]. */
    private function legacyAppend(MiniMachine $m): array
    {
        $run = $this->phpIn($m, 'require "/scripts/util/checkUserHtpasswd.php"; $p = "/home/fixtur01/.lighttpd/.htpasswd";'
            .'echo json_encode([pmssCheckUserHtpasswdLegacyAppend("fixtur01", "/home/fixtur01", $p, "new:hash\n"), @file_get_contents($p), @fileowner($p), @fileperms($p) & 0777]);');
        $this->assertSame(0, $run['rc'], 'the command did not run: '.$run['output']);
        $answer = json_decode($run['output'], true);
        $this->assertTrue(is_array($answer), 'the command did not reach its end: '.$run['output']);
        return $answer;
    }

    public function testLegacyAppendRunsUnderAccountAndRejectsLinkedParent(): void
    {
        // A root-owned file in the account's own directory gets the line as the account: the file ends up the account's, mode kept.
        $m = $this->legacyMachine();
        $this->assertSame([true, "old:hash\nnew:hash\n", 1001, 0640], $this->legacyAppend($m), 'the line is appended as the account');
        // A file that is already the account's is not a legacy file: refused, untouched.
        $this->assertSame([false, "old:hash\nnew:hash\n", 1001, 0640], $this->legacyAppend($m), 'an account-owned file is not appended through the legacy path');
        // A file over 64 KiB is refused, whatever its owner.
        $big = $this->legacyMachine();
        $big->put('/home/fixtur01/.lighttpd/.htpasswd', str_repeat('x', 65537), 0640);
        $big->owner('/home/fixtur01/.lighttpd/.htpasswd', 0, 1001);
        $this->assertSame([false, str_repeat('x', 65537), 0, 0640], $this->legacyAppend($big), 'a file over 64 KiB is left alone');
        // A directory that is a link is not followed: not into a directory only root can open, and not into another directory of the account.
        $outside = $this->legacyMachine();
        $this->assertSame(0, $this->phpIn($outside, 'exit(rename("/home/fixtur01/.lighttpd", "/home/fixtur01/.lighttpd-real") && symlink("/root/outside", "/home/fixtur01/.lighttpd") ? 0 : 1);')['rc']);
        $this->assertSame(false, $this->legacyAppend($outside)[0], 'a linked .lighttpd is followed');
        $this->assertSame("protected\n", $outside->read('/root/outside/.htpasswd'), 'what the link points at is written');
        $inside = $this->legacyMachine();
        $this->assertSame(0, $this->phpIn($inside, 'exit(rename("/home/fixtur01/.lighttpd", "/home/fixtur01/real") && symlink("/home/fixtur01/real", "/home/fixtur01/.lighttpd") ? 0 : 1);')['rc']);
        $this->assertSame(false, $this->legacyAppend($inside)[0], 'a linked .lighttpd inside the home is followed');
        $this->assertSame("old:hash\n", $inside->read('/home/fixtur01/real/.htpasswd'), 'the file behind the link is written');
    }
}
