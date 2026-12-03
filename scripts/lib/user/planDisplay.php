<?php
/** Provisioning-only plan display decoder; no enforcement inputs. @license GPL-3.0-only */
require_once __DIR__.'/../runtime/values.php';

/** Decode the complete CLI payload atomically; null means nothing may be persisted. */
function pmssPlanDisplayParse(array $arguments): ?array
{
    // Field order is the wire shape; bounds apply to every component independently.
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
    $result = ['v' => 1];
    foreach ($arguments as $argument) {
        if (!is_string($argument) || strpos($argument, '=') === false) return null;
        [$key, $raw] = explode('=', $argument, 2);
        if (!isset($schema[$key]) || isset($result[$key])) return null;
        [$fields, $maximum] = $schema[$key];
        $values = explode(',', $raw);
        // Reject surplus or omitted components rather than filling in a plausible split.
        if (count($values) !== count($fields)) return null;
        foreach ($fields as $index => $field) {
            if ($field === 'currency') {
                if (preg_match('/\A[A-Z]{3}\z/', $values[$index]) !== 1) return null;
                $result[$key][$field] = $values[$index];
            } else {
                // The shared decoder checks overflow before casting, including leading zeroes.
                $value = pmssUnsignedDecimalIntParse($values[$index]);
                if ($value === null || $value > $maximum) return null;
                $result[$key][$field] = $value;
            }
        }
    }
    // Price is optional; every resource and the applied bonus must be sent together.
    return count(array_diff(array_keys($schema), ['price'], array_keys($result))) === 0 ? $result : null;
}
