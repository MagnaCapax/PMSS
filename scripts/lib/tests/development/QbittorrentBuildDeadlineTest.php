<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../user/qbittorrentBuild.php';
require_once __DIR__.'/../../user/credentialProcess.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/qbittorrentBuild.php';

/** Execute only suite-owned fake binaries on a testing machine, never the control node. */
final class QbittorrentBuildDeadlineTest extends TestCase
{
    /** Advance deadline time after the child starts; only yield briefly for process scheduling. */
    private function deadlineOps(string $ready): array
    {
        $now = 0.0;
        $started = microtime(true);
        return ['clock' => static function () use (&$now, $started): float {
            // Keep a real emergency bound if the fixture could not start at all.
            return max($now, microtime(true) - $started);
        }, 'pause' => static function () use (&$now, $ready): void {
            usleep(1000);
            if (is_file($ready)) $now += 0.25;
        }];
    }

    public function testVersionProbeCannotWaitForADescendantHoldingStdoutOpen(): void
    {
        $root = $this->pmssMakeTempDir('pmss-qbt-probe-deadline-');
        $ready = $root.'/ready';
        $binary = $root.'/qbittorrent-nox';
        $this->pmssWriteExecutableFile($binary, "#!/bin/sh\ntouch ".escapeshellarg($ready)."\nsleep 30 &\nexit 0\n", 0755, 0700);
        foreach (['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'] as $probe) {
            if (is_file($ready)) unlink($ready);
            $start = microtime(true);
            $this->assertSame(null, $probe($binary, $this->deadlineOps($ready)));
            $this->assertTrue(is_file($ready), 'The descendant fixture must actually start');
            // The descendant holds stdout open for 30 s; returning well before that proves the probe did not wait for it.
            $this->assertTrue(microtime(true) - $start < 20, 'Version probe ignored the injected clock or failed to reap its process group');
        }
    }

    public function testSuccessfulProbeCapturesExitStatusAndRejectsExcessOutput(): void
    {
        $root = $this->pmssMakeTempDir('pmss-qbt-probe-output-');
        foreach (["printf 'qBittorrent v5.3.0\\n'" => "qBittorrent v5.3.0\n", 'exit 1' => null,
            'head -c 8192 /dev/zero' => null] as $body => $expected) {
            $binary = $root.'/qbittorrent-nox';
            $this->pmssWriteExecutableFile($binary, "#!/bin/sh\n".$body."\n", 0755, 0700);
            foreach (['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'] as $probe)
                $this->assertSame($expected, $probe($binary));
        }
    }

    public function testFifoAndLinkedVersionCachesAreRefusedWithoutBlockingOnBothSides(): void
    {
        if (!function_exists('posix_mkfifo')) throw new SkipTest('FIFO fixtures need POSIX');
        $home = $this->pmssMakeTempDir('pmss-qbt-cache-fifo-');
        $binary = $this->pmssWriteFile($home.'/qbittorrent-nox', 'fixture');
        $cache = $home.'/.config/pmss/torrentClients/qbittorrent.version-'.hash('sha256', realpath($binary).':'.filemtime($binary));
        $this->pmssEnsureDir(dirname($cache));
        posix_mkfifo($cache, 0600);
        // A reader that opened the FIFO would block forever, so both readers run in a child under a hard timeout.
        $script = 'require '.var_export(__DIR__.'/../../user/qbittorrentBuild.php', true).'; require '
            .var_export(dirname(__DIR__, 4).'/etc/skel/www/qbittorrentBuild.php', true).'; $probe = ["probe" => static function () { return null; }]; '
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach (["pmssQbittorrentBuildVersion", "pmssQbittorrentFrontendBuildVersion"] as $version) { $rows[] = $version('
            .var_export($home, true).', '.var_export($binary, true).', $probe); }');
        $run = $this->pmssExecShellCommand($this->pmssBuildArgvCommand(['timeout', '20', PHP_BINARY, '-r', $script]));
        $this->assertTrue($run['rc'] !== 124, 'A reader blocked on the FIFO cache');
        $this->assertSame('[null,null]', $run['output']);
        unlink($cache);
        $target = $this->pmssWriteFile($home.'/target', '5.3.0');
        $this->pmssCreateSymlinkOrSkip($target, $cache);
        foreach (['pmssQbittorrentBuildVersion', 'pmssQbittorrentFrontendBuildVersion'] as $version)
            $this->assertSame(null, $version($home, $binary, self::pmssMakeCallbacks(['probe' => null])));
    }

    public function testBothBoundedReadersRejectSpecialOversizedAndWrongOwnerFiles(): void
    {
        $home = $this->pmssMakeTempDir('pmss-qbt-cache-reader-');
        $path = $this->pmssWriteFile($home.'/cache', "5.3.0\n");
        foreach (['pmssReadRegularFileContentsVerified', 'PMSS\\Customer\\pmssReadRegularFileContentsVerified'] as $read) {
            $this->assertSame("5.3.0\n", $read($path, null, 128));
            $this->assertSame(null, $read($path, null, 2));
            $this->assertSame(null, $read($path, posix_geteuid() + 1, 128));
            $this->assertSame(null, $read($home, null, 128));
        }
    }

    public function testCredentialSubprocessDeadlineAndCredentialDelivery(): void
    {
        $root = $this->pmssMakeTempDir('pmss-qbt-account-deadline-');
        $ready = $root.'/ready';
        $fake = $root.'/stalled';
        $this->pmssWriteExecutableFile($fake, "#!/bin/sh\ntouch ".escapeshellarg($ready)."\nsleep 30 &\nexit 0\n", 0755, 0700);
        $output = [];
        $start = microtime(true);
        $this->assertSame(124, \pmssCredentialProcessRun(escapeshellarg($fake), null, $output, false, 45, $this->deadlineOps($ready)));
        $this->assertTrue(is_file($ready));
        $this->assertTrue(microtime(true) - $start < 25, 'the injected deadline returns well before the 30 s child or the 45 s budget');
        // cat answers at once; the generous budget only keeps a busy host from ending it early.
        $this->assertSame(0, \pmssCredentialProcessRun('cat', 'separate-service-credential', $output, false, 30));
        $this->assertSame(['separate-service-credential'], $output);
    }
}
