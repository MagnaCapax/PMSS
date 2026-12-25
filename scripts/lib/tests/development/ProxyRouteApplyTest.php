<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../lighttpd/proxyFragments.php';
require_once __DIR__.'/../../runtime/commandShell.php';

/** A decided route is written as a fragment, an identical one is kept, and a route without a target loses its fragment. */
final class ProxyRouteApplyTest extends TestCase
{
    /** A home with its custom.d directory and a root runtime directory for the retry stamp. */
    private function fixture(): array
    {
        $root = $this->pmssMakeTempDir('pmss-proxy-converge-');
        $home = $root.'/fixtur01';
        $this->pmssEnsureDir($home.'/.lighttpd/custom.d');
        $this->pmssEnsureDir($root.'/runtime');
        chmod($root.'/runtime', 0700);
        return [$home, $root.'/runtime'];
    }

    /** Write the fragment the renderer would write for a route and target. */
    private function fragment(string $home, string $route, $target): void
    {
        $this->pmssWriteFile($home.'/.lighttpd/custom.d/pmss-'.$route.'.conf', \pmssLighttpdManagedProxyFragment($route, 'fixtur01', $target));
    }

    /** Ports and socket paths are read back from rendered fragments in their decided form. */
    public function testFragmentTargetsReadPortsAndSockets(): void
    {
        $this->assertSame([24000], \pmssLighttpdProxyFragmentTargets(\pmssLighttpdManagedProxyFragment('deluge', 'fixtur01', 24000)));
        $this->assertSame([24000], \pmssLighttpdProxyFragmentTargets(\pmssLighttpdManagedProxyFragment('qbittorrent', 'fixtur01', 24000)));
        $socket = '/home/fixtur01/.lighttpd/rclone/rc.sock';
        $this->assertSame([$socket], \pmssLighttpdProxyFragmentTargets(\pmssLighttpdManagedProxyFragment('rclone', 'fixtur01', $socket)));
        $this->assertSame([], \pmssLighttpdProxyFragmentTargets("# \"port\" => 24000\n\"host\" => 24000\n\"port\" => \"24000\"\n"));
        $this->assertSame([24000, 25000], \pmssLighttpdProxyFragmentTargets("  \"port\" => 24000\n\t\"port\" => 25000,\r\n\"port\" => 24000\n"));
    }

    /** A socket route differs from a port route only in its backend line. */
    public function testSocketFragmentKeepsTheRouteRules(): void
    {
        $socket = '/home/fixtur01/.lighttpd/rclone/rc.sock';
        $tcp = \pmssLighttpdManagedProxyFragment('rclone', 'fixtur01', 24000);
        $unix = \pmssLighttpdManagedProxyFragment('rclone', 'fixtur01', $socket);
        $this->assertSame(str_replace("\"host\" => \"127.0.0.1\",\n    \"port\" => 24000", '"socket" => "'.$socket.'"', $tcp), $unix);
        $this->assertStringNotContainsString('"host"', $unix);
    }

    /** A decided route is written, an identical one keeps its mtime, and a route without a target loses its fragment. */
    public function testApplyWritesKeepsAndRemovesFragments(): void
    {
        [$home] = $this->fixture();
        $directory = $home.'/.lighttpd/custom.d';
        $path = $directory.'/pmss-deluge.conf';
        $removed = [];
        $remove = static function (string $user, string $target) use (&$removed): void { $removed[] = $target; @unlink($target); };
        $writes = [];
        $write = static function (string $route, string $user, $target, string $to) use (&$writes): bool {
            $writes[] = [$route, $target];
            return file_put_contents($to, \pmssLighttpdManagedProxyFragment($route, $user, $target)) !== false;
        };
        $ops = ['remove' => $remove, 'write' => $write];
        $this->assertTrue(\pmssLighttpdProxyRouteApply('fixtur01', 'deluge', 24100, $directory, $ops));
        $this->assertSame([['deluge', 24100]], $writes);
        $this->assertSame(\pmssLighttpdManagedProxyFragment('deluge', 'fixtur01', 24100), file_get_contents($path));
        // The real writer leaves identical bytes alone, so an unchanged route never changes the fragment's mtime.
        touch($path, 1000000000);
        clearstatcache();
        $this->assertTrue(\pmssLighttpdWriteManagedProxyFragment('deluge', 'fixtur01', 24100, $path));
        clearstatcache();
        $this->assertSame(1000000000, filemtime($path));
        $this->assertTrue(\pmssLighttpdProxyRouteApply('fixtur01', 'deluge', null, $directory, $ops));
        $this->assertSame([$path], $removed);
        $this->assertFalse(file_exists($path));
        // Nothing at the name: nothing to remove. A file there goes, a directory stays.
        $this->assertTrue(\pmssLighttpdProxyRouteApply('fixtur01', 'deluge', null, $directory, $ops));
        $this->assertSame([$path], $removed);
        $this->pmssWriteFile($path, "# not rendered here\n");
        $this->assertTrue(\pmssLighttpdProxyRouteApply('fixtur01', 'deluge', null, $directory, $ops));
        $this->assertSame([$path, $path], $removed);
        mkdir($path);
        $this->assertTrue(\pmssLighttpdProxyRouteApply('fixtur01', 'deluge', null, $directory, $ops));
        $this->assertSame([$path, $path], $removed);
        $this->assertTrue(is_dir($path));
        $this->assertSame([['deluge', 24100]], $writes);
    }

    /** The account removes a planted link itself and leaves what it pointed at; writing the route never writes through a link. */
    public function testInvidiousFragmentRemovalLeavesTheTargetOfAPlantedLink(): void
    {
        [$home] = $this->fixture();
        $directory = $home.'/.lighttpd/custom.d';
        $path = $directory.'/pmss-invidious.conf';
        $outside = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-proxy-outside-', 0700).'/keep', "keep\n");
        $suLog = $this->pmssMakeTempFile('pmss-proxy-su-log');
        $bin = $this->pmssMakeExecutableStub('su', "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> ".escapeshellarg($suLog)."\nexec sh -c \"\$3\"\n", 'pmss-proxy-su-');
        $this->pmssWithPathPrefix($bin, function () use ($directory, $path, $outside, $suLog): void {
            $this->assertTrue(symlink($outside, $path));
            $this->assertTrue(\pmssLighttpdProxyRouteApply('fixtur01', 'invidious', null, $directory));
            $this->assertFalse(is_link($path), 'the planted link is removed');
            $this->assertSame("keep\n", (string) file_get_contents($outside), 'what it pointed at is untouched');
            $this->assertSame("fixtur01\n", (string) file_get_contents($suLog), 'the account removes it, not root');
            $this->assertTrue(symlink($outside, $path));
            \pmssLighttpdProxyRouteApply('fixtur01', 'invidious', 4100, $directory);
            $this->assertSame("keep\n", (string) file_get_contents($outside), 'writing the route never writes through a link');
        });
    }

    /** A removal that did not happen is reported, not hidden. */
    public function testFailedRemovalIsReported(): void
    {
        [$home] = $this->fixture();
        $directory = $home.'/.lighttpd/custom.d';
        $this->fragment($home, 'deluge', 24100);
        $this->assertFalse(\pmssLighttpdProxyRouteApply('fixtur01', 'deluge', null, $directory, ['remove' => static function (): void {}]));
    }
}
