<?php
/**
 * iptables rule helpers for PMSS network setup.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/rules.php';
require_once __DIR__.'/restoreRules.php';
require_once __DIR__.'/monitoring.php';

/** Append a best-effort iptables log entry without surfacing logging failures. */
function networkIptablesLog(string $level, string $message): void
{
    @file_put_contents('/var/log/pmss/iptables.log', pmssLogFormatTimestampedLine("{$level} {$message}", 'c', ' '), FILE_APPEND);
}

function networkRunIptables(string $rule): void
{
    // Remember corrupt bytes before trim() can erase them at either edge.
    $hasNulByte = strpos($rule, "\0") !== false;
    $rule = trim($rule);
    if ($hasNulByte || !networkIptablesCommandSafe($rule)) {
        networkIptablesLog('ERROR', "rejected unsafe iptables rule: {$rule}");
        return;
    }

    $cmd = '/sbin/iptables '.$rule;
    echo "Executing: {$cmd}\n";
    exec($cmd, $out, $ret);
    if ($ret !== 0) {
        networkIptablesLog('ERROR', $cmd);
    }
}

function networkApplyIptablesAtomically(array $filterCommands, array $natCommands): bool
{
    return networkIptablesRuleSetsApply(['filter' => $filterCommands, 'nat' => $natCommands]);
}

/**
 * Replace the filter OUTPUT chain with the monitoring rules in one commit.
 *
 * The in-transaction flush also resets the per-UID counters trafficLog bills
 * from (iptables-nft 1.8.7 on Debian 11 ignores -Z). --noflush keeps INPUT,
 * FORWARD and the other tables as they are.
 */
function networkReplaceOutputRulesAtomically(array $commands): bool
{
    return networkIptablesRuleSetsApply(['filter' => $commands], true);
}

function networkApplyIptablesFallback(array $filterCommands, array $natCommands, array $replacements): void
{
    $renderedSets = networkIptablesRenderCommandSets($filterCommands, $natCommands, $replacements);
    if ($renderedSets === null) {
        return;
    }

    foreach (['-F INPUT', '-F FORWARD', '-F OUTPUT', '-t nat -F POSTROUTING'] as $flushCommand) {
        networkRunIptables($flushCommand);
    }

    // The shared pair preserves filter-before-NAT order and explicit NAT prefixes.
    foreach ($renderedSets as $table => $commands) {
        foreach ($commands as $cmd) {
            networkRunIptables($table === 'nat' && strpos($cmd, '-t nat') !== 0 ? '-t nat '.$cmd : $cmd);
        }
    }
    // The atomic restore declares FORWARD DROP; flushing alone would keep the old policy.
    if ($renderedSets['filter'] !== []) {
        networkRunIptables('-P FORWARD DROP');
    }
}
