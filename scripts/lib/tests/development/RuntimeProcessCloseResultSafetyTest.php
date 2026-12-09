<?php
/** Verify native exit-status evidence in scripts/lib/runtime/commandProcess.php with memory-only process shims. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeProcessCloseResultSafetyTest extends TestCase
{
    /** Malformed close results cannot certify success, use a status fallback or consume input containers. */
    public function testMalformedCloseResultsRetainUnknownExitCode(): void
    {
        $script = $this->fixture().<<<'PHP'
$capture = \pmssTestingTextContainerCapture('0', static function ($containers, $stream) {
    $values = array_merge([null, false, true, 0.0, -0.0, 7.5, INF, -INF, NAN, '', '0', '-1', '7', "\0"],
        array_values($containers));
    $failures = [];
    foreach ($values as $index => $value) foreach ([null, ['exitcode' => 0], ['exitcode' => 7]] as $status) {
        if (closeObserve($value, $status) !== [-1, true, false, ['close']]) $failures[] = $index;
    }
    return [$failures, ftell($stream)];
});
echo json_encode($capture);
PHP;
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Native close codes retain precedence; only native -1 permits an already observed integer fallback. */
    public function testNativeCodesAndStatusFallbackKeepTheirPrecedence(): void
    {
        $script = $this->fixture().<<<'PHP'
$failures = [];
$statuses = [null, false, 'status', [], ['exitcode' => null], ['exitcode' => false],
    ['exitcode' => true], ['exitcode' => '0'], ['exitcode' => 7.0], ['exitcode' => -1],
    ['exitcode' => 0], ['exitcode' => 7], ['exitcode' => PHP_INT_MAX]];
foreach ([-1, 0, 7, 255, PHP_INT_MAX] as $code) foreach ($statuses as $index => $status) {
    $fallback = is_array($status) ? ($status['exitcode'] ?? null) : null;
    $expected = $code === -1 && is_int($fallback) && $fallback >= 0 ? $fallback : $code;
    if (closeObserve($code, $status) !== [$expected, true, false, ['close']]) $failures[] = [$code, $index];
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    /** A close throwable still propagates unchanged after the shim releases its fake process stream. */
    public function testCloseFaultsPreserveThrowableIdentity(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $type) {
    $rows[] = closeObserve(null, ['exitcode' => 0], new $type('close fault'));
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [null, true, false, ['close']]), $this->pmssRunInlinePhpJson($script));
    }

    /** Reuse process-fixture ownership and fault capture; no native child is launched or signalled. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('ProcessCloseResultFixture')
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function get_resource_type($handle) {
    return $handle === $GLOBALS['process'] ? 'process' : \get_resource_type($handle);
}
function proc_close($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closeResult']); }
function closeObserve($result, $status, $failure = null) {
    caseStart([], null);
    $GLOBALS['closeResult'] = $result;
    if ($failure !== null) $GLOBALS['faults']['close'] = $failure;
    $process = processOpen($pipes, []);
    [$code, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssProcessCloseExitCode', [$process, $status]);
    return [$code, $caught === $failure, $live, $GLOBALS['events']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandProcess.php', 'ProcessCloseResultFixture');
    }
}
