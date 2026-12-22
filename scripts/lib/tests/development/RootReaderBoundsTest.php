<?php
/** The file readers, the account-path runner and the SCGI transport stop at a byte cap or a deadline, and the access-log trim never creates its file. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class RootReaderBoundsTest extends LibraryFixtureTestCase
{
    /** Run PHP code against the real runtime filesystem readers; returns the decoded JSON it prints. */
    private function readerRun(string $body): array
    {
        $out = $this->pmssRunRepoInlinePhpRequire('scripts/lib/runtime/filesystem.php', $body, [], '2>&1');
        $rows = json_decode($out, true);
        $this->assertTrue(is_array($rows), 'reader fixture output: '.substr($out, 0, 400));
        return $rows;
    }

    public function testUnboundedReadersRefuseAFileLargerThanTheCapAndKeepSmallerOnes(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-read-cap-');
        $small = $this->pmssWriteFile($dir.'/small', "line one\nline two\n");
        // Sparse files: only the size is large, so the refusal comes before any read.
        foreach (['atcap' => 33554432, 'overcap' => 33554432 + 1, 'huge' => 1024 * 1024 * 1024 * 1024] as $name => $size) {
            $handle = fopen($dir.'/'.$name, 'wb');
            ftruncate($handle, $size);
            fclose($handle);
        }
        $rows = $this->readerRun('$dir = '.var_export($dir, true).';'
            .'echo json_encode(['
            .'"small" => pmssReadRegularFileContents($dir."/small"), "trimmed" => pmssReadRegularFileTrimmed($dir."/small"),'
            .'"atcap" => strlen((string) pmssReadRegularFileContents($dir."/atcap")),'
            .'"overcap" => pmssReadRegularFileContents($dir."/overcap"), "huge" => pmssReadRegularFileContents($dir."/huge"),'
            .'"bounded" => pmssReadRegularFileContentsVerified($dir."/small", null, 4096),'
            .'"boundedTooSmall" => pmssReadRegularFileContentsVerified($dir."/small", null, 4),'
            .'"proc" => is_string(pmssReadRegularFileContents("/proc/uptime"))]);');
        $this->assertSame("line one\nline two\n", $rows['small']);
        $this->assertSame("line one\nline two", $rows['trimmed']);
        $this->assertSame(33554432, $rows['atcap'], 'a file exactly at the cap is still read');
        $this->assertSame(null, $rows['overcap'], 'one byte over the cap');
        $this->assertSame(null, $rows['huge'], 'a sparse file of 1 TiB');
        $this->assertSame("line one\nline two\n", $rows['bounded']);
        $this->assertSame(null, $rows['boundedTooSmall'], 'the bounded reader keeps its own limit');
        $this->assertTrue($rows['proc'], 'a pseudo-file reports size 0 and is still read');
    }

    public function testAccountPathRunStopsAChildThatNeverFinishesAtTheDefaultDeadline(): void
    {
        $home = $this->pmssMakeTempDir('pmss-account-path-deadline-');
        // The default is overridden to 2 s so the test needs seconds, not minutes; the child would run for 40 s.
        $run = $this->pmssRunInlinePhpJson('define("PMSS_ACCOUNT_PATH_DEFAULT_TIMEOUT_SEC", 2);'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/lighttpd/accountPath.php'), true).';'
            .'$start = microtime(true); $ok = pmssAccountPathRun("fixtur01", '.var_export($home, true).', ['.var_export($home.'/x', true).'], "sleep 40");'
            .'echo json_encode([$ok, microtime(true) - $start]);', ['PMSS_TEST_MODE' => '1']);
        $this->assertFalse($run[0], 'the run reports a failure');
        $this->assertTrue($run[1] >= 1.5 && $run[1] < 15, 'it waited for the deadline and no longer: '.$run[1].' s');
    }

    /** A child process that answers on a unix socket as the test says: "flood" (2 MiB, then closes) or "trickle" (one byte every 0.3 s for 20 s). */
    private function scgiRun(string $mode): array
    {
        $dir = $this->pmssMakeTempDir('pmss-scgi-bounds-');
        $socket = $dir.'/rtorrent.sock';
        $server = $dir.'/server.php';
        $this->pmssWriteFile($server, '<?php $s = stream_socket_server("unix://".$argv[1], $e, $m); $c = stream_socket_accept($s, 20); fread($c, 65536);'
            .' if ($argv[2] === "flood") { fwrite($c, str_repeat("x", 2097152)); }'
            .' else { for ($i = 0; $i < 66; ++$i) { if (@fwrite($c, "x") === false) break; usleep(300000); } }');
        $process = proc_open(['php', $server, $socket, $mode], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($waited = 0; !file_exists($socket) && $waited < 50; ++$waited) usleep(100000);
            $result = $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/rtorrent/scgi/transport.php',
                '$start = microtime(true); $reply = rtorrentScgiSend('.var_export($socket, true).', "request", 1);'
                .'echo json_encode([$reply === false ? false : strlen($reply), microtime(true) - $start]);');
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        return $result;
    }

    public function testScgiReplyOverTheCapIsRefused(): void
    {
        $result = $this->scgiRun('flood');
        $this->assertFalse($result[0], 'a 2 MiB reply is not returned');
    }

    public function testScgiReplyThatTricklesInIsCutOffAtTheTotalDeadline(): void
    {
        $result = $this->scgiRun('trickle');
        $this->assertFalse($result[0], 'a reply that never ends is not returned');
        // Per-read timeout 1 s, total deadline 3 s: the server sends a byte every 0.3 s for 20 s.
        $this->assertTrue($result[1] >= 2.5 && $result[1] < 8, 'it was cut off at the deadline: '.$result[1].' s');
    }

    public function testAccessLogTrimNeverCreatesTheFile(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-access-log-link-');
        $target = $dir.'/created-by-the-trim';
        symlink($target, $dir.'/access.log');
        // The path checks pass (shimmed) and the path names no file when it is opened.
        $script = $this->pmssLibraryFixture('AccessLogLinkFixture', 'scripts/lib/lighttpd/accessLog.php', <<<'PHP'
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600, 'dev' => 1, 'ino' => 2, 'size' => 128, 'nlink' => 1]; }
PHP
        ).'$result = pmssLighttpdAccessLogTrimFile('.var_export($dir.'/access.log', true).', 0);'
            .'echo json_encode([$result, \\file_exists('.var_export($target, true).')]);';
        $out = $this->pmssRunInlinePhpJson($script);
        $this->assertFalse($out[1], 'the trim created a file');
        $this->assertTrue(($out[0]['status'] ?? null) !== 'trimmed', 'the log was reported trimmed');
    }
}
