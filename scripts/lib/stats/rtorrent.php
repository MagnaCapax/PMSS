<?php
require_once __DIR__.'/../runtime.php';

/**
 * Collect decoded rTorrent state with bounded probes and graceful fallback.
 *
 * @param callable $caller
 * @return array<string, mixed>
 * @license GPL-3.0-only
 */
function pmssStatsReadRtorrentStats(callable $caller, string $socketPath): array
{
    $stats = [
        'ok' => false, 'upload_rate' => null, 'download_rate' => null, 'upload_total' => null, 'download_total' => null, 'ratio' => null,
        'torrent_total' => null, 'torrent_active' => null, 'torrent_seeding' => null, 'torrent_downloading' => null, 'torrent_stopped' => null,
    ];

    try {
        foreach (['upload_rate' => 'get_up_rate', 'download_rate' => 'get_down_rate', 'upload_total' => 'get_up_total', 'download_total' => 'get_down_total'] as $key => $method) {
            // A malformed RPC value must not turn into a successful zero reading.
            if (($stats[$key] = pmssFiniteNonNegativeFloat($caller($socketPath, $method, [], 2))) === null) return $stats;
        }
        $stats['ok'] = true;
        // Finite counters can still overflow during division; retain other RPC fields.
        $stats['ratio'] = ($stats['download_total'] > 0.0)
            ? pmssFiniteNonNegativeFloat($stats['upload_total'] / $stats['download_total']) : null;

        foreach (['torrent_total' => 'main', 'torrent_active' => 'started', 'torrent_seeding' => 'seeding'] as $key => $view) {
            $result = $caller($socketPath, 'd.multicall2', [$view, 'd.get_hash='], 2);
            if (is_array($result)) $stats[$key] = count($result);
        }
    } catch (\Throwable $exception) {
        // A failed optional RPC probe must not prevent disk and traffic stats.
        return $stats;
    }
    if ($stats['torrent_active'] !== null && $stats['torrent_seeding'] !== null) $stats['torrent_downloading'] = max(0, $stats['torrent_active'] - $stats['torrent_seeding']);
    if ($stats['torrent_total'] !== null && $stats['torrent_active'] !== null) $stats['torrent_stopped'] = max(0, $stats['torrent_total'] - $stats['torrent_active']);
    return $stats;
}
