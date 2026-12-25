# ADR 0391: Kernel module allowlist through a fail-closed kernel.modprobe helper

Date: 2026-12-25
Category: security

## Status
Accepted

## Context
The Dirty Wrap local root (CVE-2026-145930) reached `tls` through the `bonding`
autoload that an unprivileged account triggers with `unshare -Urn ip link add x
type bond`. ADR 0384 blocks two aliases for that one chain. A name-by-name deny
list is fail-open: every module nobody named yet stays autoloadable by any
account, and each new attack needs a new line and a new update.

The kernel runs `kernel.modprobe` for every in-kernel module request
(`request_module()`): socket families, filesystems, link types, netfilter and
qdisc parts, crypto algorithms, line disciplines. Many names embed account
input (`rtnl-link-<kind>`, `fs-<type>`, `net-pf-<n>`). The argv is
`<helper> -q -- <name>` with the environment `HOME=/ TERM=linux
PATH=/sbin:/usr/sbin:/bin:/usr/bin`, as root: read in `kernel/module/kmod.c`
at v7.3.4 and measured on a Debian 6.1 testing VM. Root's own `modprobe`,
udev and `systemd-modules-load` call kmod directly and never use it.

## Options Considered
- More `install X /bin/false` or `alias X off` lines: names the attack after
  the fact, per kernel; rejected.
- `kernel.modules_disabled=1`: also stops root and PMSS (WireGuard, `xt_owner`,
  qdisc modules, Docker links), and is one-way until a reboot; rejected.
- Module signing or lockdown: changes the kernel image, not what may autoload.
- A `kernel.modprobe` helper that loads only listed modules (chosen).

## Decision
Registry entry `modallow` (`kernelHardeningRegistry.php`) installs
`scripts/util/kernelModuleAllowlist.php` as `kernel.modprobe` through
`/etc/sysctl.d/92-pmss-kernel-modprobe.conf` and `sysctl -w`, only after the
update has rendered the list and the helper has passed its own `--selftest`
through the same shebang the kernel uses (list readable, modprobe resolves
names). A failed self-check removes the sysctl file and puts `/sbin/modprobe`
back; a dry run only audits.

The helper is PHP run as `php -n` (no ini file, no extensions). It validates the
name against `^[A-Za-z0-9_.:+@,=-]{1,120}$`, resolves it with `modprobe -R --`,
loads only resolved modules on the list or built into the running kernel with
`modprobe -q -a --`, and refuses the rest with exit 1. A name no module has is
answered as plain modprobe would, without a log line. Refusals go to
`/dev/kmsg` (20 lines a minute, then a drop count; syslog if the kernel log
cannot be written). Names reach modprobe only through `escapeshellarg()` after
`--`.

Lists: `etc/seedbox/config/template.kernel-modules.allow` is rendered by the
update to `/etc/seedbox/config/kernel-modules.allow` (the file the helper
reads), plus `+bonding` when a bond is declared or has members
(`pmssKernelBondSkip`, the ADR 0384 surfaces). `kernel-modules.allow.local`
holds one `+name` or `-name` per line and is per-host configuration, not a
rollout switch (ADR 0272). A list file counts only as a regular file owned by
root in a directory owned by root, not world writable and group writable only
by group root: the permission sweep of the update sets every file under
`/etc/seedbox/config` to 0664. A missing or untrusted base list allows only the
emergency boot set in `kernelModuleAllowlist.php` (storage, md, filesystems,
`loop`, `fuse`) and logs that on every request.

The base list is `scripts/dev/kernelModuleAllowlistGenerate.php` over a fleet
census (every module loaded on any complete host) minus the modules the
registry blocks on purpose (`bonding`, `tls`, the Dirty Frag set,
`algif_aead`) plus a runtime set of modules PMSS code, Docker, md and quota
load on demand. It is one list for all kernel lines: a module that is built in
on one line and loadable on another is listed once, and the helper treats
built-ins as loadable. A local `+bonding` or `+tls` also makes the Dirty Wrap
alias block of ADR 0384 step aside, so the allowlist is the one place that
says what may autoload; an administrator who needs bonding on a host adds
`+bonding` there instead of deleting the ADR 0384 file by hand.

No nginx template change. Programs that open TLS sockets ask for the `tls` ULP
(`setsockopt(TCP_ULP, "tls")`): the nginx workers do it on every accepted
connection and PHP's OpenSSL streams do it on every connection they open, and
both carry on in userspace TLS when it fails with ENOENT. The kernel requests the
module for that name only when the caller has `CAP_NET_ADMIN` in the initial
namespace, so the helper sees it from root processes (cron and update PHP code),
not from the unprivileged nginx workers or an account's PHP. Measured on the
testing VM with `tls` refused and unloaded: nginx answered HTTPS requests with
status 200 while its workers got ENOENT, and a root PHP download over HTTPS
returned its whole body (curl, wget, git and apt made no such request). No PMSS
component gives up kernel TLS offload that it was using: on the one production host
sampled with `tls` loaded, the kernel TLS counters read zero. A customer program that needs the module gets it
back with `+tls` in the per-server list.

## Consequences
Not governed: modules loaded as dependencies of a listed module (`pmssKernelTlsDrift`
still audits `tls`), modules already loaded when the helper is installed (a host
that has `tls` loaded keeps it until it reboots or unloads it), loads by name from
root, udev and modules-load.d, and built-in code. The dependency closure of the
list was computed with `modprobe --show-depends` for every listed name on the
Debian 6.1.0-50, 6.1.0-59 and the 7.3.9 kernels of the testing VM: no module the
registry blocks is reachable, and at most three modules outside the list load as
dependencies (`gpio_generic`, `ib_uverbs` and `roles`, each pulled by a hardware
driver on the 6.1.0-59 kernel). Each helper start costs
about 14 to 19 ms against 2.7 ms for stock `modprobe` (sequential refusals
on the testing VM, 7.3.9 and 6.1 kernels); the request is synchronous, so a looping account still
occupies one helper at a time, and the kernel caps concurrent helpers
(`MAX_KMOD_CONCURRENT`). Every refusal is logged until 20 lines a minute for the
whole host (the count is shared between parallel helpers under a lock), then
only counted. A root PHP process opening an HTTPS connection asks for
`tcp-ulp-tls` as above, and every rootless Docker daemon start
asks for `net-pf-16-proto-6` (libnetwork opens a NETLINK_XFRM socket when the daemon starts, warns and goes on
without IPsec rules when it fails: moby `daemon/libnetwork/ns/init_linux.go`), which resolves to
`xfrm_user`, a Dirty Frag module the registry blocks and `install xfrm_user /bin/false` already refused before
this change, so the daemon behaves as it did. These two refusals repeat by design, so each is logged once per boot
and counted after that in `/run/pmss-kmod-allowlist.expected` (`PMSS_KMOD_EXPECTED_REFUSALS`, and only while the name
resolves to the modules listed there; any other module is logged every time), which keeps them from using up the
20-line budget that a refusal nobody expected needs. A parallel flood of 120 unprivileged
requests for an unlisted protocol wrote exactly 20 log lines on the testing VM.
The list is census-derived: it also holds modules a single account may have
caused to load (`sctp` on a few hosts), and a module's presence is a statement
that a host used it, not that it is wanted; trimming it is a list edit.
During the update's swap of the scripts directory the helper does not exist for
a moment and every request fails closed.
If PHP or modprobe is gone the host fails closed until `sysctl -w
kernel.modprobe=/sbin/modprobe` or the next update. A kernel that renames a
module needs a `+name` line or a regenerated list. The census is a snapshot:
modules a host loads rarely may be missing, and the refusal log names them.
Remove the registry entry, the helper and the list once PMSS no longer wants
an allowlist.

## Verification
Testing VM (Debian 12 PMSS, brought to this change through `update.php`; the helper active
as `kernel.modprobe` from the update on, and again after each reboot), on three kernels:
6.1.0-50, then 7.3.9-zabbly+ after a reboot, then 6.1.0-59 after a one-shot reboot.
`scripts/dev/kernelModuleAllowlistVm.php` runs the same checks on each: an
unprivileged `ip link add type bond` does not load `bonding`; a root
`TCP_ULP "tls"` setsockopt fails with ENOENT and does not load `tls`; both are in the
kernel log; an unprivileged `socket()` for each rare protocol family that the kernel has as
a module and the list lacks (six to nine families) does not load it; `modprobe fuse`, a root `ip link add type wireguard` and an
`mdadm --assemble` with the raid1 personality unloaded still work; `+bonding` in the
per-server list loads bonding; the same list writable by another group is ignored
with a log line. All checks pass with the helper. With stock `modprobe` and the
ADR 0384 alias block (the state before this change) the two Dirty Wrap checks still
pass and the protocol-family, log, by-name and group-writable checks fail: the alias block
stops two names and the list stops the rest. With a stock `modprobe` that ignores the
alias block, `bonding` and `tls` load as well. After each reboot the md array assembled,
`/home` was mounted, the network and WireGuard were up, nginx answered HTTPS, `tls` and
`bonding` were not loaded and the kernel log held no refusal. Fixture tests run the helper
as the kernel does against a modprobe stub, including 40 parallel helpers against the log cap.

Production, 2026-12-25: five hosts reached this change through `update.php`, all on 7.3 kernels; four were
rebooted afterwards onto 7.3.9 and one stayed on 7.3.4. Read-only reads of the kernel log and journal (every
boot of the day), `/proc/sys/kernel/modprobe`, the list file, `lsmod`, `tc` and process counts, one to two hours
after each update: the helper was `kernel.modprobe` on all five, the update's audit named at most `tls`, and the
logged refusals were two texts only: `net-pf-16-proto-6` resolving to `xfrm_user` (113 lines, the rootless
Docker daemon starts above) and `tcp-ulp-tls` resolving to `off` (2 lines, the ADR 0384 alias, root PHP as above).
The cap dropped 32 further lines on three hosts, whose names are not known; every later minute holds the same two
texts and no other name. The host that was not rebooted logged nothing. After the reboots the features that ask
the kernel for modules were up: rootless Docker daemons on all five hosts with containers running on at least
three, `overlay` loaded after boot on three of the rebooted hosts and `veth` on two, the FireQoS tree (an `htb`
root, `fq_codel` leaves, `u32` filters) rebuilt, the `xt_owner` accounting rules, a WireGuard link, a `tun` link
and zswap with `lz4`. Not covered: no 6.1 host has the helper in production, so on 6.1 only name resolution was
checked, with `modprobe -R` for 566 request names (netfilter, qdisc, link types, filesystems, protocols, crypto,
md, devices) on a 6.1.0-54 and a 7.3.9 host against the list. The names the features above ask for resolve to a
listed or built-in module on both; the names that resolve to unlisted modules are protocols, filesystems, tunnel,
qdisc and classifier types that none of those features were seen to ask for. `iptables` is the nft backend on
the host read, so `iptable_raw` is not requested there.

## References
- [ADR 0384: Guard kernel TLS autoload mitigation against host bond use](0384-kernel-tls-autoload-bond-guard.md)
- [ADR 0272: PMSS changes reach a server only through update](0272-pmss-changes-reach-a-server-only-through-update.md)
