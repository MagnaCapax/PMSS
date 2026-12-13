<?php
/** Reset fork-diagnostic throttling and capture non-identity logs for hermetic input fixtures. @license GPL-3.0-only */

require_once __DIR__.'/../../testing/inputFixture.php';

/** Use the caller's intercepted diagnostic function; faults propagate without conversion or cleanup. */
function pmssTestingForkDiagnosticsCapture(callable $dump, string $context): array
{
    unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
    $logs = [];
    $dump($context, static function ($line) use (&$logs) { $logs[] = $line; });
    // The first line contains live PID/UID metadata, unrelated to these input boundaries.
    return array_slice($logs, 1);
}
