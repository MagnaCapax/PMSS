#!/usr/bin/env php
<?php
/** Two account file-watch passes per invocation; no cron line starts it (ADR 0422). @license GPL-3.0-only */

require_once __DIR__.'/../lib/user/accountFileWatch.php';

/** Take the shared state lock, collect twice, or stop under the same lock. */
function pmssAccountFileWatchMain(array $argv): int
{
    pmssPrepareCliEntrypoint(true);
    $args = array_slice($argv, 1);
    if ($args === ['--help']) {
        echo "Usage: accountFileWatch.php [--stop|--help]\n";
        return 0;
    }
    if ($args !== [] && $args !== ['--stop']) return pmssCliReturnWithStderr("Usage: accountFileWatch.php [--stop|--help]\n");
    $stop = $args === ['--stop'];
    $dir = pmssAccountFileWatchDir();
    if (!pmssEnsureSafeDir($dir, 0700)) return 1;
    if (($lock = pmssHomeOwnerScanLock($dir, $stop ? 60 : 0)) === false) return $stop ? 1 : 0;
    try {
        if ($stop) return pmssAccountFileWatchStop() ? 0 : 1;
        pmssAccountFileWatchPass();
        if (getenv('PMSS_TEST_MODE') !== '1') sleep(30);
        return pmssAccountFileWatchPass() ? 0 : 1;
    } finally {
        fclose($lock);
    }
}

pmssRunCliEntrypointWithArgv(__FILE__, 'pmssAccountFileWatchMain');
