<?php
/** Verify native exit-status evidence in scripts/lib/runtime/commandProcess.php with memory-only process shims. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class RuntimeProcessCloseResultSafetyTest extends TextContainerTestCase
{
    use TextContainerEvidenceTestTrait;

    /** Malformed close results cannot certify success, use a status fallback or consume input containers. */
    public function testMalformedCloseResultsRetainUnknownExitCode(): void
    {
        $this->pmssAssertTextContainerEvidence($this->fixture(), '0', <<<'PHP'
    foreach (array_merge([null, false, true, 0.0, -0.0, 7.5, INF, -INF, NAN, '', '0', '-1', '7', "\0"],
        array_values($containers)) as $index => $value) foreach ([null, ['exitcode' => 0], ['exitcode' => 7]] as $status) {
        if (closeObserve($value, $status) !== [-1, true, false, ['close']]) $rows[] = $index;
    }
PHP);
    }

    /** Native close codes retain precedence; only native -1 permits an already observed integer fallback. */
    public function testNativeCodesAndStatusFallbackKeepTheirPrecedence(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
foreach ([-1, 0, 7, 255, PHP_INT_MAX] as $code) foreach ([null, false, 'status', [], ['exitcode' => null], ['exitcode' => false],
    ['exitcode' => true], ['exitcode' => '0'], ['exitcode' => 7.0], ['exitcode' => -1],
    ['exitcode' => 0], ['exitcode' => 7], ['exitcode' => PHP_INT_MAX]] as $index => $status) {
    $fallback = is_array($status) ? ($status['exitcode'] ?? null) : null;
    $expected = $code === -1 && is_int($fallback) && $fallback >= 0 ? $fallback : $code;
    if (closeObserve($code, $status) !== [$expected, true, false, ['close']]) $rows[] = [$code, $index];
}
PHP);
    }

    /** Close faults override cached status after release; a fresh child still returns its native exit code. */
    public function testCloseFaultsPreserveThrowableIdentity(): void
    {
        $this->assertSame(array_fill(0, 24, [[null, true, false, ['close']], [7, true, false, ['close']]]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (\pmssTestingFaults('close fault') as $failure) foreach ([null, -1, 0, 7] as $code) {
    foreach ([null, ['exitcode' => 0], ['exitcode' => 7]] as $status) {
        $rows[] = [closeObserve($code, $status, $failure), closeObserve(7, null)];
    }
}
PHP));
    }

    /** Rejected handles skip pending close faults and retain cached integer codes without taking stream ownership. */
    public function testRejectedHandlesSkipPendingCloseFaultsAndPermitRecovery(): void
    {
        $this->pmssAssertTextContainerEvidence($this->fixture(), 'process', <<<'PHP'
    foreach (array_merge([null, false, true, 0, 7, 0.0, INF, NAN, '', 'process', "\0"],
        array_values($containers)) as $index => $handle) {
        foreach ([[null, -1], [[], -1], [['exitcode' => 0], 0], [['exitcode' => 7], 7],
            [['exitcode' => '0'], -1], [['exitcode' => false], -1], [['exitcode' => -1], -1]] as [$status, $expected]) {
            foreach (\pmssTestingFaults('pending close') as $pending) {
                caseStart([], null);
                $GLOBALS['faults']['close'] = $pending;
                [$code, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssProcessCloseExitCode', [$handle, $status]);
                if ([$code, $caught, $GLOBALS['events']] !== [$expected, null, []]) $rows[] = [$index, $expected];
                if (closeObserve(7, null) !== [7, true, false, ['close']]) $rows[] = ['recovery', $index];
            }
        }
    }
PHP);
    }

    /** Cached status containers cannot be converted into exit codes or consume caller-owned streams. */
    public function testMalformedCachedStatusesRetainUnknownCodeAndNativePrecedence(): void
    {
        $this->pmssAssertTextContainerEvidence($this->fixture(), '0', <<<'PHP'
    foreach (array_merge([null, false, true, -1, PHP_INT_MIN, 0.0, INF, NAN, '', '0', "\0"],
        array_values($containers)) as $index => $value) {
        foreach ([$value, ['exitcode' => $value]] as $status) foreach ([[-1, -1], [0, 0], [7, 7]] as [$code, $expected]) {
            if (closeObserve($code, $status) !== [$expected, true, false, ['close']]) $rows[] = [$index, $code];
        }
    }
PHP);
    }

    /** Probe faults win over armed close faults; fixture cleanup observes the unreaped handle before releasing it. */
    public function testResourceTypeFaultsRetainIdentityAndPermitRecovery(): void
    {
        $this->assertSame(array_fill(0, 18, [[null, true, true, ['type']], [7, true, false, ['close']]]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (\pmssTestingFaultPairs('type fault', 'pending close') as [$failure, $pending]) {
    foreach ([null, ['exitcode' => 0], ['exitcode' => 7]] as $status) {
        caseStart([], null);
        $GLOBALS['faults'] = ['type' => $failure, 'close' => $pending];
        $GLOBALS['observeType'] = true;
        [$code, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssProcessCloseExitCode',
            [processOpen($pipes, []), $status]);
        $failed = [$code, $caught === $failure, $live, $GLOBALS['events']];
        $GLOBALS['observeType'] = false;
        $rows[] = [$failed, closeObserve(7, null)];
    }
}
PHP));
    }

    /** Reuse process-fixture ownership and fault capture; no native child is launched or signalled. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('ProcessCloseResultFixture', 'scripts/lib/runtime/commandProcess.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function get_resource_type($handle) {
    $type = $handle === $GLOBALS['process'] ? 'process' : \get_resource_type($handle);
    return ($GLOBALS['observeType'] ?? false) ? observe('type', $type) : $type;
}
function proc_close($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closeResult']); }
function closeObserve($result, $status, $failure = null) {
    caseStart([], null);
    $GLOBALS['closeResult'] = $result;
    if ($failure !== null) $GLOBALS['faults']['close'] = $failure;
    [$code, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssProcessCloseExitCode', [processOpen($pipes, []), $status]);
    return [$code, $caught === $failure, $live, $GLOBALS['events']];
}
PHP
            , ['caseStart', 'processOpen', 'operationCaptureAndClose', 'releaseThenObserve', 'observe']);
    }
}
