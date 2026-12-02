<?php
/** Capture stdout and results in isolated PHP fixtures. @license GPL-3.0-only */

/** Return [result, output], releasing the buffer while preserving thrown objects. */
function pmssTestingStdoutCapture(callable $operation, array $arguments = []): array
{
    \ob_start();
    try { return [$operation(...$arguments), (string) \ob_get_contents()]; }
    finally { \ob_end_clean(); }
}

/** Capture stdout through child exit; release the buffer before rendering the caller's report. */
function pmssTestingStdoutShutdownCapture(callable $report): void
{
    \ob_start();
    \register_shutdown_function(static function () use ($report): void { echo $report(\ob_get_clean()); });
}
