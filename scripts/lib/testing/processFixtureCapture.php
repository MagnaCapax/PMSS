<?php
/** Capture process-fixture faults and leaks before native stream cleanup. @license GPL-3.0-only */

namespace PMSS\Testing\ProcessFixture;

require_once __DIR__.'/filesystem.php';

/** Reset the trace and pair the result with ordered events; faults propagate unchanged. */
function operationObserve(callable $operation, array $arguments = []): array
{
    $GLOBALS['events'] = [];
    return [$operation(...$arguments), $GLOBALS['events']];
}

/** Reset the trace and capture result, actual throwable and events without closing caller-owned resources. */
function operationCaptureObserve(callable $operation, array $arguments = []): array
{
    $GLOBALS['events'] = [];
    return array_merge(\pmssTestingOperationCapture($operation, $arguments), [$GLOBALS['events']]);
}

/** Inject each phase's exception then error; retain results, strict fault identity and ordered events. */
function operationFaultRows(array $messages, callable $operation, array $arguments = []): array
{
    return operationFaultArgumentRows($messages, $operation, [$arguments]);
}

/** Visit phases, throwable families and argument sets in order; reset the trace for each invocation. */
function operationFaultArgumentRows(array $messages, callable $operation, array $argumentSets): array
{
    $rows = [];
    foreach ($messages as $phase => $message) {
        foreach (caseKinds([$phase => $message]) as $kind) {
            foreach ($argumentSets as $arguments) {
                [$result, $caught, $events] = operationCaptureObserve($operation, $arguments);
                $rows[] = [$result, $caught === $GLOBALS['faults'][$phase], $events];
            }
        }
    }
    return $rows;
}

/** Promote every reported warning, including suppressed ones; callers retain handler restoration. */
function warningsThrow(): void
{
    \set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
}

/** Define the child-local JSONL reader with read-before-callback tracing and ordered in-memory entries. */
function jsonLineEntriesSource(): string
{
    return <<<'PHP'
function pmssJsonLineFileEach($path, $handler) {
    observe(['read', $path]);
    foreach ($GLOBALS['entries'] as $entry) $handler($entry);
    return true;
}
PHP;
}

/** Forward arguments (including references), capturing faults and leaks before caller-owned cleanup. */
function operationCapture(callable $operation, array $arguments = []): array { return \array_merge(pmssTestingOperationCapture($operation, $arguments), [resourcesLive()]); }

/** Retain the result, actual throwable and pre-cleanup leak observation, then release fake resources. */
function operationCaptureAndClose(callable $operation, array $arguments = []): array
{
    $captured = operationCapture($operation, $arguments);
    resourcesClose();
    return $captured;
}

/** Report strict last-fault identity, pre-cleanup leaks and ordered events after native cleanup. */
function operationTrace(callable $operation, array $arguments = []): array
{
    [$result, $caught, $live] = operationCaptureAndClose($operation, $arguments);
    return [$result, $caught === $GLOBALS['lastFault'], $live, $GLOBALS['events']];
}

/** Report messages and injected-fault identity, permitting operation-created faults when none was injected. */
function operationMessageTrace(callable $operation, array $arguments, ?\Throwable $expectedFault): array
{
    [$result, $caught, $live] = operationCaptureAndClose($operation, $arguments);
    return [$result, $caught === null ? null : $caught->getMessage(),
        $expectedFault === null || $caught === $expectedFault, $live, $GLOBALS['events']];
}

/** Observe every fake resource before fixture-only cleanup can hide a leak. */
function resourcesLive(): bool
{
    $live = is_resource($GLOBALS['process']);
    foreach ($GLOBALS['handles'] as $handle) $live = $live || is_resource($handle);
    return $live;
}

/** Release remaining memory streams through native I/O, outside fault interception. */
function resourcesClose(): void
{
    foreach (\array_merge($GLOBALS['handles'], [$GLOBALS['process']]) as $handle) if (is_resource($handle)) \fclose($handle);
}
