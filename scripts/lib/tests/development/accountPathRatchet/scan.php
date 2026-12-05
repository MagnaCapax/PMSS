<?php
namespace PMSS\Tests\AccountPathRatchet;

require_once __DIR__.'/tokens.php';
require_once __DIR__.'/flow.php';

/** Operator entrypoints plus libraries; customer trees and inert fixtures are outside root authority. */
function inScope(string $path): bool
{
    return strpos($path, 'scripts/') === 0 && substr($path, -4) === '.php'
        && !preg_match('~/(?:tests|testing|devristo|vendor)/~', $path);
}

/**
 * Find direct mutations of account-derived paths without executing source.
 *
 * Safe APIs are pmssAccountPathRun(), pmssBuildUserShellCommand(), pmssBuildUserServiceShellCommand(),
 * pmssReplaceAccountFile(), pmssAppendAccountFile(), pmssWriteUserFile(), pmssWriteManagedFile(),
 * pmssRootStageFileWrite() and pmssInodeSafeRewriteRegularFile(). They are not raw sinks.
 * The last uses lstat/fstat dev+ino identity; immutableClear.pl uses O_NOFOLLOW + an inode-bound ioctl.
 * A path predicate, runStep(), escaping, or a nearby safe call does NOT authorize a raw mutation.
 */
function scan(string $source, string $path): array
{
    $tokens = tokens($source);
    $calls = calls($tokens);
    [$variables, $definitions] = flow($tokens, $calls);
    $scopes = scopes($tokens);
    $findings = $occurrences = [];
    $pathArgs = ['chown' => [0], 'chgrp' => [0], 'chmod' => [0], 'rename' => [0, 1], 'copy' => [0, 1],
        'unlink' => [0], 'rmdir' => [0], 'mkdir' => [0], 'file_put_contents' => [0], 'symlink' => [0, 1],
        'touch' => [0], 'fopen' => [0], 'extractto' => [0]];
    $shellArgs = ['exec' => 0, 'shell_exec' => 0, 'system' => 0, 'passthru' => 0, 'popen' => 0,
        'proc_open' => 0, 'pmssrun' => 0, 'runstep' => 1, 'runprovisionstep' => 1, 'runuserstep' => 1];
    foreach ($calls as $call) {
        $name = $call['name'];
        $mutation = false;
        if (isset($pathArgs[$name]) && (!$call['method'] || $name === 'extractto')) {
            foreach ($pathArgs[$name] as $argument) {
                if (facts($call['args'][$argument] ?? [], $variables)['path']) $mutation = true;
            }
            // Read-only opens retain the older guard's coverage but do not add new ratchet debt.
            if ($name === 'fopen' && !preg_match('/[waxc+]/', implode('', array_column($call['args'][1] ?? [], 'text')))) $mutation = false;
        } elseif (isset($shellArgs[$name]) && !$call['method']) {
            $command = $call['args'][$shellArgs[$name]] ?? [];
            $fact = facts($command, $variables);
            $mutation = $fact['path'] && $fact['shell'] && !accountCommand($command, $definitions);
        }
        if (!$mutation) continue;
        $slice = array_slice($tokens, $call['start'], $call['end'] - $call['start'] + 1);
        $function = $scopes[$call['start']];
        $hash = hash('sha256', implode("\x1f", array_column($slice, 'text')));
        $key = $path."\t".$function."\t".$name."\t".$hash;
        $ordinal = $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
        $findings[] = ['file' => $path, 'function' => $function, 'operation' => $name,
            'hash' => $hash, 'ordinal' => $ordinal, 'key' => $key."\t".$ordinal,
            'line' => $tokens[$call['start']]['line'], 'endLine' => $tokens[$call['end']]['line'],
            'source' => implode('', array_column($slice, 'text'))];
    }
    return $findings;
}

/** Parse explicit per-occurrence review debt; a missing reason or duplicate fails closed. */
function baseline(string $source): array
{
    $baseline = [];
    foreach (explode("\n", $source) as $line) {
        if ($line === '' || $line[0] === '#') continue;
        $fields = explode("\t", $line);
        if (count($fields) !== 6 || trim($fields[5]) === '' || !ctype_digit($fields[4])
            || (int) $fields[4] < 1 || !preg_match($fields[2] === 'legacy' ? '/^[a-f0-9]{40}$/D' : '/^[a-f0-9]{64}$/D', $fields[3])) {
            throw new \RuntimeException('Malformed account-path baseline row');
        }
        $key = implode("\t", array_slice($fields, 0, 5));
        if (isset($baseline[$key])) throw new \RuntimeException('Duplicate account-path baseline row');
        $baseline[$key] = $fields[5];
    }
    return $baseline;
}

/** Preserve every existing line+SHA1 check while moving its reviewed reasons out of the test code. */
function legacyBaseline(string $source): array
{
    $result = [];
    foreach (baseline($source) as $key => $reason) {
        [$path, $function, $operation, $hash, $line] = explode("\t", $key);
        if ($operation === 'legacy') $result[$path.':'.$line] = [$hash, $reason];
    }
    return $result;
}

/** Removing operations or baseline rows is allowed; modified and extra identical calls are new debt. */
function unreviewed(array $findings, array $baseline): array
{
    return array_values(array_filter($findings, static function (array $finding) use ($baseline): bool {
        return !isset($baseline[$finding['key']]);
    }));
}
