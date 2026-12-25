#!/usr/bin/php -n
<?php
/**
 * Fail-closed kernel module allowlist: the kernel.modprobe helper of a PMSS host (ADR 0391).
 *
 * The kernel runs `<this file> -q -- <name>` for every request_module() call: the autoload of a socket family,
 * filesystem, link type, netfilter or qdisc part, crypto algorithm or device node, much of it triggered by an
 * unprivileged account. The name is resolved as modprobe would (`modprobe -R`), only the resolved modules that are on
 * the allowlist or built into the kernel are loaded, the rest is refused (exit 1) and logged to the kernel log.
 * Root's own `modprobe`, udev and systemd-modules-load never come through here.
 *
 * Lists: /etc/seedbox/config/kernel-modules.allow (rendered by the updater) and the per-server
 * kernel-modules.allow.local (`+name` adds, `-name` removes). Both must be regular files owned by root and not
 * group or world writable. A missing base list allows only PMSS_KMOD_EMERGENCY_SET and logs it on every request.
 *
 * The kernel gives the name as one argument and an empty environment, and every name is hostile input: it is
 * checked against a strict pattern before it reaches modprobe, which receives it through escapeshellarg().
 * Options (`--root=DIR`, `--modprobe=PATH`, `--selftest`) are read only before the `--`, which the kernel always sends.
 */

require __DIR__.'/../lib/kernelModuleAllowlist.php';

/**
 * Run one request.
 *
 * @param array $argv the process arguments
 * @return int exit code: 0 loaded or nothing to load, 1 refused or failed
 */
function pmssKmodMain(array $argv): int
{
    $root = '';
    $modprobe = '/sbin/modprobe';
    $selftest = false;
    $names = [];
    $bad = null;
    $afterDashes = false;
    foreach (array_slice($argv, 1) as $arg) {
        if ($afterDashes || ($arg !== '' && $arg[0] !== '-')) { $names[] = $arg; continue; }
        if ($arg === '--') $afterDashes = true;
        elseif ($arg === '--selftest') $selftest = true;
        elseif (strpos($arg, '--root=') === 0) $root = rtrim(substr($arg, 7), '/');
        elseif (strpos($arg, '--modprobe=') === 0) $modprobe = substr($arg, 11);
        elseif ($arg !== '-q') $bad = $arg;
    }
    $warn = [];
    list($allow, $baseUsable) = pmssKmodEffective($root.'/etc/seedbox/config/kernel-modules.allow', $root.'/etc/seedbox/config/kernel-modules.allow.local', $warn);
    if ($selftest) {
        $ok = $baseUsable && is_executable($modprobe) && $bad === null && pmssKmodCanResolve($modprobe);
        echo ($ok ? 'OK allow='.count($allow) : 'FAIL base list usable='.(int) $baseUsable.' modprobe='.$modprobe.' resolves nothing or unusable').($warn ? ' '.implode('; ', $warn) : '')."\n";
        return $ok ? 0 : 1;
    }
    foreach ($warn as $text) pmssKmodLog($root, $text);
    // A pattern, not a blacklist: only characters real request names use may travel on to modprobe.
    if ($bad !== null || count($names) !== 1 || !preg_match('/^[A-Za-z0-9_.:+@,=-]{1,120}$/D', $names[0])) {
        pmssKmodLog($root, 'refused a request with unexpected arguments: '.implode(' ', array_slice($argv, 1)));
        return 1;
    }
    $resolved = pmssKmodResolve($modprobe, $names[0], $rc);
    if ($rc >= 126) pmssKmodLog($root, 'ERROR modprobe '.$modprobe.' is unusable (exit '.$rc.'): every request fails closed');
    if ($resolved === []) return 1; // the module does not exist: what plain modprobe would answer, nothing to log
    $load = array_keys(array_intersect_key(array_flip($resolved), $allow));
    $rest = array_diff($resolved, $load);
    // Built-in modules need no entry: loading them is a no-op, and the kernel finds the code already registered.
    if ($rest !== [] && ($builtin = pmssKmodBuiltin($root, php_uname('r'))) !== []) $rest = array_diff($rest, array_keys($builtin));
    if ($rest !== []) {
        $text = 'refused '.$names[0].': resolves to '.implode(' ', $resolved).', not allowed: '.implode(' ', $rest);
        if (pmssKmodExpectedRefusal($names[0], $rest)) pmssKmodLogExpected($root, $names[0], $text);
        else pmssKmodLog($root, $text);
    }
    if ($load === []) return $rest === [] ? 0 : 1;
    passthru(escapeshellarg($modprobe).' -q -a -- '.implode(' ', array_map('escapeshellarg', $load)), $rc);
    return $rc === 0 ? 0 : 1;
}

exit(pmssKmodMain($argv));
