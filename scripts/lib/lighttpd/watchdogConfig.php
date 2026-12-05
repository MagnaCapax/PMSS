<?php
/** Shared bounded lighttpd watchdog config refresh. @license GPL-3.0-only */
require_once __DIR__.'/../user/watchdogTimeout.php';

/** Preserve the generator argv, timeout/backoff scope and complete result for each caller. */
function pmssLighttpdWatchdogConfigRefresh(string $username, bool $strict = false): array
{
    return pmssUserWatchdogCommandRun(pmssBuildCommand('/scripts/util/userConfigLighttpd.php', $strict ? ['--strict', $username] : [$username]), 60, $username, 'lighttpd');
}
