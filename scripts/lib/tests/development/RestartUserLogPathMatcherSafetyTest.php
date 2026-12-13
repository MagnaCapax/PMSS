<?php
/** Verify restart audit path matcher evidence before serialization or filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RestartUserLogPathMatcherSafetyTest extends TestCase
{
    /** A failed or malformed observation cannot authorize even the first path probe. */
    public function testOnlyNativeZeroAuthorizesPathValidation(): void
    {
        $this->assertSame(array_fill(0, 17, [false, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stream = \fopen('php://memory', 'w+');
$object = new class { public function __toString() { throw new \Error('Unexpected conversion'); } };
$rows = [];
foreach ([false, null, true, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', [], [0], new \stdClass(), $object, $stream] as $status) {
    $GLOBALS['matchResult'] = $status;
    $rows[] = auditObserve();
}
\fclose($stream);
echo \json_encode($rows);
PHP));
    }

    /** Native control-byte matches still refuse before path validation or serialization. */
    public function testControlBytesRetainEarlyRefusal(): void
    {
        $this->assertSame(array_fill(0, 6, [false, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['nativeMatch'] = true;
$rows = [];
foreach (["\r/fixture/audit.log", "/fixture/audit.log\r", "\n/fixture/audit.log",
    "/fixture/audit.log\n", "\0/fixture/audit.log", "/fixture/audit.log\0"] as $path) $rows[] = auditObserve($path);
echo \json_encode($rows);
PHP));
    }

    /** Successful no-matches preserve raw paths, encoding flags and append-open arguments. */
    public function testNativeNoMatchPreservesBoundaryArguments(): void
    {
        $expected = [];
        foreach (['/fixture/audit.log', 'audit.log', '/fixture/with space/audit.log', ' audit.log '] as $path) {
            $segments = ['segments', $path, true];
            $expected[] = [false, ['match', $segments, ['encode', ['outcome' => 'test'], JSON_UNESCAPED_SLASHES],
                $segments, ['open', $path, 'ab', 0137]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['nativeMatch'] = true;
$rows = [];
foreach (['/fixture/audit.log', 'audit.log', '/fixture/with space/audit.log', ' audit.log '] as $path) $rows[] = auditObserve($path);
echo \json_encode($rows);
PHP));
    }

    /** Later validation and serialization failures retain their short-circuit order. */
    public function testLaterRefusalsRemainBeforeAcquisition(): void
    {
        $segments = ['segments', '/fixture/audit.log', true];
        $this->assertSame([[false, ['match', $segments]], [false, ['match', $segments,
            ['encode', ['outcome' => 'test'], JSON_UNESCAPED_SLASHES]]]], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['nativeMatch'] = true;
$GLOBALS['pathSafe'] = false;
$rows = [auditObserve()];
$GLOBALS['pathSafe'] = true;
$GLOBALS['encodeFails'] = true;
$rows[] = auditObserve();
echo \json_encode($rows);
PHP));
    }

    /** Matcher exceptions and errors keep their identity without triggering later observations. */
    public function testMatcherThrowablesPropagateUnchanged(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, false, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (caseKinds(['match']) as $kind) {
    $rows[] = operationTrace(__NAMESPACE__.'\\pmssRestartUserLogWrite', [['outcome' => 'test'], '/fixture/audit.log']);
}
echo \json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/user/restartLog.php; successful validation ends at a refused fake open. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('RestartAuditPathMatcherFixture',
            ['caseStart', 'caseKinds', 'observe', 'operationObserve', 'operationTrace']).<<<'PHP'
caseStart([], null);
$GLOBALS['nativeMatch'] = false; $GLOBALS['matchResult'] = 0; $GLOBALS['pathSafe'] = true;
$GLOBALS['encodeFails'] = false;
function preg_match($pattern, $subject) {
    observe('match');
    return $GLOBALS['nativeMatch'] ? \preg_match($pattern, $subject) : $GLOBALS['matchResult'];
}
function pmssPathSegmentsAreSafe($path, $relative) { return observe(['segments', $path, $relative], $GLOBALS['pathSafe'], 'segments'); }
function json_encode($record, $flags) {
    observe(['encode', $record, $flags], null, 'encode');
    return $GLOBALS['encodeFails'] ? false : \json_encode($record, $flags);
}
function is_link($path) { return false; }
function is_dir($path) { return true; }
function file_exists($path) { return true; }
function is_file($path) { return true; }
function pmssFileOpenWithUmask($path, $mode, $mask) { return observe(['open', $path, $mode, $mask], false, 'open'); }
function auditObserve($path = '/fixture/audit.log', $record = ['outcome' => 'test']) {
    return operationObserve(__NAMESPACE__.'\\pmssRestartUserLogWrite', [$record, $path]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/restartLog.php', 'RestartAuditPathMatcherFixture');
    }
}
