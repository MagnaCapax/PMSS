<?php
/** Pure mdstat parsing shared by storage snapshots and scheduled RAID checks. @license GPL-3.0-only */

require_once __DIR__.'/common.php';

/** Interpret successful mdadm detail output; malformed/partial responses remain unknown. */
function pmssStorageHealthRaidBitmapParse(string $detail): ?bool
{
    if (strpos($detail, "\0") !== false
        || preg_match('/^[ \t]*Raid Level[ \t]*:[ \t]*raid\d+[ \t]*\r?$/m', $detail) !== 1
        || preg_match('/^[ \t]*State[ \t]*:[ \t]*\S[^\r\n]*\r?$/m', $detail) !== 1) {
        return null;
    }
    // mdadm omits the field when absent; internal and external bitmaps both emit it.
    if (preg_match('/^[ \t]*Intent Bitmap[ \t]*:[ \t]*([^\r\n]*)/m', $detail, $matches) === 1) {
        return trim($matches[1]) === '' ? null : true;
    }
    return false;
}

/** Return unknown when mdstat has no member summary; counts and missing members both matter. */
function pmssStorageHealthRaidDetailDegradedState(string $detail): ?bool
{
    // A valid member summary cannot certify a corrupt surrounding observation.
    if (pmssFilesystemPathHasNulByte($detail)) return null;
    if (preg_match('/\[(\d+)\/(\d+)\]\s*\[([U_]+)\]/', $detail, $matches) !== 1) return null;
    // Missing members remain decisive even when the numeric summary is corrupt.
    if (strpos($matches[3], '_') !== false) return true;
    // Saturated casts can make distinct oversized counts falsely appear healthy.
    $counts = pmssUnsignedDecimalIntFieldsParse([$matches[1], $matches[2]]);
    return $counts === null ? null : $counts[0] !== $counts[1];
}

/**
 * Parse mdadm array status text.
 *
 * @return array<int, array<string, mixed>>
 */
function pmssStorageHealthRaidEntriesParse(string $mdstat, string $timestamp): array
{
    // Direct callers need the same refusal as acquisition, before trim() hides NULs.
    if (pmssFilesystemPathHasNulByte($mdstat)) return [];
    $entries = [];
    foreach (pmssConfigTextLines($mdstat, []) as $trimmed) {
        if (preg_match('/^(md\\d+)\\s*:\\s*(\\w+)\\s+(raid\\d)\\s+(.*)$/', $trimmed, $matches)) {
            $entries[] = [
                'timestamp' => $timestamp,
                'kind' => 'raid',
                'array' => $matches[1],
                'level' => $matches[3],
                'state' => $matches[2],
                'detail' => $matches[4],
                'ok' => true,
                'severity' => 'ok',
                'flags' => pmssStorageHealthRaidDetailDegradedState($matches[4]) === true ? ['degraded'] : [],
            ];
            $last = count($entries) - 1;
        } elseif (!empty($entries) && preg_match('/\b(check|resync|recovery|reshape)\b/', $trimmed, $operation) === 1) {
            $entries[$last]['flags'][] = 'rebuild_in_progress';
            $entries[$last]['operation'] = $operation[1];
            $entries[$last]['resync'] = $trimmed;
        } elseif (!empty($entries) && pmssStorageHealthRaidDetailDegradedState($trimmed) === true) {
            // Real /proc/mdstat prints the [n/m] [UU_] summary on the blocks
            // line below the array line, not in the array detail; a degraded
            // member summary there marks the array just the same.
            if (!in_array('degraded', $entries[$last]['flags'], true)) $entries[$last]['flags'][] = 'degraded';
        }
    }
    // Keep RAID's field order and repeated activity flags in the persisted payload.
    return array_map('pmssStorageHealthEntryStatusApply', $entries);
}

/** Add the nullable bitmap observation and derive RAID status without deduplicating activity flags. */
function pmssStorageHealthRaidBitmapApply(array $entry, ?bool $bitmap): array
{
    $entry['write_intent_bitmap'] = $bitmap;
    if ($bitmap !== true) {
        $entry['flags'][] = $bitmap === false ? 'no_write_intent_bitmap' : 'write_intent_bitmap_unknown';
        $entry['message'] = $bitmap === false
            ? 'No write-intent bitmap: an unclean stop will force a full resync.'
            : 'Write-intent bitmap state unknown: mdadm detail unavailable or incomplete.';
    }
    return pmssStorageHealthEntryStatusApply($entry);
}

/**
 * Detect performance-limiting conditions (e.g., RAID resync/rebuild).
 *
 * @param array<int, array<string,mixed>> $raidEntries
 * @return array<string,string>|null ['status','reason','array']
 */
function pmssStorageHealthPerformanceStatus(array $raidEntries): ?array
{
    foreach ($raidEntries as $entry) {
        $flags = (array) ($entry['flags'] ?? []);
        $isRebuild = in_array('rebuild_in_progress', $flags, true);
        // Bitmap warnings describe recovery risk, not current performance or redundancy.
        if ((($entry['severity'] ?? 'ok') === 'warn' && $flags !== []
                && array_diff($flags, ['no_write_intent_bitmap', 'write_intent_bitmap_unknown']) === [])
            || (!$isRebuild && !in_array('degraded', $flags, true) && (string) ($entry['severity'] ?? 'ok') === 'ok')) {
            continue;
        }
        $array = (string) ($entry['array'] ?? 'md');
        return ['status' => 'performance_limited', 'reason' => $isRebuild ? 'RAID '.$array.' '.((string) ($entry['operation'] ?? 'resync')).' in progress' : 'RAID '.$array.' degraded', 'array' => $array];
    }
    return null;
}
