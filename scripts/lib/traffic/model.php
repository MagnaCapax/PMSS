<?php
/** Pure traffic amount, counter and sorting projections for usage reports. */

require_once dirname(__DIR__).'/runtime/environment.php';

// Rate calculation and terminal columns share this ordered period definition.
const PMSS_TRAFFIC_RATE_SECONDS = ['week' => 604800, 'day' => 86400, 'hour' => 3600, '15min' => 900];

/** Format a traffic amount stored in MiB using PMSS CLI conventions. */
function pmssTrafficFormatAmount(float $valueMiB): string
{
    if ($valueMiB > (1024 * 1024)) return round(($valueMiB / 1024 / 1024), 2).'TiB';
    if ($valueMiB > 1024) return round(($valueMiB / 1024), 2).'GiB';
    return round($valueMiB, 2).'MiB';
}

/** Sort report rows with the existing numeric precedence and natural-name tie break. */
function pmssShowTrafficRowsSort(array &$rows, string $sort): void
{
    if ($sort === 'name') return;
    usort($rows, static function (array $a, array $b) use ($sort): int {
        if ($sort === 'month') $cmp = $b['rawMiB']['month'] <=> $a['rawMiB']['month'];
        elseif ($sort === 'pct') $cmp = (($b['pctUsed'] === null) ? -1 : $b['pctUsed']) <=> (($a['pctUsed'] === null) ? -1 : $a['pctUsed']);
        else $cmp = $b['rates']['15min'] <=> $a['rates']['15min'];
        return $cmp !== 0 ? $cmp : strnatcasecmp($a['user'], $b['user']);
    });
}

/** @return array{month:float,week:float,day:float,hour:float,'15min':float}|null */
function pmssShowTrafficRawCounters(array $payload): ?array
{
    if (!isset($payload['raw']) || !is_array($payload['raw']) || empty($payload['raw']['month'])) {
        return null;
    }

    $counters = [];
    foreach (['month', 'week', 'day', 'hour', '15min'] as $key) {
        // Serialized numeric values can be non-finite, including after string conversion.
        if (($counters[$key] = pmssFiniteFloat($payload['raw'][$key] ?? null)) === null) return null;
    }

    return $counters;
}
