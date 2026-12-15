<?php
/** Capture stdout and results in isolated PHP fixtures. @license GPL-3.0-only */

require_once __DIR__.'/filesystem.php';

/** Emit case rows in child top-level scope; callers retain setup, case bodies and assertions. */
function pmssTestingCaseRowsSource(array $cases, string $body): string
{
    // Keep $case and body assignments visible to namespace shims through $GLOBALS.
    return '$cases = '.var_export($cases, true).';$rows = [];'."\n"
        .'foreach ($cases as $case) {'."\n".$body."\n}\n"
        .'echo json_encode($rows);';
}

/** Emit keyed process-case rows with caller-imported caseKinds(), retaining child top-level scope. */
function pmssTestingProcessKeyedRowsSource(array $cases, string $body): string
{
    // Top-level destructuring must keep publishing case variables to the shims' $GLOBALS.
    return '$cases = '.var_export($cases, true).'; $rows = [];'
        .'foreach ($cases as [$case, $keys]) foreach (caseKinds($keys, $keys !== []) as $kind) {'
        .$body."\n}\necho json_encode(\$rows);";
}

/** Capture result/message pairs, rethrowing faults outside the caller's original catch boundary. */
function pmssTestingOperationMessageCapture(callable $operation, array $arguments = [], string $caughtClass = \Throwable::class): array
{
    [$result, $error] = \pmssTestingOperationCapture($operation, $arguments);
    if ($error !== null && !($error instanceof $caughtClass)) throw $error;
    return [$result, $error === null ? null : $error->getMessage()];
}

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
