<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The per-user web server spills an answer over 64 KiB into a temp file in the account home, which
 * fails at disk quota and cuts the answer. The plugin list answer must therefore be compressed in
 * memory, and no other ruTorrent endpoint changes behaviour.
 */
class RutorrentGetpluginsCompressionTest extends TestCase
{
    /** Both the generated per-user config template and the skeleton copy carry the switch. */
    private const CONFIG_FILES = ['etc/seedbox/config/template.rutorrent.config', 'etc/skel/www/rutorrent/conf/config.php'];

    /** Report zlib.output_compression after a request for $script loaded the config in a child process. */
    private function compressionFor(string $configFile, string $script): string
    {
        return $this->pmssRunInlinePhpJson('$_SERVER["SCRIPT_FILENAME"] = '.var_export($script, true).'; '
            .'require '.var_export($this->pmssRepoPath($configFile), true).'; '
            .'echo json_encode([(string) ini_get("zlib.output_compression")]);')[0];
    }

    public function testGetpluginsAnswerIsCompressedInMemory(): void
    {
        $this->pmssSkipUnlessFunctionExists('gzencode');
        foreach (self::CONFIG_FILES as $file) {
            foreach (['/home/u/www/rutorrent/php/getplugins.php', 'getplugins.php'] as $script) {
                $this->assertSame('1', $this->compressionFor($file, $script), $file.' for '.$script);
            }
        }
    }

    public function testOtherEndpointsKeepTheirContentLengthPath(): void
    {
        $this->pmssSkipUnlessFunctionExists('gzencode');
        foreach (self::CONFIG_FILES as $file) {
            foreach (['/home/u/www/rutorrent/php/getsettings.php', '/home/u/www/rutorrent/php/getplugins.php.bak',
                '/home/u/www/rutorrent/plugins/data/action.php', '', 'xgetplugins.php'] as $script) {
                $this->assertSame('', $this->compressionFor($file, $script), $file.' for '.$script);
            }
        }
    }

    /** Answer of one endpoint script from PHP's own web server: the Content-Length header it sent, or null. */
    private function contentLengthOf(string $docroot, int $port, string $script, int $length): ?string
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
        $http_response_header = [];
        @file_get_contents('http://127.0.0.1:'.$port.'/'.$script.'?n='.$length, false, $context);
        $this->assertTrue(isset($http_response_header[0]) && strpos($http_response_header[0], ' 200') !== false, $script.' must answer');
        foreach ($http_response_header as $line) {
            if (stripos($line, 'Content-Length:') === 0) return trim(substr($line, 15));
        }
        return null;
    }

    /** A compressed answer has no length to announce (the compressed size is unknown); every other answer states its length. */
    public function testCachedEchoOmitsContentLengthWhenCompressionIsOn(): void
    {
        $this->assertTrue(function_exists('gzencode'), 'zlib is needed to compress the answer');
        $docroot = $this->pmssMakeTempDir('pmss-rutorrent-echo-');
        $entry = '<?php require '.var_export($this->pmssRepoPath('etc/skel/www/rutorrent/php/util.php'), true)
            .'; cachedEcho(str_repeat("x", (int) $_GET["n"]), "text/plain", false, false);';
        foreach (['getplugins.php', 'getsettings.php'] as $script) $this->pmssWriteFile($docroot.'/'.$script, $entry);
        $canary = bin2hex(random_bytes(8));
        $this->pmssWriteFile($docroot.'/canary.txt', $canary);

        // A free port can be taken between the probe and the bind, so the server counts only once it serves this canary.
        $server = null;
        $port = 0;
        for ($attempt = 0; $attempt < 8 && $port === 0; $attempt++) {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            $candidate = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
            fclose($probe);
            $pipes = [];
            $process = proc_open('exec '.escapeshellarg(PHP_BINARY).' -S 127.0.0.1:'.$candidate.' -t '.escapeshellarg($docroot),
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            for ($try = 0; is_resource($process) && $try < 60; $try++) {
                if (@file_get_contents('http://127.0.0.1:'.$candidate.'/canary.txt', false, stream_context_create(['http' => ['timeout' => 1]])) === $canary) {
                    $port = $candidate;
                    $server = $process;
                    break;
                }
                usleep(50000);
            }
            if ($port === 0 && is_resource($process)) { proc_terminate($process); proc_close($process); }
        }
        $this->assertTrue($server !== null, 'the loopback web server must start and serve this directory');
        try {
            // The plugin list is compressed in memory: no length for a large answer, and a small one is sent uncompressed with its length.
            $this->assertSame(null, $this->contentLengthOf($docroot, $port, 'getplugins.php', 5000));
            $this->assertSame('100', $this->contentLengthOf($docroot, $port, 'getplugins.php', 100));
            $this->assertSame('5000', $this->contentLengthOf($docroot, $port, 'getsettings.php', 5000));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
