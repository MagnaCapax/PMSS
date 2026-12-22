<?php
/** Assemble namespace-local stream-close shims for hermetic fixtures. @license GPL-3.0-only */

/** Keep setup, fault, result and event expressions in the child shim's scope, before native closure. */
function pmssTestingMemoryStreamCloseSource(string $failure = 'null', string $result = 'true',
    string $event = "['close']", string $before = ''): string
{
    return 'function fclose($handle) { '.$before.'return \\pmssTestingMemoryStreamClose($handle, $GLOBALS["events"], '
        .$failure.', '.$result.', '.$event.'); }';
}
