<?php
/**
 * Write only the failing steps of GitHub Actions job logs, so a CI fix pass gets the error text even when a whole job
 * log is too large to pass along. A step starts at its "##[group]Run " line; it failed when an "##[error]" line follows
 * before the next step starts. Each failed step keeps its first 2 KiB, the failure lines of its cut middle (a test run
 * prints each [FAIL] where the test ran, thousands of lines before the summary) and as much of its end as fits the cap.
 * Usage: php ci-failed-steps.php OUT JOBLOG [JOBLOG ...]   (writes nothing and exits 0 when no step failed)
 * Called by development/agentic-ci.sh; reads local files only.
 */

const CI_FAILED_STEPS_CAP = 524288;   // bytes per output file
const CI_FAILED_STEPS_HEAD = 2048;    // the step's command and environment lines
const CI_FAILED_STEPS_LINE = 2000;    // bytes kept of one failure line or of a line that continues it (the reserved budget is the real bound)
const CI_FAILED_STEPS_FOLLOW = 15;    // lines after a failure line that still belong to it (a multi-line message)
// What the test runners print for a failed test, a PHP fatal or a parse error, wherever it sits in the step.
const CI_FAILED_STEPS_FAILURE = '/\[FAIL\]|\bFAIL:|Fatal error|Parse error|Uncaught /';
// A line that ends the message of the failure above it.
const CI_FAILED_STEPS_RESULT = '/\[(?:PASS|SKIP)\]/';

/** Failed step sections of one job log, in order, as strings. */
function ciFailedSteps(string $log): array
{
    $lines = preg_split('/\R/', $log);
    $sections = [];
    $start = null;
    foreach ($lines as $i => $line) {
        if (strpos($line, '##[group]Run ') !== false) {
            $start = $i;
        } elseif (strpos($line, '##[error]') !== false) {
            $from = $start ?? 0;
            $sections[$from] = $i;   // a later error in the same step extends that step's section
        }
    }
    $out = [];
    foreach ($sections as $from => $to) {
        $out[] = implode("\n", array_slice($lines, $from, $to - $from + 1)) . "\n";
    }
    return $out;
}

/**
 * The failure lines of a cut part, each with the lines that continue it, in order, within $budget bytes.
 * Returns [text, number of lines left out for the budget].
 */
function ciFailedStepsFailureLines(string $cut, int $budget): array
{
    $kept = '';
    $left = 0;
    $follow = 0;
    foreach (explode("\n", $cut) as $line) {
        if (preg_match(CI_FAILED_STEPS_FAILURE, $line) === 1) {
            $follow = CI_FAILED_STEPS_FOLLOW;
        } elseif ($follow > 0 && preg_match(CI_FAILED_STEPS_RESULT, $line) !== 1) {
            $follow--;
        } else {
            $follow = 0;
            continue;
        }
        $line = substr($line, 0, CI_FAILED_STEPS_LINE) . "\n";
        if (strlen($kept) + strlen($line) > $budget) {
            $left++;
            continue;
        }
        $kept .= $line;
    }
    return [$kept, $left];
}

/** Keep the head, the failure lines of the middle and the tail of a section that is larger than its share of the cap. */
function ciFailedStepsBound(string $text, int $cap): string
{
    if (strlen($text) <= $cap) {
        return $text;
    }
    if ($cap <= 2 * CI_FAILED_STEPS_HEAD) {
        return '[... ' . (strlen($text) - $cap) . " bytes cut ...]\n" . substr($text, -$cap);
    }
    $lineBudget = intdiv($cap, 8);   // reserved for the failure lines, so head + lines + tail stay within the cap
    $tail = $cap - CI_FAILED_STEPS_HEAD - $lineBudget;
    $cut = strlen($text) - CI_FAILED_STEPS_HEAD - $tail;
    [$lines, $left] = ciFailedStepsFailureLines(substr($text, CI_FAILED_STEPS_HEAD, $cut), $lineBudget);
    $note = '[... ' . $cut . ' bytes cut' . ($lines === '' ? '' : '; failure lines of the cut part follow') . " ...]\n";
    if ($left > 0) {
        $lines .= "[... $left more failure lines left out ...]\n";
    }
    return substr($text, 0, CI_FAILED_STEPS_HEAD) . $note . $lines . substr($text, -$tail);
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === realpath(__FILE__)) {
    if ($argc < 3) {
        fwrite(STDERR, "Usage: ci-failed-steps.php OUT JOBLOG [JOBLOG ...]\n");
        exit(2);
    }
    $parts = [];
    foreach (array_slice($argv, 2) as $path) {
        $log = is_file($path) ? (string) file_get_contents($path) : '';
        foreach (ciFailedSteps($log) as $section) {
            $parts[] = "===== failed step in " . basename($path) . " =====\n" . $section;
        }
    }
    if ($parts === []) {
        exit(0);
    }
    $share = intdiv(CI_FAILED_STEPS_CAP, count($parts));
    $body = implode('', array_map(static function (string $p) use ($share): string {
        return ciFailedStepsBound($p, $share);
    }, $parts));
    if (file_put_contents($argv[1], $body) === false) {
        fwrite(STDERR, "[codex-ci] cannot write failed-steps excerpt\n");
        exit(1);
    }
    exit(0);
}
