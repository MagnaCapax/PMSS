<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
if (!defined('PMSS_RCLONE_LIBRARY_ONLY')) define('PMSS_RCLONE_LIBRARY_ONLY', true);
require_once __DIR__.'/../../../../etc/skel/www/rclone.php';

/** The address the rclone web UI listens on, chosen from the probe output the test supplies. */
final class RcloneAddressTest extends TestCase
{
    /** A home whose rclone directory is private to the current uid, with a real socket node in it. */
    private function socketFixture(int $directoryMode = 0700): array
    {
        $home = $this->pmssMakeTempDir('rca-').'/f1';
        $directory = $home.'/.lighttpd/rclone';
        mkdir($directory, 0700, true);
        chmod($directory, $directoryMode);
        $socket = $directory.'/rc.sock';
        if (strlen($socket) > 107) throw new SkipTest('the fixture path does not fit a unix socket address: '.strlen($socket).' bytes');
        $listener = @stream_socket_server('unix://'.$socket, $errno, $error);
        if (!is_resource($listener)) throw new SkipTest('cannot create a unix socket here: '.$error);
        return [$home, $socket, $listener];
    }

    /** An rclone that checks socket clients (1.69.0 and later) is served on a private socket, with its directory prepared first. */
    public function testNewRcloneGetsASocketAddress(): void
    {
        foreach (['1.69.0', '1.69.1', '1.70.2', '2.0.0'] as $version) {
            $address = \pmssRcloneAddress('/home/fixtur01', 24000, static function () use ($version): string { return "rclone v{$version}\n- os/version: debian 12\n"; });
            $this->assertSame("'unix:///home/fixtur01/.lighttpd/rclone/rc.sock'", $address['address'], $version);
            $this->assertStringContainsAllStrings(["umask 077; mkdir -p -m 0700 -- '/home/fixtur01/.lighttpd/rclone'",
                "rm -f -- '/home/fixtur01/.lighttpd/rclone/rc.sock' && "], $address['prepare']);
        }
        // The socket does not need the port marker.
        $this->assertSame("'unix:///home/fixtur01/.lighttpd/rclone/rc.sock'",
            \pmssRcloneAddress('/home/fixtur01', null, static function (): string { return "rclone v1.69.1\n"; })['address']);
    }

    /** An older rclone, an unreadable version or a path too long for a socket keeps the loopback port. */
    public function testOldOrUnknownRcloneKeepsItsLoopbackPort(): void
    {
        foreach (["rclone v1.68.2\n", "rclone v1.60.1\n", "rclone v0.9.9\n", "rclone v1.6\n", '', 'not rclone', "rclone v1.69.0-beta.7\n garbage"] as $output) {
            $address = \pmssRcloneAddress('/home/fixtur01', 24000, static function () use ($output): string { return $output; });
            $this->assertSame(['prepare' => '', 'address' => '127.0.0.1:24000', 'socket' => ''], $address, $output);
        }
        $long = '/home/'.str_repeat('a', 100);
        $this->assertSame('127.0.0.1:24000', \pmssRcloneAddress($long, 24000, static function (): string { return "rclone v1.69.1\n"; })['address']);
    }

    /** With no socket and no usable port there is no address, so nothing starts on a random port. */
    public function testNoPortAndNoSocketMeansNoAddress(): void
    {
        $old = static function (): string { return "rclone v1.60.1\n"; };
        foreach ([null, 0, 65536] as $port) {
            $this->assertSame(null, \pmssRcloneAddress('/home/fixtur01', $port, $old));
        }
    }

    /** A start is left out while the web UI answers on its socket; a dead node or no node does not stop one. */
    public function testRunningWebUiAnswersOnItsSocket(): void
    {
        [$home, $socket, $listener] = $this->socketFixture();
        $this->assertTrue(\pmssRcloneSocketAnswers($socket));
        $this->assertSame($socket, \pmssRcloneAddress($home, null, static function (): string { return "rclone v1.69.1\n"; })['socket']);
        fclose($listener);
        // The node stays after its listener is gone: nothing answers.
        $this->assertFalse(\pmssRcloneSocketAnswers($socket));
        unlink($socket);
        $this->assertFalse(\pmssRcloneSocketAnswers($socket));
    }

    /** The probe command is bounded and runs through the caller, as the account. */
    public function testProbeCommandIsBounded(): void
    {
        $asked = [];
        \pmssRcloneAddress('/home/fixtur01', 24000, static function (string $command) use (&$asked): string { $asked[] = $command; return ''; });
        $this->assertSame(['timeout --kill-after=2 5 rclone version 2>/dev/null | head -c 256'], $asked);
    }

    /** A start repairs a folder broadened by an earlier permission pass, including repeat starts. */
    public function testPrepareRestoresExistingSocketDirectoryMode(): void
    {
        $home = $this->pmssMakeTempDir('rca-mode-');
        $directory = $this->pmssEnsureDir($home.'/.lighttpd/rclone');
        $this->assertTrue(chmod($directory, 0750));
        $this->pmssWriteFile($directory.'/rc.sock', 'stale node');
        $address = \pmssRcloneAddress($home, null, static function (): string { return "rclone v1.69.1\n"; });
        for ($pass = 0; $pass < 2; ++$pass) {
            // End the prefix with a no-op; do not start rclone or inspect its process list.
            $result = $this->pmssExecShellCommand($address['prepare'].':');
            $this->assertSame([0, ''], [$result['rc'], $result['output']]);
            clearstatcache(true, $directory);
            $this->assertSame(0700, fileperms($directory) & 07777);
            $this->assertFalse(file_exists($directory.'/rc.sock'));
        }
    }
}
