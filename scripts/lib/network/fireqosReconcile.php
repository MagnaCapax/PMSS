<?php
/** Hourly FireQOS drift observation, network rebuild and verification. @license GPL-3.0-only */

/** Rebuild both UID marks and classes only when installed caps differ from the desired state. */
function networkFireqosReconcile(array $networkConfig, array $users): void
{
    if (pmssCommandPath('fireqos') === '') return;
    $desired = array_map(static function (array $user): ?int { return $user['cap']; }, networkFireqosUserCaps($networkConfig, $users));
    $fireqosPath = pmssResolvePathFromEnv('PMSS_FIREQOS_CONFIG_PATH', '/etc/seedbox/config/fireqos.conf');
    // The pre-apply and post-apply observations must decode unknown state identically.
    $readCaps = static function () use ($fireqosPath): ?array {
        $contents = @file_get_contents($fireqosPath);
        // Only acquired text can certify applied caps; malformed reads remain unknown.
        return is_string($contents) ? networkFireqosRenderedUserCaps($contents) : null;
    };
    $rendered = $readCaps();
    if (!networkFireqosNeedsApply($desired, $rendered)) return;
    echo pmssLogFormatTimestampedLine('FireQOS drift: '.networkFireqosCapChanges($desired, $rendered));
    $output = [];
    $rc = 1;
    exec('timeout --kill-after=30 300 /scripts/util/setupNetwork.php >> /var/log/pmss/setupNetwork.log 2>&1', $output, $rc);
    echo pmssLogFormatTimestampedLine("setupNetwork exit {$rc}");
    echo pmssLogFormatTimestampedLine(networkFireqosNeedsApply($desired, $readCaps()) ? 'verify mismatch' : 'verify ok');
}
