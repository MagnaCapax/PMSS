# ADR 0393: Fixed trusted per-torrent history notification flags

Date: 2026-12-23
Category: security

## Status
Proposed

## Context
The history plugin builds `d.set_custom x-pushbullet` in the browser, so
rTorrent 0.16's untrusted RPC path refuses the toggle. Multi-selection also
reverses the menu labels and reads a separate value for each hash even though
the UI sends only one. These latter defects affect 0.9.8 too. ADR 0363 limits
trusted actions to fixed server-selected commands; ADR 0389 established a
first-party panel endpoint outside the frozen bundled ruTorrent tree.

## Options Considered
- Broaden the daemon allowlist or trust browser XML: expands authority; rejected.
- Add an httprpc override: edits bundled code and depends on plugin load order.
- Deliver a first-party endpoint and two ordered account-copy repairs: chosen.

## Decision
Deliver `rutorrentHistoryNotify.php` beside the scheduler endpoint through the
updater manifest. This is updater-only delivery, with no guiv allowlist change
(ADR 0022). Require the existing POST/XHR guard first. Accept `v` only as the
string `''` or `'1'` and `hashes` as one comma-joined string of exact 40-character
hexadecimal hashes. Reject empty selections, malformed types and any invalid
item before loading RPC support or sending a command.

Load the customer-local `rutorrent/php/xmlrpc.php` at file scope from its own
directory. Send one trusted request containing a fixed `d.custom.set` for each
uppercased hash, the literal key `x-pushbullet` and the validated value. Return
JSON on success, 400 for bad input, 503 for unavailable RPC support and a short
plain 502 on RPC failure. No client command, path or custom-key choice is used.

Apply two exact compatibility rows to account copies (ADR 0287). First correct
multi-selection so on stores `''` and off stores `'1'`; then replace the old
loop with a JSON-response form post using `this.vs[0]` and joined hashes.
Apply this to every rTorrent version. Keep bundled files and the ADR 0196 RPC
catalog unchanged; the existing writer preserves metadata and skips symlinks.

## Consequences
One field avoids `max_input_vars` truncation for large selections. The batch
is not transactional: a fault returns 502 but other hashes may have changed.
Hand-edited or upgraded scripts lacking the exact anchors remain untouched.
A failed endpoint copy followed by a successful browser patch leaves the toggle
unavailable until delivery recovers. Normal delivery places the endpoint first.

Hermetic endpoint and browser tests cover refusals without RPC, fixed trusted
batches, 1,500 hashes, faults, both labels for one and three torrents on both
versions, safe account writes and second-run inode stability. Devbox checks
changed PHP syntax only; execution belongs on the testing VM/CI. Real-browser,
daemon and PHP 7.3 acceptance remain outstanding: mute and unmute one torrent,
then several, and read `d.custom x-pushbullet` for each on 0.16.25 and 0.9.8.

## Security review
The upstream 0.16.9 release documents the untrusted allowlist. The
CVE-2026-121546 datadir advisory describes symlink-based path traversal;
this endpoint accepts hashes only and constructs neither paths nor shell input.
Arbitrary trusted RPC could expose the account's files or shell authority;
the fixed command and key restrict this page to that account's notification flags.
Existing panel authentication and POST/XHR enforcement remain authoritative.
No credentials are read or stored, so primary/service credential separation
and secret file modes are unaffected. No listeners or public names are added.
Replies omit fault diagnostics; existing wrapper logging remains unchanged.

## References
- [Issue #1210](https://github.com/MagnaCapax/PMSS/issues/1210).
- [ADR 0363](0363-rutorrent-fixed-trusted-delete-action.md).
- [ADR 0389](0389-rutorrent-fixed-trusted-scheduler-exemption.md).
- [ADR 0287](0287-rutorrent-channel-global-rate-pin.md).
- [ADR 0022](0022-guiv-delivered-customer-files-must-be-self-contained.md).
- [rTorrent trust model](https://github.com/rakshasa/rtorrent/releases/tag/v0.16.9).
- [CVE-2026-121546 advisory](https://www.vulncheck.com/advisories/rutorrent-before-5.3.20-path-traversal-via-datadir-plugin-symlink-following).
