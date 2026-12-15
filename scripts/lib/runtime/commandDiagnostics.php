<?php
/** Non-shell diagnostics for command launch and fork failures. */

/**
 * Emit non-shell fork/proc diagnostics; only native integer probes certify identities.
 */
function pmssDumpForkDiagnostics(string $context, ?callable $logger = null): void
{
    $now = microtime(true);
    $lastAt = $GLOBALS['PMSS_LAST_FORK_DIAG_AT'] ?? 0.0;
    $lastCtx = $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT'] ?? '';
    if ($context === $lastCtx && ($now - (float) $lastAt) < 1.0) {
        return;
    }
    $GLOBALS['PMSS_LAST_FORK_DIAG_AT'] = $now;
    $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT'] = $context;

    $log = $logger ?? 'logMessage';
    $prefix = '[FORK] diag: ';
    $pid = function_exists('getmypid') && is_int($pid = getmypid()) && $pid > 0 ? $pid : null;
    $euid = function_exists('posix_geteuid') && is_int($euid = posix_geteuid()) && $euid >= 0 ? $euid : null;
    $uid = function_exists('posix_getuid') && is_int($uid = posix_getuid()) && $uid >= 0 ? $uid : null;
    $line = $prefix.'context='.trim($context);
    if ($pid !== null) {
        $line .= ' pid='.$pid;
    }
    if ($euid !== null || $uid !== null) {
        $line .= sprintf(' uid=%s euid=%s', (string) ($uid ?? 'n/a'), (string) ($euid ?? 'n/a'));
    }
    $log($line);

    $readTrim = static function (string $path, int $maxBytes = 4096): ?string {
        if (is_readable($path) !== true) {
            return null;
        }
        $data = @file_get_contents($path, false, null, 0, $maxBytes + 1);
        // One extra byte detects truncated prefixes; reject oversize/corruption before trimming.
        if (!is_string($data) || strlen($data) > $maxBytes || strpos($data, "\0") !== false) {
            return null;
        }
        $data = trim($data);
        return $data !== '' ? $data : null;
    };

    $procCount = null;
    $dir = @opendir('/proc'); // Only a live stream authorizes directory reads and closure.
    if (is_resource($dir) && get_resource_type($dir) === 'stream') {
        $count = 0;
        try {
            while (is_resource($dir) && false !== ($entry = readdir($dir))) {
                // Corrupt entries cannot certify a complete count; retain the unavailable fallback.
                if (!is_string($entry) || strpos($entry, "\0") !== false) { $count = null; break; }
                if ($entry !== '.' && $entry !== '..' && ctype_digit($entry)) $count++;
            }
        } finally {
            // Read callbacks may retire the handle; never retry or certify a partial count.
            if (is_resource($dir)) closedir($dir); else $count = null;
        }
        $procCount = $count;
    }
    $log($prefix.sprintf(
        'kernel procs=%s pid_max=%s threads_max=%s loadavg=%s',
        (string) ($procCount ?? 'n/a'),
        $readTrim('/proc/sys/kernel/pid_max') ?? 'n/a',
        $readTrim('/proc/sys/kernel/threads-max') ?? 'n/a',
        $readTrim('/proc/loadavg') ?? 'n/a'
    ));

    $limitsRaw = $readTrim('/proc/self/limits', 16384);
    if ($limitsRaw !== null) {
        $limits = ['Max processes' => null, 'Max open files' => null];
        foreach (pmssTextLines($limitsRaw) as $limitLine) {
            foreach ($limits as $label => $value) {
                if ($value === null && strpos($limitLine, $label) === 0) {
                    $limits[$label] = pmssLogWhitespaceCollapse(trim($limitLine));
                }
            }
        }
        $limits = array_filter($limits, static function ($value): bool { return $value !== null; });
        if ($limits !== []) $log($prefix.'rlimits | '.implode(' | ', $limits));
    }

    $meminfoRaw = $readTrim('/proc/meminfo', 16384);
    if ($meminfoRaw !== null) {
        // Native matches and text captures authorize counters in the established diagnostic order.
        $wanted = ['MemAvailable' => 'avail', 'MemTotal' => 'total', 'SwapFree' => 'swap_free',
            'SwapTotal' => 'swap_total', 'Committed_AS' => 'committed', 'CommitLimit' => 'commit_limit'];
        $vals = [];
        foreach ($wanted as $key => $label) {
            if (preg_match('/^'.$key.':\s+([0-9]+)\s+kB$/m', $meminfoRaw, $match) === 1 && is_array($match) && is_string($match[1] ?? null)
                && ($value = pmssUnsignedDecimalIntParse($match[1])) !== null) {
                $vals[] = $label.'='.sprintf('%0.1fMiB', $value / 1024.0);
            }
        }
        if ($vals !== []) $log($prefix.'mem '.implode(' ', $vals));
    }

    $cgPath = pmssCgroupSelfPath();
    if ($cgPath === '') {
        return;
    }

    // Visit each ancestor once, including the root, without staging a second path list.
    for ($i = 0, $path = $cgPath; $i < 10 && $path !== null;
        $i++, $path = $path === '/' ? null : (dirname($path) === '.' ? '/' : dirname($path))) {
        $pickedDir = null;
        foreach (['/sys/fs/cgroup'.$path, '/sys/fs/cgroup/pids'.$path, '/sys/fs/cgroup/unified'.$path] as $dirPath) {
            if (is_dir($dirPath) === true && is_readable($dirPath.'/cgroup.procs') === true) {
                $pickedDir = $dirPath;
                break;
            }
        }
        if ($pickedDir === null) {
            continue;
        }

        $groups = [];
        foreach (['pids', 'memory'] as $group) {
            foreach (['max', 'current', 'events'] as $field) $groups[$group][$field] = $readTrim($pickedDir.'/'.$group.'.'.$field);
        }
        if ($groups['pids']['max'] === null && $groups['pids']['current'] === null
            && $groups['memory']['max'] === null && $groups['memory']['current'] === null) {
            continue;
        }

        $procsInCgroup = null;
        $procsRaw = $readTrim($pickedDir.'/cgroup.procs', 262144);
        if ($procsRaw !== null) {
            $procsInCgroup = substr_count($procsRaw, "\n") + 1;
        }
        $fmtBytes = static function (?string $val): string {
            if ($val === null || $val === 'max' || !ctype_digit($val)) {
                return $val ?? 'n/a';
            }
            return sprintf('%0.1fMiB', ((float) $val) / 1048576.0);
        };

        $line = $prefix.'cgroup path='.$path.' dir='.$pickedDir.($procsInCgroup !== null ? ' procs='.$procsInCgroup : '');
        foreach (['pids' => ['pids', ['max']], 'memory' => ['mem', ['oom', 'oom_kill']]] as $group => [$label, $events]) {
            $values = $groups[$group];
            if ($values['current'] !== null || $values['max'] !== null) {
                $line .= sprintf(' %s=%s/%s', $label, $group === 'memory' ? $fmtBytes($values['current']) : ($values['current'] ?? 'n/a'), $group === 'memory' ? $fmtBytes($values['max']) : ($values['max'] ?? 'n/a'));
            }
            foreach ($events as $event) {
                if ($values['events'] !== null && preg_match('/^'.$event.'\s+([0-9]+)$/m', $values['events'], $m) === 1 && is_array($m) && is_string($m[1] ?? null)) $line .= ' '.$label.'.events.'.$event.'='.$m[1];
            }
        }
        $log($line);
    }
}
