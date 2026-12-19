<?php
/** Guarded root cleanup execution; candidates are rechecked before removal.
 * @license GPL-3.0-only
 */

/** Run canonical commands first, then guarded file and scratch removals in discovery order. */
function pmssSafeRootCleanupApply(array $candidates, int $journalMb): array
{
    $freed = [];
    // Both canonical commands measure actual reclaimed bytes, independently of estimates.
    foreach ([
        'apt_cache' => ['/var/cache/apt/archives', 'apt-get clean 2>/dev/null'],
        'journald' => ['/var/log/journal', 'journalctl --vacuum-size=' . escapeshellarg($journalMb . 'M') . ' 2>/dev/null'],
    ] as $name => [$path, $command]) {
        $before = pmssSafeRootCleanupPathBytes($path);
        @shell_exec($command);
        $freed[$name] = max(0, $before - pmssSafeRootCleanupPathBytes($path));
    }
    // Rotated and atop logs share the per-file realpath/whitelist gate and unlink accounting.
    foreach (['rotated_logs', 'atop_logs'] as $name) {
        $freed[$name] = 0;
        foreach ($candidates[$name] as $path => $size) {
            if (pmssSafeRootCleanupIsDeletableFile($path) && @unlink($path) === true) {
                $freed[$name] += (int) $size;
            }
        }
    }
    // Scratch retains its separate prefix predicate and post-command existence check.
    $freed['distupgrade_tmp'] = 0;
    foreach ($candidates['distupgrade_tmp'] as $path => $size) {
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
    // Oldest first: the newest generations are the ones an investigation needs most.
    uksort($security, static function (string $a, string $b): int {
        return [(int) @filemtime($a), $a] <=> [(int) @filemtime($b), $b];
    });
    foreach ($security as $path => $size) {
        $free = @disk_free_space('/');
        // An unavailable or unrepresentable reading cannot authorize deleting security history.
        if ((!is_int($free) && !is_float($free)) || !is_finite((float) $free)
            || $free < 0 || $free >= PHP_INT_MAX) {
            break;
        }
        $use = pmssSafeRootCleanupRootUsePct((int) $free, $totalBytes);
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
