<?php
/** Canonical unfinished-move evidence, independent of customer home contents. @license GPL-3.0-only */

/** Fail closed on malformed maps or timestamps, including entries for other sources. */
function pmssUserTransferValidateStarted(array $payload): void
{
    if (!array_key_exists('userTransferStarted', $payload)) return;
    if (is_array($payload['userTransferStarted'])) {
        foreach ($payload['userTransferStarted'] as $key => $time) {
            if (!is_string($key) || !is_string($time)
                || !preg_match('/^([0-9]+)\.[0-9]{1,9}$/D', $time, $parts)
                || pmssUnsignedDecimalIntParse($parts[1]) === null) {
                throw new RuntimeException('Cannot read transfer start history; refusing transfer', 1);
            }
        }
        return;
    }
    throw new RuntimeException('Cannot read transfer start history; refusing transfer', 1);
}

/** Select copy semantics before generating scripts; neither force nor recovery is a resume. */
function pmssUserTransferConfigureResume(array &$cfg, UserConfigStore $store): void
{
    unset($cfg['resumeStarted']);
    $payload = pmssUserTransferCompletionPayload($cfg, $store);
    $key = pmssUserTransferSourceKey($cfg);
    if (!isset($cfg['into']) && empty($cfg['force'])
        && !array_key_exists($key, $payload['userTransferCompleted'] ?? [])
        && isset($payload['userTransferStarted'][$key])) {
        // The source is still the live account of an unfinished move, so keeping the target's state would be wrong.
        if (!empty($cfg['update'])) {
            throw new RuntimeException('The move from this source has not finished; rerun the same command without --update '
                .'to resume it in place', 1);
        }
        $cfg['resumeStarted'] = $payload['userTransferStarted'][$key];
    }
}

/** Decimal wall-clock seconds without passing through a floating-point timestamp. */
function pmssUserTransferStartTime(): string
{
    [$fraction, $seconds] = explode(' ', microtime());
    return $seconds.substr($fraction, 1);
}

/**
 * After the age guard, persist before any home write; recovery invalidates only its source.
 * --update records no start: a later resume would restore the live files untouched since it over newer ones.
 */
function pmssUserTransferRecordStart(array $cfg, UserConfigStore $store): void
{
    if (!empty($cfg['dryRun']) || !empty($cfg['update'])) return;
    $payload = pmssUserTransferCompletionPayload($cfg, $store);
    $key = pmssUserTransferSourceKey($cfg);
    if (isset($cfg['into'])) {
        if (!isset($payload['userTransferStarted'][$key])) return;
        unset($payload['userTransferStarted'][$key]);
    } else {
        if (isset($payload['userTransferStarted'][$key])) return;
        $payload['userTransferStarted'][$key] = pmssUserTransferStartTime();
    }
    if (!$store->set($cfg['localUser'], $payload)) {
        throw new RuntimeException('Cannot save transfer start history; refusing transfer', 1);
    }
}
