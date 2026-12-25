<?php
/** Define kernel module mitigations and render their modprobe bodies. @license GPL-3.0-only */

const PMSS_KERNEL_TLS_REMEDY = 'Install a fixed kernel and reboot: Debian bookworm 6.1.195-1 or later, or 7.3.9 or later on the 7.3 line.';

const PMSS_KERNEL_HARDENING = [
    'copyfail' => [
        'path' => ['PMSS_ALGIF_MODPROBE_PATH', '/etc/modprobe.d/pmss-algif-blacklist.conf'], 'rationale' => "# PMSS: block Copy Fail attack-surface module\n",
        'modules' => ['algif_aead'], 'evict' => ['algif_aead'], 'label' => 'Copy Fail algif_aead blacklist', 'short' => 'Copy Fail', 'unload' => 'Unloading Copy Fail algif_aead kernel module',
        'builtin_kconfig' => 'CONFIG_CRYPTO_USER_API_AEAD', 'builtin_config_env' => 'PMSS_ALGIF_KERNEL_CONFIG_PATH',
        'builtin_warning' => 'algif_aead is built into this kernel; the PMSS modprobe blacklist is ineffective. '.'Install a patched kernel and reboot, or add initcall_blacklist=algif_aead_init until the patch lands.',
    ],
    'dirtyfrag' => [
        'path' => ['PMSS_DIRTYFRAG_MODPROBE_PATH', '/etc/modprobe.d/dirtyfrag.conf'], 'rationale' => "# PMSS: block autoload of Dirty Frag attack-surface modules\n"."# Module set: V4bel PoC + AWS bulletin 2026-027 + Sysdig analysis\n"."# espintcp added 2026-05-13 (Fragnesia / copyfail 3.0, Sam James / v12-security PoC)\n"."# esp4_offload esp6_offload xfrm_interface added 2026-10-29 (standalone modules on the ESP/XFRM path)\n",
        'modules' => ['esp4', 'esp6', 'rxrpc', 'ipcomp', 'ipcomp6', 'xfrm_user', 'espintcp', 'esp4_offload', 'esp6_offload', 'xfrm_interface'],
        'evict' => ['esp4_offload', 'esp6_offload', 'xfrm_interface', 'esp4', 'esp6', 'rxrpc', 'ipcomp', 'ipcomp6', 'espintcp'], // Offloads first: they hold esp4/esp6. xfrm_user is blacklisted but pinned on live hosts.
        'label' => 'Dirty Frag blacklist', 'short' => 'Dirty Frag', 'unload' => 'Unloading Dirty Frag modules (esp4_offload esp6_offload xfrm_interface esp4 esp6 rxrpc ipcomp ipcomp6 espintcp)',
        'runtime_flag' => ['PMSS_DIRTYFRAG_FLAG_PATH', 'dirtyfrag-modules-loaded'],
        // One kconfig symbol per blacklisted module; any of them =y means that module is in the kernel image.
        'builtin_kconfig' => ['CONFIG_INET_ESP', 'CONFIG_INET6_ESP', 'CONFIG_AF_RXRPC', 'CONFIG_INET_IPCOMP', 'CONFIG_INET6_IPCOMP', 'CONFIG_XFRM_USER', 'CONFIG_INET_ESPINTCP', 'CONFIG_INET_ESP_OFFLOAD', 'CONFIG_INET6_ESP_OFFLOAD', 'CONFIG_XFRM_INTERFACE'],
        'builtin_config_env' => 'PMSS_DIRTYFRAG_KERNEL_CONFIG_PATH',
        'builtin_warning' => 'Dirty Frag modules (esp4, esp6, rxrpc, ipcomp, ipcomp6, xfrm_user, espintcp, esp4_offload, esp6_offload or xfrm_interface) are built into this kernel; the PMSS modprobe blacklist cannot block them. '.'Install a patched kernel and reboot.',
    ],
    'dirtywrap' => [
        'path' => ['PMSS_DIRTYWRAP_MODPROBE_PATH', '/etc/modprobe.d/dirtywrap.conf'],
        'rationale' => "# PMSS: block Dirty Wrap (CVE-2026-145930) account-triggered autoload routes\n"
            .'# '.PMSS_KERNEL_TLS_REMEDY."\n"
            ."# Before configuring a bond, delete this file or load bonding by name.\n"
            ."# Loading bonding by name still works; dependency loads of tls are preserved.\n",
        'aliases' => ['rtnl-link-bond', 'tcp-ulp-tls'], 'evict' => ['bonding', 'tls'], 'loaded' => ['tls', 'bonding'],
        'label' => 'Dirty Wrap autoload block', 'short' => 'Dirty Wrap', 'unload' => 'Unloading Dirty Wrap modules (bonding tls)',
        'skip' => 'pmssKernelBondOrAllowSkip', 'audit' => 'pmssKernelTlsDrift', 'remedy' => ' '.PMSS_KERNEL_TLS_REMEDY,
        'runtime_flag' => ['PMSS_DIRTYWRAP_FLAG_PATH', 'dirtywrap-modules-loaded'],
        'builtin_kconfig' => 'CONFIG_TLS', 'builtin_config_env' => 'PMSS_DIRTYWRAP_KERNEL_CONFIG_PATH',
        'builtin_warning' => 'tls is built into this kernel; the Dirty Wrap autoload block cannot protect it. '.PMSS_KERNEL_TLS_REMEDY,
    ],
    // Allowlist entry (ADR 0391): no module names to block, one list of the modules the kernel may autoload; it has its own apply.
    'modallow' => [
        'apply' => 'pmssApplyKernelModuleAllowlist', 'label' => 'Kernel module allowlist', 'short' => 'Module allowlist',
        'template' => ['PMSS_KMOD_TEMPLATE_PATH', '/etc/seedbox/config/template.kernel-modules.allow'],
        'path' => ['PMSS_KMOD_ALLOW_PATH', '/etc/seedbox/config/kernel-modules.allow'],
        'sysctl' => ['PMSS_KMOD_SYSCTL_PATH', '/etc/sysctl.d/92-pmss-kernel-modprobe.conf'],
        'wrapper' => ['PMSS_KMOD_WRAPPER_PATH', '/scripts/util/kernelModuleAllowlist.php'],
    ],
];

function pmssModprobeBlacklistBody(array $spec): string
{
    $body = (string) $spec['rationale'];
    foreach ($spec['modules'] ?? [] as $module) {
        $body .= 'install '.$module." /bin/false\n";
    }
    foreach ($spec['aliases'] ?? [] as $alias) {
        $body .= 'alias '.$alias." off\n";
    }
    return $body;
}

function pmssDirtyFragBlacklistBody(): string { return pmssModprobeBlacklistBody(PMSS_KERNEL_HARDENING['dirtyfrag']); }
function pmssAlgifAeadBlacklistBody(): string { return pmssModprobeBlacklistBody(PMSS_KERNEL_HARDENING['copyfail']); }
function pmssAlgifAeadBuiltInKernelWarning(): string { return (string) PMSS_KERNEL_HARDENING['copyfail']['builtin_warning']; }
