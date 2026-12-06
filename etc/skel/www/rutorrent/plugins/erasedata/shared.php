<?php
/** Account-local erasedata matching; callers load php/xmlrpc.php first. @license GPL-3.0-only */

// Suppress RPC fault dumps: the worker writes one outcome per list instead.
function erasedataAnswer($request)
{
    $request->important = false;
    return $request->success() ? $request->val : null;
}

// This bundled decoder escapes only backslashes and double quotes, not apostrophes.
function erasedataUnescape($value)
{
    return strtr($value, array('\\\\' => '\\', '\\"' => '"'));
}

function erasedataLoadedDownloads()
{
    $values = erasedataAnswer(new rXMLRPCRequest(new rXMLRPCCommand('d.multicall', array(
        'default', getCmd('d.get_hash='), getCmd('d.get_directory='),
        getCmd('d.get_size_files='), getCmd('d.get_size_bytes=')
    ))));
    if ($values === null || count($values) % 4) {
        return null;
    }
    $downloads = array();
    foreach (array_chunk($values, 4) as $row) {
        if (!preg_match('/\A[0-9a-fA-F]{40}\z/', $row[0]) ||
            !ctype_digit($row[2]) || !ctype_digit($row[3]) || strpos($row[1], "\0") !== false) {
            return null;
        }
        $downloads[strtoupper($row[0])] = array(erasedataUnescape($row[1]), $row[2], $row[3]);
    }
    return $downloads;
}

// One compact size string per download; never collect all loaded file paths.
function erasedataFileSizes()
{
    $values = erasedataAnswer(new rXMLRPCRequest(new rXMLRPCCommand('d.multicall', array(
        'default', getCmd('d.get_hash='),
        getCmd('cat').'="$'.getCmd('f.multicall=').','.getCmd('f.get_size_bytes=').','.getCmd('cat=/').'"'
    ))));
    if ($values === null || count($values) % 2) {
        return null;
    }
    $sizes = array();
    foreach (array_chunk($values, 2) as $row) {
        if (!preg_match('/\A[0-9a-fA-F]{40}\z/', $row[0]) ||
            strspn($row[1], '0123456789/') !== strlen($row[1]) ||
            ($row[1] !== '' && ($row[1][0] === '/' || substr($row[1], -1) !== '/' ||
                strpos($row[1], '//') !== false))) {
            return null;
        }
        $sizes[strtoupper($row[0])] = $row[1];
    }
    return $sizes;
}

// On 32-bit PHP stat exposes only the low signed 32 bits; collisions are safe.
function erasedataSizeKey($size)
{
    return PHP_INT_SIZE >= 8 ? ltrim((string) $size, '0') :
        sprintf('%.0f', fmod((float) $size + 4294967296.0, 4294967296.0));
}

// A different hard-link name survives unlink. Directory inodes handle bind mounts.
function erasedataSameName($path, $own)
{
    // A symlink itself can have hard links too; resolve its parent before following its target.
    $directory = @stat(dirname($path));
    $ownDirectory = @stat(dirname($own));
    if ($directory !== false && $ownDirectory !== false && basename($path) === basename($own) &&
        $directory['dev'] == $ownDirectory['dev'] && $directory['ino'] == $ownDirectory['ino']) {
        return true;
    }
    $real = realpath($path);
    if ($real === false) {
        return null;
    }
    $directory = @stat(dirname($real));
    if ($directory === false || $ownDirectory === false) {
        return null;
    }
    return basename($real) === basename($own) &&
        $directory['dev'] == $ownDirectory['dev'] && $directory['ino'] == $ownDirectory['ino'];
}

// Missing intermediate directories are harmless only when their nearest parent is searchable.
function erasedataLeadsNowhere($path)
{
    if (strlen($path) >= PHP_MAXPATHLEN - 1) {
        return false;
    }
    for ($directory = dirname($path); @stat($directory) === false; $directory = $parent) {
        $parent = dirname($directory);
        if ($parent === $directory) {
            return false;
        }
    }
    return !is_dir($directory) || is_executable($directory);
}

function erasedataClaimPaths($files, $downloads, $inodes, &$claimed)
{
    $request = new rXMLRPCRequest();
    foreach ($files as $file) {
        $request->addCommand(new rXMLRPCCommand('f.get_path', array($file[0], $file[1])));
    }
    $values = erasedataAnswer($request);
    if ($values === null || count($values) != count($files)) {
        return false;
    }
    foreach ($files as $index => $file) {
        $directory = $downloads[$file[0]][0];
        // Only rTorrent knows where a relative directory starts. Never guess a cwd.
        if ($directory === '' || $directory[0] !== '/') {
            return false;
        }
        $path = $directory.'/'.erasedataUnescape($values[$index]);
        if (strpos($path, "\0") !== false) {
            return false;
        }
        clearstatcache(true, $path);
        $seen = @stat($path);
        $entry = @lstat($path);
        // Escaping/backend ambiguity must not turn an unreadable name into permission to delete.
        if ($seen === false && strpbrk($path, "\\\"'&<>") !== false) {
            return false;
        }
        if ($seen === false && $entry !== false) {
            return false;
        }
        if ($seen === false && $entry === false && !erasedataLeadsNowhere($path)) {
            return false;
        }
        foreach (array($seen, $entry) as $stat) {
            if ($stat === false) {
                continue;
            }
            foreach ($inodes[$stat['dev'].':'.$stat['ino']] ?? array() as $own => $links) {
                $same = $links > 1 ? erasedataSameName($path, $own) : true;
                if ($same === null) {
                    return false;
                }
                if ($same) {
                    $claimed[$own] = true;
                }
            }
        }
    }
    return true;
}

// Null means cannot tell. The caller must finish this entire scan before unlinking anything.
function erasedataClaimedFiles($paths, $downloads, &$sizes)
{
    $inodes = $bySize = array();
    foreach ($paths as $path) {
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($entry === false) {
            if (!erasedataLeadsNowhere($path)) {
                return null;
            }
            continue; // Already gone; do not invent an inode for it.
        }
        $seen = @stat($path);
        if ($seen === false) {
            return null;
        }
        $inodes[$entry['dev'].':'.$entry['ino']][$path] = $entry['nlink'];
        $bySize[erasedataSizeKey($seen['size'])] = true;
    }
    // A magnet may change between the two answers. Drop stale sizes and ask once more.
    for ($attempt = 0; ; $attempt++) {
        $stale = $sizes === null;
        foreach ($downloads as $hash => $download) {
            if (!isset($sizes[$hash]) || substr_count($sizes[$hash], '/') != $download[1] ||
                ($download[1] == 1 && $sizes[$hash] !== $download[2].'/')) {
                $stale = true;
                break;
            }
        }
        if (!$stale) {
            break;
        }
        if ($attempt >= 2) {
            return null;
        }
        $sizes = erasedataFileSizes();
        if ($sizes === null) {
            return null;
        }
    }
    $claimed = $files = array();
    foreach ($downloads as $hash => $download) {
        $list = $sizes[$hash];
        // Scan the string in place instead of expanding a potentially huge file array.
        for ($index = 0, $at = 0; ($end = strpos($list, '/', $at)) !== false; $index++, $at = $end + 1) {
            if (!isset($bySize[erasedataSizeKey(substr($list, $at, $end - $at))])) {
                continue;
            }
            $files[] = array($hash, $index);
            if (count($files) === 256) {
                if (!erasedataClaimPaths($files, $downloads, $inodes, $claimed)) {
                    return null;
                }
                $files = array();
            }
        }
    }
    if ($files && !erasedataClaimPaths($files, $downloads, $inodes, $claimed)) {
        return null;
    }
    return $claimed;
}

// Force deletion also protects torrents with disjoint sizes or no files on disk yet.
function erasedataDownloadsUnder($base, $downloads)
{
    $real = realpath($base);
    foreach ($downloads as $download) {
        $directory = $download[0];
        if ($directory === '' || $directory[0] !== '/') {
            return true;
        }
        $resolved = realpath($directory);
        foreach (array($directory, $resolved) as $path) {
            if ($path !== false && (strpos($path.'/', rtrim($base, '/').'/') === 0 ||
                ($real !== false && strpos($path.'/', $real.'/') === 0))) {
                return true;
            }
        }
    }
    return false;
}
