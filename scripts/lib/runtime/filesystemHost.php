<?php
/** Host memory, hostname, and network-port value interpretation. @license GPL-3.0-only */

function pmssProcMeminfoFieldsRead(string $path = '/proc/meminfo'): array
{
    $fields = [];
    foreach (pmssReadRegularFileNonEmptyLines($path) as $line) {
        // A valid numeric prefix cannot make a NUL-corrupted counter trustworthy.
        if (strpos($line, "\0") !== false) continue;
        // Require a complete kernel counter, not a numeric prefix of corrupt text.
        if (preg_match('/\A(\w+):\s+(\d+)(?:\s+kB)?\s*\z/', $line, $matches) !== 1) continue;
        // Only textual field and counter captures may reach decoding or become array keys.
        if (!is_array($matches) || !is_string($matches[1] ?? null)
            || !is_string($matches[2] ?? null)) continue;
        // An oversized sample cannot prove available memory; retain missing-field fallbacks.
        $value = pmssUnsignedDecimalIntParse($matches[2]);
        if ($value !== null) $fields[$matches[1]] = $value;
    }
    return $fields;
}

function pmssProcMeminfoTotalMiBRead(string $path = '/proc/meminfo'): int { $fields = pmssProcMeminfoFieldsRead($path); return (int) round(($fields['MemTotal'] ?? 0) / 1024); }

/** Keep unusable paths and corrupt hostname bytes on the read-failure fallback path. */
function pmssHostnameRead(string $default = '', string $path = '/etc/hostname'): string
{
    // An empty path must not reach file_get_contents(), which can throw before returning failure.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)
        || !is_string($hostname = @file_get_contents($path))) return $default;
    // Check raw bytes before trim() can conceal edge NULs in a host identity.
    return strpos($hostname, "\0") === false ? trim($hostname) : $default;
}

function pmssHostnameIsValid(string $hostname, bool $allowIpv4 = true): bool
{
    // Matcher failure cannot certify whitespace absence or an accepted hostname shape.
    if ($hostname === '' || preg_match('/\s/', $hostname) !== 0 || strlen($hostname) > 253) return false;
    $ipv4 = filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    // Only the unchanged native string can establish an IPv4 match; malformed evidence fails closed.
    if ($ipv4 !== false) return is_string($ipv4) && $ipv4 === $hostname && $allowIpv4;
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/', $hostname) !== 1 || strpos($hostname, '..') !== false || $hostname[0] === '.' || substr($hostname, -1) === '.') return false;
    foreach (explode('.', $hostname) as $label) if ($label === '' || strlen($label) > 63 || $label[0] === '-' || substr($label, -1) === '-') return false;
    return true;
}

function pmssNetworkPortInRange(int $port, int $min = 1, int $max = 65535): bool { return $min >= 1 && $max <= 65535 && $min <= $max && $port >= $min && $port <= $max; }

function pmssNetworkPortParseDigits($value, int $min = 1, int $max = 65535): ?int
{
    // Reject NUL before trim() can turn malformed port data into valid digits.
    if ((!is_int($value) && !is_string($value)) || (is_string($value) && strpos($value, "\0") !== false)) return null;
    $raw = trim((string) $value);
    $port = pmssUnsignedDecimalIntParse($raw);
    return $port !== null && pmssNetworkPortInRange($port, $min, $max) ? $port : null;
}

function pmssReadRegularFileNetworkPort(string $path, int $min = 1, int $max = 65535): ?int
{
    $raw = pmssReadRegularFileContents($path);
    return $raw === null ? null : pmssNetworkPortParseDigits($raw, $min, $max);
}
