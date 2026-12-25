<?php
/** Registry-driven kernel module hardening helpers for update-step2. */

require_once __DIR__.'/runtime/commands.php';
require_once __DIR__.'/managedPath.php';
require_once __DIR__.'/kernelHardeningRegistry.php';
require_once __DIR__.'/kernelHardeningBond.php';
require_once __DIR__.'/kernelHardeningTlsDrift.php';
require_once __DIR__.'/kernelHardeningAllowlist.php';

function pmssApplyKernelHardening(callable $log, ?callable $runner = null): void
{
    foreach (PMSS_KERNEL_HARDENING as $spec) {
        // An entry that owns its apply (the allowlist) is not a modprobe.d block.
        isset($spec['apply']) ? call_user_func($spec['apply'], $spec, $log, $runner) : pmssApplyModprobeBlacklist($spec, $log, $runner);
    }
}

function pmssApplyModprobeBlacklist(array $spec, callable $log, ?callable $runner = null): void
{
    $runner = $runner ?: 'runStep';
    if (isset($spec['audit'])) call_user_func($spec['audit'], $log);
    $reason = isset($spec['skip']) ? call_user_func($spec['skip']) : null;
    if ($reason !== null) $log('[WARN] '.$spec['short'].' skipped: '.$reason.'.'.($spec['remedy'] ?? ''));
    if (pmssEnvFlagEnabled('PMSS_DRY_RUN')) {
        $log('[DRY-RUN] '.$spec['label'].': skipping all mutations');
        return;
    }

    $blacklistPath = pmssResolvePathFromEnv($spec['path'][0], $spec['path'][1]);
    if ($reason !== null) {
        // A stale autoload block would otherwise break a configured bond on its next start.
        if (file_exists($blacklistPath) || is_link($blacklistPath)) {
            pmssRemoveManagedPathFile($blacklistPath, $spec['label'], $log);
        }
        return;
    }
    $blacklistBody = pmssModprobeBlacklistBody($spec);
    $existingBody = is_file($blacklistPath) ? (string) @file_get_contents($blacklistPath) : '';
    if ($existingBody === $blacklistBody) $log('[SKIP] '.$spec['label'].' already up to date at '.$blacklistPath);
    elseif (!pmssDirEnsureExists(dirname($blacklistPath), 0755)) { $log('[WARN] Failed to create '.$spec['short'].' modprobe directory '.dirname($blacklistPath)); return; }
    elseif (pmssWriteManagedPathFile($blacklistPath, $blacklistBody, $spec['label'], $log)) $log('Updated '.$blacklistPath);
    else return;

    $runner($spec['unload'], 'bash -lc '.escapeshellarg('modprobe -r '.implode(' ', $spec['evict']).' >/dev/null 2>&1 || true'));
    // Built-in modules never appear in lsmod, so the runtime_flag block below returns early for them: warn first.
    if (isset($spec['builtin_kconfig']) && pmssKernelHardeningBuiltIn($spec)) {
        $warning = (string) $spec['builtin_warning'];
        if (!is_string($log) || !in_array($log, ['logMessage', 'logmsg'], true)) $log('[WARN] '.$warning);
        pmssLogStatus('WARN', $warning, 0);
    }
    if (isset($spec['runtime_flag'])) {
        $flagPath = pmssResolvePathFromEnv($spec['runtime_flag'][0], pmssRuntimeDir().'/'.$spec['runtime_flag'][1]);
        $loaded = pmssKernelHardeningLoadedModules($spec['loaded'] ?? $spec['modules']);
        if ($loaded === null) { $log('[WARN] Unable to inspect '.$spec['short'].' modules after unload attempt'.($spec['remedy'] ?? '')); return; }
        if ($loaded === []) {
            is_file($flagPath) && !pmssRemoveManagedPathFile($flagPath, $spec['short'].' runtime flag', $log);
            return;
        }
        $parts = [];
        $pinned = [];
        foreach ($loaded as $module => $useCount) { $parts[] = $module.'(use='.$useCount.')'; if ($useCount > 0) $pinned[] = $module."\t".$useCount; }
        $log('[WARN] '.$spec['short'].' modules still loaded after unload attempt: '.implode(', ', $parts).($spec['remedy'] ?? ''));
        if ($pinned === []) {
            is_file($flagPath) && !pmssRemoveManagedPathFile($flagPath, $spec['short'].' runtime flag', $log);
            return;
        }
        if (!pmssDirEnsureExists(dirname($flagPath), 0755)) { $log('[WARN] Failed to create '.$spec['short'].' runtime directory '.dirname($flagPath)); return; }
        if (pmssWriteManagedPathFile($flagPath, implode(PHP_EOL, $pinned).PHP_EOL, $spec['short'].' runtime flag', $log)) {
            $log('[WARN] '.$spec['short'].' runtime flag written to '.$flagPath);
        }
    }
}

function pmssKernelHardeningBuiltIn(array $spec): bool
{
    if (!isset($spec['builtin_kconfig'])) return false;
    $kernelConfigPath = pmssResolvePathFromEnv((string) $spec['builtin_config_env'], '');
    if ($kernelConfigPath === '') {
        $release = trim((string) php_uname('r'));
        if ($release === '') return false;
        $kernelConfigPath = '/boot/config-'.$release;
    }
    if (!is_string($kernelConfig = @file_get_contents($kernelConfigPath))) return false;
    // builtin_kconfig is one symbol (string) or several (list); any symbol set to =y counts.
    foreach ((array) $spec['builtin_kconfig'] as $symbol) {
        if (preg_match('/^'.preg_quote((string) $symbol, '/').'=y$/m', $kernelConfig) === 1) return true;
    }
    return false;
}

function pmssKernelHardeningLoadedModules(array $modules): ?array
{
    $snapshotPath = pmssResolvePathFromEnv('PMSS_LSMOD_OUTPUT_PATH', '');
    $snapshot = is_string($snapshotPath) && $snapshotPath !== '' ? @file_get_contents($snapshotPath) : @shell_exec('lsmod 2>/dev/null');
    if (!is_string($snapshot)) return null;

    $loaded = [];
    $moduleSet = array_fill_keys($modules, true);
    foreach (pmssConfigTextRows($snapshot, 3, []) as $columns) {
        if ($columns[0] === 'Module' || !isset($moduleSet[$columns[0]])) continue;
        $loaded[$columns[0]] = ctype_digit($columns[2]) ? (int) $columns[2] : 0;
    }
    return $loaded;
}

function pmssEnsureDirtyFragBlacklist(callable $log, ?callable $runner = null): void { pmssApplyModprobeBlacklist(PMSS_KERNEL_HARDENING['dirtyfrag'], $log, $runner); }
function pmssEnsureAlgifAeadBlacklist(callable $log, ?callable $runner = null): void { pmssApplyModprobeBlacklist(PMSS_KERNEL_HARDENING['copyfail'], $log, $runner); }

/**
 * Strip SUID from /usr/lib/openssh/ssh-keysign.
 *
 * ssh-keysign opens host private keys before dropping privs (ssh-keysign.c:203-211),
 * then bails on EnableSSHKeysign=no with fds open. Combined with pre-31e62c2ebbfd
 * kernel pidfd_getfd-via-mm=NULL race, an unprivileged user can steal the host-key
 * file descriptors. PMSS does not use HostbasedAuthentication; the binary is unused.
 * Reapplied on every PMSS update so apt reinstalls cannot resurrect the SUID bit.
 */
function pmssEnsureSshKeysignSuidStrip(callable $log): void
{
    if (pmssEnvFlagEnabled('PMSS_DRY_RUN')) {
        $log('[DRY-RUN] ssh-keysign SUID strip: skipping mutation');
        return;
    }
    $path = pmssResolvePathFromEnv('PMSS_SSH_KEYSIGN_PATH', '/usr/lib/openssh/ssh-keysign');
    if (!is_file($path)) {
        $log('[SKIP] ssh-keysign not installed at '.$path);
        return;
    }
    $mode = @fileperms($path);
    if ($mode === false) { $log('[WARN] Failed to stat '.$path); return; }
    if (!($mode & 04000)) {
        $log('[SKIP] ssh-keysign already non-SUID at '.$path);
        return;
    }
    if (!@chmod($path, 0755)) { $log('[WARN] Failed to chmod 0755 '.$path); return; }
    $log('Stripped SUID from '.$path.' (ssh-keysign-pwn mitigation)');
}
