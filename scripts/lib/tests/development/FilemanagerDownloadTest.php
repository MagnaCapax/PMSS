<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** Downloads answer one byte range with exactly the asked bytes, in the skeleton and in converged copies. */
class FilemanagerDownloadTest extends TestCase
{
    /** The download function of a file manager source. */
    private function functionSource(string $source): string
    {
        $this->assertTrue(preg_match('/^function fm_download_file\(.*?^}/ms', $source, $match) === 1);
        return $match[0];
    }

    /** Run the function in a child process and return its headers and body. */
    private function download(string $function, string $file, array $server): array
    {
        $script = 'namespace FilemanagerDownloadFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'
            .'$GLOBALS["h"] = []; function header($line) { $GLOBALS["h"][] = $line; }'
            .'function connection_status() { return 0; } function connection_aborted() { return 0; }'
            .'function fm_get_file_mimes($extension) { return ""; } function set_time_limit($seconds) {}'
            .'function ob_end_flush() {} function ob_flush() {} function flush() {}'
            .'$_SERVER = '.var_export($server, true).' + ["HTTP_USER_AGENT" => "test"];'.$function
            .'\pmssTestingStdoutShutdownCapture(static function ($body) { return \json_encode(["headers" => $GLOBALS["h"], "body" => \base64_encode($body)]); });'
            .'fm_download_file('.var_export($file, true).', "file.bin", 1024);';
        $result = $this->pmssRunInlinePhpJson($script);
        $headers = [];
        foreach ($result['headers'] as $line) {
            $parts = explode(': ', $line, 2);
            $headers[strpos($line, 'HTTP/') === 0 ? 'status' : $parts[0]] = strpos($line, 'HTTP/') === 0 ? $line : $parts[1] ?? '';
        }
        return [$headers, (string) base64_decode($result['body'])];
    }

    /** Assert every kind of range request against one implementation. */
    private function assertRanges(string $function): void
    {
        $content = '';
        for ($i = 0; strlen($content) < 2500000; ++$i) $content .= $i.',';
        $size = strlen($content);
        $last = $size - 1;
        $file = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-fm-download-').'/file.bin', $content);

        foreach ([
            'bytes=100-' => [100, $last], 'bytes=0-499' => [0, 499], 'bytes=0-0' => [0, 0], 'bytes=0-' => [0, $last],
            'bytes=1048570-2097160' => [1048570, 2097160], 'bytes=-500' => [$size - 500, $last],
            'bytes=-99999999' => [0, $last], 'bytes=10-99999999999999999999' => [10, $last],
            'bytes='.$last.'-'.$last => [$last, $last], 'Bytes= 5-9 ' => [5, 9],
        ] as $range => [$from, $to]) {
            [$headers, $body] = $this->download($function, $file, ['HTTP_RANGE' => $range]);
            $this->assertSame('HTTP/1.1 206 Partial Content', $headers['status'] ?? null, $range);
            $this->assertSame("bytes $from-$to/$size", $headers['Content-Range'] ?? null, $range);
            $this->assertSame((string) ($to - $from + 1), $headers['Content-Length'] ?? null, $range);
            $this->assertTrue($body === substr($content, $from, $to - $from + 1), $range.': '.strlen($body).' bytes');
        }
        foreach (['bytes='.$size.'-', 'bytes=99999999-', 'bytes=-0'] as $range) {
            [$headers, $body] = $this->download($function, $file, ['HTTP_RANGE' => $range]);
            $this->assertSame(['HTTP/1.1 416 Range Not Satisfiable', "bytes */$size", '0', ''],
                [$headers['status'] ?? null, $headers['Content-Range'] ?? null, $headers['Content-Length'] ?? null, $body], $range);
        }
        foreach ([[], ['HTTP_RANGE' => 'bytes=0-1,5-6'], ['HTTP_RANGE' => 'bytes=9-5'], ['HTTP_RANGE' => 'bytes=-'], ['HTTP_RANGE' => 'bytes'],
            ['HTTP_RANGE' => 'lines=1-2'], ['HTTP_RANGE' => 'bytes=a-b'], ['HTTP_RANGE' => 'bytes=5-9', 'HTTP_IF_RANGE' => '"x"']] as $server) {
            [$headers, $body] = $this->download($function, $file, $server);
            $label = json_encode($server);
            $this->assertTrue(!isset($headers['status']) && !isset($headers['Content-Range']), $label);
            $this->assertSame((string) $size, $headers['Content-Length'] ?? null, $label);
            $this->assertTrue($body === $content, $label.': '.strlen($body).' bytes');
        }
        $empty = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-fm-download-').'/empty', '');
        $this->assertSame('Zero byte file! Aborting download', $this->download($function, $empty, ['HTTP_RANGE' => 'bytes=0-'])[1]);
    }

    public function testSkeletonAnswersRangesExactly(): void
    {
        $this->assertRanges($this->functionSource($this->pmssReadRepoFile('etc/skel/www/filemanager.php')));
    }

    public function testRowsCarryTheSkeletonTextToEarlierCopies(): void
    {
        $skeleton = $this->functionSource($this->pmssReadRepoFile('etc/skel/www/filemanager.php'));
        $rows = \pmssUserFilemanagerDownloadRows();
        $this->assertSame(2, count($rows));
        $this->assertTrue($rows[0]['legacy'] !== $rows[1]['legacy']);
        $homeRoot = $this->pmssMakeTempDir('pmss-fm-download-home-');
        $this->pmssTrackEnvOverrides(['PMSS_HOME_DIR' => $homeRoot]);
        foreach ($rows as $row) {
            $this->assertTrue(strpos($skeleton, $row['patched']) !== false, 'Row text differs from the skeleton');
            // An account copy that still has the earlier lines, with an edit of its own around them.
            $copy = $this->pmssWriteFile($homeRoot.'/fixtur01/www/filemanager.php',
                "<?php // own edit\n".str_replace($row['patched'], $row['legacy'], $skeleton)."\n");
            \pmssUserPatchWritableStrings($copy, $rows);
            $this->assertSame("<?php // own edit\n".$skeleton."\n", (string) file_get_contents($copy));
            \pmssUserPatchWritableStrings($copy, $rows);
            $this->assertSame("<?php // own edit\n".$skeleton."\n", (string) file_get_contents($copy), 'second run');
        }
    }
}
