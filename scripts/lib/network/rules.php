<?php
/** iptables command parsing and substitution; application stays in iptables.php. @license GPL-3.0-only */

require_once __DIR__.'/monitoringRules.php';

/**
 * Keep shell-executed iptables arguments to a single argv-like rule.
 */
function networkIptablesCommandSafe(string $rule): bool
{
    return $rule !== ''
        && $rule[0] === '-'
        && strpos($rule, "\0") === false
        && preg_match('/[;&|`$<>\\\\\r\n]/', $rule) !== 1;
}

function networkParseMonitoringCommands(string $raw): array
{
    $commands = [];
    foreach (pmssTextLines($raw) as $line) {
        // Inspect raw lines before the shared comment/whitespace normalization.
        if (strpos($line, "\0") !== false) continue;
        $line = pmssConfigLineTrimmed($line);
        $line = trim(preg_replace('/^(\/sbin\/iptables|sbin\/iptables|iptables)\s+/', '', $line));
        if ($line === '' || strncmp($line, '-F', 2) === 0 || !networkIptablesCommandSafe($line)) {
            continue;
        }
        $commands[] = $line;
    }
    return $commands;
}

/**
 * Render and validate iptables rules before any apply path sees them.
 *
 * @param array<int, mixed> $filterCommands
 * @param array<int, mixed> $natCommands
 * @param array<string, mixed> $replacements
 * @return ?array{filter:array<int,string>,nat:array<int,string>}
 */
function networkIptablesRenderCommandSets(array $filterCommands, array $natCommands, array $replacements): ?array
{
    foreach ($replacements as $search => $replace) {
        if (!is_string($search) || !is_string($replace)) {
            networkIptablesLog('ERROR', 'rejected non-string iptables replacement');
            return null;
        }
    }

    $renderedSets = ['filter' => [], 'nat' => []];
    $search = array_keys($replacements);
    $replace = array_values($replacements);
    foreach (['filter' => $filterCommands, 'nat' => $natCommands] as $section => $commands) {
        foreach ($commands as $cmd) {
            if (!is_string($cmd)) {
                networkIptablesLog('ERROR', 'rejected non-string iptables rule: '.gettype($cmd));
                return null;
            }
            $rendered = str_replace($search, $replace, $cmd);
            if (!networkIptablesCommandSafe($rendered)) {
                networkIptablesLog('ERROR', "rejected unsafe rendered iptables rule: {$rendered}");
                return null;
            }
            $renderedSets[$section][] = $rendered;
        }
    }

    return $renderedSets;
}
