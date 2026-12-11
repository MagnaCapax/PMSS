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
        return \PMSS\Testing\ProcessFixture\source('RuntimeTtyEvidenceFixture', ['observe', 'operationObserve']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/filesystemStream.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function function_exists($name) {
    if (($GLOBALS['retireAt'] ?? null) === $name) \fclose($GLOBALS['stream']);
    return observe(['available', $name], in_array($name, $GLOBALS['available'], true), 'available');
}
function stream_isatty($stream) {
    if (($GLOBALS['retireAt'] ?? null) === 'probe') \fclose($stream);
    return observe(['probe', 'stream_isatty'], $GLOBALS['evidence'], 'probe');
}
function posix_isatty($stream) {
    if (($GLOBALS['retireAt'] ?? null) === 'probe') \fclose($stream);
    return observe(['probe', 'posix_isatty'], $GLOBALS['evidence'], 'probe');
}
PHP
            .\pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssStreamIsTty'],
            'RuntimeTtyEvidenceFixture');
    }

    public function testMalformedProbeEvidenceRetainsFallbackWithoutConversionOrSecondProbe(): void
    {
        // The shared capture checks resource ownership and all string conversion hooks too.
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $failures = [];
    foreach ([['stream_isatty', 'posix_isatty'], ['posix_isatty']] as $available) {
        $GLOBALS['available'] = $available;
        $probe = $available[0];
        $expectedEvents = [['available', 'stream_isatty']];
        if ($probe === 'posix_isatty') $expectedEvents[] = ['available', 'posix_isatty'];
        $expectedEvents[] = ['probe', $probe];
        foreach ([false, true] as $fallback) foreach (array_merge(
            [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'false'], $containers) as $value) {
            $GLOBALS['evidence'] = $value;
            if (operationObserve(__NAMESPACE__.'\\pmssStreamIsTty', [$stream, $fallback]) !== [$fallback, $expectedEvents]) {
                $failures[] = [$probe, $fallback, gettype($value)];
            }
        }
    }
    return [$failures, ftell($stream)];
}));
PHP));
    }

    public function testNativeBooleansAndUnavailableProbesPreservePrecedenceAndStreamContents(): void
    {
        $this->assertSame([[], 'sentinel', true], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$failures = [];
try {
    fwrite($stream, 'sentinel');
    foreach ([['stream_isatty', 'posix_isatty'], ['posix_isatty'], []] as $available) {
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
PHP));
    }

    /** A probe cannot consume a retired handle or certify it with stale boolean evidence. */
    public function testRetirementDuringAvailabilityOrProbeUsesCallerFallback(): void
    {
        $this->assertSame([20, []], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = []; $count = 0;
\PMSS\Testing\ProcessFixture\warningsThrow();
foreach ([['stream_isatty', 'posix_isatty'], ['posix_isatty']] as $available) {
    $GLOBALS['available'] = $available;
    $probe = $available[0];
    $stages = $probe === 'stream_isatty' ? ['stream_isatty', 'probe']
        : ['stream_isatty', 'posix_isatty', 'probe'];
    foreach ($stages as $stage) foreach ([false, true] as $fallback) foreach ([false, true] as $value) {
        $stream = $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate();
        $GLOBALS['retireAt'] = $stage; $GLOBALS['evidence'] = $value;
        $events = [['available', 'stream_isatty']];
        if ($probe === 'posix_isatty') $events[] = ['available', 'posix_isatty'];
        if ($stage === 'probe') $events[] = ['probe', $probe];
        try {
            if (operationObserve(__NAMESPACE__.'\\pmssStreamIsTty', [$stream, $fallback]) !== [$fallback, $events]
                || is_resource($stream)) $failures[] = [$probe, $stage, $fallback, $value];
            // An already-retired handle must return before even querying API availability.
            if (operationObserve(__NAMESPACE__.'\\pmssStreamIsTty', [$stream, $fallback]) !== [$fallback, []]) {
                $failures[] = ['closed', $probe, $stage, $fallback, $value];
            }
            ++$count;
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
    }
}
echo json_encode([$count, $failures]);
PHP));
    }
}
