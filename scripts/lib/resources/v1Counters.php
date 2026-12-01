<?php
/** Read scalar and key/value cgroup-v1 counters with the existing sentinel and duplicate policy. */
require_once dirname(__DIR__).'/runtime.php';

// UINT64_MAX casts to PHP_INT_MAX (9223372036854775807) in PHP. systemd reports it
// for unavailable slice properties on cgroup v1 (#467). Treat any value at/above this
// sentinel as "absent" so it never poisons the per-user resource log.
const PMSS_RESOURCE_COUNTER_SENTINEL = PHP_INT_MAX;

/** Read one non-negative integer cgroup counter file, rejecting the UINT64_MAX sentinel. */
function pmssResourceLogReadSysfsCounter(string $path): ?int
{
    $value = pmssReadRegularFileInt($path, -1);
    return ($value < 0 || $value >= PMSS_RESOURCE_COUNTER_SENTINEL) ? null : $value;
}

/** Read requested v1 key/value counters once, retaining the first valid row per field. */
function pmssResourceLogReadMemoryStatFields(string $path, array $fields): array
{
    // Refuse malformed selectors before key conversion or reading a partial selection.
    foreach ($fields as $field) {
        if (!is_string($field) && !is_int($field)) return [];
    }
    $wanted = array_fill_keys($fields, true); $values = [];
    foreach (pmssTextLines(pmssReadRegularFileContents($path) ?? '') as $line) {
        // Keep malformed rows from claiming a field ahead of a later valid duplicate.
        if (pmssFilesystemPathHasNulByte($line) || ($columns = pmssConfigLineColumns($line, 2, [], 2)) === []) continue;
        [$name, $value] = $columns;
        if (!isset($wanted[$name]) || !ctype_digit((string) $value)) continue;
        // Even an overflowing first numeric row claims the field; later duplicates stay ignored.
        unset($wanted[$name]); $parsed = pmssUnsignedDecimalIntParse($value);
        if ($parsed !== null && $parsed < PMSS_RESOURCE_COUNTER_SENTINEL) $values[$name] = $parsed;
    }
    return $values;
}

/** Retain the single-field reader contract for existing callers. */
function pmssResourceLogReadMemoryStatField(string $path, string $field): ?int { return pmssResourceLogReadMemoryStatFields($path, [$field])[$field] ?? null; }
