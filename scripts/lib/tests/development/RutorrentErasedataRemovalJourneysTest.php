<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * End-to-end removal journeys for the erasedata plugin. Each case runs the shipped scripts the way
 * rTorrent and its scheduler do: the on-erase writer command (as plugins/erasedata/init.php builds it
 * for rTorrent 0.16, one printf per file path), then fin.sh, then the real update.php worker, against
 * fixture data. rTorrent is a scripted stand-in (fixtures/erasedataRtorrentStub.php): an empty library unless
 * a case supplies answers. Every case prints a transcript ([CASE UCnn] lines) that acceptance records keep.
 */
class RutorrentErasedataRemovalJourneysTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-erasedata-e2e-']; }

    /** A multi-file torrent is removed with its data: files, then the emptied folders. */
    public function testUC01MultiFileTorrentRemovedWithData(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/T/sub/b.bin', 'b'); $this->put($d.'/other/keep.bin', 'k');
        $event = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/sub/b.bin'], $d.'/T', '1', '1', '101', 'aa0001');
        $log = $this->work($tree);
        $this->say('UC01', 'multi-file torrent removed with data', $d, $event, $log);
        $this->assertSame(['other/keep.bin'], $this->files($d));
        $this->assertSame("erasedata: aa0001.list done; kept 0 shared file(s)\n", $log);
    }

    /** A single-file torrent: the base path is the file itself. */
    public function testUC02SingleFileTorrentRemovedWithData(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/movie.mkv', 'm'); $this->put($d.'/other/keep.bin', 'k');
        $event = $this->erase($tree, [$d.'/movie.mkv'], $d.'/movie.mkv', '0', '1', '102', 'aa0002');
        $log = $this->work($tree);
        $this->say('UC02', 'single-file torrent removed with data', $d, $event, $log);
        $this->assertSame(['other/keep.bin'], $this->files($d));
        $this->assertSame("erasedata: aa0002.list done; kept 0 shared file(s)\n", $log);
    }

    /** A file name carrying a line break and an absolute path must not delete that path. */
    public function testUC03LineBreakInFileNameRefusesTheWholeList(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/other.txt', 'precious');
        $event = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/extra'."\n".$d.'/other.txt'], $d.'/T', '1', '1', '103', 'aa0003');
        $log = $this->work($tree);
        $this->say('UC03', 'file name with a line break followed by an absolute path', $d, $event, $log);
        $this->assertTrue(file_exists($d.'/other.txt'));
        $this->assertTrue(file_exists($d.'/T/a.bin'), 'the whole list is refused');
        $this->assertMatches('/refused list aa0003\.list: file line outside the base path\n$/', $log);
    }

    /** A torrent name that ends the base path with a line break shifts the tail: the writer refuses it. */
    public function testUC04LineBreakInBasePathIsRefusedByTheWriter(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/other.txt', 'precious');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T'."\n".$d, '1', '1', '104', 'aa0004');
        $log = $this->work($tree);
        $this->say('UC04', 'torrent base path containing a line break', $d, $event, $log);
        $this->assertSame(null, $event['list']);
        $this->assertFalse($event['tmpLeft'], 'the lines gathered for the refused torrent are dropped');
        $this->assertSame(['T/a.bin', 'other.txt'], $this->files($d));
    }

    /** A trailing carriage return would make the worker delete a differently named sibling file. */
    public function testUC05CarriageReturnInFileNameDoesNotHitTheSibling(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/foo', 'sibling'); $this->put($d.'/T/foo'."\r", 'cr');
        $event = $this->erase($tree, [$d.'/T/foo'."\r"], $d.'/T', '1', '1', '105', 'aa0005');
        $log = $this->work($tree);
        $this->say('UC05', 'file name ending in a carriage return next to a plain sibling', $d, $event, $log);
        $this->assertTrue(file_exists($d.'/T/foo'));
        $this->assertMatches('/refused list aa0005\.list: empty line or carriage return\n$/', $log);
    }

    /** A second torrent folder whose name starts with the first one's name is not inside it. */
    public function testUC06SiblingFolderSharingTheNamePrefixIsNotInsideTheBase(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/T-seed/b.bin', 'other torrent');
        $event = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/extra'."\n".$d.'/T-seed/b.bin'], $d.'/T', '1', '1', '106', 'aa0006');
        $log = $this->work($tree);
        $this->say('UC06', 'extra line under a sibling folder that shares the name prefix', $d, $event, $log);
        $this->assertSame(['T-seed/b.bin', 'T/a.bin'], $this->files($d));
        $this->assertMatches('/file line outside the base path\n$/', $log);
    }

    /** A backslash in a torrent name stays a backslash: the right file is removed, nothing else. */
    public function testUC07BackslashInTorrentNameIsKeptLiteral(): void
    {
        [$tree, $d] = $this->fixture();
        $name = 'we\\ird\\nname.iso';
        $this->put($d.'/'.$name, 'x'); $this->put($d.'/we', 'bystander'); $this->put($d.'/ird', 'bystander');
        $event = $this->erase($tree, [$d.'/'.$name], $d.'/'.$name, '0', '1', '107', 'aa0007');
        $log = $this->work($tree);
        $this->say('UC07', 'torrent name containing backslash sequences', $d, $event, $log);
        $this->assertSame("$d/$name\n$d/$name\n0\n1\n", $event['list']);
        $this->assertSame(['ird', 'we'], $this->files($d));
    }

    /** A list cut short by a crash (no tail) deletes nothing. */
    public function testUC08ListCutShortByACrashDeletesNothing(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/T/b.bin', 'b');
        $this->put($tree.'/settings/erasedata/cut008.list', $d."/T/a.bin\n".$d."/T/b.bin\n".$d."/T/b.bin\n".$d."/T/a.bin\n");
        $log = $this->work($tree);
        $this->say('UC08', 'list file truncated before the tail was written', $d, ['list' => null, 'tmpLeft' => false], $log);
        $this->assertSame(['T/a.bin', 'T/b.bin'], $this->files($d));
        $this->assertMatches('/refused list cut008\.list: malformed tail\n$/', $log);
    }

    /** Two torrents removed together: the malformed list is refused, the ordinary one still cleans up. */
    public function testUC09MalformedListDoesNotBlockAnOrdinaryRemovalInTheSamePass(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/other.txt', 'precious'); $this->put($d.'/U/c.bin', 'c');
        $bad = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/extra'."\n".$d.'/other.txt'], $d.'/T', '1', '1', '109', 'bad009');
        $good = $this->erase($tree, [$d.'/U/c.bin'], $d.'/U', '1', '1', '110', 'ok0009');
        $log = $this->work($tree);
        $this->say('UC09', 'one malformed and one ordinary removal in the same worker pass', $d, $bad, $log);
        $this->assertSame(['T/a.bin', 'other.txt'], $this->files($d));
        // One line per list; the worker reads the lists in directory order, so compare them sorted.
        $this->assertSame(["erasedata: ok0009.list done; kept 0 shared file(s)",
            'erasedata: refused list bad009.list: file line outside the base path'], $this->sortedLines($log));
        $this->assertSame($d."/U/c.bin\n".$d."/U\n1\n1\n", $good['list']);
    }

    /** With forced deletion enabled in the plugin settings, a base that climbs out of the folder is refused. */
    public function testUC10ForcedDeletionWithBaseClimbingOutIsRefused(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/keep/important.db', 'precious');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T/..', '1', '2', '111', 'aa0010');
        $log = $this->work($tree, true);
        $this->say('UC10', 'forced deletion enabled, base path with a dot-dot element', $d, $event, $log);
        $this->assertSame(['T/a.bin', 'keep/important.db'], $this->files($d));
        $this->assertMatches('/refused list aa0010\.list: unusable base path\n$/', $log);
    }

    /** An empty list file (a writer that died at once) deletes nothing and is cleared away. */
    public function testUC11EmptyListFileDeletesNothing(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a');
        $this->put($tree.'/settings/erasedata/empty11.list', '');
        $log = $this->work($tree);
        $this->say('UC11', 'empty list file left by a writer that died at once', $d, ['list' => null, 'tmpLeft' => false], $log);
        $this->assertSame(['T/a.bin'], $this->files($d));
        $this->assertMatches('/refused list empty11\.list: no file lines\n$/', $log);
        $this->assertFalse(file_exists($tree.'/settings/erasedata/empty11.list'));
    }

    /** A second scheduler pass after a removal finds nothing to do and logs nothing. */
    public function testUC12SecondWorkerPassIsIdempotent(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/other/keep.bin', 'k');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T', '1', '1', '112', 'aa0012');
        $first = $this->work($tree);
        $second = $this->work($tree);
        $this->say('UC12', 'worker run twice after one removal', $d, $event, $first.$second);
        $this->assertSame(['other/keep.bin'], $this->files($d));
        $this->assertSame("erasedata: aa0012.list done; kept 0 shared file(s)\n", $first);
        $this->assertSame('', $second);
    }

    /** A list entry that is itself a symlink: the link is removed, the file it points to stays. */
    public function testUC13SymlinkedEntryRemovesTheLinkNotTheTarget(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/elsewhere/precious.db', 'precious'); $this->put($d.'/T/a.bin', 'a');
        symlink($d.'/elsewhere/precious.db', $d.'/T/link.bin');
        $event = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/link.bin'], $d.'/T', '1', '1', '113', 'aa0013');
        $log = $this->work($tree);
        $this->say('UC13', 'torrent folder holding a symlink to a file of another folder', $d, $event, $log);
        $this->assertSame(['elsewhere/precious.db'], $this->files($d));
        $this->assertFalse(is_link($d.'/T/link.bin'));
    }

    /** A second loaded torrent on the same save path keeps its file; the rest of the first is removed. */
    public function testUC14CrossSeedOnTheSameSavePathKeepsTheSharedFile(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/T/b.bin', 'b');
        $event = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/b.bin'], $d.'/T', '1', '1', '114', 'aa0014');
        $log = $this->work($tree, false, $this->twin($d.'/T', ['a.bin' => 1, 'c.bin' => 3]));
        $this->say('UC14', 'cross-seed on the same save path, one file shared', $d, $event, $log);
        $this->assertSame(['T/a.bin'], $this->files($d));
        $this->assertSame("erasedata: aa0014.list done; kept 1 shared file(s)\n", $log);
    }

    /** rTorrent not answering ends the pass and keeps the list; the next pass removes the data. */
    public function testUC15RtorrentNotAnsweringKeepsTheListAndTheDataUntilItDoes(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T', '1', '1', '115', 'aa0015');
        $log = $this->work($tree, false, [['fault' => true]]);
        $this->say('UC15', 'rTorrent does not answer during the pass', $d, $event, $log);
        $this->assertSame(['T/a.bin'], $this->files($d));
        $this->assertTrue(file_exists($tree.'/settings/erasedata/aa0015.list'), 'the list stays queued');
        $this->assertSame("erasedata: aa0015.list deferred; cannot tell which files are still used\n", $log);
        $next = $this->work($tree);
        $this->assertSame([], $this->files($d));
        $this->assertSame("erasedata: aa0015.list done; kept 0 shared file(s)\n", $next);
    }

    /** Forced deletion with a shared file falls back to the listed files: the folder and the twin's file stay. */
    public function testUC16ForcedDeletionFallsBackWhenAFileIsShared(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/T/b.bin', 'b'); $this->put($d.'/T/unlisted.txt', 'u');
        $event = $this->erase($tree, [$d.'/T/a.bin', $d.'/T/b.bin'], $d.'/T', '1', '2', '116', 'aa0016');
        $log = $this->work($tree, true, $this->twin($d.'/T', ['a.bin' => 1, 'c.bin' => 3]));
        $this->say('UC16', 'forced deletion enabled, one file shared with a loaded torrent', $d, $event, $log);
        $this->assertSame(['T/a.bin', 'T/unlisted.txt'], $this->files($d));
        $this->assertSame("erasedata: aa0016.list done; kept 1 shared file(s)\n", $log);
    }

    /** Forced deletion with nothing shared removes the folder, and a symlink inside it is removed, not followed. */
    public function testUC17ForcedDeletionRemovesTheFolderWithoutFollowingSymlinks(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/T/unlisted.txt', 'u'); $this->put($d.'/elsewhere/precious.db', 'precious');
        symlink($d.'/elsewhere', $d.'/T/link');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T', '1', '2', '117', 'aa0017');
        $log = $this->work($tree, true);
        $this->say('UC17', 'forced deletion, nothing shared, a symlink to another folder inside', $d, $event, $log);
        $this->assertSame(['elsewhere/precious.db'], $this->files($d));
        $this->assertFalse(file_exists($d.'/T'));
        $this->assertSame("erasedata: aa0017.list done; kept 0 shared file(s)\n", $log);
    }

    /** A list whose hash is loaded again (the removal was undone) is dropped and its data is kept. */
    public function testUC18ListOfAReloadedTorrentIsWithdrawnAndTheDataKept(): void
    {
        [$tree, $d] = $this->fixture();
        $hash = str_repeat('ab', 20);
        $this->put($d.'/T/a.bin', 'a');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T', '1', '1', '118', $hash);
        $log = $this->work($tree, false, [[strtoupper($hash), $d.'/T', '1', '1']]);
        $this->say('UC18', 'the same hash is loaded again before the worker runs', $d, $event, $log);
        $this->assertSame(['T/a.bin'], $this->files($d));
        $this->assertFalse(file_exists($tree.'/settings/erasedata/'.$hash.'.list'), 'the list is retired');
        $this->assertSame("erasedata: $hash.list withdrawn; download is loaded again, data kept\n", $log);
    }

    /** A pass that cannot decide stops at the first list: the other list is not touched and nothing is logged for it. */
    public function testUC19UndecidedListEndsThePassBeforeTheNextList(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a'); $this->put($d.'/U/c.bin', 'c');
        $first = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T', '1', '1', '119', 'aa0019');
        $this->erase($tree, [$d.'/U/c.bin'], $d.'/U', '1', '1', '120', 'bb0019');
        $log = $this->work($tree, false, [['fault' => true]]);
        $this->say('UC19', 'two queued removals while rTorrent does not answer', $d, $first, $log);
        $this->assertSame(['T/a.bin', 'U/c.bin'], $this->files($d));
        $this->assertSame(1, count($this->sortedLines($log)), 'the pass stops after one undecided list');
        $this->assertMatches('/^erasedata: (aa|bb)0019\.list deferred; cannot tell which files are still used\n$/', $log);
        $this->assertTrue(file_exists($tree.'/settings/erasedata/aa0019.list') && file_exists($tree.'/settings/erasedata/bb0019.list'));
    }

    /** A list that stays queued is reported once, not on every 15 s pass; the marker goes away with the list. */
    public function testUC20QueuedListIsReportedOnceNotOnEveryPass(): void
    {
        [$tree, $d] = $this->fixture();
        $this->put($d.'/T/a.bin', 'a');
        $event = $this->erase($tree, [$d.'/T/a.bin'], $d.'/T', '1', '1', '121', 'aa0020');
        $first = $this->work($tree, false, [['fault' => true]]);
        $second = $this->work($tree, false, [['fault' => true]]);
        $third = $this->work($tree);
        $this->say('UC20', 'rTorrent silent for two passes, then back', $d, $event, $first.$second.$third);
        $this->assertSame("erasedata: aa0020.list deferred; cannot tell which files are still used\n", $first);
        $this->assertSame('', $second, 'the same state is not logged again');
        $this->assertSame("erasedata: aa0020.list done; kept 0 shared file(s)\n", $third);
        $this->assertSame([], $this->files($d));
        $this->assertFalse(file_exists($tree.'/settings/erasedata/aa0020.list.noted'), 'the marker leaves with the list');
    }

    /**
     * rTorrent's answers for one other loaded torrent whose files sit under $directory: the
     * download row, its file size string, then the path of every file whose size matches a one-byte list file.
     *
     * @param array<string,int> $files file name => size in bytes
     * @return array<int,array<int,string>>
     */
    private function twin(string $directory, array $files): array
    {
        $hash = str_repeat('B', 40);
        $sizes = '';
        $paths = [];
        foreach ($files as $name => $size) {
            $sizes .= $size.'/';
            if ($size === 1) {
                $paths[] = $name;
            }
        }
        return [[$hash, $directory, (string) count($files), (string) array_sum($files)], [$hash, $sizes], $paths];
    }

    /** @return string[] the non-empty lines of a log, sorted */
    private function sortedLines(string $log): array
    {
        $lines = array_values(array_filter(explode("\n", $log), 'strlen'));
        sort($lines);
        return $lines;
    }

    /** @return array{0:string,1:string} worker tree and a fresh data directory */
    private function fixture(): array
    {
        $tree = $this->tempDir;
        $this->pmssEnsureDir($tree.'/plugins/erasedata');
        $this->pmssEnsureDir($tree.'/settings/erasedata');
        foreach (['update.php', 'listGuard.php', 'shared.php', 'fin.sh'] as $file) {
            $source = $this->pmssRepoPath('etc/skel/www/rutorrent/plugins/erasedata/'.$file);
            // A file that is absent before the change is replaced by an empty script; the worker then fails, which the cases show.
            $this->put($tree.'/plugins/erasedata/'.$file, is_file($source) ? (string) file_get_contents($source) : '<?php');
        }
        chmod($tree.'/plugins/erasedata/fin.sh', 0755);
        // rTorrent is scripted: an empty library unless a case passes answers to work().
        $this->put($tree.'/php/xmlrpc.php', $this->pmssReadRepoFile('scripts/lib/tests/fixtures/erasedataRtorrentStub.php'));
        // Stub of the ruTorrent helpers update.php requires; everything else is the shipped worker.
        $this->put($tree.'/php/util.php', <<<'PHP'
<?php
function getPluginConf($name) { return '$enableForceDeletion = '.(getenv('ERASEDATA_FORCE') ? 'true' : 'false').'; $erasedebug_enabled = false;'; }
function getSettingsPath() { return getenv('ERASEDATA_SETTINGS'); }
function toLog($str) { file_put_contents(getenv('ERASEDATA_LOG'), $str."\n", FILE_APPEND); }
PHP);
        $d = $tree.'/data';
        $this->pmssEnsureDir($d);
        return [$tree, $d];
    }

    private function put(string $path, string $content): void { $this->pmssWriteFile($path, $content); }

    /**
     * One on-erase event as rTorrent runs it: a printf per file path (init.php, rTorrent 0.16 writer), then fin.sh.
     *
     * @return array{rc:int,list:?string,tmpLeft:bool}
     */
    private function erase(string $tree, array $paths, string $base, string $multi, string $mode, string $pid, string $hash): array
    {
        $profile = $tree.'/settings/erasedata';
        foreach ($paths as $path) {
            $this->pmssExecArgvCommand(['sh', '-c', 'printf \'%s\\n\' "$0" >> "$1/$2.tmp"', $path, $profile, $pid]);
        }
        $result = $this->pmssExecArgvCommand([$tree.'/plugins/erasedata/fin.sh', $profile, $pid, $hash, $base, $multi, $mode]);
        // The writer renames in the background; a refusal never creates the list, so wait the same short time.
        $list = $profile.'/'.$hash.'.list';
        for ($i = 0; $i < 20 && !file_exists($list); $i++) {
            usleep(100000);
        }
        return ['rc' => $result['rc'], 'list' => is_file($list) ? (string) file_get_contents($list) : null,
            'tmpLeft' => file_exists($profile.'/'.$pid.'.tmp')];
    }

    /**
     * One scheduler pass of the real worker; returns what it logged.
     *
     * @param array $rpc the answers rTorrent gives, one per request in order (see the stub); none means an empty library
     */
    private function work(string $tree, bool $force = false, array $rpc = []): string
    {
        $log = $tree.'/worker.log';
        @unlink($log);
        $env = ['ERASEDATA_SETTINGS' => $tree.'/settings', 'ERASEDATA_LOG' => $log, 'ERASEDATA_RPC' => json_encode($rpc)];
        if ($force) {
            $env['ERASEDATA_FORCE'] = '1';
        }
        $result = $this->pmssExecArgvCommand([PHP_BINARY, $tree.'/plugins/erasedata/update.php'], $env);
        $this->assertSame(0, $result['rc'], $result['output']);
        return is_file($log) ? (string) file_get_contents($log) : '';
    }

    /** Sorted relative paths of the regular files left under a directory. */
    private function files(string $dir): array
    {
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $found[] = substr($file->getPathname(), strlen($dir) + 1);
            }
        }
        sort($found);
        return $found;
    }

    /** Transcript lines for acceptance records: what the writer made, what the worker logged, what is left. */
    private function say(string $id, string $title, string $dir, array $event, string $log): void
    {
        $show = static function ($text): string { return addcslashes((string) $text, "\0..\37\177\\"); };
        $lines = ['journey: '.$title, 'writer rc: '.($event['rc'] ?? 'n/a'),
            'list written: '.(isset($event['list']) ? $show(str_replace($dir, '$D', $event['list'])) : 'none (refused or absent)'),
            'writer temp file left: '.(!empty($event['tmpLeft']) ? 'yes' : 'no'),
            'worker log: '.($log === '' ? '(empty)' : $show(str_replace($dir, '$D', $log))),
            'files left: '.$show(implode(' | ', $this->files($dir)))];
        fwrite(STDOUT, "[CASE $id BEGIN]\n");
        foreach ($lines as $line) {
            fwrite(STDOUT, "[CASE $id] $line\n");
        }
        fwrite(STDOUT, "[CASE $id END]\n");
    }
}
