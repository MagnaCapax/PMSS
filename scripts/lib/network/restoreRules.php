<?php
/** Validate, serialize and publish iptables rule sets through one atomic application path. @license GPL-3.0-only */

/**
 * Internal filter/NAT transaction shared by the stable application facades.
 * OUTPUT-only mode flushes that chain even for an empty list; full mode skips empty tables.
 * Validation completes before allocation, writing or command execution in networkIptablesRestore().
 */
function networkIptablesRuleSetsApply(array $tables, bool $outputOnly = false): bool
{
    foreach (array_merge(...array_values($tables)) as $command) {
        if (!is_string($command) || ($outputOnly && strpos($command, '-A OUTPUT ') !== 0)
            || !networkIptablesCommandSafe($command)) {
            $summary = is_scalar($command) ? str_replace("\0", '<NUL>', (string) $command) : gettype($command);
            networkIptablesLog('ERROR', "rejected unsafe iptables-restore rule: {$summary}");
            return false;
        }
    }

    $data = '';
    foreach ($tables as $table => $commands) {
        if (!$commands && !$outputOnly) continue;
        // Full transactions declare policies; --noflush transactions must leave other chains alone.
        // FORWARD defaults to DROP: only the explicit accepts of the setup rule list forward (ADR 0370).
        $chains = $outputOnly ? ['-F OUTPUT'] : ($table === 'filter'
            ? [':INPUT ACCEPT [0:0]', ':FORWARD DROP [0:0]', ':OUTPUT ACCEPT [0:0]']
            : [':PREROUTING ACCEPT [0:0]', ':INPUT ACCEPT [0:0]', ':OUTPUT ACCEPT [0:0]', ':POSTROUTING ACCEPT [0:0]']);
        $data .= implode("\n", array_merge(['*'.$table], $chains, array_values($commands), ['COMMIT']))."\n";
    }

    return $data === '' || networkIptablesRestore($data, $outputOnly);
}

/**
 * Feed a ruleset to iptables-restore through a private temp file. With $noflush
 * only the chains named in $data change. -w 30 waits at most 30 seconds for the
 * xtables lock (ADR 0035), so a held lock fails over to the caller's fallback.
 */
function networkIptablesRestore(string $data, bool $noflush = false): bool
{
    $tmp = pmssCreatePrivateTempFile('pmss-iptables-');
    if ($tmp === null) {
        networkIptablesLog('ERROR', 'unable to allocate iptables-restore temp file');
        return false;
    }
    try {
        // Never restore an incomplete ruleset, even when the write made progress.
        if (!pmssFileWriteComplete($tmp, $data)) {
            networkIptablesLog('ERROR', 'unable to write iptables-restore temp file');
            return false;
        }
        $command = sprintf('sh -c %s', escapeshellarg('iptables-restore'.($noflush ? ' -w 30 --noflush' : '').' < '.escapeshellarg($tmp)));
        return runCommand($command, false, 'logMessage') === 0;
    } finally {
        // Command execution or logging may throw; the private file is still ours.
        @unlink($tmp);
    }
}
