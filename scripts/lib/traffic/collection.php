<?php
/** Traffic OUTPUT counter acquisition and iptables record decoding. */

/** Parse one iptables OUTPUT rule line into bytes, destination, and UID. */
function pmssTrafficParseOutputRule(string $line): ?array
{
    $columns = pmssObservedLineColumns($line, 11);
    $ownerIndex = array_search('owner', $columns, true);
    if ($columns === [] || $columns[2] !== 'ACCEPT' || $ownerIndex === false || $ownerIndex < 1 || !isset($columns[$ownerIndex + 3]) || $columns[$ownerIndex + 1] !== 'UID' || $columns[$ownerIndex + 2] !== 'match') return null;
    // Digit-only observations must fit an integer before they can name an account or byte count.
    $values = pmssUnsignedDecimalIntFieldsParse(['bytes' => $columns[1], 'uid' => $columns[$ownerIndex + 3]]);
    return $values === null ? null : ['bytes' => $values['bytes'], 'destination' => $columns[$ownerIndex - 1], 'uid' => $values['uid']];
}

/** Emit an optional traffic collection warning. */
function pmssTrafficCollectWarn(?callable $logger, string $message): void { if ($logger !== null) $logger($message); }

/**
 * Collect OUTPUT counters only after proving the list command succeeded.
 *
 * @param ?callable $executor Test hook matching exec(string, array&, int&).
 * @param ?callable $logger   Optional warning sink for collection failures.
 * @return ?string Filtered iptables listing, or null when collection is unsafe.
 */
function pmssTrafficCollectOutputUsage(?callable $executor = null, ?callable $logger = null): ?string
{
    $executor = $executor ?? 'exec';

    $listOutput = [];
    $listRc = 1;
    $executor('/sbin/iptables -nvx -L OUTPUT', $listOutput, $listRc);
    if ($listRc !== 0) {
        // Failure diagnostics must not coerce malformed statuses or invoke object hooks.
        $listRc = is_scalar($listRc) || $listRc === null ? $listRc : 'invalid';
        pmssTrafficCollectWarn($logger, "Failed to list iptables OUTPUT counters before reset (rc={$listRc}).");
        return null;
    }

    // Validate the entire capture before coercion or MARK filtering can hide corrupt evidence.
    $listOutputValid = is_array($listOutput) && array_filter($listOutput, static function ($line): bool {
        return (!is_scalar($line) && $line !== null)
            || (is_string($line) && strpos($line, "\0") !== false);
    }) === [];
    $usage = $listOutputValid ? implode("\n", array_filter(array_map('strval', $listOutput), static function (string $line): bool {
        return strpos($line, ' MARK ') === false;
    })) : '';
    if (trim($usage) === '') {
        pmssTrafficCollectWarn($logger, 'iptables OUTPUT counter listing returned no usable rows; counters were not reset.');
        return null;
    }

    $resetOutput = [];
    $resetRc = 1;
    $executor('/sbin/iptables -Z OUTPUT', $resetOutput, $resetRc);
    if ($resetRc !== 0) {
        // Keep the collected sample available even when the reset status is malformed.
        $resetRc = is_scalar($resetRc) || $resetRc === null ? $resetRc : 'invalid';
        pmssTrafficCollectWarn($logger, "Failed to zero iptables OUTPUT counters after collection (rc={$resetRc}).");
    }

    return $usage;
}

/** Parse OUTPUT chain accounting into external/local per-UID byte totals. */
function pmssTrafficParseOutputUsage(string $usage, array $localnets): array
{
    $traffic = ['traffic' => [], 'local' => [], 'unmatched' => 0];
    // Direct callers must refuse corrupt captures before line trimming hides NULs.
    if (strpos($usage, "\0") !== false) return $traffic;
    $localnetLookup = array_fill_keys(array_filter($localnets, 'is_string'), true);
    foreach (pmssConfigTextLines($usage, []) as $trimmed) {
        if (strpos($trimmed, 'Chain OUTPUT (') === 0) {
            // An unrepresentable header is unavailable, just like an unrecognized header.
            if (preg_match('/,\s*([0-9]+)\s+bytes\)/', $trimmed, $matches) === 1
                && ($bytes = pmssUnsignedDecimalIntParse($matches[1])) !== null) $traffic['unmatched'] = $bytes;
            continue;
        }
        $rule = pmssTrafficParseOutputRule($trimmed);
        if ($rule === null) continue;
        $bucket = $rule['destination'] === '0.0.0.0/0' ? 'traffic' : (isset($localnetLookup[$rule['destination']]) ? 'local' : '');
        $bucket !== '' && $traffic[$bucket][$rule['uid']] = ($traffic[$bucket][$rule['uid']] ?? 0) + $rule['bytes'];
    }
    return $traffic;
}
