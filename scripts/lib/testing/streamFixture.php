<?php
/** Capture memory-stream output and assemble stream-close shims for hermetic fixtures. @license GPL-3.0-only */

require_once __DIR__.'/filesystem.php';

/** Capture callback results and bytes before native cleanup; callback faults propagate unchanged. */
function pmssTestingMemoryStreamCapture(callable $operation, array $arguments = []): array
{
    $handle = pmssTestingMemoryStreamCreate();
    try {
        $result = $operation($handle, ...$arguments);
        \rewind($handle);
        return [$result, \stream_get_contents($handle)];
    } finally { \fclose($handle); }
}

/** Keep setup, fault, result and event expressions in the child shim's scope, before native closure. */
function pmssTestingMemoryStreamCloseSource(string $failure = 'null', string $result = 'true',
    string $event = "['close']", string $before = ''): string
{
    return 'function fclose($handle) { '.$before.'return \\pmssTestingMemoryStreamClose($handle, $GLOBALS["events"], '
        .$failure.', '.$result.', '.$event.'); }';
}
