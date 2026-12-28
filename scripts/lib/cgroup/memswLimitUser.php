<?php
/**
 * Reconcile one account's cgroup-v1 swap headroom without changing its sold RAM.
 * Systemd supplies MemoryMax for repair; only stored ramMiB or MemoryHigh sizes headroom.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/memswLimit.php';

/** Sold RAM in MiB, falling back only to a numeric systemd MemoryHigh (bytes). */
function pmssMemswUserRamMiB(array $json, string $slice, array $deps): int
{
    $ram = is_numeric($json['ramMiB'] ?? null) ? (int) $json['ramMiB'] : 0;
    if ($ram > 0) return $ram;
    $raw = trim((string) $deps['configuredHighBytes']($slice));
    return preg_match('/^[0-9]{1,18}$/D', $raw) === 1 ? intdiv((int) $raw, 1048576) : 0;
}

/**
 * Reconcile one account; return its action and expose the planned memsw target (before ratcheting).
 * A null target means no target could be calculated (missing slice, RAM or counters).
 */
function pmssMemswApplyUser(string $user, int $uid, array $json, array $opts, array $deps, ?int &$target = null): string
{
    $target = null;
    $root = (string) $deps['memoryRoot'];
    $sliceDir = dirname(pmssMemswSliceFile($root, $uid, 'memory.limit_in_bytes'));
    if ($sliceDir === '.' || !is_dir($sliceDir) || is_link($sliceDir)) return 'noslice';
    $slice = 'user-'.$uid.'.slice';
    // Rollback needs no RAM baseline; it must also reach accounts with incomplete stored plans.
    $ram = !empty($opts['unlimit']) ? 0 : pmssMemswUserRamMiB($json, $slice, $deps);
    if (empty($opts['unlimit']) && $ram <= 0) return 'no_ram';
    $memswPath = pmssMemswSliceFile($root, $uid, 'memory.memsw.limit_in_bytes');
    $limit = pmssMemswReadBytes(pmssMemswSliceFile($root, $uid, 'memory.limit_in_bytes'));
    $prev = pmssMemswReadBytes($memswPath);
    $usage = pmssMemswReadBytes(pmssMemswSliceFile($root, $uid, 'memory.memsw.usage_in_bytes'));
    if ($limit === null || $prev === null || $usage === null) {
        $deps['emit'](['event' => 'memsw.error', 'user' => $user, 'uid' => $uid, 'reason' => 'unreadable cgroup file', 'limit' => $limit, 'memsw' => $prev, 'usage' => $usage]);
        return 'error';
    }
    // An unlimited RAM slice cannot have a finite combined limit.
    if (pmssMemswIsUnlimited($limit)) { $target = -1; return 'skip-unlimited-limit'; }
    $configured = !empty($opts['unlimit']) ? 0 : (int) $deps['configuredMaxBytes']($slice);
    $wantsUnlimited = $configured < 0;
    $configured = $wantsUnlimited ? 0 : pmssMemswPageFloor(max(0, $configured));
    $override = $json['swapMaxMiB'] ?? null;
    if (pmssMemswOverrideParse($override)['kind'] === 'invalid') {
        $deps['emit'](['event' => 'memsw.override_invalid', 'user' => $user, 'uid' => $uid]);
    }
    $headroom = !empty($opts['unlimit']) || $wantsUnlimited || empty($deps['policy']['swapEnabled']) ? null : pmssMemswHeadroomMiB($ram, (int) $deps['swapTotalMiB'], $override, (array) $deps['policy']);
    $target = pmssMemswTargetBytes($limit, $configured, $headroom);
    $next = pmssMemswNextBytes($target, $prev, $usage);
    // A refused RAM raise leaves the live limit below systemd's configured MemoryMax.
    $repair = $wantsUnlimited || $configured > $limit;
    if (!$repair && ($next === $prev || (pmssMemswIsUnlimited($next) && pmssMemswIsUnlimited($prev)))) return 'none';
    $mode = $repair ? 'repair' : (pmssMemswIsUnlimited($next) ? 'unlimited' : ($next > $target ? 'ratchet' : 'bound'));
    $event = ['event' => 'memsw.'.$mode, 'user' => $user, 'uid' => $uid, 'old' => $prev, 'new' => $next, 'limit' => $limit, 'boundMiB' => $headroom];
    if (!empty($opts['dryRun'])) {
        $deps['emit']($event + ['dryRun' => true]);
        return $mode;
    }
    // Raise memsw before a RAM repair. Direct writes avoid a runtime drop-in masking later policy
    // changes or surviving UID reuse (ADR 0160); the writer checks the kernel value on readback.
    $write = $deps['writer'] ?? 'pmssMemswWriteBytes';
    if (($next !== $prev && !$write($memswPath, $next))
        || ($repair && !$write(pmssMemswSliceFile($root, $uid, 'memory.limit_in_bytes'), $wantsUnlimited ? PMSS_MEMSW_UNLIMITED : $configured))) {
        $event['event'] = 'memsw.error';
        $deps['emit']($event);
        return 'error';
    }
    $deps['emit']($event);
    // The first pass that finds an account above its bound stores the hold as the account's own override (the ADR 0394 control), so
    // a slice a reboot re-creates, or a dip in usage, cannot drop it below the footprint it was running at. An existing value is never
    // replaced. The stored value is a measurement of what the account used at that moment, so it is capped at PMSS_MEMSW_PIN_MAX_PERCENT_OF_RAM
    // of the sold RAM and by the installed swap: an account cannot buy a larger bound by filling swap just before the pass.
    if ($mode === 'ratchet' && $override === null && empty($opts['unlimit']) && isset($deps['pin'])) {
        $pinMiB = min(intdiv($next - pmssMemswPageFloor(max($limit, $configured)) + 1048575, 1048576), max(0, (int) $deps['swapTotalMiB']), intdiv($ram * PMSS_MEMSW_PIN_MAX_PERCENT_OF_RAM, 100));
        if ($pinMiB > (int) $headroom) {
            $stored = (bool) $deps['pin']($user, $pinMiB);
            $deps['emit'](['event' => $stored ? 'memsw.pin' : 'memsw.pin_failed', 'user' => $user, 'uid' => $uid, 'swapMaxMiB' => $pinMiB, 'heldBytes' => $next]);
        }
    }
    return $mode;
}
