<?php
/** Report kernel TLS dependency aliases outside the reviewed autoload block. @license GPL-3.0-only */

/** Compare each installed module tree with the reviewed kernel TLS autoload routes. */
function pmssKernelTlsDrift(callable $log): void
{
    $root = pmssResolvePathFromEnv('PMSS_KERNEL_HARDENING_ROOT', '');
    $remedy = PMSS_KERNEL_TLS_REMEDY;
    foreach (glob($root.'/lib/modules/*/modules.dep') ?: [] as $depPath) {
        $deps = @file_get_contents($depPath);
        $aliases = @file_get_contents(dirname($depPath).'/modules.alias');
        if (!is_string($deps) || !is_string($aliases)) {
            $log('[WARN] Dirty Wrap: unreadable module metadata in '.dirname($depPath).'; '.$remedy);
            continue;
        }
        $dependents = ['tls' => []];
        // modules.dep includes dependency paths; compressed module filenames retain their identity.
        foreach (explode("\n", $deps) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2 || !preg_match('~(?:^|\s)kernel/net/tls/tls\.ko(?:\.(?:xz|gz|zst))?(?:\s|$)~', $parts[1])) continue;
            $module = preg_replace('/\.ko(?:\.(?:xz|gz|zst))?$/', '', basename($parts[0]));
            $dependents[str_replace('-', '_', $module)] = [];
        }
        $log('[INFO] Dirty Wrap tls dependents in '.dirname($depPath).': '.implode(', ', array_diff(array_keys($dependents), ['tls'])));
        foreach (explode("\n", $aliases) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) !== 3 || $parts[0] !== 'alias') continue;
            $module = str_replace('-', '_', $parts[2]);
            // Bus aliases require hardware discovery (vfio_pci: matches only a root-set driver_override); audit only the other autoload names.
            if (!isset($dependents[$module]) || preg_match('/^(pci|vfio_pci|usb|auxiliary|of|acpi|platform):/', $parts[1])) continue;
            $dependents[$module][] = $parts[1];
            if (!in_array(str_replace('-', '_', $parts[1]), ['rtnl_link_bond', 'tcp_ulp_tls', 'tls'], true)) {
                $log('[WARN] Dirty Wrap unblocked alias '.$parts[1].' for '.$module.' in '.dirname($depPath).'; '.$remedy);
            }
        }
        foreach ($dependents as $module => $names) {
            $log('[INFO] Dirty Wrap '.$module.' aliases: '.implode(', ', array_unique($names)));
        }
    }
}
