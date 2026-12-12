<?php
/** Verify canonical path and probe evidence in scripts/lib/runtime/cli.php without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeCliResolutionEvidenceSafetyTest extends TestCase
{
    /** Intercept only acquisition; retain the real resolver, path rules and exception messages. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CliResolutionEvidenceFixture', ['operationObserve']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).'; require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
// The separately evaluated library keeps its namespace without inheriting outer imports.
class RuntimeException extends \RuntimeException {}
function realpath($path) {
    $GLOBALS['events'][] = ['realpath', $path];
    return $path === '/fixture/base' ? $GLOBALS['base'] : $GLOBALS['script'];
}
function is_dir($path) { $GLOBALS['events'][] = ['directory', $path]; return $GLOBALS['directory']; }
function is_file($path) { $GLOBALS['events'][] = ['file', $path]; return $GLOBALS['file']; }
function resolveObserve($base = '/fixture/base', $relative = 'util/target.php') {
    [[$result, $error], $events] = operationObserve('pmssTestingOperationMessageCapture',
        [__NAMESPACE__.'\\pmssCliEntrypointScriptResolve', [$base, $relative], \RuntimeException::class]);
    return [$error ?? $result, $events];
}
$base = '/fixture/canonical'; $script = '/fixture/canonical/util/target.php';
$directory = $file = true;
PHP;
        return $script.'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/cli.php', 'CliResolutionEvidenceFixture');
    }

    public function testMalformedCanonicalPathsStopBeforeProbesOrConversion(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('/fixture/canonical', static function ($containers, $stream) {
    $values = array_merge([null, false, true, 0, 1, 0.0, INF, NAN, '', "\0", "/fixture\0/path"], array_values($containers));
    $failures = [];
    foreach (['base', 'script'] as $stage) foreach ($values as $index => $value) {
        $GLOBALS['base'] = '/fixture/canonical'; $GLOBALS['script'] = '/fixture/canonical/util/target.php';
        $GLOBALS[$stage] = $value;
        $events = [['realpath', '/fixture/base']];
        if ($stage === 'script') $events = array_merge($events, [
            ['directory', '/fixture/canonical'], ['realpath', '/fixture/canonical/util/target.php']]);
        $message = $stage === 'base' ? 'Unsafe CLI entrypoint base directory' : 'Unable to resolve CLI entrypoint script';
        if (resolveObserve() !== [$message, $events]) $failures[] = [$stage, $index];
    }
    return [$failures, ftell($stream)];
}));
PHP;
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyNativeProbeSuccessMayResolveAScript(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], array_values($containers));
    $failures = [];
    foreach (['directory', 'file'] as $stage) foreach ($values as $index => $value) {
        $GLOBALS['directory'] = $GLOBALS['file'] = true;
        $GLOBALS[$stage] = $value;
        $events = [['realpath', '/fixture/base'], ['directory', '/fixture/canonical']];
        if ($stage === 'file' || $value === true) $events = array_merge($events, [
            ['realpath', '/fixture/canonical/util/target.php'], ['file', '/fixture/canonical/util/target.php']]);
        $message = $value === true ? '/fixture/canonical/util/target.php'
            : ($stage === 'directory' ? 'Unsafe CLI entrypoint base directory' : 'Unable to resolve CLI entrypoint script');
        if (resolveObserve() !== [$message, $events]) $failures[] = [$stage, $index];
    }
    return [$failures, ftell($stream)];
}));
PHP;
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidCanonicalPathsKeepExactBytesAndContainment(): void
    {
        $script = $this->fixture().<<<'PHP'
$failures = [];
foreach (['/fixture/canonical', '/fixture/canonical space', '/fixture/canonical/'] as $base) {
    foreach (['util/target.php', 'util/target space.php'] as $relative) {
        $script = rtrim($base, '/').'/'.$relative;
        $expected = [$script, [['realpath', '/fixture/base'], ['directory', $base],
            ['realpath', $script], ['file', $script]]];
        if (resolveObserve('/fixture/base', $relative) !== $expected) $failures[] = [$base, $relative];
    }
}
$base = '/fixture/canonical';
foreach (['/fixture/outside.php', '/fixture/canonical-sibling/target.php'] as $script) {
    if (resolveObserve()[0] !== 'Unsafe CLI entrypoint script path') $failures[] = $script;
}
$base = '/';
if (resolveObserve() !== ['Unsafe CLI entrypoint base directory', [['realpath', '/fixture/base']]]) $failures[] = 'root';
foreach (['', "\0/fixture/base"] as $invalid) {
    if (resolveObserve($invalid) !== ['Unsafe CLI entrypoint base directory', []]) $failures[] = 'base input';
    if (resolveObserve($invalid, '../target.php') !== ['Unsafe CLI entrypoint relative path', []]) $failures[] = 'relative precedence';
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }
}
