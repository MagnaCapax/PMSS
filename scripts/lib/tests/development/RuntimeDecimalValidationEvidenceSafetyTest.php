<?php
/** Verify native digit-validation evidence in the shared decimal and environment readers. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class RuntimeDecimalValidationEvidenceSafetyTest extends TextContainerTestCase
{
    /** Truthy containers must neither certify digits nor invoke conversion or consume borrowed streams. */
    public function testMalformedValidationEvidenceCannotAuthorizeEitherCast(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixture(), '1', <<<'PHP'
    $failures = []; $raw = '0012';
    $GLOBALS['override'] = true; $GLOBALS['raw'] = $raw;
    foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $key => $evidence) {
        $GLOBALS['evidence'] = $evidence;
        // The raw and normalization-enabled parser must require identical validator evidence.
        foreach ([false, true] as $normalize) {
            if (operationObserve(__NAMESPACE__.'\\pmssUnsignedDecimalIntParse', [$raw, $normalize])
                !== [null, [['digits', $raw]]]) $failures[] = ['parser', $key, $normalize];
        }
        if (operationObserve(__NAMESPACE__.'\\pmssEnvReadDigits', ['PMSS_TEST_DECIMAL'])
            !== [null, [['get', 'PMSS_TEST_DECIMAL'], ['digits', $raw]]]) $failures[] = ['environment', $key];
    }
    return [$failures, ftell($stream)];
PHP));
    }

    /** Preserve each reader's existing grammar instead of making their conversion policies identical. */
    public function testNativeBooleansKeepDistinctWhitespaceAndOverflowPolicies(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([['0', 0, 0, 0], ['000', 0, 0, 0], ['0012', 12, 12, 12],
    [(string) PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX],
    ['000'.PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX],
    // Environment overrides saturate where the exact parser rejects overflow.
    [PHP_INT_MAX.'0', null, null, PHP_INT_MAX], [str_repeat('9', 40), null, null, PHP_INT_MAX],
    [' 12 ', null, 12, null], ["\t0012\r\n", null, 12, null],
    ['', null, null, null], [' ', null, null, null], ['-1', null, null, null],
    ['+1', null, null, null], ['1.5', null, null, null], ['1e3', null, null, null],
    ["12\0", null, null, null], ["\0".'12', null, null, null], ["1\0".'2', null, null, null]]
    as [$raw, $exact, $normalized, $environment]) {
    $GLOBALS['raw'] = $raw;
    if ([pmssUnsignedDecimalIntParse($raw), pmssUnsignedDecimalIntParse($raw, true),
        pmssEnvReadDigits('PMSS_TEST_DECIMAL')] !== [$exact, $normalized, $environment]) $failures[] = $raw;
}
echo json_encode($failures);
PHP));
    }

    /** Refusal must not catch validation faults or replace their original objects. */
    public function testValidatorFaultsRetainIdentityAndObservationOrder(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = []; $raw = '0012';
foreach (['pmssUnsignedDecimalIntParse', 'pmssEnvReadDigits'] as $reader) {
    $arguments = [$reader === 'pmssEnvReadDigits' ? 'PMSS_TEST_DECIMAL' : $raw];
    // Only the environment reader acquires text before validation.
    $expected = $reader === 'pmssEnvReadDigits' ? [['get', 'PMSS_TEST_DECIMAL']] : [];
    $expected[] = ['digits', $raw];
    foreach ([new \RuntimeException('digit validation fault'), new \Error('digit validation fault')] as $fault) {
        $faults = ['digits' => $fault];
        try {
            operationObserve(__NAMESPACE__.'\\'.$reader, $arguments);
            $failures[] = ['missing fault', $reader];
        } catch (\Throwable $caught) {
            if ($caught !== $fault || $events !== $expected) $failures[] = ['fault', $reader];
        }
    }
}
echo json_encode($failures);
PHP));
    }

    /** Intercept scripts/lib/runtime/environment.php and values.php without process-environment changes. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeDecimalEvidenceFixture', 'scripts/lib/runtime/environment.php', <<<'PHP'
$override = false;
function getenv($key) { return observe(['get', $key], $GLOBALS['raw'], 'get'); }
function ctype_digit($raw) {
    return observe(['digits', $raw], $GLOBALS['override'] ? $GLOBALS['evidence'] : \ctype_digit($raw), 'digits');
}
PHP
            , ['observe', 'operationObserve'], ['values.php']);
    }
}
