#!/usr/bin/env php
<?php
/**
 * CLI entrypoint for direct per-account cgroup-v1 IOPS and opt-in bandwidth caps.
 *
 * The cycle owns allocation, monthly budget holds, census and idempotent writes.
 * Direct writes bypass systemd's ineffective v1 throttle properties (ADR 0249);
 * bandwidth remains opt-in and empty values never clear it (ADR 0345).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
declare(strict_types=1);

require_once __DIR__.'/../lib/cgroup/directIopsCycle.php';

$dryRun = in_array('--dry-run', $argv ?? [], true) || pmssEnvFlagEnabled('PMSS_DRY_RUN');
exit(pmssCgroupIopsCycle($dryRun, in_array('--census', $argv ?? [], true), in_array('--demand', $argv ?? [], true)));
