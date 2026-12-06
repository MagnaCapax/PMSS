<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Match only private temp fixtures; RPC replies are supplied in memory, never over a socket. */
class ErasedataMatcherTest extends TestCase
{
    public function testPlainSharedDistinctAndMissingFiles(): void
    {
        $root = $this->pmssMakeTempDir('pmss-erasedata-');
        $this->pmssWriteFiles($root, ['own' => 'data', 'other' => 'data']);
        foreach (['own' => true, 'other' => false, 'gone/child' => false] as $name => $shared) {
            $result = $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '1', '4'], [$hash, '4/'], [escaped($name)]];
$downloads = erasedataLoadedDownloads();
$sizes = null;
$claimed = erasedataClaimedFiles([$root.'/own', $root.'/missing'], $downloads, $sizes);
echo json_encode([array_keys($claimed), $GLOBALS['calls'], file_get_contents($root.'/own')]);
PHP
                , ['name' => $name]);
            $this->assertSame($shared ? [$root.'/own'] : [], $result[0]);
            $this->assertSame([1, 1, 1], array_column($result[1], 'count'));
            // The default view includes stopped/closed downloads; do not filter by d.is_open.
            $this->assertSame(['default', 'd.get_hash=', 'd.get_directory=', 'd.get_size_files=', 'd.get_size_bytes='],
                $result[1][0]['commands'][0]['params']);
            $this->assertSame('data', $result[2]);
        }
    }

    public function testSymlinksAndHardLinksKeepOnlyNamesStillUsed(): void
    {
        $root = $this->pmssMakeTempDir('pmss-erasedata-');
        $this->pmssWriteFile($root.'/own', 'data');
        $this->assertTrue(link($root.'/own', $root.'/hard'));
        $this->pmssWriteSymlinks($root, ['soft' => 'own']);
        $this->assertTrue(link($root.'/soft', $root.'/softHard'));
        // Removing a symlink name leaves its target; removing a different hard-link name is safe.
        foreach ([['own', 'own', true], ['own', 'hard', false], ['own', 'soft', true],
            ['soft', 'own', false], ['soft', 'soft', true], ['hard', 'own', false],
            ['soft', 'softHard', false], ['softHard', 'soft', false]] as [$own, $other, $keep]) {
            $result = $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '1', '4'], [$hash, '4/'], [escaped($other)]];
$sizes = null;
$claimed = erasedataClaimedFiles([$root.'/'.$own], erasedataLoadedDownloads(), $sizes);
echo json_encode(array_keys($claimed));
PHP
                , ['own' => $own, 'other' => $other]);
            $this->assertSame($keep ? [$root.'/'.$own] : [], $result);
        }
    }

    public function testSpecialCharactersRestoreExactBytesAndMissingNamesDefer(): void
    {
        $root = $this->pmssMakeTempDir('pmss-erasedata-');
        foreach (["'", '"', '\\', '&', '<', '>'] as $character) {
            $directory = $root.'/dir'.$character;
            $name = 'file'.$character;
            $this->pmssWriteFile($directory.'/'.$name, 'data');
            foreach ([true, false] as $exists) {
                $result = $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, escaped($directory), '1', '4'], [$hash, '4/'],
    [escaped($exists ? $name : 'missing'.$name)]];
$sizes = null;
echo json_encode(erasedataClaimedFiles([$directory.'/'.$name], erasedataLoadedDownloads(), $sizes));
PHP
                    , ['directory' => $directory, 'name' => $name, 'exists' => $exists]);
                $this->assertSame($exists ? [$directory.'/'.$name => true] : null, $result);
            }
        }
    }

    public function testFaultsAndMalformedAnswersNeverAuthorizeDeletion(): void
    {
        $root = $this->pmssMakeTempDir('pmss-erasedata-');
        $this->pmssWriteFile($root.'/own', 'data');
        $hash = str_repeat('A', 40);
        // Fault after a valid path batch must discard all tentative matches too.
        foreach ([null, ['fault' => true], [$hash], [$hash, $root, 'x', '4'],
            ['bad hash', $root, '1', '4']] as $answer) {
            $this->assertSame(null, $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [$answer];
echo json_encode(erasedataLoadedDownloads());
PHP
                , ['answer' => $answer]));
        }
        foreach ([null, ['fault' => true], [$hash], [$hash, '4/x/'], [$hash, '4'],
            [$hash, '4//'], [$hash, '-4/'], [$hash, '4/0/']] as $answer) {
            $this->assertSame(null, $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '1', '4'], $answer, $answer];
$sizes = null;
echo json_encode(erasedataClaimedFiles([$root.'/own'], erasedataLoadedDownloads(), $sizes));
PHP
                , ['answer' => $answer]));
        }
        foreach ([null, ['fault' => true], [], ['own', 'extra']] as $answer) {
            $this->assertSame(null, $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '1', '4'], [$hash, '4/'], $answer];
$sizes = null;
echo json_encode(erasedataClaimedFiles([$root.'/own'], erasedataLoadedDownloads(), $sizes));
PHP
                , ['answer' => $answer]));
        }
    }

    public function testSizesRefreshCacheAndBatchBoundaries(): void
    {
        $root = $this->pmssMakeTempDir('pmss-erasedata-');
        $this->pmssWriteFile($root.'/own', 'data');
        $result = $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '513', '2052'], [$hash, '4/'],
    [$hash, str_repeat('4/', 513)], array_fill(0, 256, 'own'), array_fill(0, 256, 'own'), ['own']];
$downloads = erasedataLoadedDownloads();
$sizes = null;
$claimed = erasedataClaimedFiles([$root.'/own'], $downloads, $sizes);
$firstCalls = array_column($GLOBALS['calls'], 'count');
// Three removals in one pass reuse the size inventory, while paths remain bounded.
for ($n = 0; $n < 3; $n++) {
    $GLOBALS['answers'] = [array_fill(0, 256, 'own'), array_fill(0, 256, 'own'), ['own']];
    erasedataClaimedFiles([$root.'/own'], $downloads, $sizes);
}
echo json_encode([array_keys($claimed), $firstCalls, array_column($GLOBALS['calls'], 'count')]);
PHP
        );
        $this->assertSame([$root.'/own'], $result[0]);
        $this->assertSame([1, 1, 1, 256, 256, 1], $result[1]);
        $this->assertSame(array_merge($result[1], [256, 256, 1, 256, 256, 1, 256, 256, 1]), $result[2]);
        // A one-file magnet can change size without changing its file count.
        $this->assertSame([$root.'/own' => true], $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '1', '4'], [$hash, '0/'], [$hash, '4/'], ['own']];
$sizes = null;
echo json_encode(erasedataClaimedFiles([$root.'/own'], erasedataLoadedDownloads(), $sizes));
PHP
        ));
    }

    public function testPrefilterFaultMidPassAndForceDirectoryGuard(): void
    {
        $root = $this->pmssMakeTempDir('pmss-erasedata-');
        $this->pmssWriteFile($root.'/own', 'data');
        $this->assertSame(null, $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '257', '1028'], [$hash, str_repeat('4/', 257)],
    array_fill(0, 256, 'own'), ['fault' => true]];
$sizes = null;
echo json_encode(erasedataClaimedFiles([$root.'/own'], erasedataLoadedDownloads(), $sizes));
PHP
        ));
        $this->assertSame([[], 2], $this->match($root, <<<'PHP'
$GLOBALS['answers'] = [[$hash, $root, '1', '9'], [$hash, '9/']];
$sizes = null;
$claimed = erasedataClaimedFiles([$root.'/own'], erasedataLoadedDownloads(), $sizes);
echo json_encode([$claimed, count($GLOBALS['calls'])]);
PHP
        ));
        $this->pmssWriteSymlinks($root, ['alias' => '.']);
        foreach (['' => true, 'relative' => true, $root => true, $root.'/child' => true,
            $root.'/alias/child' => true, $root.'-other' => false] as $directory => $under) {
            $this->assertSame($under, $this->match($root,
                'echo json_encode(erasedataDownloadsUnder($root, [[$directory, "1", "4"]]));',
                ['directory' => $directory]));
        }
    }

    /** The namespaced adapter mirrors the bundled decoder and records every RPC request. */
    private function match(string $root, string $body, array $variables = [])
    {
        $script = <<<'PHP'
namespace ErasedataMatcherFixture;
function getCmd($name) { return $name; }
function escaped($value) { return str_replace(['\\', '"'], ['\\\\', '\\"'], $value); }
class rXMLRPCCommand {
    public $command;
    public $params;
    function __construct($command, $params) { $this->command = $command; $this->params = $params; }
}
class rXMLRPCRequest {
    public $important = true;
    public $val = [];
    private $commands = [];
    function __construct($command = null) { if ($command) $this->commands[] = $command; }
    function addCommand($command) { $this->commands[] = $command; }
    function success() {
        if ($this->important) throw new \RuntimeException('RPC fault logging must be disabled');
        $GLOBALS['calls'][] = ['count' => count($this->commands), 'commands' => $this->commands];
        $answer = array_shift($GLOBALS['answers']);
        if ($answer === null || isset($answer['fault'])) return false;
        $this->val = $answer;
        return true;
    }
}
$GLOBALS['calls'] = [];
$hash = str_repeat('A', 40);
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/rutorrent/plugins/erasedata/shared.php',
            'ErasedataMatcherFixture');
        foreach (array_merge(['root' => $root], $variables) as $name => $value) {
            $script .= '$'.$name.' = '.var_export($value, true).';';
        }
        // The shared JSON helper rejects a JSON null, which is the expected answer when the matcher cannot tell.
        $output = trim($this->pmssRunInlinePhp($script.$body));
        $this->assertTrue($output !== '', 'Matcher child process produced no output');
        return json_decode($output, true);
    }
}
