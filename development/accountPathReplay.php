#!/usr/bin/env php
<?php
/** Replay the last 104 local commits. Reviews remain on stdin/stdout, outside the repository. */
require_once dirname(__DIR__).'/scripts/lib/tests/development/accountPathRatchet/replay.php';

use function PMSS\Tests\AccountPathRatchet\replay;
use function PMSS\Tests\AccountPathRatchet\report;

$revision = 'HEAD';
$json = $reviewStdin = false;
foreach (array_slice($argv, 1) as $option) {
    if ($option === '--json') $json = true;
    elseif ($option === '--reviews-stdin') $reviewStdin = true;
    elseif (strpos($option, '--revision=') === 0 && preg_match('/^[a-f0-9]{40}$/D', substr($option, 11))) $revision = substr($option, 11);
    else {
        fwrite(STDERR, "Usage: php development/accountPathReplay.php [--revision=<full SHA>] [--json | --reviews-stdin]\n");
        exit(2);
    }
}
if ($json && $reviewStdin) {
    fwrite(STDERR, "Choose JSON discovery or reviewed text output\n");
    exit(2);
}
try {
    $reviews = $reviewStdin ? json_decode((string) stream_get_contents(STDIN), true) : [];
    if (!is_array($reviews)) throw new RuntimeException('Review input must be a JSON object');
    $result = replay(dirname(__DIR__), $revision);
    if ($json) fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n");
    else {
        [$lines, $unreviewed] = report($result, $reviews);
        fwrite(STDOUT, implode("\n", $lines)."\n");
    }
    exit(($unreviewed ?? count($result['findings'])) === 0 ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(2);
}
