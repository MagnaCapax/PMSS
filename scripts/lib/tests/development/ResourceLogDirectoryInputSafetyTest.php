<?php
/** Verify resource log directory refusal and path forwarding before file or command access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/runtime/commandShell.php';

class ResourceLogDirectoryInputSafetyTest extends TestCase
{
    public function testUnusableDirectoriesNeverReachPathChecksOrCommands(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture/resources", "/fixture/resources\0", "/fixture/re\0sources",
    "/fixture/resources\0suffix", " \0 ", "\0\0"] as $directory) {
    foreach (['fixtur01', 'www-data'] as $user) {
        $rows[] = operationObserve(__NAMESPACE__.'\\readDirectory', [$directory, $user, 1]);
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 16, [[null, ''], []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testUsableDirectoriesKeepPathsAndTailCommandBytes(): void
    {
        $directories = ['/fixture/resources', '/fixture/resources/', '/fixture/resources//',
            'relative/resources', '.', '/', ' spaced directory ', "\tresources\n"];
        $script = $this->fixture().'$directories = '.var_export($directories, true).';'.<<<'PHP'
$rows = [];
foreach ($directories as $directory) {
    foreach (['fixtur01', 'www-data'] as $user) {
        $rows[] = operationObserve(__NAMESPACE__.'\\readDirectory', [$directory, $user, 2]);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($directories as $directory) {
            foreach (['fixtur01', 'www-data'] as $user) {
                $path = rtrim($directory, '/').'/'.$user;
                $expected[] = [[$path, 'sample'], [
                    ['safe', $path, false, true], ['safe', $path, false, true], ['command', 'tail'],
                    ['capture', \pmssCommandArgvShellQuote(['/fixture/tail', '-n', '2', $path]), 5],
                ]];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testPathCheckRefusalsNeverResolveOrLaunchTail(): void
    {
        $directories = ['/fixture/resources', '/fixture/resources/', 'relative/resources', '.', '/'];
        $script = $this->fixture().'$directories = '.var_export($directories, true).';'.<<<'PHP'
$GLOBALS['safe'] = false;
$rows = [];
foreach ($directories as $directory) {
    $rows[] = operationObserve(__NAMESPACE__.'\\readDirectory', [$directory, 'fixtur01', 1]);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($directories as $directory) {
            $path = rtrim($directory, '/').'/fixtur01';
            $expected[] = [[null, ''], [['safe', $path, false, true], ['safe', $path, false, true]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/resources.php path probes, command lookup and capture without host I/O. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('ResourceLogDirectoryInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssPathTargetIsSafe($path, $directory, $parent) {
    return observe(['safe', $path, $directory, $parent], $GLOBALS['safe'], 'safe');
}
function pmssCommandPath($command) {
    return observe(['command', $command], '/fixture/'.$command, 'command');
}
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => " sample\n"], 'capture');
}
// Keep construction and both reader calls inside the shared observation boundary.
function readDirectory($directory, $user, $limit) {
    $stats = new resourceStatistics(['resource_dir' => $directory]);
    return [pmssResourceLogFilePath($directory, $user), $stats->getData($user, $limit)];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources.php', 'ResourceLogDirectoryInputFixture');
        return $script.<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$GLOBALS['safe'] = true;
PHP;
    }
}
