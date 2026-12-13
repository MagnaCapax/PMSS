<?php
/** Verify CLI entrypoint path matcher evidence without filesystem access or script execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeCliPathMatcherSafetyTest extends TestCase
{
    public function testOnlyNativeNoMatchMayReachRelativePathValidation(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([false, null, true, '0', '1', 0.0, 1.0, -1, 2, [], new \stdClass()] as $index => $result) {
    $GLOBALS['matchResult'] = $result;
    foreach (['util/target.php', "util\\target.php", "util/target\n.php", "util/target\0.php"] as $path) {
        if (operationObserve(__NAMESPACE__.'\\pmssCliEntrypointRelativePathIsSafe', [$path])
            !== [false, ['match']]) $failures[] = [$index, $path];
    }
}
echo json_encode($failures);
PHP));
    }

    public function testMatcherFailureStopsResolutionBeforeAnyPathProbe(): void
    {
        $this->assertSame([null, 'Unsafe CLI entrypoint relative path', ['match']],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matchResult'] = false;
[[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
    [__NAMESPACE__.'\\pmssCliEntrypointScriptResolve', ['/fixture/base', 'util/target.php']]);
echo json_encode([$result, $caught === null ? null : $caught->getMessage(), $events]);
PHP));
    }

    public function testNativeMatchingRetainsPathGrammarAndShortCircuitOrder(): void
    {
        $cases = [
            ['', false, []], ['/target.php', false, []],
            ['target.php', true, ['match', 'relative']],
            ['util/nested-name_1.php', true, ['match', 'relative']],
            ["util/two words' file.php", true, ['match', 'relative']],
            ['../target.php', false, ['match', 'relative']],
            ['util/../target.php', false, ['match', 'relative']],
            ['util/./target.php', false, ['match', 'relative']],
            ['util//target.php', false, ['match', 'relative']],
            ['util/target.php/', false, ['match', 'relative']],
            ["util\\target.php", false, ['match']], ["util/target\r.php", false, ['match']],
            ["util/target\n.php", false, ['match']], ["util/target\0.php", false, ['match']],
        ];
        $expected = [];
        foreach ($cases as [, $valid, $events]) $expected[] = [$valid, $events];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$paths = '.var_export(array_column($cases, 0), true).';'.<<<'PHP'
$rows = [];
foreach ($paths as $path) $rows[] = operationObserve(__NAMESPACE__.'\\pmssCliEntrypointRelativePathIsSafe', [$path]);
echo json_encode($rows);
PHP));
    }

    public function testNativeNoMatchRetainsResolvedPathBytesAndProbeOrder(): void
    {
        $this->assertSame(["/fixture/base/util/two words' file.php", ['match', 'relative',
            ['realpath', '/fixture/base'], ['directory', '/fixture/base'],
            ['realpath', "/fixture/base/util/two words' file.php"],
            ['file', "/fixture/base/util/two words' file.php"]]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matchResult'] = 0;
echo json_encode(operationObserve(__NAMESPACE__.'\\pmssCliEntrypointScriptResolve',
    ['/fixture/base', "util/two words' file.php"]));
PHP));
    }

    public function testMatcherThrowablesRetainIdentityAndStopLaterProbes(): void
    {
        $this->assertSame(array_fill(0, 4, [null, true, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['pmssCliEntrypointRelativePathIsSafe', 'pmssCliEntrypointScriptResolve'] as $function) {
    foreach (caseKinds(['match' => 'path matcher fault']) as $kind) {
        $arguments = $function === 'pmssCliEntrypointScriptResolve'
            ? ['/fixture/base', 'util/target.php'] : ['util/target.php'];
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\'.$function, $arguments]);
        $rows[] = [$result, $caught === $GLOBALS['faults']['match'], $events];
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/runtime/cli.php matching and resolution; use the real lexical path rules. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('RuntimeCliPathMatcherFixture',
            ['observe', 'operationObserve', 'caseKinds', 'warningsThrow'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/pathSafety.php'), true).';'.<<<'PHP'
class RuntimeException extends \RuntimeException {}
function preg_match($pattern, $subject) {
    observe('match');
    return array_key_exists('matchResult', $GLOBALS) ? $GLOBALS['matchResult'] : \preg_match($pattern, $subject);
}
function pmssPathRelativeStringIsSafe($path) {
    observe('relative');
    return \pmssPathRelativeStringIsSafe($path);
}
function realpath($path) { observe(['realpath', $path]); return $path; }
function is_dir($path) { observe(['directory', $path]); return true; }
function is_file($path) { observe(['file', $path]); return true; }
warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/cli.php', 'RuntimeCliPathMatcherFixture');
    }
}
