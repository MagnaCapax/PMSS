<?php
/** Guarded root cleanup execution; candidates are rechecked before removal.
 * @license GPL-3.0-only
 */

require_once __DIR__.'/spaceObservation.php';

/** Keep only discovery-shaped candidates before metadata probes or destructive operations. */
function pmssSafeRootCleanupCandidatesFilter($candidates): array
{
    if (!is_array($candidates)) return [];
    $valid = [];
    foreach ($candidates as $path => $size) {
        // Unknown selectors or byte counts cannot authorize removal or audit accounting.
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false
            || !is_int($size) || $size < 0) continue;
        $valid[$path] = $size;
    }
    return $valid;
}

/** Run canonical commands first, then guarded file and scratch removals in discovery order. */
function pmssSafeRootCleanupApply(array $candidates, int $journalMb): array
{
    $freed = [];
    // Both canonical commands measure actual reclaimed bytes, independently of estimates.
    foreach ([
        'apt_cache' => ['/var/cache/apt/archives', 'apt-get clean 2>/dev/null'],
        'journald' => ['/var/log/journal', 'journalctl --vacuum-size=' . escapeshellarg($journalMb . 'M') . ' 2>/dev/null'],
    ] as $name => [$path, $command]) {
        // Direct callers cannot bypass the CLI's journal retention minimum.
        if ($name === 'journald' && $journalMb < 50) {
            $freed[$name] = 0;
            continue;
        }
        $before = pmssSafeRootCleanupPathBytes($path);
        @shell_exec($command);
        $freed[$name] = max(0, $before - pmssSafeRootCleanupPathBytes($path));
    }
    // Rotated and atop logs share the per-file realpath/whitelist gate and unlink accounting.
    foreach (['rotated_logs', 'atop_logs'] as $name) {
        $freed[$name] = 0;
        foreach (pmssSafeRootCleanupCandidatesFilter($candidates[$name] ?? []) as $path => $size) {
            if (pmssSafeRootCleanupIsDeletableFile($path) && @unlink($path) === true) {
                $freed[$name] += (int) $size;
            }
        }
    }
    // Scratch retains its separate prefix predicate and post-command existence check.
    $freed['distupgrade_tmp'] = 0;
    foreach (pmssSafeRootCleanupCandidatesFilter($candidates['distupgrade_tmp'] ?? []) as $path => $size) {
        if (pmssSafeRootCleanupIsDistUpgradeTmp($path)) {
            @shell_exec('rm -rf ' . escapeshellarg($path) . ' 2>/dev/null');
            if (file_exists($path) === false) {
                $freed['distupgrade_tmp'] += (int) $size;
            }
        }
    }
    return $freed;
}

/**
 * Last resort (ADR 0357): remove rotated security logs, oldest first, only while root
 * use is still at or above $floorPct after every other class was removed. Each file
 * passes the same realpath/whitelist gate as any unlink, and every removal prints a
 * warning line on stderr. Returns removed path => [bytes, mtime]; empty when root use
 * is already below the floor, so the common run never touches these logs.
 */
function pmssSafeRootCleanupApplySecurityLogs(array $security, int $floorPct, int $totalBytes): array
{
    $removed = [];
    // The last-resort floor also applies when the CLI is not the caller (ADR 0357).
    if ($floorPct < 90) return $removed;
    // Reject malformed entries before even the age-sort callback can probe their paths.
    $security = pmssSafeRootCleanupCandidatesFilter($security);
    // Oldest first: the newest generations are the ones an investigation needs most.
    uksort($security, static function (string $a, string $b): int {
        $aTime = @filemtime($a);
        $bTime = @filemtime($b);
        // Unknown metadata keeps the failed-read ordering fallback without container casts.
        // Removal still requires a fresh native timestamp below.
        return [is_int($aTime) ? $aTime : 0, $a] <=> [is_int($bTime) ? $bTime : 0, $b];
    });
    foreach ($security as $path => $size) {
        $free = pmssSafeRootCleanupSpaceBytes(@disk_free_space('/'));
        // Unknown free space or capacity cannot authorize deleting security history.
        if ($free === null || $totalBytes <= 0) {
            break;
        }
        $use = pmssSafeRootCleanupRootUsePct($free, $totalBytes);
        if ($use < $floorPct) {
            break;
        }
        $mtime = @filemtime($path);
        // Unknown metadata cannot authorize removal or supply the security-log audit timestamp.
        if (!is_int($mtime)) continue;
        if (pmssSafeRootCleanupIsDeletableFile($path) && @unlink($path) === true) {
            $removed[$path] = [(int) $size, $mtime];
            pmssCliReturnWithStderr("WARNING: root use {$use}% >= {$floorPct}% after all other cleanup: removed security log {$path} ("
                . (int) $size . " bytes, last written " . date('c', $mtime) . ")\n", 0);
        }
    }
    return $removed;
}
