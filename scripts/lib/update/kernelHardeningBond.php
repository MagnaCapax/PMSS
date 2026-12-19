<?php
/** Detect host bond use before applying kernel autoload hardening. @license GPL-3.0-only */

/** Read an optional surface; an existing unreadable surface cannot certify safety. */
function pmssKernelBondRead(string $path, ?string &$reason): ?string
{
    if (!file_exists($path) && !is_link($path)) return null;
    // Permission bits also catch unreadable configuration when the updater runs as root.
    $mode = @fileperms($path);
    $text = $mode !== false && ($mode & 0444) && is_file($path) ? @file_get_contents($path) : false;
    if (!is_string($text)) { $reason = 'unreadable bond surface '.$path; return null; }
    return $text;
}

/** Expand a directory without treating an unreadable directory as an empty one. */
function pmssKernelBondFiles(string $path, string $pattern, ?string &$reason): array
{
    if (!file_exists($path) && !is_link($path)) return [];
    $mode = @fileperms($path);
    $names = $mode !== false && ($mode & 0444) && ($mode & 0111) ? @scandir($path) : false;
    if (!is_array($names)) { $reason = 'unreadable bond surface '.$path; return []; }
    $files = [];
    foreach ($names as $name) {
        if ($name !== '.' && $name !== '..' && fnmatch($pattern, $name)) $files[] = $path.'/'.$name;
    }
    return $files;
}

/** Inspect ifupdown declarations and recursively follow its source directives, without shelling. */
function pmssKernelBondInterfaces(string $root): ?string
{
    $pending = [$root.'/etc/network/interfaces'];
    $seen = [];
    $reason = null;
    pmssKernelBondFiles($root.'/etc/network', 'interfaces', $reason);
    if ($reason !== null) return $reason;
    while ($pending !== []) {
        $path = array_pop($pending);
        // Source includes can be cyclic or reference the same file through a symlink.
        $identity = realpath($path) ?: $path;
        if (isset($seen[$identity])) continue;
        $seen[$identity] = true;
        $text = pmssKernelBondRead($path, $reason);
        if ($reason !== null) return $reason;
        foreach (explode("\n", (string) $text) as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if (preg_match('/^(bond-[\w-]+\b|type\s+bond\b)/i', $line)) return 'bond declared in '.$path;
            if (!preg_match('/^(source|source-directory)\s+(.+)$/', $line, $match)) continue;
            foreach (preg_split('/\s+/', $match[2]) as $source) {
                $source = trim($source, "\"'");
                if ($source === '') return 'unreadable bond source in '.$path;
                $source = $source[0] === '/' ? $root.$source : dirname($path).'/'.$source;
                // Check the literal parent even when the glob has no readable matches.
                $prefix = preg_split('/[?*\[]/', $source, 2)[0];
                $parent = dirname($prefix.'x');
                pmssKernelBondFiles($parent, '*', $reason);
                $matches = glob($source);
                if ($matches === false) $reason = 'unreadable bond source '.$source;
                foreach ($matches ?: [] as $included) {
                    if ($match[1] === 'source') $pending[] = $included;
                    else foreach (pmssKernelBondFiles($included, '*', $reason) as $file) {
                        // ifupdown source-directory ignores names outside this alphabet.
                        if (preg_match('/^[a-zA-Z0-9_-]+$/', basename($file))) $pending[] = $file;
                    }
                }
                if ($reason !== null) return $reason;
            }
        }
    }
    return null;
}

/** Skip only host bond members/declarations, never a merely loaded bonding module or empty device. */
function pmssKernelBondSkip(): ?string
{
    $root = pmssResolvePathFromEnv('PMSS_KERNEL_HARDENING_ROOT', '');
    $reason = null;
    foreach (pmssKernelBondFiles($root.'/sys/class/net', '*', $reason) as $device) {
        $members = pmssKernelBondRead($device.'/bonding/slaves', $reason);
        if ($members !== null && trim($members) !== '') return 'bond has members at '.$device;
    }
    if ($reason !== null) return $reason;
    $reason = pmssKernelBondInterfaces($root);
    if ($reason !== null) return $reason;
    $surfaces = [
        ['/etc/systemd/network', '*.netdev', '/^\s*Kind\s*=\s*bond\s*$/mi'],
        ['/run/systemd/network', '*.netdev', '/^\s*Kind\s*=\s*bond\s*$/mi'],
        ['/etc/netplan', '*.yaml', '/^\s*bonds\s*:/mi'],
        ['/etc/NetworkManager/system-connections', '*', '/^\s*type\s*=\s*bond\s*$/mi'],
    ];
    foreach ($surfaces as list($directory, $pattern, $declaration)) {
        foreach (pmssKernelBondFiles($root.$directory, $pattern, $reason) as $file) {
            $text = pmssKernelBondRead($file, $reason);
            if ($text !== null && preg_match($declaration, $text)) return 'bond declared in '.$file;
        }
        if ($reason !== null) return $reason;
    }
    return null;
}
