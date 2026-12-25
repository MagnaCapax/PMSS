<?php
/** Shared bounded lighttpd watchdog config refresh. @license GPL-3.0-only */
require_once __DIR__.'/../user/watchdogTimeout.php';

/**
 * Preserve the generator argv, timeout/backoff scope and complete result for each caller.
 * $keepIdentical asks the generator not to republish an identical ~/.lighttpd.conf (ADR 0407).
 */
function pmssLighttpdWatchdogConfigRefresh(string $username, bool $strict = false, bool $keepIdentical = false): array
{
    $flags = array_merge($strict ? ['--strict'] : [], $keepIdentical ? ['--keep-identical'] : []);
    return pmssUserWatchdogCommandRun(pmssBuildCommand('/scripts/util/userConfigLighttpd.php', array_merge($flags, [$username])), 60, $username, 'lighttpd');
}
