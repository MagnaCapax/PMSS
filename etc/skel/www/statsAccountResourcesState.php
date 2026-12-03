<?php
/** Customer-only resource display inputs; loaded by statsAccountResources.php. @license GPL-3.0-only */

/** Validate schema 1 without coercing JSON strings, floats, booleans or unknown fields. */
function pmssAccountResourcesPlanValidate($value): ?array
{
    if (!is_array($value) || ($value['v'] ?? null) !== 1) return null;
    // Kept in parity with the operator decoder; customer PHP cannot include /scripts/.
    $schema = [
        'disk' => [['plan', 'extra', 'total'], 100000000],
        'ram' => [['plan', 'extra'], 100000000],
        'traffic' => [['plan', 'extra'], 100000000],
        'cpuw' => [['plan', 'extra'], 10000],
        'iow' => [['plan', 'extra'], 10000],
        'threads' => [['plan', 'extra'], 100000],
        'bonus' => [['pct', 'cap'], 1000],
        'price' => [['cents', 'currency'], 1000000000],
    ];
    if (array_diff(array_keys($value), array_merge(['v'], array_keys($schema))) !== []) return null;
    foreach ($schema as $key => [$fields, $maximum]) {
        // Required resources are complete objects; partial updates are never merged at read time.
        if ($key === 'price' && !array_key_exists($key, $value)) continue;
        $part = $value[$key] ?? null;
        if (!is_array($part) || count($part) !== count($fields) || array_diff($fields, array_keys($part)) !== []) return null;
        foreach ($fields as $field) {
            if ($field === 'currency') {
                if (!is_string($part[$field]) || preg_match('/\A[A-Z]{3}\z/', $part[$field]) !== 1) return null;
            } elseif (!is_int($part[$field]) || $part[$field] < 0 || $part[$field] > $maximum) return null;
        }
    }
    return $value;
}

/** Parse used/soft bytes, mirroring index.php pmssLocalFrameQuotaInfoRead (including wrapped device rows). */
function pmssAccountResourcesQuotaParse(?string $raw): array
{
    $wrapped = false;
    foreach (preg_split('/\r?\n/', $raw ?? '') as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^\/dev\/\S+\s+(\S+)\s+(\S+)\s+\S+/', $line, $match) === 1
            || ($wrapped && preg_match('/^(\S+)\s+(\S+)\s+\S+/', $line, $match) === 1)) {
            $sizes = [];
            foreach (['used' => $match[1], 'total' => $match[2]] as $key => $token) {
                if (preg_match('/\A([0-9]+(?:\.[0-9]+)?)([KMGTPE]?)(?:i?B)?\*?\z/i', $token, $size) !== 1) return [];
                $powers = ['' => 0, 'K' => 1, 'M' => 2, 'G' => 3, 'T' => 4, 'P' => 5, 'E' => 6];
                $bytes = (float) $size[1] * pow(1024, $powers[strtoupper($size[2])]);
                if (!is_finite($bytes) || $bytes >= PHP_INT_MAX) return [];
                $sizes[$key] = (float) round($bytes);
            }
            return $sizes;
        }
        $wrapped = preg_match('/^\/dev\/\S+$/', $line) === 1;
    }
    return [];
}

/** Gather only account-readable snapshots; missing or invalid data stays unknown. */
function pmssAccountResourcesStateRead(array $memoryPressure): array
{
    $home = dirname((string) getcwd());
    $raw = \PMSS\Customer\pmssReadRegularFileContentsVerified($home.'/.planDisplay', null, 4096);
    $plan = pmssAccountResourcesPlanValidate(is_string($raw) ? json_decode($raw, true) : null);
    $config = pmssJsonFileReadAssoc('../.config/pmss-user.json') ?? [];
    $numbers = [];
    foreach (['ramMiB' => 100000000, 'CPUWeight' => 10000, 'IOWeight' => 10000,
        'cpuQuotaPercent' => 100000, 'billingServiceId' => PHP_INT_MAX] as $key => $maximum) {
        $number = $config[$key] ?? null;
        // CPU quota is persisted as decimal text by older provisioning clients.
        $digits = (is_int($number) || is_string($number)) && ctype_digit((string) $number)
            ? ltrim((string) $number, '0') : null;
        $bound = (string) $maximum;
        $valid = $digits !== null && (strlen($digits) < strlen($bound)
            || (strlen($digits) === strlen($bound) && strcmp($digits, $bound) <= 0));
        $numbers[$key] = $valid ? (int) $number : null;
    }
    if (empty($numbers['billingServiceId'])) {
        // Retain welcome.php's current marker precedence for older provisioned accounts.
        foreach (['../.billingServiceId', '../.billingId'] as $path) {
            $id = pmssCustomerPositiveIntegerFileRead($path);
            if ($id !== null) { $numbers['billingServiceId'] = $id; break; }
        }
    }
    $traffic = pmssStatsSerializedStateRead('../.trafficData', 'Invalid traffic data.');
    $resources = pmssStatsSerializedStateRead('../.resourceData', 'Invalid resource data.');
    // Prefer saved process counters over current memory, which may also contain page cache.
    $memory = $resources['data']['memory'] ?? [];
    $process = pmssCustomerNonnegativeFloat($memory['anon'] ?? null)
        ?? pmssCustomerNonnegativeFloat($memory['current'] ?? null)
        ?? pmssCustomerNonnegativeFloat($memoryPressure['memory_current'] ?? null);
    return [
        'plan' => $plan, 'config' => $numbers,
        'quota' => pmssAccountResourcesQuotaParse(pmssCustomerFileRead('../.quota')),
        'bonus' => $plan === null ? pmssCustomerBonusDisplayStateRead() : [],
        'traffic' => pmssTrafficLimitStateRead('../.trafficLimit', '../.bonusTraffic'),
        'trafficUsed' => pmssCustomerNonnegativeFloat($traffic['data']['raw']['month'] ?? null),
        'processBytes' => $process, 'pressure' => $memoryPressure,
    ];
}
