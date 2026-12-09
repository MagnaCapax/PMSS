<?php
/**
 * Swap the tenants may hold on top of the user.slice RAM bound on cgroup v1 (ADR 0373).
 *
 * The memory+swap limit of user.slice is the RAM bound (ADR 0296) plus a headroom: a percentage of the
 * system's swap. The percentage is per-host configuration in /etc/seedbox/config/userSliceSwapPercent,
 * one whole number: a missing or blank file means 50, 0 means no headroom (the ADR 0298 rule, memory+swap
 * equal to the bound) and a value above 100 means 100, all the swap. The limit never exceeds the bound
 * plus the swap total, and it is never unlimited by default.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__).'/runtime/environment.php';
require_once dirname(__DIR__).'/runtime/filesystem.php';

const PMSS_USER_SLICE_SWAP_PERCENT_FILE = '/etc/seedbox/config/userSliceSwapPercent';
const PMSS_USER_SLICE_SWAP_PERCENT_DEFAULT = 50;
const PMSS_USER_SLICE_SWAP_MEMINFO_FILE = '/proc/meminfo';
/** The setting is one short number; a longer file is not it. */
const PMSS_USER_SLICE_SWAP_PERCENT_MAX_BYTES = 64;

/**
 * Decode the text of the per-host percentage file (null when the file is absent or unusable).
 *
 * Absent or blank is the default; text that is not one unsigned whole number is the default with a note;
 * a value above 100 is clamped to 100, because tenants can never hold more than all the swap.
 *
 * @return array{percent: int, note: ?string}
 */
function pmssUserSliceSwapPercentParse(?string $raw): array
{
    $default = PMSS_USER_SLICE_SWAP_PERCENT_DEFAULT;
    if ($raw === null) {
        return ['percent' => $default, 'note' => null];
    }
    // A corrupt read must not become a number after trimming.
    $value = strpos($raw, "\0") === false ? trim($raw) : null;
    if ($value === '') {
        return ['percent' => $default, 'note' => null];
    }
    $percent = $value === null ? null : pmssUnsignedDecimalIntParse($value);
    if ($percent === null) {
        // The text is not echoed: a log line carries only what this code vouches for.
        return ['percent' => $default, 'note' => 'userSliceSwapPercent is not one whole number; using the default '.$default];
    }
    if ($percent > 100) {
        return ['percent' => 100, 'note' => 'userSliceSwapPercent '.$percent.' is above 100; using 100'];
    }
    return ['percent' => $percent, 'note' => null];
}

/**
 * Bytes of swap the tenants may hold on top of the RAM bound: the percentage of the swap total, rounded
 * down to whole MiB so the written limit is page aligned and a rerun finds it unchanged.
 *
 * @return int Never above the swap total.
 */
function pmssUserSliceSwapHeadroomBytes(int $swapTotalBytes, int $percent): int
{
    $total = max(0, $swapTotalBytes);
    $percent = max(0, min(100, $percent));
    // Divide before multiplying so the largest total cannot overflow.
    $share = intdiv($total, 100) * $percent + intdiv(($total % 100) * $percent, 100);
    return $share - $share % 1048576;
}

/**
 * Read the percentage file and the system's swap total and return the headroom for user.slice.
 *
 * A file that is not a small regular file is ignored with a note (the directory is root-only, so the
 * file's owner is not checked again); a missing file is the normal case and has no note. An unreadable or
 * missing swap total counts as no swap, so the limit falls back to the bound alone.
 *
 * @return array{bytes: int, percent: int, swapTotal: int, note: ?string}
 */
function pmssUserSliceSwapHeadroomRead(?string $percentPath = null, ?string $meminfoPath = null): array
{
    $percentPath = $percentPath ?? pmssEnvTrimmed('PMSS_USER_SLICE_SWAP_PERCENT_PATH', PMSS_USER_SLICE_SWAP_PERCENT_FILE);
    $meminfoPath = $meminfoPath ?? pmssEnvTrimmed('PMSS_USER_SLICE_SWAP_MEMINFO_PATH', PMSS_USER_SLICE_SWAP_MEMINFO_FILE);
    $raw = pmssReadRegularFileContentsVerified($percentPath, null, PMSS_USER_SLICE_SWAP_PERCENT_MAX_BYTES);
    $setting = pmssUserSliceSwapPercentParse($raw);
    // A file the administrator wrote and this reader refuses (a link, a second hard link, over 64 bytes,
    // unreadable) must not vanish silently: the default applies and the log line says why.
    if ($raw === null && @lstat($percentPath) !== false) {
        $setting['note'] = 'userSliceSwapPercent exists but is not a plain file of at most '
            .PMSS_USER_SLICE_SWAP_PERCENT_MAX_BYTES.' bytes; using the default '.PMSS_USER_SLICE_SWAP_PERCENT_DEFAULT;
    }
    $kib = pmssProcMeminfoFieldsRead($meminfoPath)['SwapTotal'] ?? 0;
    $swapTotal = $kib > intdiv(PHP_INT_MAX, 1024) ? PHP_INT_MAX : $kib * 1024;
    return [
        'bytes' => pmssUserSliceSwapHeadroomBytes($swapTotal, $setting['percent']),
        'percent' => $setting['percent'],
        'swapTotal' => $swapTotal,
        'note' => $setting['note'],
    ];
}
