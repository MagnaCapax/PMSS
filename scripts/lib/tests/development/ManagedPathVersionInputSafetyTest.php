<?php
/** Guard completion-marker inputs in scripts/lib/update/managedPath.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class ManagedPathVersionInputSafetyTest extends TestCase
{
    /** Keep every read and publication in memory, retaining the real marker controller. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('ManagedVersionInputFixture', ['observe']).<<<'PHP'
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['contents'], 'read'); }
function pmssWriteManagedPathFile(...$args) { return observe(['write', $args], $GLOBALS['writeResult'], 'write'); }
function collect($path, $contents, $writeResult = true, $readFailure = null, $writeFailure = null) {
    $GLOBALS['events'] = [];
    $GLOBALS['contents'] = $contents;
    $GLOBALS['faults'] = ['read' => $readFailure, 'write' => $writeFailure];
    $GLOBALS['writeResult'] = $writeResult;
    $logs = [];
    $logger = static function ($line) use (&$logs) { $logs[] = $line; };
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssWriteCompletedVersionMarker',
        [$path, '/fixture/version.completed', $logger]);
    $events = $GLOBALS['events'];
    // Closures cannot be serialized; assert exact callback forwarding before projecting it.
    foreach ($events as &$event) {
        if ($event[0] === 'write') $event[1][3] = $event[1][3] === $logger;
    }
    return [$result, $events, $logs, $caught === ($readFailure ?? $writeFailure)];
}
PHP;
    }

    public function testMalformedSourcesNeverPublishCompletion(): void
    {
        $cases = $expected = [];
        $warning = '[WARN] Cannot write completed version marker: version file missing or empty at ';
        foreach (['', "\0", "\0/fixture/version", "/fixture/ver\0sion", "/fixture/version\0"] as $path) {
            $cases[] = [$path, 'must not be read'];
            $expected[] = [false, [], [$warning.$path], true];
        }
        foreach ([false, '', " \t\r\n", "\0", "\0git/main", "git/ma\0in", "git/main\0", "git/main\n\0"] as $contents) {
            $cases[] = ['/fixture/version', $contents];
            $expected[] = [false, [['read', '/fixture/version']], [$warning.'/fixture/version'], true];
        }
        $script = $this->fixture().$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/update/managedPath.php', 'ManagedVersionInputFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) $rows[] = collect(...$case);
echo json_encode($rows);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testValidSourcesRetainBytesWriteResultsAndThrowables(): void
    {
        $cases = $expected = [];
        $write = static function (string $contents): array {
            return ['write', ['/fixture/version.completed', $contents."\n", 'completed version marker', true, null, null, 0644]];
        };
        foreach (['/fixture/version', 'version', '/fixture/with spaces', "/fixture/quote'", "/fixture/line\n"] as $path) {
            foreach ([true, false] as $result) {
                $cases[] = [$path, " \tgit/main\r\n", $result];
                $expected[] = [$result, [['read', $path], $write('git/main')], [], true];
            }
        }
        foreach (['0', "release:fixture\nsecond-line"] as $contents) {
            $cases[] = ['/fixture/version', $contents];
            $expected[] = [true, [['read', '/fixture/version'], $write($contents)], [], true];
        }
        for ($kind = 0; $kind < 2; $kind++) {
            $expected[] = [null, [['read', '/fixture/version']], [], true];
            $expected[] = [null, [['read', '/fixture/version'], $write('git/main')], [], true];
        }
        $script = $this->fixture().$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/update/managedPath.php', 'ManagedVersionInputFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) $rows[] = collect(...$case);
foreach ([new \RuntimeException('fixture'), new \Error('fixture')] as $failure) {
    $rows[] = collect('/fixture/version', 'git/main', true, $failure);
    $rows[] = collect('/fixture/version', 'git/main', true, null, $failure);
}
echo json_encode($rows);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
