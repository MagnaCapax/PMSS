<?php
/** Memory-stream process primitives for hermetic cleanup fault fixtures. @license GPL-3.0-only */

namespace PMSS\Testing\ProcessFixture;

require_once __DIR__.'/filesystem.php';

/** Export fixture primitives beside caller-owned process and I/O shims. */
function source(string $namespace): string
{
    $source = 'namespace '.$namespace.';';
    foreach (['fault', 'observe', 'pipeOpen', 'release', 'resourcesLive', 'resourcesClose'] as $function) {
        $source .= \pmssTestingFunctionExport(__NAMESPACE__.'\\'.$function, $namespace);
    }
    return $source;
}

/** Throw the configured object itself so later-fault identity remains observable. */
function fault($key)
{
    if (isset($GLOBALS['faults'][$key])) {
        $GLOBALS['lastFault'] = $GLOBALS['faults'][$key];
        throw $GLOBALS['lastFault'];
    }
}

/** Record an operation before dispatching its configured fault. */
function observe($phase): void
{
    $GLOBALS['events'][] = $phase;
    fault($phase);
}

/** Acquire and label a fake pipe; callers retain missing/invalid-pipe scenarios. */
function pipeOpen($index, $name)
{
    $handle = $GLOBALS['handles'][$index] = \fopen('php://memory', 'w+');
    $GLOBALS['names'][(int) $handle] = $name;
    return $handle;
}

/** Release with the shared before/after fault protocol, including repeated attempts. */
function release($phase, $handle): void
{
    $GLOBALS['events'][] = $phase;
    $attempt = $GLOBALS['attempts'][$phase] = ($GLOBALS['attempts'][$phase] ?? 0) + 1;
    fault($phase.'-'.$attempt.'-before');
    \fclose($handle);
    fault($phase.'-'.$attempt.'-after');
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
