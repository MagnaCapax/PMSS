<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../lighttpd/rcloneSocket.php';

/** The route to the account's private rclone socket, decided from the node and the kernel's table the test supplies. */
final class RcloneSocketRouteTest extends TestCase
{
    /** The uid the fixture's account holds: the current one, or an ordinary non-root one when the run is root's. */
    private function accountUid(): int
    {
        return posix_getuid() === 0 ? 64999 : posix_getuid();
    }

    /** Hand a path to the fixture's account when the run is root's (the route is never decided for uid 0). */
    private function giveToAccount(string $path): void
    {
        if (posix_getuid() === 0) chown($path, $this->accountUid());
    }

    /** A home whose rclone directory is private to the account, with a real socket node in it. */
    private function socketFixture(int $directoryMode = 0700): array
    {
        $home = $this->pmssMakeTempDir('rcs-').'/f1';
        $directory = $home.'/.lighttpd/rclone';
        mkdir($directory, 0700, true);
        chmod($directory, $directoryMode);
        $this->giveToAccount($directory);
        $socket = $directory.'/rc.sock';
        if (strlen($socket) > 107) throw new SkipTest('the fixture path does not fit a unix socket address: '.strlen($socket).' bytes');
        $listener = @stream_socket_server('unix://'.$socket, $errno, $error);
        if (!is_resource($listener)) throw new SkipTest('cannot create a unix socket here: '.$error);
        $this->giveToAccount($socket);
        return [$home, $socket, $listener];
    }

    /** The reader the library takes as its table seam: it answers with the given text, or with nothing. */
    private function table(?string $text): callable
    {
        return static function () use ($text): ?string {
            return $text;
        };
    }

    /** A /proc/net/unix table naming one socket path with the given flags. */
    private function unixTable(string $path, string $flags = '00010000'): string
    {
        return "Num       RefCount Protocol Flags    Type St Inode Path\n"
            ."0000000000000000: 00000002 00000000 {$flags} 0001 01 12345 {$path}\n"
            ."0000000000000000: 00000003 00000000 00000000 0001 03 54321 /run/other.sock\n";
    }

    /** A listening socket in the account's private directory is the route; a dead node or another uid's node is not. */
    public function testOnlyAListeningAccountSocketIsALiveRoute(): void
    {
        [$home, $socket, $listener] = $this->socketFixture();
        $uid = $this->accountUid();
        $this->assertSame($socket, \pmssLighttpdRcloneSocketLive($home, $uid, ['unixTable' => $this->table($this->unixTable($socket))]));
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $uid, ['unixTable' => $this->table($this->unixTable($socket, '00000000'))]));
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $uid, ['unixTable' => $this->table($this->unixTable($socket.'x'))]));
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $uid, ['unixTable' => $this->table(null)]));
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $uid + 1, ['unixTable' => $this->table($this->unixTable($socket))]));
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, 0, ['unixTable' => $this->table($this->unixTable($socket))]));
        fclose($listener);
        @unlink($socket);
    }

    /** Each fact about the directory and the node is checked on its own: owner, mode and type of both. */
    public function testEachOwnerModeAndTypeIsCheckedOnItsOwn(): void
    {
        $home = '/home/f1';
        $socket = $home.'/.lighttpd/rclone/rc.sock';
        $table = $this->table($this->unixTable($socket));
        $directory = ['mode' => 040700, 'uid' => 1234];
        $node = ['mode' => 0140700, 'uid' => 1234];
        $decide = function (array $dir, array $entry) use ($home, $table) {
            return \pmssLighttpdRcloneSocketLive($home, 1234, [
                'unixTable' => $table,
                'lstat' => static function (string $path) use ($dir, $entry) {
                    return substr($path, -7) === 'rc.sock' ? $entry : $dir;
                },
            ]);
        };
        $this->assertSame($socket, $decide($directory, $node));
        $this->assertSame(null, $decide(['uid' => 1235] + $directory, $node), 'a directory of another uid');
        $this->assertSame(null, $decide($directory, ['uid' => 1235] + $node), 'a node of another uid');
        $this->assertSame(null, $decide(['mode' => 040750] + $directory, $node), 'a directory open to the group');
        $this->assertSame(null, $decide(['mode' => 040705] + $directory, $node), 'a directory open to everyone');
        $this->assertSame(null, $decide(['mode' => 0100700] + $directory, $node), 'a directory that is a file');
        $this->assertSame(null, $decide($directory, ['mode' => 0100700] + $node), 'a node that is a file');
        $this->assertSame(null, $decide($directory, ['mode' => 0120777] + $node), 'a node that is a link');
        $this->assertSame(null, $decide($directory, ['uid' => 0] + $node), 'a node of root');
    }
    /** The directory must be closed to everyone but the account, and the node must be a socket. */
    public function testDirectoryModeAndNodeTypeAreChecked(): void
    {
        [$home, $socket, $listener] = $this->socketFixture(0750);
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $this->accountUid(), ['unixTable' => $this->table($this->unixTable($socket))]));
        chmod(dirname($socket), 0700);
        $this->assertSame($socket, \pmssLighttpdRcloneSocketLive($home, $this->accountUid(), ['unixTable' => $this->table($this->unixTable($socket))]));
        fclose($listener);
        unlink($socket);
        $this->pmssWriteFile($socket, 'not a socket');
        $this->giveToAccount($socket);
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $this->accountUid(), ['unixTable' => $this->table($this->unixTable($socket))]));
        unlink($socket);
        $this->assertSame(null, \pmssLighttpdRcloneSocketLive($home, $this->accountUid(), ['unixTable' => $this->table($this->unixTable($socket))]));
    }
}
