<?php
/**
 * Shared sysfs walk from a block device to the disks carrying its I/O.
 *
 * A failed branch leaves a partial set for callers that can use it.
 * @license GPL-3.0-only
 */

/** @return array{leaves:array<int, string>,complete:bool} */
function pmssBlockDeviceLeaves(string $device, string $root, ?callable $globber = null, ?callable $visit = null): array
{
    // A missing root must not become /<device>; malformed paths are unknown topology.
    if ($root === '' || strpos($root, "\0") !== false) return ['leaves' => [], 'complete' => false];
    $leaves = []; $complete = true;
    $globber = $globber ?: 'glob';
    $walk = static function (string $name, int $depth) use (&$walk, &$leaves, &$complete, $root, $globber, $visit): void {
        // Bound cycles and reject names before constructing a sysfs path.
        if ($depth > 8 || $name === '.' || $name === '..'
            || preg_match('/\A[A-Za-z0-9._+-]+\z/', $name) !== 1) { $complete = false; return; }
        if ($visit !== null) $visit($name);
        $path = $root.'/'.$name;
        $directory = is_dir($path);
        // Unknown type evidence proves neither a node nor a missing-node partition lookup.
        if (!is_bool($directory)) { $complete = false; return; }
        if (!$directory) {
            $partitions = $globber($root.'/*/'.$name.'/partition');
            if (!is_array($partitions) || count($partitions) !== 1) { $complete = false; return; }
            $partition = $partitions[0] ?? null;
            // Validate discovered bytes before dirname can hide corruption or coerce a value.
            if (!is_string($partition) || $partition === '' || strpos($partition, "\0") !== false) { $complete = false; return; }
            $parent = basename(dirname(dirname($partition)));
            // A plausible basename cannot establish that discovery matched this lookup.
            if ($partition !== $root.'/'.$parent.'/'.$name.'/partition') { $complete = false; return; }
            $walk($parent, $depth + 1);
            return;
        }
        $slaves = $globber($path.'/slaves/*');
        if (!is_array($slaves)) { $complete = false; return; }
        if ($slaves !== []) {
            foreach ($slaves as $slave) {
                // A failed branch must not erase valid siblings or authorize a fabricated leaf.
                if (!is_string($slave) || $slave === '' || strpos($slave, "\0") !== false) { $complete = false; continue; }
                $child = basename($slave);
                // Require a direct entry in this node's slave scan before visiting it.
                if ($slave !== $path.'/slaves/'.$child) { $complete = false; continue; }
                $walk($child, $depth + 1);
            }
            return;
        }
        // Class/block partitions are symlinks; sys/block fixtures may be paths.
        $partition = is_file($path.'/partition');
        // Only a native non-partition result may certify this node as a leaf.
        if (!is_bool($partition)) { $complete = false; return; }
        if ($partition) {
            $real = realpath($path);
            if (!is_string($real) || $real === '' || strpos($real, "\0") !== false) { $complete = false; return; }
            $name = basename(dirname($real));
            if ($name === '.' || $name === '..' || preg_match('/\A[A-Za-z0-9._+-]+\z/', $name) !== 1
                || is_dir($root.'/'.$name) !== true) { $complete = false; return; }
        }
        $leaves[$name] = true;
    };
    $walk($device, 0);
    return ['leaves' => array_keys($leaves), 'complete' => $complete];
}
