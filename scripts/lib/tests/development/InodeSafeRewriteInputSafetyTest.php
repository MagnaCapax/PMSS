<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/pathSafety.php';

/** Corrupt rewrite paths must be refused before probing or mutating any file. */
class InodeSafeRewriteInputSafetyTest extends LibraryFixtureTestCase
{
    public function testNulInputsSkipFilesystemAccessAndRewriteCallback(): void
    {
        $this->assertSame(array_fill(0, 15, [false, false]), $this->pmssRunInlinePhpJson(
            $this->pmssLibraryFixture('InodeSafeRewriteInputFixture', ['scripts/lib/runtime/filesystem.php', 'scripts/lib/pathSafety.php'], <<<'PHP'
function clearstatcache($clear, $path) { throw new \RuntimeException('unexpected filesystem access'); }
PHP
            ).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$invalid = ["\0", "\0/fixture/state", "/fixture/sta\0te", "/fixture/state\0", "/fixture/state\0suffix"];
foreach ($invalid as $value) {
    foreach ([[$value, '/fixture/state'], ['/fixture', $value], [$value, $value]] as [$root, $path]) {
        $called = false;
        $result = pmssInodeSafeRewriteRegularFile($root, $path, static function () use (&$called) {
            $called = true;
            return 'replacement';
        });
        $rows[] = [$result, $called];
    }
}
PHP)));
    }

    public function testValidRewritesRetainBytesInodeAndMetadata(): void
    {
        $root = $this->pmssMakeTempDir('pmss-inode-rewrite-input-');
        $path = $this->pmssWriteFile($root.'/state with spaces.dat', 'original payload');
        $identity = stat($path);
        // Unchanged, shorter, empty and binary payloads keep the same opened inode.
        foreach (['original payload', 'short', '', "binary\0payload", 'longer replacement payload'] as $replacement) {
            $before = file_get_contents($path);
            $seen = null;
            $this->assertTrue(\pmssInodeSafeRewriteRegularFile($root, $path,
                static function (string $raw) use (&$seen, $replacement): string {
                    $seen = $raw;
                    return $replacement;
                }));
            $this->assertSame($before, $seen);
            $this->assertSame($replacement, file_get_contents($path));
            clearstatcache(true, $path);
            $this->pmssAssertArraySubsetSame(array_intersect_key($identity,
                array_flip(['dev', 'ino', 'uid', 'gid', 'mode'])), stat($path));
        }
    }

    /** The file is replaced by another one right after it was opened: neither may be rewritten. */
    public function testFileReplacedWhileOpenIsNotRewritten(): void
    {
        $root = $this->pmssMakeTempDir('pmss-inode-rewrite-replaced-');
        foreach (['state' => 'opened', 'other' => 'replacement'] as $name => $content) $this->pmssWriteFile($root.'/'.$name, $content);
        $this->assertSame([false, false, 'replacement', 'opened'], $this->pmssRunInlinePhpJson(
            $this->pmssLibraryFixture('InodeSafeRewriteReplacedFixture', ['scripts/lib/runtime/filesystem.php', 'scripts/lib/pathSafety.php'], <<<'PHP'
function fopen($path, $mode) {
    $handle = \fopen($path, $mode);
    \rename($path, $path.'.opened');
    \rename(\dirname($path).'/other', $path);
    return $handle;
}
PHP
            ).'$root = '.var_export($root, true).';'.<<<'PHP'
$called = false;
$result = pmssInodeSafeRewriteRegularFile($root, $root.'/state', static function () use (&$called) {
    $called = true;
    return 'rewritten';
});
echo json_encode([$result, $called, file_get_contents($root.'/state'), file_get_contents($root.'/state.opened')]);
PHP));
    }

    public function testRefusedReplacementLeavesOriginalFileIntact(): void
    {
        $root = $this->pmssMakeTempDir('pmss-inode-rewrite-refusal-');
        $path = $this->pmssWriteFile($root.'/state.dat', 'unchanged');
        foreach ([null, false, 0, [], new \stdClass()] as $replacement) {
            $this->assertFalse(\pmssInodeSafeRewriteRegularFile($root, $path,
                self::pmssMakeCallbacks(['rewrite' => $replacement])['rewrite']));
            $this->assertSame('unchanged', file_get_contents($path));
        }
    }
}
