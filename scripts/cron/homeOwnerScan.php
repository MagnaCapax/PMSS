#!/usr/bin/env php
<?php
/**
 * Cron entrypoint for the account-home ownership scan (ADR 0359).
 *
 * Waits a per-host offset (so guests on one hypervisor do not walk together), then walks owner, mode
 * and type metadata of every account home at the lowest I/O and CPU class and publishes a root-only
 * summary the nightly account-integrity read collects. It repairs nothing and reads no file contents.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/runtime.php';

pmssPrepareCliEntrypoint(true, ['--quiet']);

require_once __DIR__.'/../util/homeOwnerScan.php';

/** Sleep the host's offset, then run the scan. */
function pmssHomeOwnerScanCronMain(array $argv): int
{
    $offset = pmssHomeOwnerScanOffsetSeconds((string) gethostname());
    if ($offset > 0 && getenv('PMSS_TEST_MODE') !== '1') {
        sleep($offset);
    }
    return pmssHomeOwnerScanMain($argv);
}

pmssRunCliEntrypointWithArgv(__FILE__, 'pmssHomeOwnerScanCronMain');
