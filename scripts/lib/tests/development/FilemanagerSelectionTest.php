<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Actions on several selected entries act on entries of the current folder only. */
class FilemanagerSelectionTest extends TestCase
{
    /** Submit one form against a temporary home and return the message it leaves. */
    private function submit(string $home, string $path, array $post): string
    {
        $script = sprintf(
            <<<'PHP'
define('FM_EMBED', true);
$_SERVER = ['USER' => %s, 'HTTP_HOST' => 'localhost', 'PHP_SELF' => '/filemanager.php',
    'SCRIPT_NAME' => '/filemanager.php', 'REQUEST_URI' => '/filemanager.php', 'REQUEST_METHOD' => 'POST'];
$_SESSION = ['filemanager' => ['action_token' => str_repeat('a', 64)]];
$_GET = ['p' => %s]; $_POST = unserialize(base64_decode(%s)); $_FILES = $_REQUEST = [];
register_shutdown_function(function () { echo $_SESSION['filemanager']['message'] ?? ''; });
require %s;
PHP,
            var_export('../'.ltrim($home, '/'), true),
            var_export($path, true),
            var_export(base64_encode(serialize($post + ['action_token' => str_repeat('a', 64)])), true),
            var_export($this->pmssRepoPath('etc/skel/www/filemanager.php'), true)
        );
        $run = $this->pmssExecInlinePhp($script, [], '2>/dev/null');
        $this->assertSame(0, $run['rc'], $run['output']);
        return trim((string) $run['output']);
    }

    /** A home with an entry next to the opened folder, which the form is not about. */
    private function makeHome(): string
    {
        $home = $this->pmssMakeTempDir('pmss-fm-selection-');
        foreach (['outside.txt', 'outside/kept.txt', 'open/a.txt', 'open/sub/b.txt', 'to/.keep'] as $file) {
            $this->pmssWriteFile($home.'/'.$file, 'text of '.$file);
        }
        return $home;
    }

    public function testOnlyPlainNamesReachTheActions(): void
    {
        foreach (['../outside.txt', '../outside', 'sub/../../outside.txt', '/../outside.txt', 'sub/b.txt', '..', '.', '',
            "a.txt\0", ['a.txt']] as $value) {
            $label = json_encode($value);
            $home = $this->makeHome();
            $before = $this->listHome($home);
            foreach ([['delete' => '1'], ['zip' => '1'], ['tar' => '1']] as $action) {
                $message = $this->submit($home, 'open', ['group' => '1', 'file' => [$value]] + $action);
                $this->assertTrue(in_array($message, ['Error while deleting items', 'Archive not created'], true), $label.': '.$message);
                $this->assertSame($before, $this->listHome($home), key($action).' '.$label);
            }
            foreach ([[], ['move' => '1']] as $mode) {
                $message = $this->submit($home, 'open', ['file' => [$value], 'copy_to' => 'to', 'finish' => '1'] + $mode);
                $this->assertTrue(strpos($message, 'Error while') === 0, $label.': '.$message);
                $this->assertSame($before, $this->listHome($home), 'copy '.$label);
            }
        }
    }

    public function testPlainNamesKeepWorking(): void
    {
        foreach (['a b.txt', ' lead', 'trail ', 'back\\slash', '..hidden', 'a..b', "quote'\"", '-dash'] as $name) {
            $home = $this->makeHome();
            $this->pmssWriteFile($home.'/open/'.$name, 'text');
            $this->assertSame('Selected files and folders copied', $this->submit($home, 'open', ['file' => [$name], 'copy_to' => 'to', 'finish' => '1']), $name);
            $this->assertTrue(is_file($home.'/to/'.$name) && is_file($home.'/open/'.$name), $name);
            $this->assertSame('Selected files and folder deleted', $this->submit($home, 'to', ['group' => '1', 'delete' => '1', 'file' => [$name]]), $name);
            $this->assertSame('Selected files and folders moved', $this->submit($home, 'open', ['file' => [$name], 'copy_to' => 'to', 'finish' => '1', 'move' => '1']), $name);
            $this->assertTrue(is_file($home.'/to/'.$name) && !file_exists($home.'/open/'.$name), $name);
        }
    }

    public function testMixedSelectionActsOnItsPlainNamesAndReportsTheRest(): void
    {
        $home = $this->makeHome();
        $message = $this->submit($home, 'open', ['group' => '1', 'delete' => '1', 'file' => ['a.txt', '../outside.txt']]);
        $this->assertSame('Error while deleting items', $message);
        $this->assertTrue(!file_exists($home.'/open/a.txt') && is_file($home.'/outside.txt'));
    }

    public function testNothingSelectedIsStillReported(): void
    {
        $home = $this->makeHome();
        foreach ([['group' => '1', 'delete' => '1'], ['group' => '1', 'zip' => '1'], ['group' => '1', 'delete' => '1', 'file' => 'a.txt'],
            ['file' => [], 'copy_to' => 'to', 'finish' => '1']] as $post) {
            $this->assertSame('Nothing selected', $this->submit($home, 'open', $post), json_encode($post));
        }
        $this->assertTrue(is_file($home.'/open/a.txt'));
    }

    /** Every path below the home, in a fixed order. */
    private function listHome(string $home): array
    {
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $paths[] = substr($file->getPathname(), strlen($home));
        }
        sort($paths);
        return $paths;
    }
}
