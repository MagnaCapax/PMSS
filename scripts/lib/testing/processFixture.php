<?php
/** Memory-stream process primitives for hermetic cleanup fault fixtures. @license GPL-3.0-only */

namespace PMSS\Testing\ProcessFixture;

require_once __DIR__.'/filesystem.php';

/** Export fixture primitives beside caller-owned process and I/O shims. */
function source(string $namespace): string
{
    $source = 'namespace '.$namespace.';';
    $source .= \pmssTestingFunctionExport('pmssTestingOperationCapture', $namespace);
    foreach (['caseStart', 'operationCapture', 'fault', 'observe', 'launchRecord', 'processOpen', 'pipeOpen', 'release', 'resourcesLive', 'resourcesClose'] as $function) {
        $source .= \pmssTestingFunctionExport(__NAMESPACE__.'\\'.$function, $namespace);
    }
    return $source;
}

/** Reset process observations and construct each case's original throwable objects. */
function caseStart(array $keys, string $type, string $messageSuffix = ''): void
{
    $GLOBALS['events'] = $GLOBALS['faults'] = $GLOBALS['handles'] = $GLOBALS['names'] = $GLOBALS['attempts'] = [];
    $GLOBALS['process'] = $GLOBALS['lastFault'] = null;
    foreach ($keys as $key) $GLOBALS['faults'][$key] = new $type($key.$messageSuffix);
}

/** Capture a result or the actual throwable, observing leaks before caller-owned cleanup. */
function operationCapture(callable $operation): array { return \array_merge(pmssTestingOperationCapture($operation), [resourcesLive()]); }

/** Throw the configured object itself so later-fault identity remains observable. */
function fault($key)
{
    if (isset($GLOBALS['faults'][$key])) {
        $GLOBALS['lastFault'] = $GLOBALS['faults'][$key];
        throw $GLOBALS['lastFault'];
    }
}

/** Record an operation and dispatch its fault before returning the selected result. */
function observe($phase, $result = null)
{
    $GLOBALS['events'][] = $phase;
    fault($phase);
    return $result;
}

/** Retain launch arguments before an optional acquisition fault, without opening anything. */
function launchRecord(array $launch, bool $canFault = true): void
{
    $GLOBALS['events'][] = 'open';
    $GLOBALS['launch'] = $launch;
    if ($canFault) fault('open');
}

/** Expand unchanged traces for the selected throwable family; case order stays caller-owned. */
function faultCases(array $traces, string $type): array
{
    $cases = [];
    foreach ($traces as [$keys, $events]) $cases[] = ['fault', $keys, $type, $events, null];
    return $cases;
}

/** Acquire and label a fake pipe; callers retain missing/invalid-pipe scenarios. */
function pipeOpen($index, $name)
{
    $handle = $GLOBALS['handles'][$index] = \fopen('php://memory', 'w+');
    $GLOBALS['names'][(int) $handle] = $name;
    return $handle;
}

/** Acquire the caller's ordered pipe labels before the fake process handle. */
function processOpen(&$pipes, array $names)
{
    foreach ($names as $index => $name) $pipes[$index] = pipeOpen($index, $name);
    return $GLOBALS['process'] = \fopen('php://memory', 'w+');
}

/** Return the selected result only after release and its before/after fault protocol. */
function release($phase, $handle, $result = null)
{
    $GLOBALS['events'][] = $phase;
    $attempt = $GLOBALS['attempts'][$phase] = ($GLOBALS['attempts'][$phase] ?? 0) + 1;
    fault($phase.'-'.$attempt.'-before');
    \fclose($handle);
    fault($phase.'-'.$attempt.'-after');
    return $result;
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
    foreach ($GLOBALS['handles'] as $handle) if (is_resource($handle)) \fclose($handle);
    if (is_resource($GLOBALS['process'])) \fclose($GLOBALS['process']);
}
