<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The erasedata cleanup worker deletes whatever its list file names. These tests run the real
 * skeleton worker and writer script against fixture files and prove that a list which does not
 * verify deletes nothing, while normal single- and multi-file removals still clean up.
 */
class RutorrentErasedataListGuardTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-erasedata-']; }

    /** Normal multi-file and single-file lists delete their files, then the emptied directories. */
    public function testNormalSingleAndMultiFileRemovalsStillCleanUp(): void
    {
        $d = $this->tempDir.'/data';
        $this->pmssWriteFile($d.'/T/a.bin', 'a');
        $this->pmssWriteFile($d.'/T/sub/b.bin', 'b');
        $this->pmssWriteFile($d.'/single.iso', 's');
        $this->pmssWriteFile($d.'/bystander.txt', 'keep');

        $run = $this->runWorker([
            $d.'/T/a.bin', $d.'/T/sub/b.bin', $d.'/T', '1', '1',
        ]);
        $this->assertSame("erasedata: h.list done; kept 0 shared file(s)\n", $run['log']);
        $this->assertFalse(file_exists($d.'/T'), 'multi-file torrent folder is removed');
        $run = $this->runWorker([$d.'/single.iso', $d.'/single.iso', '0', '1']);
        $this->assertSame("erasedata: h.list done; kept 0 shared file(s)\n", $run['log']);
        $this->assertFalse(file_exists($d.'/single.iso'));
        $this->assertTrue(file_exists($d.'/bystander.txt'));
        $this->assertFalse($run['listLeft'], 'the worker still removes the processed list');
    }

    /** A list line outside the base path refuses the whole list: nothing is deleted, one log line is written. */
    public function testLineOutsideBaseDeletesNothingAndLogsRefusal(): void
    {
        $d = $this->tempDir.'/data';
        $this->pmssWriteFile($d.'/T/a.bin', 'a');
        $this->pmssWriteFile($d.'/other.txt', 'precious');
        $this->pmssWriteFile($d.'/T-sibling/x.bin', 'sibling');

        foreach ([
            'absolute path elsewhere' => [$d.'/T/a.bin', $d.'/other.txt'],
            'sibling sharing the string prefix' => [$d.'/T/a.bin', $d.'/T-sibling/x.bin'],
            'dot-dot element under the base' => [$d.'/T/a.bin', $d.'/T/../other.txt'],
        ] as $label => $files) {
            $run = $this->runWorker(array_merge($files, [$d.'/T', '1', '1']));
            $this->assertMatches('/erasedata: refused list h\.list: file line outside the base path\n$/', $run['log'], $label);
            $this->assertTrue(file_exists($d.'/other.txt'), $label.': outside file kept');
            $this->assertTrue(file_exists($d.'/T-sibling/x.bin'), $label.': sibling kept');
            $this->assertTrue(file_exists($d.'/T/a.bin'), $label.': the whole list is refused');
            $this->assertFalse($run['listLeft'], $label.': a refused list is not re-read');
        }
    }

    /** A tail that does not parse cleanly deletes nothing, whichever field is wrong. */
    public function testMalformedTailsDeleteNothing(): void
    {
        $d = $this->tempDir.'/data';
        $this->pmssWriteFile($d.'/T/a.bin', 'a');
        $file = $d.'/T/a.bin';

        foreach ([
            'multi flag 2' => [$file, $d.'/T', '2', '1'],
            'multi flag text' => [$file, $d.'/T', 'x', '1'],
            'mode 0' => [$file, $d.'/T', '1', '0'],
            'mode 3' => [$file, $d.'/T', '1', '3'],
            'relative base' => [$file, 'T', '1', '1'],
            'root base' => [$file, '/', '1', '1'],
            'dot-dot base' => [$file, $d.'/T/..', '1', '1'],
            'file lines but no tail' => [$file, $file, $file, $file],
            'tail only' => [$d.'/T', '1', '1'],
        ] as $label => $lines) {
            $run = $this->runWorker($lines);
            $this->assertMatches('/^erasedata: refused list h\.list: [a-z ]+\n$/', $run['log'], $label);
            $this->assertTrue(file_exists($file), $label.': file kept');
        }
        // An empty line (a base that went missing) and a CR (a line break only half stripped) are refused too.
        foreach (["$file\n\n$d/T\n1\n1\n", "$file\r\n$d/T\r\n1\r\n1\r\n", "$file\n$d/T\n1\n1\r\n"] as $i => $raw) {
            $run = $this->runWorker(null, $raw);
            $this->assertMatches('/refused list h\.list: empty line or carriage return\n$/', $run['log'], 'raw '.$i);
            $this->assertTrue(file_exists($file), 'raw '.$i.': file kept');
        }
    }

    /** The writer refuses a field with a line break, drops the lines gathered so far, and writes the tail byte for byte. */
    public function testWriterRefusesLineBreaksAndWritesTailLiterally(): void
    {
        $tree = $this->workerTree();
        $profile = $tree.'/settings/erasedata';
        $fin = $tree.'/plugins/erasedata/fin.sh';

        // Normal call: the tail follows the lines the on-erase event wrote into the pid-named file.
        $this->pmssWriteFile($profile.'/4242.tmp', "/d/T/a\n/d/T/b\n");
        $this->assertSame(0, $this->pmssExecArgvCommand([$fin, $profile, '4242', 'abc123', '/d/T', '1', '1'])['rc']);
        $this->assertTrue($this->waitForFile($profile.'/abc123.list'), 'list is renamed into place');
        $this->assertSame("/d/T/a\n/d/T/b\n/d/T\n1\n1\n", file_get_contents($profile.'/abc123.list'));

        // A backslash in the path stays a backslash (echo may turn "\n" into a line break).
        $this->pmssWriteFile($profile.'/4243.tmp', "/d/x\n");
        $this->pmssExecArgvCommand([$fin, $profile, '4243', 'def456', '/d/x\\ny', '0', '2']);
        $this->assertTrue($this->waitForFile($profile.'/def456.list'));
        $this->assertSame("/d/x\n/d/x\\ny\n0\n2\n", file_get_contents($profile.'/def456.list'));

        foreach (["/d/T\n/home/other", "/d/T\n", "/d/T\r", "/d/T\r\n1"] as $i => $base) {
            $this->pmssWriteFile($profile.'/5000.tmp', "/d/T/a\n/home/other\n");
            $this->assertSame(0, $this->pmssExecArgvCommand([$fin, $profile, '5000', 'bad'.$i, $base, '1', '1'])['rc']);
            // The writer works in the background and drops the temp file last: wait for that before checking what it left.
            for ($wait = 0; $wait < 100 && file_exists($profile.'/5000.tmp'); $wait++) usleep(100000);
            $this->assertFalse(file_exists($profile.'/5000.tmp'), 'base '.$i.': the temp file is dropped');
            $this->assertFalse(file_exists($profile.'/bad'.$i.'.list'), 'base '.$i.': no list is written');
        }
    }

    /** Copy the skeleton worker files next to a stub of the ruTorrent helpers the worker needs. */
    private function workerTree(): string
    {
        $tree = $this->tempDir;
        $this->pmssEnsureDir($tree.'/plugins/erasedata');
        $this->pmssEnsureDir($tree.'/settings/erasedata');
        foreach (['update.php', 'listGuard.php', 'shared.php', 'fin.sh'] as $file) {
            $source = $this->pmssRepoPath('etc/skel/www/rutorrent/plugins/erasedata/'.$file);
            $this->pmssWriteFile($tree.'/plugins/erasedata/'.$file, (string) file_get_contents($source));
        }
        chmod($tree.'/plugins/erasedata/fin.sh', 0755);
        // rTorrent is a scripted stand-in with nothing loaded; a refused list never reaches it.
        $this->pmssWriteFile($tree.'/php/xmlrpc.php', $this->pmssReadRepoFile('scripts/lib/tests/fixtures/erasedataRtorrentStub.php'));
        $this->pmssWriteFile($tree.'/php/util.php', <<<'PHP'
<?php
function getPluginConf($name) { return '$enableForceDeletion = false; $erasedebug_enabled = false;'; }
function getSettingsPath() { return getenv('ERASEDATA_SETTINGS'); }
function toLog($str) { file_put_contents(getenv('ERASEDATA_LOG'), $str."\n", FILE_APPEND); }
PHP);
        return $tree;
    }

    /**
     * Write one list (lines, or a raw body) and run the real worker on it.
     *
     * @return array{log:string,listLeft:bool}
     */
    private function runWorker(?array $lines, ?string $raw = null): array
    {
        $tree = $this->workerTree();
        $log = $tree.'/worker.log';
        @unlink($log);
        $list = $tree.'/settings/erasedata/h.list';
        $this->pmssWriteFile($list, $raw !== null ? $raw : implode("\n", (array) $lines)."\n");
        $result = $this->pmssExecArgvCommand([PHP_BINARY, $tree.'/plugins/erasedata/update.php'],
            ['ERASEDATA_SETTINGS' => $tree.'/settings', 'ERASEDATA_LOG' => $log]);
        $this->assertSame(0, $result['rc'], $result['output']);
        return ['log' => is_file($log) ? (string) file_get_contents($log) : '', 'listLeft' => file_exists($list)];
    }

    /** The writer renames in the background; wait briefly for the result. */
    private function waitForFile(string $path): bool
    {
        for ($i = 0; $i < 100 && !file_exists($path); $i++) {
            usleep(100000);
        }
        return file_exists($path);
    }
}
