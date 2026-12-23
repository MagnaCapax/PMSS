# ADR 0389: Fixed trusted scheduler exemptions outside the bundled plugin

Date: 2026-12-23
Category: security

## Status
Proposed

## Context
The scheduler's browser-built stop, throttle-name, start and custom-flag commands
are refused on rTorrent 0.16's untrusted RPC path. ADR 0363 established fixed
server-selected commands for operations that need trust. The bundled plugin
must stay unchanged, and 0.9.8 must retain its existing browser commands.

## Options Considered
- Trust browser XML or broaden the daemon allowlist: exposes arbitrary commands
  and violates the existing trust boundary; rejected.
- Add an httprpc mode inside the bundled tree: requires a vendor edit; rejected.
- Deliver a first-party panel page and route modern account copies through the
  guarded compatibility writer (ADR 0287); chosen.

## Decision
Extend ADR 0363's fixed-command rule to `rutorrentSchedulerIgnore.php`, outside
the plugin. Require the existing POST/XHR guard first. Accept `on` and `off`
as comma-joined strings of exact 40-character hexadecimal hashes; validate the
complete selection before loading RPC support. Reject empty items, malformed
types and an empty selection. Two form fields avoid `max_input_vars` truncation
for selections above 500 torrents. No client-selected command or path is accepted.

Load the customer-local XML-RPC bootstrap at file scope from its PHP directory.
Before loading it, enable `ignore_user_abort(true)` and remove PHP's execution
time limit so browser disconnection or its timeout cannot interrupt a restart.
For each torrent, read `d.is_active`; only `0` and `1` authorize further commands.
Stop active torrents, set the throttle name to `NULL` for on or empty for off,
and attempt start whenever stop was sent, including failed/unanswered stops and
name-set failures. Write `d.custom.set sch_ignore` as integer `1` or empty string
only when the name set succeeded. Use separate trusted requests for every command
because a multicall cannot attribute a fault to the name setter.

Continue after failed torrents. Return JSON on success; report HTTP 502 with a
plain failure count on RPC failure, without RPC diagnostics or account paths.
Deliver the page immediately after `scriptsInc.php` in the updater manifest;
this is updater-only delivery, not a guiv allowlist change (ADR 0022). One exact
browser anchor routes `iVersion >= 0x1000` to the page and retains the old body.
The RPC catalog and its ADR 0196 snapshot stay unchanged.

## Consequences
Active torrents require five RPC round trips, paused torrents three. Large
selections can exceed the browser timeout while the server continues applying
them; duration is unmeasured. Restart is attempted, not guaranteed if RPC fails.
Hand-edited stubs without the anchor retain their existing behavior. A routed
stub without the page receives 404 and makes no RPC changes.

Hermetic endpoint, browser and delivery tests cover invalid requests, numbered
hashes, mixed flags, 600 torrents, failure continuation, restart attempts and
repeat-run inode stability. Devbox checks PHP syntax only; execution belongs on
the testing VM/CI. Live acceptance must toggle running and paused torrents both
ways, read custom/throttle/active state, and time a large selection on 0.16;
confirm 0.9.8 behavior separately. These live checks have not run here.

## Security review
The [upstream trust-model release](https://github.com/rakshasa/rtorrent/releases/tag/v0.16.9)
documents the untrusted allowlist. The [CVE-2026-121546 advisory](https://www.vulncheck.com/advisories/rutorrent-before-5.3.20-path-traversal-via-datadir-plugin-symlink-following)
describes symlink-based datadir traversal, illustrating why accepting paths is
unsafe. This endpoint accepts hashes only and limits trusted authority to the
existing account's torrent state. Arbitrary trusted RPC could otherwise expose
files or shell authority as that account. Existing authenticated panel routing
and the POST/XHR guard remain authoritative. No credentials, secret files,
listeners or public names are added; credential separation and secret modes
are unaffected. Responses omit fault details; existing wrapper logging is unchanged.

## References
- [Issue #1209](https://github.com/MagnaCapax/PMSS/issues/1209).
- [ADR 0363](0363-rutorrent-fixed-trusted-delete-action.md).
- [ADR 0287](0287-rutorrent-channel-global-rate-pin.md).
- [ADR 0022](0022-guiv-delivered-customer-files-must-be-self-contained.md).
