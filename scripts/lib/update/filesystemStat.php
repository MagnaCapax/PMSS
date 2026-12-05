<?php
/** Filesystem stat decoding and inode-density transforms. @license GPL-3.0-only */

/**
 * Parse the `stat -f -c "%S %b %c"` output needed for inode density checks.
 *
 * @return array{block_size:int,blocks:int,inodes:int}|null
 */
function pmssFilesystemStatLineParse(string $line): ?array
{
    // Observation parsing rejects NUL corruption before whitespace normalization.
    if (($parts = pmssObservedLineColumns($line, 3)) === []) {
        return null;
    }

    // Decode together, retaining the positive-counter policy and ordered field names.
    $values = pmssUnsignedDecimalIntFieldsParse(array_combine(['block_size', 'blocks', 'inodes'], array_slice($parts, 0, 3)));
    return $values !== null && min($values) > 0 ? $values : null;
}

/** Return bytes-per-inode for a parsed filesystem stat row. */
function pmssFilesystemBytesPerInode(array $stats): ?float
{
    foreach (['block_size', 'blocks', 'inodes'] as $key) {
        if (($value = pmssFiniteNonNegativeFloat($stats[$key] ?? null)) === null || $value <= 0.0) {
            return null;
        }
    }

    $density = ((float) $stats['block_size'] * (float) $stats['blocks']) / (float) $stats['inodes'];
    // Finite operands can still overflow or underflow during arithmetic.
    return is_finite($density) && $density > 0.0 ? $density : null;
}

/** Format a bytes-per-inode value for concise operator logs. */
function pmssFilesystemBytesPerInodeFormat(float $bytes): string
{
    return pmssFormatBytes($bytes, 1, 1).' per inode';
}
