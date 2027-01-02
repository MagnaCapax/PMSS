# Socket-table privacy BPF-LSM filter

Part of the socket-table privacy feature (default on) — see `docs/adr/0068`.

## What it is

`sockdiag_filter.bpf.c` is a small BPF-LSM program on the `netlink_send` hook. It
stops unprivileged accounts (uid ≥ 1000, covering tenants, their `/etc/subuid`
ranges, and `nobody`) from dumping **connected** socket rows via `NETLINK_SOCK_DIAG`
(the interface `ss` uses) — those rows carry a peer's remote address. It still allows
the **listening/unconnected** dumps that `ss -tln` / `ss -tlnp` send (finding a free
port is a documented customer workflow), and leaves root and system accounts (uid <
1000) unfiltered.

This closes the `ss` channel that the file-mode + sysctl restrictions in
`socketTablePrivacy.php` (stage 1) cannot reach.

## Files

- `sockdiag_filter.bpf.c` — source.
- `sockdiag_filter.bpf.o` — prebuilt **CO-RE** object (relocates against each host's
  own kernel BTF; one object serves the whole Debian-12/13 fleet).
- `sockdiag_filter.bpf.o.sha256` — integrity sidecar. The loader refuses to load an
  object whose hash does not match this file.
- `socket-privacy-load.sh` — the fail-open loader (called from update-step2 and the
  boot-tuning unit; BPF state is not reboot-persistent, so it reloads at boot).

## Rebuild

Requires `clang`, `llvm` and `bpftool` (host installs `libbpf1` + `bpftool` only; build
on a workstation or a dev host):

```sh
bpftool btf dump file /sys/kernel/btf/vmlinux format c > vmlinux.h   # needs root
clang -O2 -g -target bpf -D__TARGET_ARCH_x86 -c sockdiag_filter.bpf.c -o sockdiag_filter.bpf.o
llvm-strip -g sockdiag_filter.bpf.o          # drop DWARF, keep .BTF (CO-RE needs it)
rm vmlinux.h
sha256sum sockdiag_filter.bpf.o > sockdiag_filter.bpf.o.sha256
```

Verify the object still loads before committing a rebuild:

```sh
bpftool prog loadall sockdiag_filter.bpf.o /sys/fs/bpf/pmss-test autoattach && rm -rf /sys/fs/bpf/pmss-test
```

## Toolchain

An autoattach-capable `bpftool` (>= 7.5) is required to attach the program. It is installed
on demand by `pmssSocketTablePrivacyEnsureBpftool()` in
`../socketTablePrivacy.php`: from **bookworm-backports** on Debian 12 (main ships 7.1.0,
which lacks `autoattach` and cannot attach LSM programs), from the main archive elsewhere.
Debian 11 (`bpftool` 5.10, no `autoattach`) runs **stage 1 only**; the loader fails open.

## Account file watch

The second object, `account_file_watch.bpf.o`, collects account/home-owner pairs
for the account file watch (ADR 0422). Its source uses local CO-RE type
declarations and needs no `vmlinux.h`. Its sidecar is
`account_file_watch.bpf.o.sha256`. The same loader accepts the object name and
pin directory as arguments:

```sh
sh socket-privacy-load.sh account_file_watch /sys/fs/bpf/pmss-file-watch
```

The node command refreshes `home_root`, reads `file_held_seen`, and dumps
`pairs` and `counters` under that directory. Collection is switched off:
no cron line and no update step starts it.

Build in this directory with the system libbpf headers available:

```sh
clang -O2 -g -target bpf -D__TARGET_ARCH_x86 -I/usr/include/x86_64-linux-gnu -Wall -fdebug-compilation-dir=. -ffile-prefix-map="$PWD"=. -c account_file_watch.bpf.c -o account_file_watch.bpf.o
llvm-strip -g account_file_watch.bpf.o
sha256sum account_file_watch.bpf.o > account_file_watch.bpf.o.sha256
```

The two path options keep the builder's directory out of the object.
