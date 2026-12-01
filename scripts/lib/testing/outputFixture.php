<?php
/** Capture stdout and results in isolated PHP fixtures. @license GPL-3.0-only */

/** Return [result, output], releasing the buffer while preserving thrown objects. */
function pmssTestingStdoutCapture(callable $operation, array $arguments = []): array
{
    \ob_start();
    try { return [$operation(...$arguments), (string) \ob_get_contents()]; }
    finally { \ob_end_clean(); }
}
