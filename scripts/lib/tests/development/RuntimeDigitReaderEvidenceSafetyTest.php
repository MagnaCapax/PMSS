<?php
/** Verify boolean digit evidence in runtime file-marker and systemd property readers. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../runtime/filesystemRead.php';
require_once __DIR__.'/../../runtime/systemdProperties.php';

class RuntimeDigitReaderEvidenceSafetyTest extends FunctionObservationTestCase
{
    /** Unknown results authorize neither numeric values, configured defaults nor unit parsing. */
    public function testMalformedEvidenceRetainsUnavailableResultsWithoutConversion(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $failures = []; $GLOBALS['override'] = true;
    foreach (array_merge([null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $key => $evidence) {
        $GLOBALS['evidence'] = $evidence;
        foreach ([['pmssReadRegularFileDigits', ['/fixture/counter'], null, ['read', ['digits', '0012']]],
            ['pmssReadRegularFileInt', ['/fixture/counter', 97], 97, ['read', ['digits', '0012'], ['digits', '']]],
            ['pmssMapSystemdIntProperties', [['Count' => '0012'], ['Count' => 'count'], ['Count' => 97]], null,
                [['digits', '0012']]],
            ['pmssSystemdTimeSpanUsec', ['0012'], null, [['digits', '0012']]],
            ['pmssSystemdTimeSpanUsec', ['12ms'], null, [['digits', '12ms']]]]
            as [$reader, $arguments, $expected, $events]) {
            if (operationObserve(__NAMESPACE__.'\\'.$reader, $arguments) !== [$expected, $events]) {
                $failures[] = [$key, $reader];
            }
        }
    }
    return [$failures, ftell($stream)];
}));
PHP));
    }

    /** Keep whitespace normalization, leading zeroes, raw corruption checks and exact integer bounds. */
    public function testNativeFileResultsKeepStringAndIntegerPoliciesDistinct(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([[null, null, 97], ['', null, 97], [' ', null, 97], ['0', '0', 0], ['000', '000', 0],
    ['0012', '0012', 12], [" \t0012\r\n", '0012', 12],
    [(string) PHP_INT_MAX, (string) PHP_INT_MAX, PHP_INT_MAX],
    [PHP_INT_MAX.'0', PHP_INT_MAX.'0', 97], ['-1', null, 97], ['+1', null, 97],
    ['1.5', null, 97], ['1e3', null, 97], ["\0".'12', null, 97], ["12\0", null, 97], ["1\0".'2', null, 97]]
    as $index => [$raw, $digits, $integer]) {
    $GLOBALS['raw'] = $raw;
    if ([pmssReadRegularFileDigits('/fixture/counter'), pmssReadRegularFileInt('/fixture/counter', 97)]
        !== [$digits, $integer]) $failures[] = $index;
}
echo json_encode($failures);
PHP));
    }

    /** Defaults require native false, while overflow remains unavailable even with a default. */
    public function testNativeSystemdResultsKeepDefaultsAndUnitGrammar(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([['0', 0], ['0012', 12], [12, 12], [true, 1], [false, 97], ['', 97], ['bad', 97],
    [' 12 ', 97], [(string) PHP_INT_MAX, PHP_INT_MAX], [PHP_INT_MAX.'0', null], ["12\0", null]] as [$raw, $value]) {
    $result = pmssMapSystemdIntProperties(['Count' => $raw], ['Count' => 'count'], ['Count' => 97]);
    if ($result !== ($value === null ? null : ['count' => $value])) $failures[] = 'counter';
}
foreach ([['0', 0.0], ['0012', 12.0], [" \t12\r\n", 12.0], ['1us', 1.0], ['1.5ms', 1500.0],
    ['1min 2s', 62000000.0], ['1h', 3600000000.0], ['', null], ['infinity', null], ['[not set]', null],
    ['-1', null], ['1.5', null], ['bad', null], ["12\0", null], [str_repeat('9', 400), null]] as [$raw, $value]) {
    if (pmssSystemdTimeSpanUsec($raw) !== $value) $failures[] = 'duration';
}
echo json_encode($failures);
PHP));
    }

    /** Raw corruption and missing reads must short-circuit before the validator. */
    public function testUnavailableFileBytesDoNotReachValidation(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([null, "\0".'12', "12\0", "1\0".'2'] as $raw) {
    $GLOBALS['raw'] = $raw;
    if (operationObserve(__NAMESPACE__.'\\pmssReadRegularFileDigits', ['/fixture/counter']) !== [null, ['read']]) {
        $failures[] = 'unexpected validation';
    }
}
echo json_encode($failures);
PHP));
    }

    /** Both throwable families retain identity; no fallback may swallow a validator fault. */
    public function testValidatorFaultsPropagateUnchanged(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([['pmssReadRegularFileDigits', ['/fixture/counter'], ['read', ['digits', '0012']]],
    ['pmssReadRegularFileInt', ['/fixture/counter', 97], ['read', ['digits', '0012']]],
    ['pmssMapSystemdIntProperties', [['Count' => '0012'], ['Count' => 'count'], ['Count' => 97]], [['digits', '0012']]],
    ['pmssSystemdTimeSpanUsec', ['12ms'], [['digits', '12ms']]]] as [$reader, $arguments, $expected]) {
    foreach ([new \RuntimeException('digit fault'), new \Error('digit fault')] as $failure) {
        $faults = ['digits' => $failure];
        try {
            operationObserve(__NAMESPACE__.'\\'.$reader, $arguments);
            $failures[] = ['missing fault', $reader];
        } catch (\Throwable $caught) {
            if ($caught !== $failure || $events !== $expected) $failures[] = ['fault', $reader];
        }
    }
}
echo json_encode($failures);
PHP));
    }

    /** Export the real readers from filesystemRead.php and systemdProperties.php beside memory-only shims. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('RuntimeDigitReaderFixture', ['pmssReadRegularFileDigits',
            'pmssReadRegularFileInt', 'pmssMapSystemdIntProperties', 'pmssSystemdTimeSpanUsec',
            'pmssUnsignedDecimalIntParse', 'pmssFiniteNonNegativeFloat', 'pmssFiniteFloat'],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$override = false; $raw = '0012';
function pmssReadRegularFileContents($path) { return observe('read', $GLOBALS['raw']); }
function ctype_digit($raw) {
    return observe(['digits', $raw], $GLOBALS['override'] ? $GLOBALS['evidence'] : \ctype_digit($raw), 'digits');
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP);
    }
}
