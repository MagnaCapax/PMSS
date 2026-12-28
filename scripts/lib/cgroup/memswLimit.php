<?php
/**
 * Per-account swap headroom on cgroup v1: sizing, planning and guarded cgroupfs IO.
 *
 * The kernel value is memory.memsw.limit_in_bytes = RAM limit + bound. The kernel refuses a memsw
 * limit below memory.limit_in_bytes (EINVAL), and a memsw limit below current usage makes it
 * reclaim page cache (never swap) until the value fits, failing with EBUSY when nothing more can be
 * reclaimed, so the planner never writes below usage.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__).'/runtime/filesystem.php';
require_once dirname(__DIR__).'/runtime/filesystemRead.php';
require_once __DIR__.'/userSliceMemsw.php';

const PMSS_MEMSW_PAGE_BYTES = 4096;
const PMSS_MEMSW_UNLIMITED = -1;
// Slack above usage for a held account, so growth between the read and the write does not hit EBUSY.
const PMSS_MEMSW_HOLD_SLACK_BYTES = 4 * 1048576;
const PMSS_MEMSW_FILES = ['memory.limit_in_bytes', 'memory.memsw.limit_in_bytes', 'memory.memsw.usage_in_bytes'];
// Largest headroom the first hold of an account can be stored as, in percent of its sold RAM (ADR 0394, amendment of 2026-12-28).
const PMSS_MEMSW_PIN_MAX_PERCENT_OF_RAM = 150;

/** True for -1 and the kernel's "no limit" readings (PAGE_COUNTER_MAX pages, about 8 EiB). */
function pmssMemswIsUnlimited(int $bytes): bool { return $bytes < 0 || $bytes >= (1 << 62); }

/** Round a byte count down to a whole page; unlimited stays unlimited. */
function pmssMemswPageFloor(int $bytes): int { return pmssMemswIsUnlimited($bytes) ? PMSS_MEMSW_UNLIMITED : intdiv($bytes, PMSS_MEMSW_PAGE_BYTES) * PMSS_MEMSW_PAGE_BYTES; }

/** Round a byte count up to a whole page; unlimited stays unlimited. */
function pmssMemswPageCeil(int $bytes): int { return pmssMemswIsUnlimited($bytes) ? PMSS_MEMSW_UNLIMITED : intdiv($bytes + PMSS_MEMSW_PAGE_BYTES - 1, PMSS_MEMSW_PAGE_BYTES) * PMSS_MEMSW_PAGE_BYTES; }

/**
 * Classify a stored swapMaxMiB override.
 *
 * Unset, empty and "auto" select the host default; "infinity" removes the bound; a whole number
 * of MiB (0 included) is an explicit bound. Anything else is invalid and falls back to the default,
 * never to unlimited.
 *
 * @return array{kind:string,mib:int}
 */
function pmssMemswOverrideParse($raw): array
{
    if ($raw === null || $raw === '' || (is_string($raw) && strtolower(trim($raw)) === 'auto')) return ['kind' => 'auto', 'mib' => 0];
    if (is_string($raw) && strtolower(trim($raw)) === 'infinity') return ['kind' => 'infinity', 'mib' => 0];
    if (is_int($raw) && $raw >= 0) return ['kind' => 'mib', 'mib' => $raw];
    if (is_string($raw) && preg_match('/^[0-9]{1,9}$/D', trim($raw)) === 1) return ['kind' => 'mib', 'mib' => (int) trim($raw)];
    return ['kind' => 'invalid', 'mib' => 0];
}

/** Shipped defaults of the swap policy keys (etc/seedbox/config/cgroup.policy.php), used for every invalid value. */
const PMSS_MEMSW_POLICY_DEFAULTS = ['swapEnabled' => true, 'swapDivider' => 8, 'swapFloorMiB' => 500, 'swapCeilMiB' => 12288];

/** One policy value checked against its key's type and range: [valid, normalised value]. */
function pmssMemswPolicyValue(string $key, $raw): array
{
    if (!array_key_exists($key, PMSS_MEMSW_POLICY_DEFAULTS)) return [false, null];
    if (is_bool(PMSS_MEMSW_POLICY_DEFAULTS[$key])) return is_bool($raw) ? [true, $raw] : [false, null];
    $ok = is_int($raw) || (is_string($raw) && preg_match('/^[0-9]{1,9}$/D', $raw) === 1);
    $min = $key === 'swapDivider' ? 1 : 0;
    return $ok && (int) $raw >= $min && (int) $raw <= 1000000000 ? [true, (int) $raw] : [false, null];
}

/** A value as the log shows it: JSON, cut to 64 characters. */
function pmssMemswPolicyValueText($value): string
{
    $text = json_encode($value, JSON_UNESCAPED_SLASHES);
    return substr(is_string($text) ? $text : 'unencodable', 0, 64);
}

/**
 * Per-server overrides of the swap policy: one optional root-owned file per key in the seedbox config
 * directory, named by the key and holding one value (flags: true|false|1|0; numbers: whole digits), the
 * same pattern as logPolicyMaxAgeWeeks (ADR 0293). The files are never shipped, so updates keep them.
 *
 * An absent file changes nothing. A file that is not a small root-owned regular file, or whose value is
 * invalid, is skipped and reported; the shipped policy value stays in force for that key. $ownerUid is root
 * in production; hermetic tests pass their own uid.
 *
 * @return array{values:array,invalid:array<int,array{key:string,value:string}>}
 */
function pmssMemswHostPolicyRead(string $configDir, int $ownerUid = 0): array
{
    $values = [];
    $invalid = [];
    foreach (array_keys(PMSS_MEMSW_POLICY_DEFAULTS) as $key) {
        $path = rtrim($configDir, '/').'/'.$key;
        if (@lstat($path) === false) continue;
        $text = pmssReadRegularFileContentsVerified($path, $ownerUid, 64);
        $raw = is_string($text) && strpos($text, "\0") === false ? trim($text) : null;
        if ($raw !== null && is_bool(PMSS_MEMSW_POLICY_DEFAULTS[$key])) {
            $flag = strtolower($raw);
            $raw = in_array($flag, ['true', '1'], true) ? true : (in_array($flag, ['false', '0'], true) ? false : $raw);
        }
        [$ok, $value] = $raw === null ? [false, null] : pmssMemswPolicyValue($key, $raw);
        if ($ok) $values[$key] = $value; else $invalid[] = ['key' => $key, 'value' => $raw === null ? 'unreadable' : pmssMemswPolicyValueText($raw)];
    }
    return ['values' => $values, 'invalid' => $invalid];
}

/**
 * Validate the swap keys of the shipped cgroup policy. A missing key takes the shipped default silently; a
 * present but invalid value takes it and is reported (ceiling not below floor, or both revert).
 *
 * @return array{policy:array,invalid:array<int,array{key:string,value:string}>}
 */
function pmssMemswPolicyResolve(array $policy): array
{
    $out = PMSS_MEMSW_POLICY_DEFAULTS;
    $invalid = [];
    foreach (array_keys(PMSS_MEMSW_POLICY_DEFAULTS) as $key) {
        if (!array_key_exists($key, $policy)) continue;
        [$ok, $value] = pmssMemswPolicyValue($key, $policy[$key]);
        if ($ok) $out[$key] = $value; else $invalid[] = ['key' => $key, 'value' => pmssMemswPolicyValueText($policy[$key])];
    }
    if ($out['swapCeilMiB'] < $out['swapFloorMiB']) {
        $invalid[] = ['key' => 'swapCeilMiB', 'value' => pmssMemswPolicyValueText($out['swapCeilMiB'])];
        $out['swapFloorMiB'] = PMSS_MEMSW_POLICY_DEFAULTS['swapFloorMiB'];
        $out['swapCeilMiB'] = PMSS_MEMSW_POLICY_DEFAULTS['swapCeilMiB'];
    }
    return ['policy' => $out + $policy, 'invalid' => $invalid];
}
/**
 * Size headroom above the RAM limit in MiB; null means unlimited.
 *
 * Default (operator spec 2026-11-02): RAM setting / swapDivider, clamped to swapFloorMiB..swapCeilMiB,
 * never above the installed swap. An explicit override is capped only by the installed swap.
 */
function pmssMemswHeadroomMiB(int $ramMiB, int $swapTotalMiB, $override, array $policy): ?int
{
    $swapTotalMiB = max(0, $swapTotalMiB);
    $parsed = pmssMemswOverrideParse($override);
    if ($parsed['kind'] === 'infinity') return null;
    if ($parsed['kind'] === 'mib') return min($parsed['mib'], $swapTotalMiB);
    $divider = (int) ($policy['swapDivider'] ?? PMSS_MEMSW_POLICY_DEFAULTS['swapDivider']);
    $floor = (int) ($policy['swapFloorMiB'] ?? 500);
    $ceil = (int) ($policy['swapCeilMiB'] ?? 12288);
    // A broken host override must not disable the bound or divide by zero.
    if ($divider < 1) $divider = PMSS_MEMSW_POLICY_DEFAULTS['swapDivider'];
    if ($floor < 0 || $ceil < $floor) { $floor = 500; $ceil = 12288; }
    return min(max(intdiv(max(0, $ramMiB), $divider), $floor), $ceil, $swapTotalMiB);
}

/** Target memsw bytes: the larger of the live and configured RAM limit, plus the bound. */
function pmssMemswTargetBytes(int $liveLimitBytes, int $configuredMaxBytes, ?int $boundMiB): int
{
    if ($boundMiB === null) return PMSS_MEMSW_UNLIMITED;
    return pmssMemswPageFloor(max($liveLimitBytes, $configuredMaxBytes, 0)) + $boundMiB * 1048576;
}

/**
 * Down-only ratchet: max(target, min(prev, usage rounded up + 4 MiB slack)).
 *
 * An account already above its target is held at its current usage (stops growth, flushes no cache)
 * and the value only falls toward the target as usage falls. It rises only when the target rises.
 */
function pmssMemswNextBytes(int $targetBytes, int $prevBytes, int $usageBytes): int
{
    if (pmssMemswIsUnlimited($targetBytes)) return PMSS_MEMSW_UNLIMITED;
    $usage = pmssMemswPageCeil(max(0, $usageBytes)) + PMSS_MEMSW_HOLD_SLACK_BYTES;
    $held = pmssMemswIsUnlimited($prevBytes) ? $usage : min($prevBytes, $usage);
    return max($targetBytes, $held);
}

/** Build one pinned memory-controller file path below a positive-UID user slice; '' when refused. */
function pmssMemswSliceFile(string $memoryRoot, int $uid, string $file): string
{
    if ($uid < 1 || !in_array($file, PMSS_MEMSW_FILES, true) || $memoryRoot === '' || pmssFilesystemPathHasNulByte($memoryRoot)) return '';
    return rtrim($memoryRoot, '/').'/user.slice/user-'.$uid.'.slice/'.$file;
}

/** Read a cgroupfs byte counter from a regular, non-link file; null when unreadable or malformed. */
function pmssMemswReadBytes(string $path): ?int
{
    if ($path === '' || is_link($path) || !is_file($path)) return null;
    $raw = @file_get_contents($path);
    if (!is_string($raw) || preg_match('/^(-1|[0-9]{1,20})\s*$/D', $raw, $m) !== 1) return null;
    // Values past PHP_INT_MAX are the kernel's unlimited marker.
    return $m[1] === '-1' || strlen($m[1]) > 19 || (strlen($m[1]) === 19 && strcmp($m[1], (string) PHP_INT_MAX) > 0) ? PMSS_MEMSW_UNLIMITED : (int) $m[1];
}

/**
 * Write one limit file and confirm it by reading it back. The write goes through the same timeout(1)-bounded
 * sysfs writer as the user.slice limit (ADR 0298): lowering a limit toward usage reclaims inside the write.
 */
function pmssMemswWriteBytes(string $path, int $bytes): bool
{
    if ($path === '' || is_link($path) || !is_file($path) || !is_writable($path)) return false;
    $value = pmssMemswIsUnlimited($bytes) ? '-1' : (string) pmssMemswPageFloor($bytes);
    if (!pmssUserSliceMemswWrite($path, $value)) return false;
    clearstatcache(true, $path);
    $back = pmssMemswReadBytes($path);
    return $back !== null && ($value === '-1' ? pmssMemswIsUnlimited($back) : $back === (int) $value);
}
