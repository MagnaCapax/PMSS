<?php
/** Install and activate the fail-closed kernel module allowlist registry entry (ADR 0391). @license GPL-3.0-only */

require_once dirname(__DIR__).'/kernelModuleAllowlist.php';

/**
 * Read the loaded module names from lsmod, or from the fixture file the tests point PMSS_LSMOD_OUTPUT_PATH at.
 *
 * @return array|null list of names, null when lsmod cannot be read
 */
function pmssKernelModuleAllowlistLoaded(): ?array
{
    $snapshotPath = pmssResolvePathFromEnv('PMSS_LSMOD_OUTPUT_PATH', '');
    $snapshot = $snapshotPath !== '' ? @file_get_contents($snapshotPath) : @shell_exec('lsmod 2>/dev/null');
    if (!is_string($snapshot)) return null;
    $names = [];
    foreach (pmssConfigTextRows($snapshot, 3, []) as $columns) {
        if ($columns[0] !== 'Module') $names[] = pmssKmodNormalize($columns[0]);
    }
    return $names;
}

/**
 * Read-only audit: warn about loaded modules the effective list would refuse to autoload again.
 *
 * @param string $listPath rendered base list
 * @param callable $log message sink
 * @return void
 */
function pmssKernelModuleAllowlistAudit(string $listPath, callable $log): void
{
    $loaded = pmssKernelModuleAllowlistLoaded();
    if ($loaded === null) { $log('[WARN] Module allowlist: unable to read loaded modules for the audit'); return; }
    $warn = [];
    list($allow) = pmssKmodEffective($listPath, $listPath.'.local', $warn);
    foreach ($warn as $text) $log('[WARN] Module allowlist: '.$text);
    $refused = array_values(array_diff($loaded, array_keys($allow)));
    if ($refused !== []) $log('[WARN] Module allowlist: '.count($refused).' loaded modules are not on the list and a kernel request for them is refused: '.implode(' ', array_slice($refused, 0, 40)).(count($refused) > 40 ? ' ...' : ''));
}

/**
 * Point kernel.modprobe back at the stock helper and remove the PMSS sysctl file, so a helper that fails its check never stays active.
 *
 * @param array $spec registry entry
 * @param callable $log message sink
 * @param callable $runner runStep-compatible command runner
 * @return void
 */
function pmssKernelModuleAllowlistDeactivate(array $spec, callable $log, callable $runner): void
{
    $sysctl = pmssResolvePathFromEnv($spec['sysctl'][0], $spec['sysctl'][1]);
    if (file_exists($sysctl) || is_link($sysctl)) pmssRemoveManagedPathFile($sysctl, $spec['label'].' sysctl file', $log);
    $active = trim((string) @file_get_contents(pmssResolvePathFromEnv('PMSS_KMOD_PROC_PATH', '/proc/sys/kernel/modprobe')));
    if ($active === pmssResolvePathFromEnv($spec['wrapper'][0], $spec['wrapper'][1])) {
        $runner('Restoring the stock kernel.modprobe helper', 'sysctl -w '.escapeshellarg('kernel.modprobe=/sbin/modprobe'));
    }
}

/**
 * Registry apply: render the list, prove the helper on this host, then route kernel module requests through it.
 *
 * @param array $spec registry entry
 * @param callable $log message sink
 * @param callable|null $runner runStep-compatible command runner
 * @return void
 */
function pmssApplyKernelModuleAllowlist(array $spec, callable $log, ?callable $runner = null): void
{
    $runner = $runner ?: 'runStep';
    $listPath = pmssResolvePathFromEnv($spec['path'][0], $spec['path'][1]);
    $wrapper = pmssResolvePathFromEnv($spec['wrapper'][0], $spec['wrapper'][1]);
    $sysctl = pmssResolvePathFromEnv($spec['sysctl'][0], $spec['sysctl'][1]);
    $procPath = pmssResolvePathFromEnv('PMSS_KMOD_PROC_PATH', '/proc/sys/kernel/modprobe');
    if (pmssEnvFlagEnabled('PMSS_DRY_RUN')) {
        // The audit reads only; a host that has no rendered list yet has nothing to audit.
        if (is_file($listPath)) pmssKernelModuleAllowlistAudit($listPath, $log);
        $log('[DRY-RUN] '.$spec['label'].': skipping all mutations');
        return;
    }

    $template = @file_get_contents(pmssResolvePathFromEnv($spec['template'][0], $spec['template'][1]));
    if (!is_string($template) || trim($template) === '') { $log('[WARN] '.$spec['short'].' template missing or empty: list and helper left as they are'); return; }
    // A host with a configured bond keeps loading bonding by autoload: the same rule ADR 0384 applies to its alias block.
    $bond = pmssKernelBondSkip();
    if ($bond !== null) $bond = preg_replace('/[^A-Za-z0-9 _.\/:=,()-]/', '?', $bond);
    $body = rtrim($template)."\n".($bond !== null ? "\n# Added by the updater for this server (".$bond.")\n+bonding\n" : '');
    if (@file_get_contents($listPath) === $body) $log('[SKIP] '.$spec['label'].' list already up to date at '.$listPath);
    elseif (!pmssDirEnsureExists(dirname($listPath), 0755) || !pmssWriteManagedPathFile($listPath, $body, $spec['label'].' list', $log, null, null, 0644)) { $log('[WARN] '.$spec['short'].' list not written: helper not activated'); return; }

    pmssKernelModuleAllowlistAudit($listPath, $log);
    // The kernel runs the helper with no one to read its errors: prove it here, through its own shebang, before it is trusted.
    if ($runner('Checking the kernel module allowlist helper', escapeshellarg($wrapper).' --selftest') !== 0) {
        $log('[WARN] '.$spec['short'].' helper failed its self-check: kernel module requests stay on the stock modprobe');
        pmssKernelModuleAllowlistDeactivate($spec, $log, $runner);
        return;
    }
    $line = "# PMSS: route kernel module requests through the allowlist helper (ADR 0391)\nkernel.modprobe = ".$wrapper."\n";
    if (!pmssDirEnsureExists(dirname($sysctl), 0755) || !pmssWriteManagedPathFile($sysctl, $line, $spec['label'].' sysctl file', $log, null, null, 0644)) return;
    if (trim((string) @file_get_contents($procPath)) !== $wrapper) $runner('Routing kernel module requests through the allowlist helper', 'sysctl -w '.escapeshellarg('kernel.modprobe='.$wrapper));
    $log('[INFO] '.$spec['short'].' active: kernel.modprobe '.$wrapper.($bond !== null ? ', bonding allowed ('.$bond.')' : ''));
}

/**
 * Dirty Wrap skip rule: a configured bond (ADR 0384), or a per-server allowlist line that grants bonding or tls.
 *
 * @return string|null the reason the alias block steps aside, null to write it
 */
function pmssKernelBondOrAllowSkip(): ?string
{
    $reason = pmssKernelBondSkip();
    if ($reason !== null) return $reason;
    $spec = PMSS_KERNEL_HARDENING['modallow'];
    $path = pmssResolvePathFromEnv($spec['path'][0], $spec['path'][1]).'.local';
    $warn = [];
    $local = pmssKmodListRead($path, $warn);
    // The allowlist is the one place that says what may autoload: an explicit local grant outranks the alias block.
    foreach (['bonding', 'tls'] as $module) {
        if (isset($local['allow'][$module])) return $module.' is allowed in '.$path;
    }
    return null;
}
