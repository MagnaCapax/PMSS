<?php
/** Pure systemd property queries and decoding without account or host observations.
 * @license GPL-3.0-only
 */
require_once __DIR__.'/config.php';
require_once __DIR__.'/values.php';

/** @param array<int, string> $propertyNames @return array<string, string> */
function pmssParseSystemdPropertyOutput(array $propertyNames, string $output): array
{
    // Container keys cannot authorize a partial capture or invoke conversion hooks.
    foreach ($propertyNames as $propertyName) if (!is_scalar($propertyName) && $propertyName !== null) return [];
    $properties = array_fill_keys($propertyNames, '');
    // Reject a corrupt capture before trim can turn it into usable properties.
    if (strpos($output, "\0") !== false) {
        return $properties;
    }
    $parsed = array_map('trim', iterator_to_array(pmssConfigAssignments(pmssTextLines(trim($output)))));
    return array_replace($properties, array_intersect_key($parsed, $properties));
}

/**
 * Build a read-only property query; NUL arguments use the empty-query fallback
 * before shell quoting, so malformed input cannot abort a caller's collection.
 *
 * @param array<int, string> $propertyNames
 */
function pmssBuildSystemdShowCommand(string $unit, array $propertyNames): string
{
    if (strpos($unit, "\0") !== false) {
        return 'printf %s ""';
    }
    $propertyArgs = [];
    foreach ($propertyNames as $propertyName) {
        if (!is_string($propertyName) || $propertyName === '') {
            continue;
        }
        // Reject the whole query instead of collecting a misleading partial set.
        if (strpos($propertyName, "\0") !== false) {
            return 'printf %s ""';
        }
        $propertyArgs[] = '-p '.escapeshellarg($propertyName);
    }

    return $propertyArgs === [] ? 'printf %s ""'
        : 'systemctl show '.escapeshellarg($unit).' '.implode(' ', $propertyArgs).' 2>/dev/null';
}

/** @param array<string, string> $properties @param array<string, string> $fieldMap @param array<string, int> $defaults @return array<string, int>|null */
function pmssMapSystemdIntProperties(array $properties, array $fieldMap, array $defaults = []): ?array
{
    $values = [];
    foreach ($fieldMap as $propertyName => $outputField) {
        // Refuse malformed destination keys before offset assignment can warn or throw.
        if (!is_scalar($outputField) && $outputField !== null) return null;
        $raw = $properties[$propertyName] ?? '';
        // A malformed value must not invoke object conversion or become a defaulted counter.
        if (!is_scalar($raw)) return null;
        $raw = (string) $raw;
        // Corruption cannot become an optional counter through its missing-value default.
        if (strpos($raw, "\0") !== false) return null;
        // Native booleans select parsed counters or defaults; overflow never uses a default.
        $digits = ctype_digit($raw);
        if ($digits !== true && $digits !== false) return null;
        $value = $digits === true ? pmssUnsignedDecimalIntParse($raw) : ($defaults[$propertyName] ?? null);
        // Only native integer defaults may certify a counter; never cast unknown evidence.
        if (!is_int($value)) return null;
        $values[$outputField] = $value;
    }
    return $values;
}

/**
 * Parse plain or device-qualified integer properties.
 */
function pmssSystemdPropertyTrailingInt($value): ?int
{
    if (!is_string($value) || strpos($value, "\0") !== false) {
        return null;
    }
    $value = trim($value);
    if ($value === '' || $value === '[not set]' || stripos($value, 'infinity') !== false) {
        return null;
    }
    if (preg_match('/(\d+)\s*$/', $value, $matches) !== 1) return null;
    // Native success cannot authorize missing or non-text captures for length checks and casts.
    if (!is_array($matches) || !is_string($matches[1] ?? null) || strlen($matches[1]) > 15) {
        return null;
    }
    $parsed = (int) $matches[1];
    return ($parsed > 0 && $parsed <= 999999999999999) ? $parsed : null;
}

/** Parse a systemd time span into microseconds; unset or malformed values have no duration. */
function pmssSystemdTimeSpanUsec(string $value): ?float
{
    // Raw NUL bytes must not disappear during whitespace normalization.
    if (strpos($value, "\0") !== false) return null;
    $value = trim($value);
    if ($value === '' || $value === '[not set]' || strcasecmp($value, 'infinity') === 0) {
        return null;
    }
    if (($digits = ctype_digit($value)) !== false) {
        return $digits === true ? pmssFiniteNonNegativeFloat($value) : null;
    }
    if (preg_match('/\A\d+(?:\.\d+)?(?:us|ms|min|s|h)(?:\s+\d+(?:\.\d+)?(?:us|ms|min|s|h))*\z/i', $value) !== 1) {
        return null;
    }

    // Syntax success alone cannot certify extraction; require every reported match row.
    $count = preg_match_all('/(\d+(?:\.\d+)?)(us|ms|min|s|h)/i', $value, $parts, PREG_SET_ORDER);
    if (!is_int($count) || $count < 1 || !is_array($parts) || count($parts) !== $count) return null;
    $multipliers = ['us' => 1, 'ms' => 1000, 's' => 1000000, 'min' => 60000000, 'h' => 3600000000];
    $usec = 0.0;
    foreach ($parts as $part) {
        // A corrupt row invalidates the whole duration, including any earlier valid components.
        if (!is_array($part) || !is_string($part[1] ?? null) || !is_string($part[2] ?? null)) return null;
        $unit = strtolower($part[2]);
        if (!isset($multipliers[$unit]) || ($number = pmssFiniteNonNegativeFloat($part[1])) === null) return null;
        $usec += $number * $multipliers[$unit];
    }
    return is_finite($usec) ? $usec : null;
}

/** Extract CPU quota percentage from `systemctl show` properties. */
function pmssSystemdCpuQuotaPercent(array $properties): ?int
{
    $rawQuota = $properties['CPUQuota'] ?? '';
    // Check shape before casting: objects can throw or execute conversion code.
    if (!is_scalar($rawQuota)) return null;
    $rawQuota = (string) $rawQuota;
    // A malformed direct value cannot authorize a numeric-prefix or fallback quota.
    if (strpos($rawQuota, "\0") !== false) return null;
    $rawQuota = trim($rawQuota);
    if ($rawQuota !== '' && stripos($rawQuota, 'infinity') === false && strpos($rawQuota, '%') !== false) {
        $quota = (float) $rawQuota;
    } else {
        $rawPerSec = $properties['CPUQuotaPerSecUSec'] ?? '';
        if (!is_scalar($rawPerSec)) return null;
        $perSecUsec = pmssSystemdTimeSpanUsec((string) $rawPerSec);
        if ($perSecUsec === null) return null;
        // PerSecUSec is allowed CPU time per wall-clock second; the scheduling period is unrelated.
        $quota = $perSecUsec / 10000;
        if ($quota > PHP_INT_MAX) return null;
    }
    if (!is_finite($quota) || $quota <= 0) return null;
    // Compare rounded decimal digits: a float comparison rounds PHP_INT_MAX up on 64-bit PHP.
    $quota = pmssUnsignedDecimalIntParse(sprintf('%.0f', round($quota)));
    return $quota !== null && $quota > 0 ? $quota : null;
}
