<?php
/** Restore untouched provisioning copies before a resume's newer-file protection. @license GPL-3.0-only */

/** Physical, same-filesystem walk; stdout is redirected by the root launcher, never captured in logs. */
function pmssUserTransferBuildRestoreScan(string $home, string $started): string
{
    pmssUserTransferValidateStarted(['userTransferStarted' => ['scan' => $started]]);
    // Writes, renames, chmod and chown advance ctime; unlike mtime, customers cannot set it back.
    return 'cd / || exit 1' . "\n" .'LC_ALL=C find -P '.escapeshellarg(rtrim($home, '/').'/')
        .' -xdev -type f ! -newerct '.escapeshellarg('@'.$started)." -printf '%P\\0' 2>/dev/null\n";
}

/** Apply main exclusions to every ancestor too: --files-from must never bypass a pruned directory. */
function pmssUserTransferRestorePathAllowed(string $path, array $main, array $final): bool
{
    $ancestor = '';
    foreach (explode('/', $path) as $component) {
        if ($component === '' || $component === '.' || $component === '..') {
            throw new RuntimeException('Invalid restore scan output; refusing transfer', 1);
        }
        $ancestor .= ($ancestor === '' ? '' : '/').$component;
        foreach ($main['excludes'] as $rule) {
            $candidate = $rule[0] === '/' ? '/'.$ancestor : $component;
            if (fnmatch($rule, $candidate, FNM_PATHNAME)) return false;
        }
        if (in_array($ancestor, $final['sources'], true)) return false;
    }
    return true;
}

/** Stream the private NUL list in constant memory, rejecting incomplete records without exposing paths. */
function pmssUserTransferFilterRestoreList(array $cfg, string $scan, string $list): bool
{
    $input = @fopen($scan, 'rb');
    $output = @fopen($list, 'ab');
    if ($input === false || $output === false) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        throw new RuntimeException('Cannot open restore list; refusing transfer', 1);
    }
    $main = pmssUserTransferRsyncPass($cfg);
    $final = pmssUserTransferRsyncPass($cfg, true);
    $nonempty = false;
    try {
        while (!feof($input)) {
            $offset = ftell($input);
            $path = stream_get_line($input, 1048576, "\0");
            if ($path === false && feof($input)) break;
            if ($path === false || ftell($input) - $offset !== strlen($path) + 1) {
                throw new RuntimeException('Incomplete restore scan output; refusing transfer', 1);
            }
            if (!pmssUserTransferRestorePathAllowed($path, $main, $final)) continue;
            if (fwrite($output, $path."\0") !== strlen($path) + 1) {
                throw new RuntimeException('Cannot write restore list; refusing transfer', 1);
            }
            $nonempty = true;
        }
        if (!fflush($output)) throw new RuntimeException('Cannot flush restore list; refusing transfer', 1);
    } finally {
        fclose($input);
        fclose($output);
    }
    return $nonempty;
}

/** Restore has the ordinary main rules, but copies its exact selected paths regardless of mtime. */
function pmssUserTransferRsyncRestorePass(array $cfg): array
{
    unset($cfg['resumeStarted']);
    $pass = pmssUserTransferRsyncPass($cfg);
    $pass['options'] = array_merge($pass['options'], ['--from0', '--files-from=-', '--ignore-missing-args']);
    return $pass;
}

/** A failed scan or restore stops before any --update pass; no resume means no I/O at all. */
function pmssUserTransferRestoreUntouched(array $cfg, string $home, array $paths, ?callable $runner = null): void
{
    if (!isset($cfg['resumeStarted']) || !empty($cfg['dryRun'])) return;
    $runner = $runner ?? 'runStep';
    pmssUserTransferWriteFile($paths['restoreScan'], '', 0600);
    pmssUserTransferWriteFile($paths['restoreList'], '', 0600);
    $scan = pmssUserTransferBuildReceiver($cfg,
        pmssBuildCommand('bash', ['-c', pmssUserTransferBuildRestoreScan($home, $cfg['resumeStarted'])]));
    // Open outside the receiver: its private mount view makes root's scratch directory read-only.
    $command = rtrim($scan).' > '.escapeshellarg($paths['restoreScan']).' 2>/dev/null';
    if ($runner('Scanning untouched target files', $command) !== 0) {
        throw new RuntimeException('Cannot scan untouched target files; refusing transfer', 1);
    }
    if (!pmssUserTransferFilterRestoreList($cfg, $paths['restoreScan'], $paths['restoreList'])) return;
    $pass = pmssUserTransferRsyncRestorePass($cfg);
    pmssUserTransferWriteFile($paths['restoreScript'], pmssUserTransferBuildRsyncCommand($cfg,
        ['/home/'.$cfg['remoteUser'].'/'], $pass['excludes'], $pass['options'], $paths['restoreList']), 0700);
    // Rsync errors can name files; expose only the status, including when expect propagates failure.
    $rc = $runner('Restoring untouched target files',
        pmssBuildCommand($paths['expect'], [$paths['restoreScript']]).' >/dev/null 2>&1');
    if (!pmssUserTransferRsyncRcTransferred($rc)) {
        throw new RuntimeException('Cannot restore untouched target files; refusing transfer', 1);
    }
}
