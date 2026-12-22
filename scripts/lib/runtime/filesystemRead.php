<?php
/** Checked regular-file acquisition and record decoding. @license GPL-3.0-only */

/**
 * Most bytes the unbounded readers return (32 MiB). Their callers read configuration, state and /proc text; the largest
 * file shipped under etc/ and scripts/ is 356 KB, so the cap leaves about 90 times that. A larger file reads as unreadable.
 */
if (!defined('PMSS_REGULAR_FILE_READ_CAP_BYTES')) define('PMSS_REGULAR_FILE_READ_CAP_BYTES', 33554432);

/** Read a bounded regular file and optionally return the metadata from its opened inode. */
function pmssReadRegularFileContentsVerified(string $path, ?int $requiredUid = null, int $maxBytes = 4096, ?array &$metadata = null): ?string { return pmssRegularFileRead($path, $requiredUid, $maxBytes, $metadata); }

/** Preserve the unbounded reader's relative-path and pseudo-file support. */
function pmssReadRegularFileContents(string $path): ?string { return pmssRegularFileRead($path); }

/** One checked-open lifetime; only bounded reads require owner, size, and complete-length checks. */
function pmssRegularFileRead(string $path, ?int $requiredUid = null, ?int $maxBytes = null, ?array &$metadata = null): ?string
{
    $metadata = null;
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return null;
    // Bounded reads require absolute paths and a representable one-byte overread.
    if ($maxBytes !== null && ($path[0] !== '/' || $maxBytes < 1 || $maxBytes === PHP_INT_MAX)) return null;
    clearstatcache(true, $path);
    $entry = @lstat($path);
    if (!pmssUserFileStatIsSingleRegular($entry)) return null;
    $handle = pmssRegularFileOpenVerified($path, $entry, $opened);
    if ($handle === false) return null;
    try {
        if (!pmssUserFileStatIsSingleRegular($opened)
            || ($requiredUid !== null && ($opened['uid'] ?? null) !== $requiredUid)
            // Only native nonnegative sizes can establish a bounded read's length.
            || ($maxBytes !== null && (!is_int($opened['size'] ?? null)
                || $opened['size'] < 0 || $opened['size'] > $maxBytes))
            // An unbounded read is still capped: a pseudo-file reports size 0, so only a larger reported size refuses early.
            || ($maxBytes === null && is_int($opened['size'] ?? null) && $opened['size'] > PMSS_REGULAR_FILE_READ_CAP_BYTES)) return null;
        $limit = $maxBytes ?? PMSS_REGULAR_FILE_READ_CAP_BYTES;
        $contents = @stream_get_contents($handle, $limit + 1);
        if (!is_string($contents) || strlen($contents) > $limit || ($maxBytes !== null && strlen($contents) !== $opened['size'])) return null;
    } finally {
        // A read callback may retire the stream; do not close twice or mask its original fault.
        $closed = pmssStreamHandleIsOpen($handle) ? @fclose($handle) : false;
    }
    // A failed close cannot certify contents or publish an opened-inode snapshot.
    if ($closed !== true) return null;
    $metadata = $opened;
    return $contents;
}

function pmssReadRegularFileTrimmed(string $path): ?string { return (($contents = pmssReadRegularFileContents($path)) === null) ? null : trim($contents); }
function pmssReadRegularFileNonEmptyLines(string $path): array { return pmssNonEmptyStrings(pmssTextLines(pmssReadRegularFileContents($path) ?? '')); }

/** Decode legacy array payloads without instantiating serialized classes. */
function pmssSerializedArrayDecode(string $raw): ?array { $data = @unserialize($raw, ['allowed_classes' => false]); return is_array($data) ? $data : null; }

function pmssReadSerializedArrayFile(string $path): ?array { $raw = pmssReadRegularFileContents($path); return $raw === null || $raw === '' ? null : pmssSerializedArrayDecode($raw); }

function pmssReadOptionalSerializedArrayFile(string $path, string $label = 'serialized array file'): array
{
    if (pmssFilesystemPathHasNulByte($path) || !file_exists($path)) return [];
    $payload = pmssReadSerializedArrayFile($path);
    if ($payload === null) throw new RuntimeException('Invalid '.$label.': '.$path);
    return $payload;
}

function pmssReadRequiredRegularFile(string $path, string $label = 'required file'): string
{
    if (!pmssRegularFilePathIsReadable($path)) throw new RuntimeException('Missing '.$label.': '.$path);
    $contents = pmssReadRegularFileContents($path);
    if ($contents === null) throw new RuntimeException('Unable to read '.$label.': '.$path);
    return $contents;
}

/** Reject malformed numeric bytes before whitespace normalization can hide them. */
function pmssReadRegularFileDigits(string $path): ?string
{
    $raw = pmssReadRegularFileContents($path);
    if ($raw === null || strpos($raw, "\0") !== false) return null;
    $digits = trim($raw);
    // Unknown validator evidence cannot certify file bytes as a numeric marker.
    return ctype_digit($digits) === true ? $digits : null;
}
function pmssColonRecordFieldsLookup(string $path, string $recordName, int $minFields = 2, bool $skipEmptyLines = true): ?array
{
    // Only a successful no-match can authorize reading records for this selector.
    if ($recordName === '' || $minFields < 1 || strpos($recordName, ':') !== false || preg_match('/[\r\n\0\/]/', $recordName) !== 0 || !pmssRegularFilePathIsReadable($path)) return null;
    $flags = FILE_IGNORE_NEW_LINES | ($skipEmptyLines ? FILE_SKIP_EMPTY_LINES : 0);
    $lines = @file($path, $flags);
    if (!is_array($lines)) return null;
    $prefix = $recordName.':';
    foreach ($lines as $line) {
        if (!is_string($line) || strpos($line, $prefix) !== 0) continue;
        $fields = explode(':', $line);
        return count($fields) >= $minFields ? $fields : null;
    }
    return null;
}

function pmssReadRegularFileInt(string $path, int $default = 0): int
{
    return pmssUnsignedDecimalIntParse(pmssReadRegularFileDigits($path) ?? '') ?? $default;
}
