<?php
namespace PMSS\Tests\AccountPathRatchet;

require_once __DIR__.'/scan.php';

/** Git object reads only: no checkout, hooks, historical PHP execution, fetch, or working-tree writes. */
function git(string $root, array $arguments): string
{
    $command = 'git -C '.escapeshellarg($root).' --no-pager';
    foreach ($arguments as $argument) $command .= ' '.escapeshellarg($argument);
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) throw new \RuntimeException('Cannot start local Git reader');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status !== 0 || !is_string($output)) throw new \RuntimeException('Local Git object read failed');
    return $output;
}

/** Track changed postimage lines, excluding context and deleted lines, in a single-file unified diff. */
function addedLines(string $diff): array
{
    $lines = [];
    $current = null;
    foreach (explode("\n", $diff) as $line) {
        if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $match)) {
            $current = (int) $match[1];
        } elseif ($current !== null && isset($line[0])) {
            if ($line[0] === '+') $lines[$current++] = true;
            elseif ($line[0] === ' ') ++$current;
        }
    }
    return $lines;
}

/** Findings must intersect added lines, including a changed argument on a multiline call. */
function onAddedLines(array $findings, array $lines): array
{
    return array_values(array_filter($findings, static function (array $finding) use ($lines): bool {
        for ($line = $finding['line']; $line <= $finding['endLine']; ++$line) if (isset($lines[$line])) return true;
        return false;
    }));
}

/** Replay changed PHP postimages from each commit, without using today's grandfather baseline. */
function replay(string $root, string $revision, int $limit = 104): array
{
    $commits = array_values(array_filter(explode("\n", trim(git($root, ['rev-list', '--max-count='.(string) $limit, $revision, '--'])))));
    $findings = [];
    $flagged = [];
    $files = 0;
    foreach ($commits as $commit) {
        $parents = explode(' ', trim(git($root, ['rev-list', '--parents', '-n', '1', $commit])));
        $parent = $parents[1] ?? null;
        $diffArgs = $parent === null ? ['diff-tree', '--root', '--no-commit-id', '-r'] : ['diff', $parent, $commit];
        $changed = explode("\0", git($root, array_merge($diffArgs, ['--no-renames', '--name-only', '--diff-filter=AM', '-z', '--', '*.php'])));
        foreach (array_filter($changed) as $path) {
            if (!inScope($path)) continue;
            ++$files;
            // This is a checkout into memory: only the current scanner executes, never historical source.
            $source = git($root, ['show', $commit.':'.$path]);
            $diff = git($root, array_merge($diffArgs, ['--no-ext-diff', '--no-textconv', '--no-color', '--unified=0', '--', $path]));
            foreach (onAddedLines(scan($source, $path), addedLines($diff)) as $finding) {
                $finding['commit'] = $commit;
                $finding['reviewKey'] = $commit.':'.$path.':'.$finding['line'].':'.$finding['hash'].':'.$finding['ordinal'];
                $findings[] = $finding;
                $flagged[$commit] = true;
            }
        }
    }
    return ['commitsScanned' => count($commits), 'commitsFlagged' => count($flagged), 'filesScanned' => $files, 'findings' => $findings];
}

/** Human classifications are supplied through stdin, never stored or inferred from the baseline. */
function report(array $result, array $reviews): array
{
    $lines = ['Commits scanned: '.$result['commitsScanned'], 'Commits flagged: '.$result['commitsFlagged'],
        'Changed PHP files scanned: '.$result['filesScanned']];
    $unreviewed = 0;
    foreach ($result['findings'] as $finding) {
        $review = $reviews[$finding['reviewKey']] ?? [];
        if (!is_array($review)) $review = [];
        $classification = $review['classification'] ?? 'unreviewed';
        $reason = $review['reason'] ?? '';
        if (!in_array($classification, ['true finding', 'false positive'], true) || !is_string($reason) || trim($reason) === '') {
            ++$unreviewed;
            $classification = 'unreviewed';
            $reason = 'Manual authority/path review required; a static candidate is not a confirmed weakness';
        }
        $lines[] = substr($finding['commit'], 0, 12).' '.$finding['file'].':'.$finding['line'].' '.$classification.' — '.$reason;
    }
    $lines[] = 'Findings: '.count($result['findings']).'; unreviewed: '.$unreviewed;
    return [$lines, $unreviewed];
}
