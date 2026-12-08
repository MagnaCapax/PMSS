<?php
/** Read-only process UID and listening-socket acquisition. @license GPL-3.0-only */

/** Real uid of a /proc entry, or null when it cannot be read. */
function pmssRootGuardProcessUid(string $procDir): ?int
{
    $status = @file_get_contents($procDir.'/status');
    if (!is_string($status) || preg_match('/^Uid:\s+(\d+)/m', $status, $match) !== 1) {
        return null;
    }

    return (int) $match[1];
}

/** Map listening TCP ports to their kernel socket inodes. */
function pmssRootGuardListeningSocketInodes(string $procNetRoot): array
{
    $inodes = array();
    foreach (array('tcp', 'tcp6') as $table) {
        $lines = @file($procNetRoot.'/'.$table, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach (pmssConfigRows((array) $lines, 10, []) as $fields) {
            if (($fields[3] ?? '') !== '0A') {
                continue;
            }

            $local = explode(':', (string) ($fields[1] ?? ''));
            if (count($local) !== 2 || !ctype_xdigit($local[1]) || !ctype_digit((string) $fields[9])) {
                continue;
            }

            $inodes[hexdec($local[1])][] = (string) $fields[9];
        }
    }

    return $inodes;
}

/** Return true when a process owns a listening socket on the selected port. */
function pmssRootGuardProcessHasListeningPort(string $procDir, int $port, array $socketInodes): bool
{
    $wanted = array_fill_keys($socketInodes[$port] ?? array(), true);
    if ($wanted === array()) {
        return false;
    }

    foreach ((array) glob($procDir.'/fd/*') as $fd) {
        $target = @readlink($fd);
        if (is_string($target) && preg_match('/^socket:\[(\d+)\]$/', $target, $match) === 1
            && isset($wanted[$match[1]])) {
            return true;
        }
    }

    return false;
}
