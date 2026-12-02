#!/usr/bin/env php
<?php
/**
 * Account-home ownership scan CLI (ADR 0359). Cron runs it through scripts/cron/homeOwnerScan.php;
 * an operator may run it with --dry-run (nothing is written) or --home NAME (one account, dry run).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/runtime.php';
require_once __DIR__.'/../lib/runtime/locks.php';
require_once __DIR__.'/../lib/cli/optionParser.php';
require_once __DIR__.'/../lib/homeMount.php';
require_once __DIR__.'/../lib/lighttpd/userFileWrite.php';
require_once __DIR__.'/../lib/user/homeOwnerScan.php';

/** Run one scan. Exit 0 when the result was committed or printed, 1 when it could not be written. */
function pmssHomeOwnerScanMain(array $argv): int
{
    $usage = "\nAccount-home ownership scan: owner other than the account, setgid with a foreign group, file capabilities\n"
        ."Usage: homeOwnerScan.php [--dry-run] [--home NAME] [--quiet]\n\n"
        ."  --dry-run    walk and print the result; write no state, summary or event\n"
        ."  --home NAME  scan one account only (implies --dry-run)\n"
        ."  --quiet      print nothing on success\n\n"
        ."Results: ".pmssHomeOwnerScanStateDir()." (root-only): summary.json, state.json, events.jsonl\n\n";
    if (($parsed = pmssParseCliTokensOrHelp($argv, $usage, ['home'])) === null) return 0;
    $only = pmssCliOptionString($parsed, 'home');
    $dryRun = pmssCliOptionPresent($parsed, 'dry-run') || $only !== null;
    $dir = pmssHomeOwnerScanStateDir();
    $lock = pmssCronLockAcquire('homeOwnerScan');
    if (!pmssIsHomeMounted()) {
        // A host whose /home is gone is unknown to the fleet reader, never clean.
        return $dryRun || pmssHomeOwnerScanUnknown($dir, time(), 'home-not-mounted') ? 0 : 1;
    }
    $io = pmssHomeOwnerScanIo(pmssHomeOwnerScanStateRead($dir), $only);
    $out = pmssHomeOwnerScanRun($dryRun ? $io : pmssHomeOwnerScanIoCommitting($io, $dir));
    $ok = $dryRun || pmssHomeOwnerScanCommit($dir, $out, time());
    if ($dryRun) {
        foreach ($out['events'] as $event) echo json_encode($event, JSON_UNESCAPED_SLASHES)."\n";
    }
    if (!pmssCliOptionPresent($parsed, 'quiet') || !$ok) {
        echo json_encode($out['counts'], JSON_UNESCAPED_SLASHES)."\n";
    }
    unset($lock);
    return $ok ? 0 : 1;
}

pmssRunCliEntrypointWithArgv(__FILE__, 'pmssHomeOwnerScanMain');
