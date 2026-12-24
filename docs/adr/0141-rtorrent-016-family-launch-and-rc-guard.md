# ADR 0141: rTorrent 0.16 family launch and rc guard

Date: 2026-10-22
Category: architecture

## Status

Accepted

## Context

ADR 0130 curated jesec's static 0.9.8-r16 build and named newer upstream
rTorrent as follow-up work. Upstream rTorrent continued as the 0.16 series
(0.16.25, 2026-10-05). Running it against the PMSS rc template shows three
differences from 0.9.8:

- The template's `schedule2` and `network.http.max_open` names are deprecated.
  Without the `-D` command-line flag 0.16.25 refuses the rc file
  (`Command "schedule2" does not exist`). With `-D` the old names redirect.
- `encoding.add` was removed and `-D` does not restore it. 0.16 has a separate
  `system.file_name.allow_legacy_utf8` setting, which defaults to true. That is
  the 0.9.8 `encoding.add = utf8` behaviour: prefer `name.utf-8` and `path.utf-8`.
- Without a bind address, 0.16 opens its listen socket as IPv6. On a kernel
  without IPv6 this fails with `EAFNOSUPPORT`. PMSS hosts are IPv4 (systemPrep
  sets `net.ipv6.conf.all.disable_ipv6=1`), and 0.9.8 listens on IPv4 only.

The main thread is named `rtorrent-main` instead of `rtorrent main`.

## Decision

- Upstream 0.16.25 is built as one fully static musl binary, with libtorrent
  linked in and XMLRPC via tinyxml2. The build uses the source tarballs, whose
  SHA-256 matches the GitHub release digests. The binary is hosted add-only at
  `https://pulsedmedia.com/remote/pkg/rtorrent-0.16.25-static-amd64-r1`, SHA-256
  `84f2b40561f353249fa463d1f79a8d3f6c5ce886cbd974372d4e5553201e2f49`.
  Its catalog entry is `compatFamily: 0.16`, `isDefault: false`.
- `pmssRtorrentExecutorCommand()` appends `-D` only when the selected store
  version's projection entry has a numeric `compatFamily` of 0.16 or later.
  The system command and 0.9.8 selections launch exactly as before.
- The template replaces `encoding.add = utf8` with one `branch` line. It runs
  `encoding.add` when `system.client_version` is `0.9.8`; otherwise it binds
  `0.0.0.0`. 0.16 parses the line without resolving the 0.9.8-only command;
  jesec 0.9.8-r16 takes the first branch.
- `.rtorrentRestart.php` matches `rtorrent([ -]main)?`, so switching away
  from 0.16 stops it. The watchdogs already match the `^rtorrent` prefix, and
  the Configure switch identifies processes by executable path.

The stickz/rtorrent community fork (v7.2, rTorrent 0.9.8 with libtorrent 0.13.8)
is built the same way: static musl, XMLRPC via tinyxml2, async DNS via udns, from
the release tag tarball (SHA-256
`5091b54add2b913437512f4e10122423ada9408b2a101db2b6aae0814e569988`). It is hosted
at `https://pulsedmedia.com/remote/pkg/rtorrent-stickz-7.2-static-amd64-r1`,
SHA-256 `726f9ce28d2675425d45a624b95957b22f2777d4ccacf3634e5f9f7da3cf003c`, as
`0.9.8-stickz7.2` with `compatFamily: 0.9.8`. It reports client version 0.9.8,
so it takes the template's 0.9.8 branch and launches without `-D`.

## Consequences

0.16.25 is a customer-selectable version wherever the client store is enabled.
Switching between 0.9.8 and 0.16 is not a recorded major downgrade (both are
major 0 under ADR 0120). A user's `.rtorrent.rc.custom` still loads under `-D`;
a custom command that 0.16 removed outright stops that user's 0.16 rTorrent at
start, and switching back to 0.9.8 is the recovery. Accounts with no selection
keep `/usr/local/bin/rtorrent`.

## References

- Issues #1066 and #1068; ADRs 0105, 0120 and 0130
- [rTorrent 0.16.25 release](https://github.com/rakshasa/rtorrent/releases/tag/v0.16.25)

## Amendment 2026-10-22: 0.16.25 and jesec 0.9.8-r16 disabled

A full ruTorrent check (not only the torrent list) on a QA host showed the
bundled ruTorrent 3.10 is not compatible with 0.16.25. rTorrent 0.16 requires a
string target as the first parameter of every RPC call, in both XML-RPC
backends, and ruTorrent 3.10 sends calls such as `to_kb` and `execute_capture`
without one. ruTorrent then cannot read the account's uid, directory or session
and reports errors, and the ratio and rutracker_check plugins disable
themselves. jesec 0.9.8-r16 shows a similar loss: the uid is not detected and
`system.api_version` returns an out-of-range value. stickz 7.2 behaves like the
system build.

Both entries are `disabled: true`. The projection no longer offers a disabled
entry even when an earlier run installed it, so an account that selected one
resolves to the system build again. The builds, the `-D` launch rule and the rc
guard stay in place for when ruTorrent support for these builds lands.

ADR 0146 re-enables both offers with ruTorrent 3.10 compatibility patches and guarded 0.16.25 default seeding.

## Amendment 2026-10-24: 0.16.26 log-group guard

Upstream [0.16.26](https://github.com/rakshasa/rtorrent/releases/tag/v0.16.26)
(2026-10-22) removes the remaining cascading log groups, including
`storage_critical`. An unknown group in `log.add_output` is an option-file error
and stops startup. The shipped `.rtorrent.rc.custom` now wraps that output in
`catch`, like the existing `socket_critical` line: older builds still enable
the group, while builds without it continue loading the configuration.

The stock-file refresh recognizes the previous skeleton's SHA-1
`a0d0394d457baeeb1f8b5a341180e111febad8d4`. Only untouched stock files migrate;
customer edits survive, with ADR 0146's fast-exit fallback still available.
The rc template, skeleton `.rtorrent.rc`, token renderer and appended localnet
guard contain no critical log-group outputs and need no further changes.
The existing 0.16 `-D` launch and encoding/IPv4 guards remain applicable.

## Amendment 2026-10-27: Diagnose edited custom rc files before switching

Configure performs a bounded, read-only check before a switch to 0.16.25 or
0.16.26 mutates the selection or stops the client (Refs #1202). A bare
`log.add_output` for `socket_critical` is refused on both versions; one for
`storage_critical` is refused on 0.16.26 only. The response and existing notice
name the group and physical line and ask the customer to wrap it in `catch`.
Comments and already wrapped commands pass. Customer edits remain untouched.

The account-side check reads at most 256 KiB through the existing regular-file
reader; missing, symlinked, unreadable or oversized files retain the existing
startup/rollback path. It does not interpret nested commands or imports and
does not claim full rc validation. Other startup failures keep the existing
rollback message; asynchronous executor output is not exposed by the panel.

## Amendment 2026-12-24: Padding entries get their own names in store builds (Refs #1413)

rTorrent 0.16 refuses a multi-file torrent whose file list repeats a path, and
it does so without a message. A hybrid v1/v2 torrent, which qBittorrent 5.x
creates, carries one padding entry per gap between files. When files have the
same size, those entries share one path (`.pad/<size>`), so the whole torrent
never reached the download list.

The static builds of 0.16.25 and 0.16.26 are now revision `r2`. They carry one
libtorrent patch in `DownloadConstructor::parse_multi_files`: each padding
entry (attribute `p`) gets its own in-memory name, the entry's index appended to
the last path component (`.pad/5` becomes `.pad/5.1`), before the file list is
checked. Upstream's duplicate and prefix check is untouched and sees the
renamed names. Padding entries are never opened, written or resumed, and the
info-hash does not change. Padding rows show the numeric suffix in file lists.
The patch is identical for both versions: `download_constructor.cc` is
byte-identical in 0.16.25 and 0.16.26.

The catalog pins, hosted add-only next to the `r1` files (which stay published):

- 0.16.25: `https://pulsedmedia.com/remote/pkg/rtorrent-0.16.25-static-amd64-r2`,
  SHA-256 `badac632e5d7a44d728dcf97c823dd3c79cf5d2f1058d386810df49f75bd2c20`.
- 0.16.26: `https://pulsedmedia.com/remote/pkg/rtorrent-0.16.26-static-amd64-r2`,
  SHA-256 `18a4a53512c8f383c9a7efd80a93d0ae6cc6ce8982cd80eff7cf3c25bc6d9b7e`.

Each file has its `.Dockerfile`, `.patch`, `.sources.sha256`, `.packages.txt`
and `.BUILD.txt` beside it. The base image is pinned by digest, the upstream
tarballs by their release digests, and the resolved Alpine package versions are
listed. The store reinstalls an entry whose installed hash differs from its
pin, so the pins reach hosts through the normal update.

Consequences measured on the built binaries:

- A torrent with several padding entries that share a path now loads, opens,
  completes and survives a restart. `r1` never listed it.
- A padding entry that shares its name with a real file or directory is still
  refused, as is a repeated real path.
- One shape that `r1` accepted is now refused: a padding entry `x/5` at an
  earlier index than a real file `x/5.1`, because the renamed padding path
  equals the real one.
- Moving the pin back to `r1` hides torrents that rely on the rename while
  `r1` runs. Their session files stay unchanged, and `r2` lists them again.

The patch is removed, with its build step, once an upstream release loads
torrents whose padding entries repeat a path.
