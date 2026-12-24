<?php
/** Load-command values are a second language, not opaque XML-RPC strings. @license GPL-3.0-only */

/** Require an absolute home path, including the resolution of existing symlink ancestors. */
function pmssRutorrentRpcDirectory(string $path, string $home): bool
{
    $home = realpath($home);
    if ($home === false || $home === '/' || $path === '' || $path[0] !== '/'
        || preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f\x7f]~', $path) !== 0
        || ($path !== $home && strpos($path, $home.'/') !== 0)) return false;
    // The account's own dot-directories (.ssh, .config) are never a download target.
    if ($path !== $home && substr($path, strlen($home) + 1, 1) === '.') return false;
    $ancestor = rtrim($path, '/');
    while (!file_exists($ancestor)) {
        if (is_link($ancestor)) return false;
        $ancestor = dirname($ancestor);
    }
    $resolved = realpath($ancestor);
    return is_string($resolved) && is_dir($resolved)
        && ($resolved === $home || strpos($resolved, $home.'/') === 0);
}

/** Parse comma-separated literal values, accepting spaces while rejecting ambiguous quoting. */
function pmssRutorrentRpcLoadValues(string $input): ?array
{
    $values = [];
    $length = strlen($input);
    $offset = 0;
    do {
        // rTorrent skips spaces before each object and after a quoted one.
        while ($offset < $length && $input[$offset] === ' ') ++$offset;
        $value = '';
        $quoted = isset($input[$offset]) && $input[$offset] === '"';
        if ($quoted) ++$offset;
        $closed = !$quoted;
        while ($offset < $length) {
            $char = $input[$offset++];
            if ($char === '\\') {
                if ($offset === $length) return null;
                $value .= $input[$offset++];
            } elseif ($quoted && $char === '"') {
                $closed = true;
                break;
            } elseif (!$quoted && $char === ',') {
                --$offset;
                break;
            } elseif (!$quoted && $char === ';') {
                return null;
            } else {
                $value .= $char;
            }
        }
        while ($quoted && $offset < $length && $input[$offset] === ' ') ++$offset;
        if (!$closed || ($offset < $length && $input[$offset] !== ',')) return null;
        $values[] = $value;
    } while ($offset++ < $length);
    return $values;
}

/** Rebuild a fixed setter with escaped literal arguments, never client-supplied command syntax. */
function pmssRutorrentRpcLoadCommand(string $command, string $home): ?string
{
    if (strpos($command, '$') !== false || preg_match('/[\x00-\x1f\x7f]/', $command)
        || !preg_match('/^([a-z0-9_.]+)=(.*)$/D', $command, $match)) return null;
    $name = $match[1];
    $count = $name === 'd.custom.set' ? 2 : 1;
    if (!in_array($name, ['d.directory.set', 'd.custom.set', 'd.custom1.set', 'd.custom2.set',
        'd.custom3.set', 'd.custom4.set', 'd.custom5.set', 'd.priority.set'], true)) return null;
    $values = pmssRutorrentRpcLoadValues($match[2]);
    if ($values === null || count($values) !== $count
        || ($name === 'd.directory.set' && !pmssRutorrentRpcDirectory($values[0], $home))) return null;
    // rTorrent escapes double quotes and backslashes; backticks have no shell meaning here.
    return $name.'='.implode(',', array_map(static function ($value) {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }, $values));
}
