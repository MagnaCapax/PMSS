<?php
/** Pure numeric and size transforms; loaded by environment.php. @license GPL-3.0-only */

/** Preserve legacy numeric acceptance and native integer casts; callers own bounds and defaults. */
function pmssNumericInt($value): ?int { return is_numeric($value) === true ? (int) $value : null; }

/** Add parsed integers without float promotion; callers retain their unavailable/overflow policy. */
function pmssIntAdd(?int $left, ?int $right): ?int
{
    return $left === null || $right === null
        || ($right > 0 && $left > PHP_INT_MAX - $right)
        || ($right < 0 && $left < PHP_INT_MIN - $right) ? null : $left + $right;
}

/** Parse numeric scalars without trimming strings or accepting non-finite conversions. */
function pmssFiniteFloat($value): ?float
{
    // Unknown validator evidence cannot authorize conversion or certify finiteness.
    if ((!is_int($value) && !is_float($value) && !is_string($value)) || is_numeric($value) !== true) return null;
    $number = (float) $value;
    return is_finite($number) === true ? $number : null;
}

/** Accept finite, non-negative numeric scalars from telemetry and policy data. */
function pmssFiniteNonNegativeFloat($value): ?float
{
    $number = pmssFiniteFloat($value);
    return $number !== null && $number >= 0 ? $number : null;
}

/** Parse an exact unsigned decimal; optional whitespace normalization never erases NUL corruption. */
function pmssUnsignedDecimalIntParse(string $raw, bool $trimWhitespace = false): ?int
{
    if ($trimWhitespace && strpos($raw, "\0") !== false) return null;
    if ($trimWhitespace) $raw = trim($raw);
    // Unknown validator evidence cannot authorize a numeric cast.
    if (ctype_digit($raw) !== true) return null;
    $digits = ltrim($raw, '0');
    $limit = (string) PHP_INT_MAX;
    if (strlen($digits) > strlen($limit)
        || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) return null;
    return (int) $raw;
}

/** Decode string fields together, preserving keys; any malformed or overflowing field rejects the record. */
function pmssUnsignedDecimalIntFieldsParse(array $raw): ?array
{
    $values = [];
    foreach ($raw as $key => $value) {
        if (!is_string($value) || ($values[$key] = pmssUnsignedDecimalIntParse($value)) === null) return null;
    }
    return $values;
}

/** Parse size observations without allowing trim to erase NUL corruption. */
function pmssParseSizeToBytes(string $value, bool $wholeNumberOnly = false, bool $allowBareBinarySuffix = false): ?float
{
    if (strpos($value, "\0") !== false) return null;
    $value = trim($value);
    $numberPattern = $wholeNumberOnly ? '[0-9]+' : '[0-9]+(?:\.[0-9]+)?';
    $suffixPattern = $allowBareBinarySuffix ? '(?:i?B?)?' : '(?:i?B)?';
    if (preg_match('/^('.$numberPattern.')\s*([KMGTPE]?)'.$suffixPattern.'$/i', $value, $matches) !== 1) return null;
    // A successful status alone cannot supply the textual magnitude and optional unit.
    if (!is_array($matches) || !is_string($matches[1] ?? null)
        || !is_string($matches[2] ?? null)) return null;
    $powers = ['' => 0, 'K' => 1, 'M' => 2, 'G' => 3, 'T' => 4, 'P' => 5, 'E' => 6];
    // Unknown capture units cannot become an undefined-key warning or an unscaled byte count.
    $power = $powers[strtoupper($matches[2])] ?? null;
    if ($power === null) return null;
    $bytes = (float) $matches[1] * pow(1024, $power);
    // Both decimal conversion and unit scaling can overflow; unavailable sizes stay nullable.
    return is_finite($bytes) === true ? $bytes : null;
}

/** Preserve legacy MiB conversion and its nullable fallback for corrupt observations. */
function pmssParseSizeToMiB($value): ?int
{
    // Malformed containers and resources must not warn, throw or invoke conversion hooks.
    if ($value !== null && !is_scalar($value)) return null;
    $raw = (string) $value;
    if (strpos($raw, "\0") !== false) return null;
    $raw = trim($raw);
    if ($raw === '' || $raw === 'infinity' || $raw === '0') return null;
    $bytes = preg_match('/^[0-9.]+\s*[KMG]?B?$/i', $raw) !== 1
        ? (is_numeric($raw) === true ? (float) $raw : null) : pmssParseSizeToBytes($raw);
    if ($bytes === null) return null;
    $mib = round($bytes / 1048576);
    // Check after rounding; the float minimum gives an exact exclusive upper bound.
    return is_finite($mib) === true && $mib >= PHP_INT_MIN && $mib < -(float) PHP_INT_MIN ? (int) $mib : null;
}
