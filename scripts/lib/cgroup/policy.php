<?php
/** Stable cgroup policy include and shipped-policy loading. @license GPL-3.0-only */

require_once __DIR__.'/bfqPolicy.php';
require_once __DIR__.'/ioPolicy.php';
require_once __DIR__.'/readIopsPolicy.php';

/** Load the shipped cgroup policy; hosts carry no local overrides (ADR 0233). */
function pmssCgroupPolicyLoad(?string $configDir = null): array
{
    $cfgDir = rtrim($configDir ?? pmssResolvePathFromEnv('PMSS_CONFIG_DIR', '/etc/seedbox/config'), '/');
    $policyFile = ($cfgDir !== '' ? $cfgDir : '/etc/seedbox/config').'/cgroup.policy.php';
    $loaded = file_exists($policyFile) ? @include $policyFile : null;
    return is_array($loaded) ? $loaded : [];
}
