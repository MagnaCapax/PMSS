#!/usr/bin/env php
<?php
/**
 * Real-kernel acceptance of the kernel module allowlist (ADR 0391). Run as root on a TESTING machine only:
 * it unloads and loads modules, creates a link and a throwaway md array, and writes the per-server list.
 *
 * Usage: php scripts/dev/kernelModuleAllowlistVm.php [--stock[=<modprobe path>]]
 * --stock points kernel.modprobe at /sbin/modprobe (or the given path) first and back at the helper at the end: the
 * negative control. The same checks run unchanged, so S0, A3, A4, C0 and C2 must FAIL there while the others still PASS.
 * A1 and A2 FAIL too when the given modprobe ignores the modprobe.d alias block for the two Dirty Wrap names (ADR 0384),
 * for example a wrapper that runs /sbin/modprobe -C <empty directory>.
 * Needs socat (a TCP_ULP "tls" setsockopt), ifconfig (a request by plain module name), unshare, ip, perl, setpriv and mdadm.
 * Prints one PASS or FAIL line per check, and exits 1 when any check failed.
 *
 * @license GPL-3.0-only
 */
$control = null;
foreach ($argv as $arg) {
    if ($arg === '--stock') $control = '/sbin/modprobe';
    if (strpos($arg, '--stock=') === 0) $control = substr($arg, 8);
}
$stock = $control !== null;
$helper = '/scripts/util/kernelModuleAllowlist.php';
$local = '/etc/seedbox/config/kernel-modules.allow.local';
$failed = 0;

/** Run a shell command and return its exit code, keeping its output in $out. */
function pmssKmodVmRun(string $command, ?array &$out = null): int { $out = []; exec($command.' 2>&1', $out, $rc); return $rc; }
/** Whether a module is loaded right now. */
function pmssKmodVmLoaded(string $module): bool { return (bool) preg_match('/^'.preg_quote($module, '/').' /m', (string) @file_get_contents('/proc/modules')); }
/** Print one check line and count a failure. */
function pmssKmodVmCheck(string $id, bool $ok, string $seen): void { global $failed; $failed += $ok ? 0 : 1; echo ($ok ? 'PASS ' : 'FAIL ').$id.' :: '.$seen."\n"; }
/** Unload a module and the modules that hold it, so a check starts from an unloaded state; false when it stays loaded. */
function pmssKmodVmUnload(string $module): bool
{
    foreach ((array) @file('/proc/modules') as $line) {
        $field = explode(' ', $line);
        if ($field[0] !== $module) continue;
        foreach (explode(',', (string) ($field[3] ?? '')) as $holder) {
            if ($holder !== '' && $holder !== '-') pmssKmodVmUnload($holder);
        }
    }
    pmssKmodVmRun('rmmod '.escapeshellarg($module));
    return !pmssKmodVmLoaded($module);
}
/** Unload the modules the checks load and reset the log budget (20 lines a minute), so each check starts from the same state. */
function pmssKmodVmReset(): void
{
    foreach (['bonding', 'tls', 'wireguard', 'raid1'] as $module) pmssKmodVmUnload($module);
    @unlink('/run/pmss-kmod-allowlist.state');
}

if (function_exists('posix_geteuid') && posix_geteuid() !== 0) { fwrite(STDERR, "run as root on a testing machine\n"); exit(2); }
if ($stock) pmssKmodVmRun('sysctl -w '.escapeshellarg('kernel.modprobe='.$control));
$active = trim((string) @file_get_contents('/proc/sys/kernel/modprobe'));
pmssKmodVmCheck('S0 kernel.modprobe is the helper', $active === $helper, $active);
$rc = pmssKmodVmRun(escapeshellarg($helper).' --selftest', $self);
pmssKmodVmCheck('S1 helper self-check', $rc === 0, implode(' ', $self));

pmssKmodVmReset();
pmssKmodVmRun('dmesg -C');
$rc = pmssKmodVmRun('unshare -Urn ip link add x type bond', $o);
pmssKmodVmCheck('A1 unprivileged bond link', $rc !== 0 && !pmssKmodVmLoaded('bonding'), 'rc='.$rc.' bonding loaded='.(int) pmssKmodVmLoaded('bonding'));
$rc = pmssKmodVmRun('socat -u /dev/null TCP:127.0.0.1:22,setsockopt-string=6:31:tls', $o);
pmssKmodVmCheck('A2 TCP_ULP tls as root', $rc !== 0 && !pmssKmodVmLoaded('tls'), 'rc='.$rc.' tls loaded='.(int) pmssKmodVmLoaded('tls'));
pmssKmodVmRun('dmesg | grep pmss-kmod-allowlist', $log);
$text = implode("\n", $log);
pmssKmodVmCheck('A3 both refusals logged', strpos($text, 'refused rtnl-link-bond') !== false && strpos($text, 'refused tcp-ulp-tls') !== false, count($log).' lines');

// Any account can make the kernel autoload a rarely used protocol family (net-pf-N): only modules on the list may come in.
$tried = [];
foreach ([[5, 'appletalk'], [9, 'x25'], [3, 'ax25'], [6, 'netrom'], [11, 'rose'], [29, 'can'], [31, 'bluetooth'], [41, 'kcm'], [43, 'smc'], [40, 'vsock']] as $pair) {
    list($family, $module) = $pair;
    if (pmssKmodVmRun('modinfo -n '.escapeshellarg($module)) !== 0 || pmssKmodVmRun('grep -qx '.escapeshellarg($module).' /etc/seedbox/config/kernel-modules.allow') === 0) continue;
    if (!pmssKmodVmUnload($module)) {
        pmssKmodVmCheck('A4 '.$module.' starts unloaded', false, 'still loaded by a holder');
        continue;
    }
    pmssKmodVmRun('setpriv --reuid=65534 --regid=65534 --clear-groups perl -e '.escapeshellarg('socket(S, '.$family.', 5, 0)'));
    $tried[] = $module.'='.(int) pmssKmodVmLoaded($module);
    pmssKmodVmCheck('A4 unprivileged socket family net-pf-'.$family.' does not load '.$module, !pmssKmodVmLoaded($module), end($tried));
    pmssKmodVmUnload($module);
}
pmssKmodVmCheck('A4 at least one unlisted protocol module was tried', $tried !== [], implode(' ', $tried));

pmssKmodVmReset();
pmssKmodVmCheck('B1 root modprobe fuse', pmssKmodVmRun('modprobe fuse') === 0, 'rc=0');
$rc = pmssKmodVmRun('ip link add wgkmod type wireguard', $o);
pmssKmodVmCheck('B2 autoload of a listed module', $rc === 0 && pmssKmodVmLoaded('wireguard'), 'rc='.$rc.' wireguard loaded='.(int) pmssKmodVmLoaded('wireguard'));
pmssKmodVmRun('ip link del wgkmod');
if (pmssKmodVmRun('command -v mdadm') === 0) {
    // md assembles through request_module("md-personality-N"): the helper must let the raid1 personality in.
    pmssKmodVmRun('truncate -s 64M /root/kmodvm-a.img /root/kmodvm-b.img');
    pmssKmodVmRun('losetup -f --show /root/kmodvm-a.img', $la);
    pmssKmodVmRun('losetup -f --show /root/kmodvm-b.img', $lb);
    $a = trim($la[0] ?? ''); $b = trim($lb[0] ?? '');
    pmssKmodVmRun('mdadm --create /dev/md98 --run --level=1 --raid-devices=2 '.escapeshellarg($a).' '.escapeshellarg($b));
    pmssKmodVmRun('mdadm --stop /dev/md98'); pmssKmodVmRun('modprobe -r raid1');
    $rc = pmssKmodVmRun('mdadm --assemble /dev/md98 '.escapeshellarg($a).' '.escapeshellarg($b), $o);
    $mdstat = (string) @file_get_contents('/proc/mdstat');
    pmssKmodVmCheck('B3 md array assembles with the personality unloaded', $rc === 0 && strpos($mdstat, 'md98 : active') !== false, 'rc='.$rc);
    pmssKmodVmRun('mdadm --stop /dev/md98'); pmssKmodVmRun('losetup -d '.escapeshellarg($a).' '.escapeshellarg($b)); @unlink('/root/kmodvm-a.img'); @unlink('/root/kmodvm-b.img');
} else {
    pmssKmodVmCheck('B3 md array assembles with the personality unloaded', false, 'mdadm missing on this machine');
}

// A request by plain module name (the kernel asks for the interface name as a module): refused, then allowed by the per-server list.
pmssKmodVmReset();
pmssKmodVmRun('ifconfig bonding');
pmssKmodVmCheck('C0 request by name before the list', !pmssKmodVmLoaded('bonding'), 'bonding loaded='.(int) pmssKmodVmLoaded('bonding'));
pmssKmodVmReset();
file_put_contents($local, "# acceptance check\n+bonding\n");
chmod($local, 0644);
pmssKmodVmRun('ifconfig bonding');
pmssKmodVmCheck('C1 +bonding in the per-server list', pmssKmodVmLoaded('bonding'), 'bonding loaded='.(int) pmssKmodVmLoaded('bonding'));
pmssKmodVmReset();
chmod($local, 0664);
chgrp($local, 'daemon');
pmssKmodVmRun('dmesg -C');
pmssKmodVmRun('ifconfig bonding');
pmssKmodVmRun('dmesg | grep ignored', $log);
pmssKmodVmCheck('C2 the same list group-writable by another group', !pmssKmodVmLoaded('bonding') && $log !== [], 'bonding loaded='.(int) pmssKmodVmLoaded('bonding').', warnings='.count($log));
file_put_contents($local, "# acceptance check done\n");
chmod($local, 0644);
chgrp($local, 'root');
pmssKmodVmReset();
if ($stock) pmssKmodVmRun('sysctl -w '.escapeshellarg('kernel.modprobe='.$helper));
echo "RESULT failed=".$failed."\n";
exit($failed > 0 ? 1 : 0);
