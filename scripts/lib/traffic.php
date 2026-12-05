<?php
/**
 * Library helper: traffic.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/traffic/storage.php';

require_once __DIR__.'/traffic/collection.php';
require_once __DIR__.'/traffic/model.php';

/** Log and notify when a traffic sample exceeds the five-minute link budget. */
function pmssTrafficBudgetExceeded(string $path, string $user, string $label, int $bytes, ?float $linkSpeed, string $debugBody, string $userMessage): bool
{
    if (!pmssResourceLogExceedsFiveMinuteLinkBudget($bytes, $linkSpeed)) return false;
    pmssAppendRootTimestampedLogEntry($path, ": User {$user} {$label} exceeds 90% link max: {$bytes}\n{$debugBody}\n");
    function_exists('pmssUserLog') && pmssUserLog($user, sprintf($userMessage, $bytes));
    return true;
}

/**
 * Read and persist per-user traffic statistics for PMSS hosts.
 *
 * This helper offers a thin wrapper around the on-disk traffic logs and the
 * `TrafficStorage` implementation so callers can fetch recent utilisation and
 * append new samples without knowing the underlying file layout.
 */
class trafficStatistics {
    private $trafficDir;
    private $storage;

    /** Configure traffic storage paths and mode. */
    public function __construct(array $paths = [])
    {
        $this->trafficDir = pmssDirPathResolve($paths['traffic_dir'] ?? null, 'PMSS_TRAFFIC_DIR', '/var/log/pmss/traffic');
        $this->storage = new \TrafficStorage([
            'home_dir' => $paths['home_dir'] ?? null,
            'runtime_dir' => $paths['runtime_dir'] ?? null,
            'traffic_mode' => $paths['traffic_mode'] ?? 'egress',
        ]);
    }
    /**
     * Fetch raw traffic log lines for a user from the PMSS log directory.
     *
     * Reads at most the requested number of lines from
     * `/var/log/pmss/traffic/<user>` and trims trailing whitespace. Missing
     * or unreadable files yield an empty string.
     *
     * @param string $user       Username whose traffic log should be tailed.
     * @param int    $timePeriod Number of lines to read from the log.
     *
     * @return string Raw log slice, possibly empty when no data is available.
     */
    public function getData($user, $timePeriod = 5050) {
        if (!pmssTrafficUserKeyIsValid((string) $user)) {
            return '';
        }

        $lines = max(1, (int) $timePeriod);
        $path = escapeshellarg($this->trafficDir.'/'.$user);
        return trim(`tail -n{$lines} {$path} 2>/dev/null`);
    }
    /**
     * Parse a single traffic log line into structured data.
     *
     * Validates the format, converts the timestamp to a UNIX epoch and the
     * recorded byte count into megabytes, and discards clearly unreasonable
     * samples that would skew reporting or suggest corrupt input.
     *
     * @param string $thisLine Raw line from the traffic log.
     *
     * @return array|false Normalised sample with `data` and `timestamp` keys
     *                     or false when the line cannot be parsed safely.
     */
    public function parseLine($thisLine) {
        $parts = explode(': ', $thisLine);
        if (count($parts) !== 2) return false;    // Erroneous data, too many parts :
        $data = (float) trim($parts[1]) / 1024 / 1024;   // Transform from bytes to megabytes
        if ($data > 150000) return false;    // Pruning erroneous data, 7500Mb in max 6 minutes or so? Yeap.
        if (($timestamp = strtotime(trim($parts[0]))) === false) return false;
        return [
            'data' => $data,
            'timestamp' => $timestamp,
        ];
    }
    /**
     * Persist a newly observed traffic sample for the given user.
     *
     * Delegates to the `TrafficStorage` helper, which is responsible for
     * ensuring on-disk structures exist and writing the data safely.
     *
     * @param string $user Username whose traffic data should be recorded.
     * @param array  $data Structured traffic statistics payload.
     * @return void
     */
    public function saveUserTraffic($user, $data) {
        $this->storage->ensureRuntime(); $this->storage->save($user, $data);
    }
}
