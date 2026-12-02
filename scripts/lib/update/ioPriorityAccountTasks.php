<?php
/** Numeric task discovery and single-task ionice command observations. @license GPL-3.0-only */

/** Numeric directory entries of $dir in ascending order; empty when it cannot be read. */
function pmssIoPriorityNumericEntries(string $dir): array
{
    $entries = pmssDirectoryEntriesRead($dir);
    $numeric = array_map('intval', array_filter(is_array($entries) ? $entries : [], static function ($entry): bool {
        return ctype_digit((string) $entry);
    }));
    sort($numeric);
    return $numeric;
}

/** `ionice -p` output for one task id; null when it cannot be read (the task may have exited). One id per call: the output names no id. */
function pmssIoPriorityIoniceRead(int $tid): ?string
{
    $out = [];
    $rc = 1;
    exec(pmssBuildCommand('ionice', ['-p', (string) $tid]).' 2>/dev/null', $out, $rc);
    return $rc === 0 ? implode("\n", $out) : null;
}

/** Put one task id in best-effort level 4. */
function pmssIoPriorityIoniceSet(int $tid): bool
{
    $out = [];
    $rc = 1;
    exec(pmssBuildCommand('ionice', ['-c', '2', '-n', '4', '-p', (string) $tid]).' 2>&1', $out, $rc);
    return $rc === 0;
}
