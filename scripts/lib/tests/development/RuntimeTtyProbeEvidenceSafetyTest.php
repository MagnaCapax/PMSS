<?php
/** Verify native TTY evidence in scripts/lib/runtime/system.php without terminal or process probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/system.php';
require_once dirname(__DIR__, 2).'/runtime/filesystemStream.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeTtyProbeEvidenceSafetyTest extends TestCase
{
    /** Export the real stream guard and terminal selector beside intercepted native probes. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeTtyEvidenceFixture', ['observe', 'operationObserve']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/filesystemStream.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function function_exists($name) { return observe(['available', $name], in_array($name, $GLOBALS['available'], true), 'available'); }
function stream_isatty($stream) { return observe(['probe', 'stream_isatty'], $GLOBALS['evidence'], 'probe'); }
function posix_isatty($stream) { return observe(['probe', 'posix_isatty'], $GLOBALS['evidence'], 'probe'); }
PHP;
        return $script.\pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssStreamIsTty'],
            'RuntimeTtyEvidenceFixture');
    }

    public function testMalformedProbeEvidenceRetainsFallbackWithoutConversionOrSecondProbe(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $failures = [];
    $values = array_merge([null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'false'],
        array_values($containers));
    foreach ([['stream_isatty', 'posix_isatty'], ['posix_isatty']] as $available) {
        $GLOBALS['available'] = $available;
        $probe = $available[0];
        $expectedEvents = [['available', 'stream_isatty']];
        if ($probe === 'posix_isatty') $expectedEvents[] = ['available', 'posix_isatty'];
        $expectedEvents[] = ['probe', $probe];
        foreach ([false, true] as $fallback) foreach ($values as $value) {
            $GLOBALS['evidence'] = $value;
            if (operationObserve(__NAMESPACE__.'\\pmssStreamIsTty', [$stream, $fallback]) !== [$fallback, $expectedEvents]) {
                $failures[] = [$probe, $fallback, gettype($value)];
            }
        }
    }
    return [$failures, ftell($stream)];
});
echo json_encode($observed);
PHP;
        // The shared capture checks resource ownership and all string conversion hooks too.
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeBooleansAndUnavailableProbesPreservePrecedenceAndStreamContents(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$failures = [];
try {
    fwrite($stream, 'sentinel');
    foreach ([['stream_isatty', 'posix_isatty'], ['posix_isatty'], []] as $available) {
        $GLOBALS['available'] = $available;
        $events = [['available', 'stream_isatty']];
        if ($available !== ['stream_isatty', 'posix_isatty']) $events[] = ['available', 'posix_isatty'];
        if ($available !== []) $events[] = ['probe', $available[0]];
        foreach ([false, true] as $fallback) foreach ([false, true] as $value) {
            $GLOBALS['evidence'] = $value;
            $expected = $available === [] ? $fallback : $value;
            if ([operationObserve(__NAMESPACE__.'\\pmssStreamIsTty', [$stream, $fallback]), ftell($stream)] !== [[$expected, $events], 8]) {
                $failures[] = [$available, $fallback, $value];
            }
        }
    }
    rewind($stream);
    echo json_encode([$failures, stream_get_contents($stream), is_resource($stream)]);
} finally {
    fclose($stream);
}
PHP;
        $this->assertSame([[], 'sentinel', true], $this->pmssRunInlinePhpJson($script));
    }
}
