<?php
/**
 * Helpers for per-user resource metering via systemd slice accounting.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../userLifecycle.php';
pmssRequireRelativeFiles(dirname(__DIR__), [
    'lighttpd/userFileWrite.php', 'user/userFilesystem.php',
]);
require_once __DIR__.'/counterState.php';
require_once __DIR__.'/counters.php';

const PMSS_RESOURCE_LOG_MAX_INTERVAL_IO_BYTES = 1125899906842624; // 1 PiB per sample.
const PMSS_RESOURCE_LOG_MAX_INTERVAL_IO_OPS = 1000000000; // 3.3M IOPS over the normal 5m cadence.

/**
 * Resolve a validated managed username to its UID.
 */
function pmssResourceLogLookupManagedUid(string $user): ?int
{
    if (!pmssResourceUserIsValid($user)) {
        return null;
    }
    if (($info = pmssUserAccountLookup($user)) !== null) {
        $uid = pmssPasswdEntryPositiveUid($info);
        if ($uid !== null) return $uid;
    }

    $uid = pmssUnsignedDecimalIntParse(trim((string) @shell_exec('id -u '.escapeshellarg($user).' 2>/dev/null')));
    return $uid !== null && $uid > 0 ? $uid : null;
}

/** Return managed resource-account users keyed by validated UID. */
function pmssResourceLogManagedUserUids(array $additionalUsers = ['www-data'], ?callable $listUsers = null, ?callable $uidResolver = null): array
{
    $listUsers = $listUsers ?? ['userFilesystem', 'listManagedUsersWithAdditionalUsers'];
    $uidResolver = $uidResolver ?? 'pmssResourceLogLookupManagedUid';
    $result = [];

    foreach ($listUsers($additionalUsers) as $user) {
        // Malformed list entries must not warn or invoke object conversion before validation.
        if ($user !== null && !is_scalar($user)) continue;
        $user = (string) $user;
        // The list and resolver are separate process boundaries; trust neither result.
        if (!pmssResourceUserIsValid($user)) continue;
        if (!is_int($uid = $uidResolver($user)) || $uid <= 0) continue;
        $result[$user] = $uid;
    }

    return $result;
}

function pmssAppendRootTimestampedLogEntry(string $path, string $message, int $mode = 0644): bool
{
    return pmssAppendUserFile($path, date('Y-m-d H:i:s').$message, 'root', $mode);
}

/**
 * Check whether five minutes of usage exceed 90% of the configured link budget.
 */
function pmssResourceLogExceedsFiveMinuteLinkBudget(int $bytes, ?float $linkSpeed): bool
{
    return $linkSpeed !== null
        && $linkSpeed > 0
        && $bytes > ($linkSpeed * 1000 * 1000 * 60 * 5) * 0.9;
}

/** Update the resource state file and return the latest interval deltas.
 *
 * @return array{delta: array, state: array}
 */
function pmssResourceLogUpdateState(string $statePath, array $counters): array
{
    $state = [];
    foreach (PMSS_RESOURCE_LOG_CURRENT_FIELDS as $field) $state[$field] = (int) ($counters[$field] ?? 0);
    $state['ts'] = time();
    foreach (PMSS_RESOURCE_LOG_DELTA_FIELDS as $field) {
        $state[$field] = (int) ($counters[$field] ?? 0);
    }
    foreach (pmssResourceMemoryBreakdownFieldMap() as $field) { array_key_exists($field, $counters) && $state[$field] = (int) $counters[$field]; }
    // Persist accounting family and scope; either change invalidates the previous IO baseline.
    foreach (['io_source', 'io_scope'] as $field) {
        if (array_key_exists($field, $counters)) { $state[$field] = (string) $counters[$field]; }
    }

    // One ordered IO group supplies both interval ceilings and whole-group reseeding.
    $ceilings = array_fill_keys(array_slice(PMSS_RESOURCE_LOG_DELTA_FIELDS, 0, 2), PMSS_RESOURCE_LOG_MAX_INTERVAL_IO_BYTES)
        + array_fill_keys(array_slice(PMSS_RESOURCE_LOG_DELTA_FIELDS, 2, 2), PMSS_RESOURCE_LOG_MAX_INTERVAL_IO_OPS);
    $result = pmssCounterStateUpdate($statePath, $state, PMSS_RESOURCE_LOG_DELTA_FIELDS, $ceilings);

    // Source/scope changes or a labelled integer counter decrease invalidate the whole IO group.
    // Booking a cumulative counter as one interval could spuriously enforce the monthly IOPS cap.
    // Legacy string baselines retain generic deltas; CPU and the persisted baseline stay intact.
    foreach (array_keys($ceilings) as $field) {
        if (($result['previous_state']['io_source'] ?? null) !== ($state['io_source'] ?? null)
            || ($result['previous_state']['io_scope'] ?? null) !== ($state['io_scope'] ?? null)
            || (isset($state['io_source']) && is_int($previous = $result['previous_state'][$field] ?? null)
                && $state[$field] < $previous)) {
            $result['delta'] = array_replace($result['delta'], array_fill_keys(array_keys($ceilings), 0));
            break;
        }
    }

    return ['delta' => $result['delta'], 'state' => $state];
}
