<?php
/** Pure Info resource table projection; no operator-side dependencies. @license GPL-3.0-only */

/** Two-decimal binary size without trailing zeros, whichever pmssFormatBytes definition was loaded first. */
function pmssAccountResourcesBytesFormat($bytes): string
{
    // The root runtime defines a pmssFormatBytes without the trim flag; trim here so both give one text.
    return preg_replace(array('/(\.\d*?[1-9])0+ /', '/\.0+ /'), array('$1 ', ' '), pmssFormatBytes($bytes, 2, 0, true));
}

/** Format sizes with the panel's binary units; quotas in percent become CPU threads. */
function pmssAccountResourcesAmountFormat($value, string $unit): string
{
    if ($value === null) return '—';
    if ($unit === 'GiB' || $unit === 'MiB') return pmssAccountResourcesBytesFormat($value * ($unit === 'GiB' ? 1073741824 : 1048576));
    return $unit === 'threads' ? rtrim(rtrim(number_format($value / 100, 2, '.', ''), '0'), '.') : (string) $value;
}

/** Project snapshot evidence into ordered, plain-text cells; hide splits that disagree with totals. */
function pmssAccountResourcesRowsBuild(array $state): array
{
    $plan = $state['plan'] ?? null;
    $config = $state['config'] ?? [];
    $bonus = $state['bonus'] ?? [];
    $pct = $plan['bonus']['pct'] ?? (($bonus['unit'] ?? '') === 'percent' ? ($bonus['value'] ?? 0) : 0);
    $pct = max(0, (int) $pct);
    $cap = $plan['bonus']['cap'] ?? 0;
    $rows = [];
    // One row builder keeps units and split suppression consistent across all resources.
    $row = static function ($label, $part, $total, $unit, $split, $bonusText = '—', $used = null, $near = 90, $status = '', $inclusive = true): array {
        $format = static function ($value) use ($unit): string { return pmssAccountResourcesAmountFormat($value, $unit); };
        $use = $used === null ? '—' : $format($used);
        if ($used !== null && $total > 0) {
            $percent = $used / $total * 100;
            $use .= ' / '.$format($total).' ('.number_format($percent, 0, '.', '').'%)';
            $limit = $percent > 100 || ($inclusive && $percent >= 100) ? 'At limit' : ($percent >= $near ? 'Near limit' : '');
            // A usage warning leads; a bonus cap reached at the same time is still shown after it.
            if ($limit !== '') $status = $status === '' ? $limit : $limit.' · '.$status;
        }
        return ['label' => $label, 'plan' => $format($split ? $part['plan'] : null),
            'extra' => $format($split ? $part['extra'] : null), 'bonus' => $bonusText,
            'total' => $format($total), 'use' => $use, 'status' => $status];
    };
    // Only the backend's applied disk total can identify bonus GiB separately from paid extras.
    $disk = $plan['disk'] ?? null;
    $total = $disk['total'] ?? (isset($state['quota']['total']) ? $state['quota']['total'] / 1073741824 : null);
    $diskBonus = $disk === null ? null : $total - $disk['plan'] - $disk['extra'];
    $split = $disk !== null && $diskBonus >= 0;
    // The disk share is not the loyalty percentage (#1360): the backend applies
    // a share of it to the quota (half, under the current policy), so the
    // percent beside the GiB is derived from this row's own figures. $pct stays
    // in use for the priority rows, which do apply it 1:1.
    $diskPct = $split && $disk['plan'] > 0 ? $diskBonus / $disk['plan'] * 100 : null;
    $diskPctText = $diskPct === null ? null : rtrim(rtrim(number_format($diskPct, 1, '.', ''), '0'), '.');
    $bonusText = $split ? '+'.pmssAccountResourcesAmountFormat($diskBonus, 'GiB').' (+'.$diskPctText.'%)'
        : ($disk === null && $pct > 0 ? '+'.$pct.'%' : '—');
    $rows[] = $row('Storage', $disk, $total, 'GiB', $split, $bonusText,
        isset($state['quota']['used']) ? $state['quota']['used'] / 1073741824 : null, 90,
        $cap > 0 && $pct >= $cap ? 'Bonus at maximum' : '');

    // A missing traffic file is unknown; only a successfully parsed zero means unlimited.
    $traffic = $state['traffic'] ?? [];
    $known = !empty($traffic['limitKnown']);
    $base = $known ? $traffic['limitGiB'] : null;
    $total = $known ? $traffic['effectiveLimitGiB'] : null;
    $part = $plan['traffic'] ?? null;
    $rows[] = $row('Traffic, 30 days', $part, $total, 'GiB', $known && $part !== null && array_sum($part) === $base,
        ($traffic['bonusGiB'] ?? 0) > 0 ? '+'.pmssAccountResourcesAmountFormat($traffic['bonusGiB'], 'GiB') : '—',
        isset($state['trafficUsed']) ? $state['trafficUsed'] / 1024 : null, 80, '', false);
    if ($known && $base === 0) $rows[count($rows) - 1]['total'] = 'Unlimited';

    $ram = $config['ramMiB'] ?? null;
    $part = $plan['ram'] ?? null;
    $process = $state['processBytes'] ?? null;
    // As on welcome, compare process memory (current only when anon is unavailable), not page cache.
    $atLimit = ($state['pressure']['status'] ?? '') === 'THROTTLED'
        || ($ram > 0 && $process !== null && round($process / ($ram * 1048576) * 100, 1) > 100);
    $rows[] = $row('RAM', $part, $ram, 'MiB', $part !== null && array_sum($part) === $ram,
        '—', null, 90, $atLimit ? 'At limit' : '');
    $rows[count($rows) - 1]['use'] = $process === null ? '—' : pmssAccountResourcesBytesFormat($process);
    $threads = $config['cpuQuotaPercent'] ?? null;
    // CPU quota is a percentage of one thread; an absent or zero cap needs no row.
    if ($threads > 0) {
        $part = $plan['threads'] ?? null;
        $rows[] = $row('CPU threads', $part, $threads, 'threads', $part !== null && array_sum($part) === $threads);
    }
    foreach (['cpuw' => ['CPU priority', 'CPUWeight', 10000], 'iow' => ['Disk priority', 'IOWeight', 1000]] as $key => [$label, $field, $maximum]) {
        $base = $config[$field] ?? null;
        if (!$base) continue;
        // Mirrors pmssCpuApplyBonusWeight and pmssBfqApplyBonusWeight; parity is tested off-host.
        $total = max($key === 'cpuw' ? $base : 1, (int) min($maximum, round($base * (1 + $pct / 100))));
        $part = $plan[$key] ?? null;
        $rows[] = $row($label, $part, $total, 'weight', $part !== null && array_sum($part) === $base,
            $pct > 0 ? '+'.$pct.'%' : '—', null, 90, $total >= $maximum ? 'Maximum' : '');
    }
    return $rows;
}
