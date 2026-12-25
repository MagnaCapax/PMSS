# ADR 0403: Recreate files uses Force recheck on rTorrent 0.16

Date: 2026-12-25
Category: architecture

## Status
Proposed

## Context
"Recreate files" in the ruTorrent torrent menu runs the core stub `createqueued` in
`js/rtorrent.js`. For each torrent it builds an `f.multicall` whose sub-commands are
`f.set_create_queued=0` and `f.set_resize_queued=0`, and the browser sends that XML
over the untrusted channel. rTorrent 0.16 refuses the two setters there: they are
registered and are not on the untrusted safe list (`src/command_file.cc` at v0.16.25
and v0.16.32). Measured on a real 0.16.25 daemon with a seeder (the 2026-12-24
investigation on #1211): the setters sent as a trusted call and followed by Start
leave a 0-byte file and an inactive torrent, the same as Start alone, while Force
recheck followed by Start restores the file byte for byte. ADR 0287 patches account
copies through first-party rows and leaves bundled vendor sources unchanged.

## Options Considered
- A trusted fixed-command route (an httprpc case or a first-party panel page, as ADR
  0363, 0389 and 0393 do for other actions): the call is accepted, and it restores
  nothing that Start does not; rejected.
- Hide the menu entry on 0.16: same size, drops a familiar action; rejected.
- Send the entry down the existing Force recheck path on 0.16: chosen.

## Decision
One row in the first-party replacement list, for account copies of `js/webui.js`,
replaces `this.perform("createqueued");` with
`this.perform(theWebUI.systemInfo.rTorrent.iVersion >= 0x1000 ? "recheck" : "createqueued");`.
`0x1000` is rTorrent 0.16 and later, the same test `plugins/httprpc/action.php` uses
for its trusted calls. There is no new endpoint, no new trusted call, and the bundled
files and the ADR 0196 RPC catalog stay unchanged. The existing writer preserves
metadata and skips symlinks.

## Consequences
On 0.16 the entry re-hashes the whole torrent, the load of the neighbouring Force
recheck entry, and a torrent with missing data still needs Start; the file then
comes back from peers. 0.9.x sends the same request as before. A copy without the
exact anchor is left alone. With the httprpc plugin disabled the click behaves like
Force recheck does in that configuration. Real-browser acceptance on a 0.16.25 and
a 0.9.8 account is outstanding.

## References
- [Issue #1211](https://github.com/MagnaCapax/PMSS/issues/1211).
- [ADR 0287](0287-rutorrent-channel-global-rate-pin.md).
- [ADR 0196](0196-rutorrent-rpc-compatibility-catalog-boundaries.md).
- [ADR 0146](0146-rtorrent-store-default-and-fast-exit-fallback.md).
