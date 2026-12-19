# ADR 0384: Guard kernel TLS autoload mitigation against host bond use

Date: 2026-12-19
Category: security

## Status
Proposed

## Context
Issue #1425's reviewed design adds interim Dirty Wrap (CVE-2026-145930)
mitigation. Local code execution can lead to host root through the kernel TLS
software path, compromising every account and service on a shared host.
The [Debian tracker](https://security-tracker.debian.org/tracker/CVE-2026-145930)
lists fixed bookworm 6.1.195-1, trixie 6.12.122-1 and unstable 7.3.9-1 packages.
The [vendor advisory](https://kb.ciq.com/article/security-advisories/cve-dirty-wrap-mitigation)
documents bonding as an autoload route and warns that blocking TLS dependencies
can break network drivers. No credentials, listeners or public endpoints change.

## Options Considered
- Wait for the independent kernel upgrade (#1426): leaves the pre-reboot gap.
- Refuse every TLS module load: can prevent dependent network drivers starting.
- Block the reviewed account-triggered aliases with a host bond guard: selected.

## Decision
Register `alias rtnl-link-bond off` and `alias tcp-ulp-tls off`, preserving
dependency loads and explicit administrator loads by name. Before writing,
unloading `bonding tls` or updating the runtime flag, inspect initial-namespace
bond members, ifupdown sources, persistent/runtime networkd netdevs, netplan
and NetworkManager profiles. A bond declaration/member or unreadable existing
surface skips this entry, removes its stale managed block and warns with the
fixed-kernel remedy. Loaded bonding or an empty bond alone cannot force a skip.
Audit every installed module dependency/alias tree even during skips and dry
runs; warn on additional non-bus aliases of TLS dependents. Existing registry
entries retain their rendered bodies. Dry runs perform no mutations.

## Consequences
Bonded hosts and hosts with residual or built-in TLS still require a fixed
running kernel. Custom boot scripts outside the inspected surfaces remain an
accepted residual risk. Administrators configuring a bond must delete
`/etc/modprobe.d/dirtywrap.conf` or load `bonding` by name first. No initramfs
rebuild, hardware-driver block or fleet exception list is introduced. Remove
the interim registry entry and managed file once patched kernels cover the fleet.
Fixture tests exercise dispatcher effects; execution remains on the testing VM/CI.
