<?php
/**
 * Per-account read-limit status for the panel (ADR 0232).
 *
 * Each enforce cycle publishes the applied limit alongside the preceding read sample.
 * Root writes the file in the account's home with the account's read group, like
 * ~/.quota, so the panel needs no cgroupfs access.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once __DIR__.'/../lighttpd/rootStage.php';

const PMSS_READ_LIMIT_STATUS_FILE = '.readLimit';
/** Caps at or above this are placeholders, not limits. */
const PMSS_READ_LIMIT_UNLIMITED = 1000000;

/** Reads per second the throttle delivers for a cap: whole tens per 100 ms slice. */
function pmssReadLimitDelivered(?int $cap): ?int
{
    if ($cap === null || $cap <= 0 || $cap >= PMSS_READ_LIMIT_UNLIMITED) return null;
    return $cap < 10 ? $cap : 10 * intdiv($cap, 10);
}

/** One status document for the panel; $reason 'monthly-budget' marks a cap held by the monthly IOPS budget (ADR 0325). */
function pmssReadLimitStatusJson(int $limit, bool $held, int $now, ?string $reason = null, ?array $sample = null): string
{
    $doc = ['read_limit' => $limit, 'held' => $held, 'updated' => $now];
    if ($reason !== null) $doc['reason'] = $reason;
    if ($sample !== null) $doc['sample'] = $sample;
    return json_encode($doc)."\n";
}

/** Publish every account's status; failures warn and never affect the caps. */
function pmssReadLimitStatusPublish(array $caps, array $observed, int $now, array $budgetBound = []): int
{
    $home = rtrim((string) (getenv('PMSS_HOME_DIR') ?: '/home'), '/');
    $failed = 0;
    foreach ($caps as $user => $cap) {
        $limit = pmssReadLimitDelivered(is_int($cap) ? $cap : null);
        if ($limit === null) continue;
        // The arrival rate and held test refer to the limit in force before the writer ran.
        $previous = pmssReadLimitDelivered($observed['caps'][$user] ?? null);
        $rate = $observed['rates'][$user] ?? null;
        $sample = $previous === null || $rate === null ? null : ['limit' => $previous, 'rate' => $rate,
            'seconds' => $observed['seconds'], 'held' => $observed['held'][$user]];
        $reason = isset($budgetBound[$user]) ? 'monthly-budget' : null;
        $held = $reason === null && $sample !== null && $sample['held'] && $limit <= $previous;
        $path = $home.'/'.$user.'/'.PMSS_READ_LIMIT_STATUS_FILE;
        if (!pmssRootStageFileWrite($path, pmssReadLimitStatusJson($limit, $held, $now, $reason, $sample), (string) $user, 0640)) {
            $failed++;
            syslog(LOG_WARNING, "read-limit status $user: publish failed");
        }
    }
    return $failed;
}
