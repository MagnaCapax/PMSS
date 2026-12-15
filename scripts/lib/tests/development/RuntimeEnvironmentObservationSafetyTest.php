<?php
/** Guard environment reads in scripts/lib/runtime/environment.php without changing process state. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

final class RuntimeEnvironmentObservationSafetyTest extends InputObservationTestCase
{
    /** Intercept acquisition and decoding while loading the actual environment readers. */
    private function fixtureScript(): string
    {
        return $this->pmssInputObservationFixture('RuntimeEnvironmentObservationFixture', 'scripts/lib/runtime/environment.php', <<<'PHP'
function getenv($key) { return observe(['get', $key], $GLOBALS['value'], 'get'); }
function trim($value) { return observe(['trim', $value], \trim($value), 'trim'); }
function ctype_digit($value) { return observe(['digits', $value], \ctype_digit($value), 'digits'); }
PHP);
    }

    /** A conversion-capable container must never supply an override or lose its borrowed resource. */
    public function testMalformedObservationsUseFallbacksBeforeConversionOrDecoding(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('123', static function ($containers, $stream) {
    $failures = [];
    // Include integer character codes as well as ordinary numeric and container observations.
    foreach (array_merge([null, true, 0, 1, 48, 57, -1, 0.0, 1.5, INF, -INF, NAN], $containers) as $key => $value) {
        $GLOBALS['value'] = $value;
        foreach (['', ' default ', '0'] as $default) {
            if (operationObserve(__NAMESPACE__.'\\pmssEnvTrimmed', ['PMSS_TEST_OBSERVATION', $default])
                !== [$default, [['get', 'PMSS_TEST_OBSERVATION']]]) $failures[] = ['trimmed', $key, $default];
        }
        if (operationObserve(__NAMESPACE__.'\\pmssEnvReadDigits', ['PMSS_TEST_OBSERVATION'])
            !== [null, [['get', 'PMSS_TEST_OBSERVATION']]]) $failures[] = ['digits', $key];
    }
    return [$failures, ftell($stream)];
}));
PHP));
    }

    /** Defaults remain verbatim; native text retains the existing trim policy, including NUL handling. */
    public function testTrimmedTextAndUnsetObservationsKeepDefaultAndWhitespaceRules(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach ([[false, ' default '], ['', ' default '], [" \t\r\n", ' default '],
    ['0', '0'], [' 0012 ', '0012'], [' /fixture/path/ ', '/fixture/path/'],
    ["a\nb", "a\nb"], ["\0value\0", 'value'], ["a\0b", "a\0b"]] as [$value, $expected]) {
    $GLOBALS['value'] = $value;
    $events = [['get', 'PMSS_TEST_OBSERVATION']];
    if (is_string($value)) $events[] = ['trim', $value];
    if (operationObserve(__NAMESPACE__.'\\pmssEnvTrimmed', ['PMSS_TEST_OBSERVATION', ' default '])
        !== [$expected, $events]) $failures[] = $value;
}
echo json_encode($failures);
PHP));
    }

    /** The raw-digit reader deliberately differs from the range-checked decimal parser. */
    public function testDigitTextKeepsRawGrammarZeroLeadingZeroesAndSaturation(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach ([[false, null], ['', null], ['0', 0], ['000', 0], ['0012', 12],
    [(string) PHP_INT_MAX, PHP_INT_MAX], [str_repeat('9', 40), PHP_INT_MAX],
    [' 12', null], ['12 ', null], ['-1', null], ['+1', null], ['1.5', null],
    ['1e3', null], ["12\n", null], ["12\0", null], ["\0".'12', null]] as [$value, $expected]) {
    $GLOBALS['value'] = $value;
    $events = [['get', 'PMSS_TEST_OBSERVATION']];
    if (is_string($value)) $events[] = ['digits', $value];
    if (operationObserve(__NAMESPACE__.'\\pmssEnvReadDigits', ['PMSS_TEST_OBSERVATION'])
        !== [$expected, $events]) $failures[] = $value;
}
echo json_encode($failures);
PHP));
    }

    /** The type guard must not catch acquisition faults or replace a decoder's original throwable. */
    public function testAcquisitionAndDecoderThrowablesRetainIdentityAndStopTheTrace(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = []; $value = '123';
foreach (['pmssEnvTrimmed' => 'trim', 'pmssEnvReadDigits' => 'digits'] as $reader => $decoder) {
    foreach (['get', $decoder] as $stage) foreach ([\RuntimeException::class, \Error::class] as $kind) {
        $fault = new $kind('environment observation fault'); $faults = [$stage => $fault];
        $expected = [['get', 'PMSS_TEST_OBSERVATION']];
        if ($stage === $decoder) $expected[] = [$decoder, '123'];
        try {
            operationObserve(__NAMESPACE__.'\\'.$reader, ['PMSS_TEST_OBSERVATION']);
            $failures[] = ['missing fault', $reader, $stage, $kind];
        } catch (\Throwable $caught) {
            if ($caught !== $fault || $events !== $expected) $failures[] = [$reader, $stage, $kind];
        }
    }
}
echo json_encode($failures);
PHP));
    }
}
