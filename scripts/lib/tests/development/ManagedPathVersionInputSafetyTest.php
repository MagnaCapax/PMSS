<?php
/** Guard completion-marker inputs in scripts/lib/update/managedPath.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ManagedPathVersionInputSafetyTest extends TestCase
{
    /** Keep every read and publication in memory, retaining the real marker controller. */
    private function fixture(): string
    {
        return 'namespace ManagedVersionInputFixture; require_once '
            .var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function file_get_contents($path) {
    $GLOBALS['events'][] = ['read', $path];
    if ($GLOBALS['readFailure'] !== null) throw $GLOBALS['readFailure'];
    return $GLOBALS['contents'];
}
function pmssWriteManagedPathFile(...$args) {
    $GLOBALS['events'][] = ['write', $args];
    if ($GLOBALS['writeFailure'] !== null) throw $GLOBALS['writeFailure'];
    return $GLOBALS['writeResult'];
}
function collect($path, $contents, $writeResult = true, $readFailure = null, $writeFailure = null) {
    $GLOBALS['events'] = [];
    $GLOBALS['contents'] = $contents;
    $GLOBALS['readFailure'] = $readFailure;
    $GLOBALS['writeFailure'] = $writeFailure;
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
        $script = $this->fixture().$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/update/managedPath.php', 'ManagedVersionInputFixture');
        $script .= <<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture/version", "/fixture/ver\0sion", "/fixture/version\0"] as $path) {
    $rows[] = collect($path, 'must not be read');
}
foreach ([false, '', " \t\r\n", "\0", "\0git/main", "git/ma\0in", "git/main\0", "git/main\n\0"] as $contents) {
    $rows[] = collect('/fixture/version', $contents);
}
echo json_encode($rows);
PHP;
        $expected = [];
        $warning = '[WARN] Cannot write completed version marker: version file missing or empty at ';
        foreach (['', "\0", "\0/fixture/version", "/fixture/ver\0sion", "/fixture/version\0"] as $path) {
            $expected[] = [false, [], [$warning.$path], true];
        }
        for ($case = 0; $case < 8; $case++) {
            $expected[] = [false, [['read', '/fixture/version']], [$warning.'/fixture/version'], true];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testValidSourcesRetainBytesWriteResultsAndThrowables(): void
    {
        $script = $this->fixture().$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/update/managedPath.php', 'ManagedVersionInputFixture');
        $script .= <<<'PHP'
$rows = [];
foreach (['/fixture/version', 'version', '/fixture/with spaces', "/fixture/quote'", '/fixture/line'."\n"] as $path) {
    foreach ([true, false] as $writeResult) $rows[] = collect($path, " \tgit/main\r\n", $writeResult);
}
foreach (['0', "release:fixture\nsecond-line"] as $contents) $rows[] = collect('/fixture/version', $contents);
foreach ([new \RuntimeException('fixture'), new \Error('fixture')] as $failure) {
    $rows[] = collect('/fixture/version', 'git/main', true, $failure);
    $rows[] = collect('/fixture/version', 'git/main', true, null, $failure);
}
echo json_encode($rows);
PHP;
        $expected = [];
        $write = static function (string $contents): array {
            return ['write', ['/fixture/version.completed', $contents."\n", 'completed version marker', true, null, null, 0644]];
        };
        foreach (['/fixture/version', 'version', '/fixture/with spaces', "/fixture/quote'", "/fixture/line\n"] as $path) {
            foreach ([true, false] as $result) $expected[] = [$result, [['read', $path], $write('git/main')], [], true];
        }
        foreach (['0', "release:fixture\nsecond-line"] as $contents) {
            $expected[] = [true, [['read', '/fixture/version'], $write($contents)], [], true];
        }
        for ($kind = 0; $kind < 2; $kind++) {
            $expected[] = [null, [['read', '/fixture/version']], [], true];
            $expected[] = [null, [['read', '/fixture/version'], $write('git/main')], [], true];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
