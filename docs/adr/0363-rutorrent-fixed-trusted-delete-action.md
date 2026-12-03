# ADR 0363: ruTorrent fixed trusted remove-with-data action

Date: 2026-11-23
Category: security

## Status
Accepted

## Context
rTorrent 0.16 restricts untrusted XML-RPC connections. The erasedata browser
stub sends the delete flag, tied-file deletion and erase as client-built XML
through httprpc's untrusted raw path. The first commands can fail while erase
succeeds, leaving the data behind. The 0.9.x behavior must remain unchanged.

## Options Considered
- Allow-list client XML in httprpc: requires inspecting arbitrary nested RPC
  payloads at a shared trust boundary and expands the scope of that endpoint.
- Send fixed commands from an erasedata-local action: a narrow request contract
  with explicit ordering and no client-selected RPC method names; chosen.
- Trust all raw browser XML: exposes the daemon account's command execution
  authority and is rejected.

## Decision
For `iVersion >= 0x1000`, use the existing JavaScript
`theWebUI.systemInfo.rTorrent.iVersion` exposure to route remove-with-data to
`plugins/erasedata/action.php`. Keep the original browser stub for 0.9.x.
The action uses the same customer-local `php/xmlrpc.php` bootstrap as sibling
plugin endpoints and the existing authenticated account web route.

Accept POST only, and only with the `X-Requested-With: XMLHttpRequest` header that the ruTorrent
browser code sends on same-origin calls: a form post from another site cannot add it without a
preflight, so a request from another site is refused (the action takes form-encoded input, unlike the
`text/xml` RPC mount). Require a nonempty `hash[]` list of exact 40-character hex hashes
and mode `1` or `2`. Validate every hash before any RPC and uppercase it. Load
the server plugin configuration using `eval(getPluginConf('erasedata'))`;
downgrade mode 2 to 1 unless `$enableForceDeletion` permits it. Browser force
selection still requires both `force_delete` and `enableForceDeletion`.

For each hash, issue `d.custom5.set`, `d.delete_tied` and `d.erase` separately
through `rXMLRPCRequest::success(true)`. Stop on any failure, including a failed
flag or tied-file step, so erase never follows a failed flag. A multicall cannot
provide that ordering guarantee because later commands may run after a fault.
Use fixed names and structured parameters only: no client XML, paths, shell
strings or filename interpolation enters this action. Torrent names
remain data handled by the existing erase hook; the cleanup worker's list format
is outside this decision.

Deliver the new action through the skeleton file manifest. Apply the browser
patch through the existing guarded legacy replacement writer during account
maintenance, preserving metadata and repeat-run inode stability. The small
browser patch list sits beside the erasedata RPC patches; ADR 0196's 18-entry
RPC catalog and its snapshot remain unchanged. Refresh only the skeleton
manifest's count/digest snapshot for the added action.

## Consequences
- Remove-with-data works with modern rTorrent without broadening httprpc trust.
- Invalid requests return HTTP 400 or 405; RPC failures return 502 with a generic
  JSON error so the existing UI error callback displays the failure.
- The requests are ordered, not transactional. Earlier selected torrents may
  already be removed when a later one fails; processing stops at that failure.
- There are three RPC round trips per hash. Plain Remove and 0.9.x keep their
  current contracts. No dependencies, credentials, listeners or public names
  are added. Existing account file ownership and authentication remain in force.
- Hermetic endpoint and delivery fixtures cover validation, server force policy,
  fixed trusted methods, failure ordering, POST enforcement and safe publication.
  Execution and live 0.16/0.9.8 deletion checks belong on the testing machine;
  this development checkout checks changed PHP syntax only.

## Security review
The upstream rTorrent release describes the `UNTRUSTED_CONNECTION` boundary.
The ruTorrent CVE-2026-121546 report describes a datadir symlink escape: accepting
client paths can affect files writable by the daemon/web account. This action
accepts hashes instead of paths and does not construct shell commands. Exposure
of a trusted RPC path could otherwise grant shell/file access as that account;
the fixed method set constrains it to deletion of that account's torrents.
No primary or service credentials are read, stored or returned; secret file
modes and credential separation are unaffected. Responses omit filenames and
RPC fault details; existing RPC fault logging remains owned by the wrapper.

## References
- [rTorrent 0.16.9 trust model](https://github.com/rakshasa/rtorrent/releases/tag/v0.16.9).
- [CVE-2026-121546 upstream report](https://github.com/Novik/ruTorrent/issues/3474).
- [ADR 0196](0196-rutorrent-rpc-compatibility-catalog-boundaries.md).
- [ADR 0016](0016-customer-php-tree-separation-from-operator-scripts.md).
