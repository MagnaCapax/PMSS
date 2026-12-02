<?php
/** Memory-stream process primitives for hermetic cleanup fault fixtures. @license GPL-3.0-only */

namespace PMSS\Testing\ProcessFixture;

require_once __DIR__.'/filesystem.php';

/** Import fixture primitives beside caller-owned shims, retaining optional local adapters. */
function source(string $namespace, array $functions = ['caseStart', 'caseKinds', 'caseFailures', 'caseFaultKeys', 'caseObserve', 'operationCapture', 'fault', 'observe', 'observeFirst', 'launchRecord', 'processOpen', 'pipeOpen', 'release', 'releaseThenObserve', 'resourcesLive', 'resourcesClose']): string
{
    return 'namespace '.$namespace.';require_once '.\var_export(__FILE__, true).';'
        .'use function pmssTestingOperationCapture;use function '.__NAMESPACE__.'\\{'.implode(', ', $functions).'};';
}

/** Reset observations and build keyed faults from phase names or a key/message map; null disables faults. */
function caseStart(array $keys, ?string $type, string $messageSuffix = ''): void
{
    $GLOBALS['events'] = $GLOBALS['faults'] = $GLOBALS['handles'] = $GLOBALS['names'] = $GLOBALS['attempts'] = [];
    $GLOBALS['process'] = $GLOBALS['lastFault'] = null;
    foreach ($keys as $key => $message) $GLOBALS['faults'][is_int($key) ? $message : $key] = $type === null ? null : new $type($message.$messageSuffix);
}

/** Reset both throwable families in order, or one ordinary run, preserving caller-selected messages. */
function caseKinds(array $keys, bool $throws = true, string $messageSuffix = ''): iterable
{
    foreach ($throws ? [\RuntimeException::class, \Error::class] : [null] as $kind) {
        caseStart($keys, $kind, $messageSuffix);
        yield $kind;
    }
}

/** Reset observations and yield ordinary or paired fault runs, decoding -throw cases or an explicit phase. */
function caseFailures(string $case, ?string $phase = null): iterable
{
    if ($phase === null && \substr($case, -6) === '-throw') $phase = \substr($case, 0, -6);
    foreach ($phase === null ? [null] : [new \RuntimeException($case), new \Error($case)] as $failure) {
        $GLOBALS['case'] = $case; $GLOBALS['phase'] = $phase; $GLOBALS['failure'] = $failure;
        $GLOBALS['faults'] = $failure === null ? [] : [$phase => $failure];
        $GLOBALS['events'] = $GLOBALS['handles'] = $GLOBALS['modes'] = [];
        yield $failure;
    }
}

/** Decode compound cases without treating ordinary outcomes or refusal markers as faults. */
function caseFaultKeys(string $case, array $ordinary): array
{
    return array_filter(explode('+', $case), static function ($phase) use ($ordinary): bool {
        return !in_array($phase, $ordinary, true) && strpos($phase, '-false') === false
            && strpos($phase, '-null') === false;
    });
}

/** Observe the current case before faults; compound false markers and exact null cases retain their policy. */
function caseObserve($phase, $result = true)
{
    return observe($phase, in_array($phase.'-false', explode('+', $GLOBALS['case']), true) ? false
        : ($GLOBALS['case'] === $phase.'-null' ? null : $result));
}

/** Forward arguments (including references), capturing faults and leaks before caller-owned cleanup. */
function operationCapture(callable $operation, array $arguments = []): array { return \array_merge(pmssTestingOperationCapture($operation, $arguments), [resourcesLive()]); }

/** Throw the configured object itself so later-fault identity remains observable. */
function fault($key)
{
    if (isset($GLOBALS['faults'][$key])) {
        $GLOBALS['lastFault'] = $GLOBALS['faults'][$key];
        throw $GLOBALS['lastFault'];
    }
}

/** Record an event and dispatch its phase or explicit fault key before returning the selected result. */
function observe($event, $result = null, $faultKey = null)
{
    $GLOBALS['events'][] = $event;
    fault($faultKey ?? $event);
    return $result;
}

/** Record every attempt, injecting the selected fault only on its first observation. */
function observeFirst($phase, $result = null)
{
    $GLOBALS['events'][] = $phase;
    $GLOBALS['counts'][$phase] = ($GLOBALS['counts'][$phase] ?? 0) + 1;
    if ($GLOBALS['counts'][$phase] === 1) fault($phase);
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

/** Close the fake resource before recording and injecting its cleanup fault. */
function releaseThenObserve($phase, $handle, $result = null)
{
    \fclose($handle);
    return observe($phase, $result);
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
