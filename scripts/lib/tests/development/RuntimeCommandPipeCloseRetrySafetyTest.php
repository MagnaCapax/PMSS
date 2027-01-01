<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

/** Faults in scripts/lib/runtime/commandPipes.php use memory streams, never child processes. */
class RuntimeCommandPipeCloseRetrySafetyTest extends LibraryFixtureTestCase
{
    public function testLiveCloseFailuresRetryOnceAndRetainTheFirstThrowable(): void
    {
        $cases = $expected = [];
        foreach (['closed-false', 'closed-throw', 'live-false', 'live-throw', 'retry-throw',
            'always-throw', 'false-then-throw'] as $mode) {
            foreach ([[], [0], [1], [2], [0, 2], [0, 1, 2]] as $slots) {
                $events = [];
                foreach (range(0, 2) as $slot) {
                    $events[] = $slot;
                    if (in_array($slot, $slots, true) && !in_array($mode, ['closed-false', 'closed-throw'], true)) {
                        $events[] = $slot;
                    }
                }
                foreach ([false, true] as $errorFirst) {
                    $cases[] = [$mode, $slots, $errorFirst];
                    $expected[] = [[true, $mode === 'always-throw' ? count($slots) : 0, $events, null, true],
                        [null, null, 0, [0, 1, 2], true]];
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('CommandPipeCloseRetryFixture',
            'scripts/lib/runtime/commandPipes.php', 'require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingClosedMemoryStreamCreate, pmssTestingStreamOperationCapture;
function fclose($handle) {
    $slot = array_search($handle, $GLOBALS['handles'], true);
    $attempt = $GLOBALS['attempts'][$slot]++;
    $GLOBALS['events'][] = $slot;
    if (!in_array($slot, $GLOBALS['slots'], true)) return \fclose($handle);
    $mode = $GLOBALS['mode'];
    // Some wrappers fail before closing; others close and then report a fault.
    if ($mode === 'always-throw' || ($attempt === 0 && in_array($mode, ['live-throw', 'retry-throw'], true))) {
        throw $GLOBALS['failures'][$slot][$attempt];
    }
    if ($attempt === 0 && in_array($mode, ['live-false', 'false-then-throw'], true)) return false;
    \fclose($handle);
    if ($mode === 'closed-throw' || ($attempt === 1 && in_array($mode, ['retry-throw', 'false-then-throw'], true))) {
        throw $GLOBALS['failures'][$slot][$attempt];
    }
    return $mode !== 'closed-false';
}
PHP).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$mode, $slots, $errorFirst] = $case;
    $GLOBALS['handles'] = $GLOBALS['events'] = $GLOBALS['failures'] = [];
    $GLOBALS['attempts'] = [0, 0, 0];
    foreach (range(0, 2) as $slot) {
        $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate();
        // Retry failures have a different identity and family from the initial fault.
        $GLOBALS['failures'][$slot] = $errorFirst
            ? [new \Error('first fault'), new \RuntimeException('retry fault')]
            : [new \RuntimeException('first fault'), new \Error('retry fault')];
    }
    $closed = pmssTestingClosedMemoryStreamCreate();
    $context = stream_context_create();
    [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssProcessPipesClose',
        $GLOBALS['handles'], [[null, $GLOBALS['handles'][0], $closed, $GLOBALS['handles'][1], $context, false, $GLOBALS['handles'][2]]]);
    $failed = [$caught === ($slots === [] || in_array($mode, ['closed-false', 'live-false'], true)
        ? null : $GLOBALS['failures'][$slots[0]][$mode === 'false-then-throw' ? 1 : 0]),
        $live, $GLOBALS['events'], $result, is_resource($context)];
    // Fixture cleanup has retired any exhausted streams; fresh descriptors must not inherit retry state.
    $GLOBALS['handles'] = $GLOBALS['events'] = $GLOBALS['slots'] = [];
    $GLOBALS['attempts'] = [0, 0, 0];
    foreach (range(0, 2) as $slot) $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate();
    [$result, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssProcessPipesClose',
        $GLOBALS['handles'], [$GLOBALS['handles']]);
    $rows[] = [$failed, [$result, $caught, $live, $GLOBALS['events'], is_resource($context)]];
PHP)));
    }

    /** A nonthrowing close that never retires its stream must fail after the bounded retry. */
    public function testExhaustedRetriesReportFailureAndStillCloseEveryOtherPipe(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('CommandPipeCloseExhaustionFixture',
            'scripts/lib/runtime/commandPipes.php', 'require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function fclose($handle) {
    $slot = array_search($handle, $GLOBALS['handles'], true);
    $GLOBALS['events'][] = $slot;
    if (in_array($slot, $GLOBALS['slots'], true)) return $GLOBALS['value'];
    \fclose($handle);
    if ($slot === $GLOBALS['faultSlot']) throw $GLOBALS['fault'];
    return true;
}
PHP).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, 0, 1, 1.0, '1', [], ['unused']] as $valueIndex => $value)
foreach ([[], [0], [1], [2], [0, 2], [0, 1, 2]] as $slots)
foreach ([null, 0, 1, 2] as $faultSlot)
foreach ([false, true] as $errorFirst) {
    if (in_array($faultSlot, $slots, true)) continue;
    $GLOBALS['handles'] = $GLOBALS['events'] = [];
    $GLOBALS['fault'] = $errorFirst ? new \Error('close fault') : new \RuntimeException('close fault');
    $expectedEvents = [];
    foreach (range(0, 2) as $slot) {
        $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
        $expectedEvents[] = $slot;
        if (in_array($slot, $slots, true)) $expectedEvents[] = $slot;
    }
    $closed = \pmssTestingClosedMemoryStreamCreate();
    $context = stream_context_create();
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssProcessPipesClose',
        $GLOBALS['handles'], [array_merge([null, false, $closed, $context], $GLOBALS['handles'])]);
    // The first exhausted pipe wins over later throwables, and earlier throwables retain identity.
    if ($faultSlot !== null && $faultSlot < ($slots[0] ?? PHP_INT_MAX)) {
        $expected = $caught === $GLOBALS['fault'];
    } elseif ($slots !== []) {
        $expected = $caught instanceof \RuntimeException
            && get_class($caught) === \RuntimeException::class && $caught->getMessage() === 'Unable to close command pipe';
    } else {
        $expected = $caught === null;
    }
    // Observe still-live streams before the fixture closes them with native fclose().
    if (!$expected || $result !== null || $live !== count($slots) || $GLOBALS['events'] !== $expectedEvents
        || !is_resource($context)) $rows[] = [$valueIndex, $slots, $faultSlot, $errorFirst];
    // Exhaustion or a close fault on one call must not prevent a later clean descriptor set from closing.
    $recoveryCase = [$valueIndex, $slots, $faultSlot, $errorFirst];
    $GLOBALS['slots'] = $GLOBALS['handles'] = $GLOBALS['events'] = [];
    $GLOBALS['faultSlot'] = null;
    foreach (range(0, 2) as $slot) $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssProcessPipesClose',
        $GLOBALS['handles'], [$GLOBALS['handles']]);
    if ([$result, $caught, $live, $GLOBALS['events'], is_resource($context)] !== [null, null, 0, [0, 1, 2], true]) {
        $rows[] = ['recovery', $recoveryCase];
    }
    // Case variables are globals in this child; restore the surrounding traversal after the clean call.
    [$valueIndex, $slots, $faultSlot, $errorFirst] = $recoveryCase;
}
PHP)));
    }
}
