<?php
/**
 * Fetch what a CI repair pass needs from ONE completed GitHub Actions run: the run, its job list and the log of every
 * job that failed. Everything goes through `gh api`, whose job-log endpoint answers for a run of any age; the
 * `gh run view --log` form prints nothing once a run is older than about 90 minutes.
 * Usage: php ci-run-fetch.php --out=DIR [--run-id=N] [--job=NAME]
 *   --run-id  the run to repair; without it, the newest completed push run of the current branch
 *   --job     only the failed job of exactly this name
 * Writes DIR/ci-summary.txt (what the fix pass reads), DIR/job-<name>.log for each failed job, and the raw API
 * answers DIR/run.json and DIR/jobs.json (DIR/runs.json too when it had to pick the run).
 * Exit: 0 files written; 3 the run succeeded, nothing to repair; 2 usage; 1 anything else, named on stderr
 * (a failed job whose log comes back empty is such a failure, never a silent gap).
 * Called by development/agentic-ci.sh; the only commands it starts are gh and git.
 */
declare(strict_types=1);

/** Run `gh ARGS` with its stdout written to $out; throws with gh's own message when it fails. */
function ciRunGh(array $args, string $out): void
{
    $cmd = 'gh ' . implode(' ', array_map('escapeshellarg', $args));
    $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('cannot start gh');
    }
    $err = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException('gh ' . implode(' ', $args) . ' failed: ' . $err);
    }
}

/** The JSON document in $file as an array; throws when gh printed something else. */
function ciRunJson(string $file): array
{
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        throw new RuntimeException(basename($file) . ' is not a JSON document');
    }
    return $data;
}

/** The newest completed push run of $branch in gh's newest-first list (any completed run when $branch is ''). */
function ciRunSelect(array $rows, string $branch): ?int
{
    foreach ($rows as $row) {
        $ofBranch = is_array($row) && ($branch === '' || (($row['event'] ?? '') === 'push' && ($row['headBranch'] ?? '') === $branch));
        if ($ofBranch && ($row['status'] ?? '') === 'completed' && isset($row['databaseId'])) {
            return (int) $row['databaseId'];
        }
    }
    return null;
}

/** The jobs whose conclusion is failure, narrowed to the one named $only when it is not ''. */
function ciRunFailedJobs(array $jobs, string $only): array
{
    return array_values(array_filter($jobs, static function ($job) use ($only): bool {
        return is_array($job) && ($job['conclusion'] ?? '') === 'failure' && ($only === '' || ($job['name'] ?? '') === $only);
    }));
}

/** Write each failed job's log to $dir/job-<name>.log; returns [job name => path]. */
function ciRunFetchLogs(array $failed, string $dir): array
{
    $paths = [];
    foreach ($failed as $job) {
        $name = (string) $job['name'];
        $path = $dir . '/job-' . trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', $name), '_') . '.log';
        if (in_array($path, $paths, true)) {
            throw new RuntimeException("two failed jobs would share the log file $path");
        }
        ciRunGh(['api', 'repos/{owner}/{repo}/actions/jobs/' . (int) $job['id'] . '/logs'], $path);
        clearstatcache(true, $path);
        if (filesize($path) === 0) {
            throw new RuntimeException("job '$name' (id " . (int) $job['id'] . ') failed but its log came back empty');
        }
        $paths[$name] = $path;
        echo "[codex-ci] failed job '$name': " . filesize($path) . " bytes -> $path\n";
    }
    return $paths;
}

/** The run summary the fix pass reads: the run, every job with its conclusion, and where the whole logs of the failed ones are. */
function ciRunSummary(array $run, array $jobs, array $logs): string
{
    $text = 'CI run ' . ($run['id'] ?? '?') . ' (' . ($run['name'] ?? 'CI') . '): ' . ($run['conclusion'] ?? '?') . ', '
        . ($run['event'] ?? '?') . ' on ' . ($run['head_branch'] ?? '?') . ', commit ' . ($run['head_sha'] ?? '?') . "\n"
        . ($run['html_url'] ?? '') . "\nJobs:\n";
    foreach ($jobs as $job) {
        $name = (string) ($job['name'] ?? '?');
        $text .= '  ' . $name . ': ' . ($job['conclusion'] ?? $job['status'] ?? '?')
            . (isset($logs[$name]) ? ', whole log ' . $logs[$name] . ' (' . filesize($logs[$name]) . ' bytes)' : '') . "\n";
    }
    return $text . "The whole job logs named above stay on disk and are not part of your context. If one is readable from where you run,\n"
        . "open it with head, tail or rg when the failed-step excerpt is not enough; if not, say what is missing (CI-RESULT: evidence-missing).\n";
}

/** The fetch itself; returns the exit code (see the file header). */
function ciRunMain(): int
{
    $opt = (getopt('', ['out:', 'run-id:', 'job:']) ?: []) + ['out' => '', 'run-id' => '', 'job' => ''];   // a repeated option is an array
    [$out, $runId, $only] = [$opt['out'], $opt['run-id'], $opt['job']];
    if (!is_string($out) || !is_string($runId) || !is_string($only) || !is_dir($out) || ($runId !== '' && preg_match('/^[0-9]+$/', $runId) !== 1)) {
        fwrite(STDERR, "Usage: ci-run-fetch.php --out=DIR [--run-id=N] [--job=NAME]\n");
        return 2;
    }
    try {
        if ($runId === '') {
            ciRunGh(['run', 'list', '--limit', '50', '--json', 'databaseId,headBranch,event,status'], $out . '/runs.json');
            $branch = trim((string) shell_exec('git rev-parse --abbrev-ref HEAD 2>/dev/null'));
            $picked = ciRunSelect(ciRunJson($out . '/runs.json'), $branch === 'HEAD' ? '' : $branch);
            if ($picked === null) {
                throw new RuntimeException("no completed push run of branch '$branch' among the newest 50 runs");
            }
            $runId = (string) $picked;
        }
        ciRunGh(['api', 'repos/{owner}/{repo}/actions/runs/' . $runId], $out . '/run.json');
        $run = ciRunJson($out . '/run.json');
        if (($run['status'] ?? '') !== 'completed') {
            throw new RuntimeException("run $runId is " . ($run['status'] ?? 'in an unknown state') . ', not completed: it has no failure logs yet');
        }
        if (($run['conclusion'] ?? '') === 'success') {
            return 3;
        }
        ciRunGh(['api', 'repos/{owner}/{repo}/actions/runs/' . $runId . '/jobs?per_page=100'], $out . '/jobs.json');
        $list = ciRunJson($out . '/jobs.json');
        $jobs = is_array($list['jobs'] ?? null) ? $list['jobs'] : [];
        if ((int) ($list['total_count'] ?? 0) > count($jobs)) {
            throw new RuntimeException("run $runId has " . (int) $list['total_count'] . ' jobs, the list holds ' . count($jobs));
        }
        $failed = ciRunFailedJobs($jobs, $only);
        if ($failed === []) {
            $seen = implode(', ', array_map(static function ($j): string { return ($j['name'] ?? '?') . '=' . ($j['conclusion'] ?? $j['status'] ?? '?'); }, $jobs));
            throw new RuntimeException("run $runId concluded " . ($run['conclusion'] ?? '?') . ' but no job'
                . ($only === '' ? '' : " named '$only'") . " has the conclusion failure (jobs: $seen)");
        }
        echo "[codex-ci] run $runId: " . ($run['conclusion'] ?? '?') . ' (' . ($run['event'] ?? '?') . ' on ' . ($run['head_branch'] ?? '?') . ")\n";
        $logs = ciRunFetchLogs($failed, $out);
        file_put_contents($out . '/ci-summary.txt', ciRunSummary($run, $jobs, $logs));
    } catch (RuntimeException $e) {
        fwrite(STDERR, '[codex-ci] ERROR: ' . $e->getMessage() . "\n");
        return 1;
    }
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === realpath(__FILE__)) {
    exit(ciRunMain());
}
