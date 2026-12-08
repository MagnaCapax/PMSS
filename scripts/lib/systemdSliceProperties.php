<?php
/** Systemd slice property acquisition; preserves the legacy include and all public helpers.
 * @license GPL-3.0-only
 */
require_once __DIR__.'/runtime/systemdProperties.php';
require_once __DIR__.'/user/identity.php';

/** @param array<int, string> $propertyNames @return array<string, string> */
function pmssReadSystemdProperties(string $unit, array $propertyNames): array
{
    $lines = [];
    $exitCode = 1;
    $result = @exec(pmssBuildSystemdShowCommand($unit, $propertyNames), $lines, $exitCode);
    // A failed query may emit partial properties; none establish a usable snapshot.
    return pmssParseSystemdPropertyOutput($propertyNames,
        $result !== false && $exitCode === 0 ? implode("\n", $lines) : '');
}

/** @param array<string, string> $fieldMap @param array<string, int> $defaults @return array<string, int>|null */
function pmssReadSystemdIntProperties(string $unit, array $fieldMap, array $defaults = []): ?array
{
    return pmssMapSystemdIntProperties(pmssReadSystemdProperties($unit, array_keys($fieldMap)), $fieldMap, $defaults);
}

/** @param array<int, string> $propertyNames @return array<string, string> */
function pmssReadUserSlicePropertiesByUsername(string $username, array $propertyNames): array
{
    $uid = pmssPasswdEntryPositiveUid(pmssUserAccountLookup($username)) ?? 0;
    return $uid > 0
        ? pmssReadSystemdProperties(sprintf('user-%d.slice', $uid), $propertyNames)
        : pmssParseSystemdPropertyOutput($propertyNames, '');
}
