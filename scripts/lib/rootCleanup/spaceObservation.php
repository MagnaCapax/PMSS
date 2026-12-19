<?php
/** Validate native root-cleanup disk-space observations before integer conversion. @license GPL-3.0-only */

/** Preserve zero and finite float truncation; unknown or unrepresentable bytes stay unavailable. */
function pmssSafeRootCleanupSpaceBytes($value): ?int
{
    // Keep the security-log tier's existing bounds at every disk-space read boundary.
    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
        || $value < 0 || $value >= PHP_INT_MAX) {
        return null;
    }
    return (int) $value;
}
