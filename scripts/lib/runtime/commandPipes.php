<?php
/** Nonblocking output collection for command capture. */

require_once __DIR__.'/filesystem.php';

function pmssProcessPipeDescriptorSpec(string $stdinMode = 'r', string $stdoutMode = 'w', string $stderrMode = 'w'): array
{
    return [0 => ['pipe', $stdinMode], 1 => ['pipe', $stdoutMode], 2 => ['pipe', $stderrMode]];
}

/** Attempt every live pipe close with one retry, then propagate the first close failure unchanged. */
function pmssProcessPipesClose(array $pipes): void
{
    $failure = null;
    foreach ($pipes as $pipe) {
        // A failed close can leave its stream live; retry once without delaying the other pipes indefinitely.
        for ($attempt = 0; $attempt < 2 && pmssStreamHandleIsOpen($pipe); $attempt++) {
            try {
                fclose($pipe);
            } catch (\Throwable $error) {
                // One wrapper's failure must not strand the remaining descriptors.
                if ($failure === null) $failure = $error;
            }
        }
        // Exhausted retries cannot silently certify cleanup while an owned stream remains live.
        if ($failure === null && pmssStreamHandleIsOpen($pipe)) {
            $failure = new \RuntimeException('Unable to close command pipe');
        }
    }
    if ($failure !== null) throw $failure;
}

/**
 * @return array{stdout:string,stderr:string,timed_out:bool}
 */
function pmssCommandOutputPipesDrain(array $pipes, int $timeoutSec, float $startedAt, int $maxBuffer = 0, bool $mirrorOutput = false, string $streamSelectError = ''): array
{
    $output = ['stdout' => '', 'stderr' => ''];
    $timedOut = false;
    $streamFailed = false;

    // Validate both channels before consuming either; invalid handles must not
    // turn a partial launch/cleanup failure into a PHP stream-operation fatal.
    if (!pmssStreamHandleIsOpen($pipes[1] ?? null) || !pmssStreamHandleIsOpen($pipes[2] ?? null)) return ['stdout' => '', 'stderr' => $streamSelectError, 'timed_out' => false];
    // An unusable origin cannot enforce a deadline; unbounded capture leaves it unused.
    if ($timeoutSec > 0 && !is_finite($startedAt)) return ['stdout' => '', 'stderr' => $streamSelectError, 'timed_out' => false];

    while (true) {
        $read = [];
        foreach ([1, 2] as $index) {
            // A previous read or stream callback may have closed a borrowed channel.
            if (!pmssStreamHandleIsOpen($pipes[$index])) { $streamFailed = true; break 2; }
            $eof = feof($pipes[$index]);
            // Only native EOF evidence can select or retire a channel; corruption uses stream failure.
            if (!is_bool($eof)) { $streamFailed = true; break 2; }
            if (!$eof) {
                $read[] = $pipes[$index];
            }
        }
        // EOF callbacks can retire either channel, including one reporting completion.
        foreach ([1, 2] as $index) {
            if (!pmssStreamHandleIsOpen($pipes[$index])) { $streamFailed = true; break 2; }
        }
        if ($read === []) {
            break;
        }

        $watched = $read;
        $write = $except = [];
        $ready = stream_select($read, $write, $except, 0, 200000);
        // Poll callbacks can retire an unselected or completed channel; refuse before any further read.
        foreach ([1, 2] as $index) {
            if (!pmssStreamHandleIsOpen($pipes[$index])) { $streamFailed = true; break 2; }
        }
        // Aliases can share a ready descriptor; zero readiness must still select no streams.
        if (!is_int($ready) || !is_array($read) || $ready < 0 || $ready > count($read)
            || ($ready === 0 && $read !== [])) {
            $streamFailed = true;
            break;
        }
        // Validate the entire selection before any read; preserve input aliases but reject extra copies.
        foreach ($read as $stream) {
            $index = array_search($stream, $watched, true);
            if ($index === false || !pmssStreamHandleIsOpen($stream)) { $streamFailed = true; break 2; }
            unset($watched[$index]);
        }

        foreach ($read as $stream) {
            // Reading an earlier channel can invalidate a later selected stream.
            if (!pmssStreamHandleIsOpen($stream)) { $streamFailed = true; break 2; }
            $chunk = fread($stream, 8192);
            // Failed, malformed or oversized reads cannot enter capture or mirroring; empty text may be transient.
            if (!is_string($chunk) || strlen($chunk) > 8192) { $streamFailed = true; break 2; }
            if ($chunk === '') {
                continue;
            }

            // Both channels retain the same tail; mirroring preserves their original sinks.
            $channel = $stream === $pipes[1] ? 'stdout' : 'stderr';
            $output[$channel] .= $chunk;
            if ($maxBuffer > 0 && strlen($output[$channel]) > $maxBuffer) {
                $output[$channel] = substr($output[$channel], -$maxBuffer);
            }
            if ($mirrorOutput) {
                $sink = $channel === 'stdout' ? STDOUT : STDERR;
                // Borrowed console streams may retire during output callbacks; never flush a stale sink.
                if (!pmssStreamHandleIsOpen($sink)) { $streamFailed = true; break 2; }
                if ($channel === 'stdout') {
                    echo $chunk;
                } elseif (fwrite($sink, $chunk) !== strlen($chunk)) {
                    $streamFailed = true;
                    break 2;
                }
                // Failed writes/flushes retain captured bytes and the existing stream-failure diagnostic.
                if (!pmssStreamHandleIsOpen($sink) || fflush($sink) !== true || !pmssStreamHandleIsOpen($sink)) {
                    $streamFailed = true;
                    break 2;
                }
            }
        }

        // Polling and reads can retire borrowed channels; a deadline must not hide that failure.
        foreach ([1, 2] as $index) {
            if (!pmssStreamHandleIsOpen($pipes[$index])) { $streamFailed = true; break 2; }
        }
        if ($timeoutSec > 0) {
            $now = microtime(true);
            // Corrupt clock observations must not coerce values or silently disable the deadline.
            if (!is_float($now) || !is_finite($now)) { $streamFailed = true; break; }
            if (($now - $startedAt) > $timeoutSec) { $timedOut = true; break; }
        }
    }

    if ($streamFailed && $streamSelectError !== '') {
        $output['stderr'] .= ($output['stderr'] !== '' ? "\n" : '').$streamSelectError;
    }
    return $output + ['timed_out' => $timedOut];
}
