<?php
/** Verify native numeric and finite-validation evidence in scripts/lib/runtime/values.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class RuntimeNumericValidationEvidenceSafetyTest extends TextContainerTestCase
{
    /** Refusal must precede conversion and must not consume resources or invoke text hooks. */
    public function testMalformedNumericEvidenceCannotAuthorizeConversions(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixture(), '12', <<<'PHP'
    $failures = []; $GLOBALS['probe'] = 'numeric';
    foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $key => $evidence) {
        $GLOBALS['evidence'] = $evidence;
        foreach (['pmssNumericInt', 'pmssFiniteFloat', 'pmssFiniteNonNegativeFloat', 'pmssParseSizeToMiB'] as $reader) {
            if (operationObserve(__NAMESPACE__.'\\'.$reader, ['12e0']) !== [null, ['numeric']]) {
                $failures[] = [$key, $reader];
            }
        }
    }
    return [$failures, ftell($stream)];
PHP));
    }

    /** Size scaling and rounded MiB casts must require the same finiteness evidence. */
    public function testMalformedFiniteEvidenceRetainsUnavailableResults(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixture(), '12', <<<'PHP'
    $failures = []; $GLOBALS['probe'] = 'finite';
    foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers) as $key => $evidence) {
        $GLOBALS['evidence'] = $evidence;
        foreach ([['pmssFiniteFloat', '12', ['numeric', 'finite']],
            ['pmssFiniteNonNegativeFloat', '12', ['numeric', 'finite']],
            ['pmssParseSizeToBytes', '1MiB', ['finite']],
            ['pmssParseSizeToMiB', '1048576e0', ['numeric', 'finite']],
            ['pmssParseSizeToMiB', '1MB', ['finite']]] as [$reader, $raw, $expected]) {
            if (operationObserve(__NAMESPACE__.'\\'.$reader, [$raw]) !== [null, $expected]) {
                $failures[] = [$key, $reader, $raw];
            }
        }
    }
    return [$failures, ftell($stream)];
PHP));
    }

    /** Keep integer truncation, signed numeric grammar, binary units and overflow policies distinct. */
    public function testNativeBooleansPreserveExistingConversions(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([[0, 0, 0.0], ['0012', 12, 12.0], ['-1.5', -1, -1.5], ['+2', 2, 2.0],
    ['1e3', 1000, 1000.0], ['', null, null], ['bad', null, null], [null, null, null],
    [false, null, null], [[], null, null], [INF, 0, null], [NAN, 0, null]] as [$raw, $integer, $finite]) {
    if (pmssNumericInt($raw) !== $integer || pmssFiniteFloat($raw) !== $finite
        || pmssFiniteNonNegativeFloat($raw) !== ($finite !== null && $finite >= 0 ? $finite : null)) {
        $failures[] = 'numeric';
    }
}
foreach ([['1MB', 1048576.0, 1], ['1MiB', 1048576.0, null], ['0', 0.0, null], ['1.5 MiB', 1572864.0, null],
    ['2MB', 2097152.0, 2], ['1048576e0', null, 1], ['-1048576', null, -1],
    ["1MiB\0", null, null], [str_repeat('9', 400).'GB', null, null]] as [$raw, $bytes, $mib]) {
    if (pmssParseSizeToBytes($raw) !== $bytes || pmssParseSizeToMiB($raw) !== $mib) $failures[] = 'size';
}
echo json_encode($failures);
PHP));
    }

    /** Numeric and finite probe throwables retain their original identity and event order. */
    public function testValidationFaultsPropagateUnchanged(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([['pmssNumericInt', '12', 'numeric', ['numeric']],
    ['pmssFiniteFloat', '12', 'finite', ['numeric', 'finite']],
    ['pmssParseSizeToBytes', '1MiB', 'finite', ['finite']],
    ['pmssParseSizeToMiB', '1048576e0', 'numeric', ['numeric']],
    ['pmssParseSizeToMiB', '1048576e0', 'finite', ['numeric', 'finite']]] as [$reader, $raw, $phase, $expected]) {
    foreach ([new \RuntimeException('validation fault'), new \Error('validation fault')] as $failure) {
        $faults = [$phase => $failure];
        try {
            operationObserve(__NAMESPACE__.'\\'.$reader, [$raw]);
            $failures[] = ['missing fault', $reader];
        } catch (\Throwable $caught) {
            if ($caught !== $failure || $events !== $expected) $failures[] = ['fault', $reader];
        }
    }
}
echo json_encode($failures);
PHP));
    }

    /** Intercept validation only; the real conversion and size parsers remain loaded together. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeNumericEvidenceFixture', 'scripts/lib/runtime/values.php', <<<'PHP'
$probe = null;
function is_numeric($value) {
    return observe('numeric', $GLOBALS['probe'] === 'numeric' ? $GLOBALS['evidence'] : \is_numeric($value));
}
function is_finite($value) {
    return observe('finite', $GLOBALS['probe'] === 'finite' ? $GLOBALS['evidence'] : \is_finite($value));
}
PHP);
    }
}
