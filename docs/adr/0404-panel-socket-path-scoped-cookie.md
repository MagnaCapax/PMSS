# ADR 0404: Socket routes in the panel zone accept a path-scoped cookie issued behind the panel login

Date: 2026-12-25
Category: security

## Status

Proposed

## Context

The Pikkumies socket at `/user-<account>/pikkumies/ws` belongs to the account's
panel Basic-auth zone. Browser page scripts have no control over the Basic
Authorization header on a WebSocket upgrade, so an otherwise signed-in page
can receive 401. The pinned server upgrades before checking its application
token. Removing the panel gate would expose that upgrade (ADR 0087).

## Options Considered

- Exempt the socket from `auth.require`: rejected because the pinned server
  upgrades before checking a token. The panel boundary must remain.
- Default the full panel session login: expands an opt-in policy (ADR 0053).
- Change transport: requires changing the pinned client and server contract.
- Add a cookie scoped to the socket, issued by the authenticated launcher:
  preserves the panel zone and existing transport.

## Decision

The panel zone stays unchanged. After the launcher's application-token mint,
the customer-tree helper issues a separate random 256-bit socket id. The id
itself and creation time are stored as `<64 hex>=<unix seconds>` in the
account-owned `~/.lighttpd/pikkumies-socket` (0600), at the same trust level as
the existing panel-session records. Debian 11's lighttpd 1.4.59 has no `lighty.c`
table or hashing helpers in mod_magnet. The gate therefore uses pure Lua to
compare all 64 bytes, accumulating squared byte differences without early exit
or secret-string equality after checking lengths. It works with both the
`lighty.env`/`lighty.request` and `lighty.r.req_attr`/`lighty.r.req_header` APIs.
Each open creates a fresh record, retaining the newest eight and
pruning expired records. The cookie is `pmss_pikkumies_socket`, with
`Secure; HttpOnly; SameSite=Lax; Path=/user-<account>/pikkumies/ws`, no Domain,
and an eight-hour absolute lifetime. The socket id never goes in a URL.

Configuration generation deploys `pikkumiesSocketGate.lua` with the shared
account gate writer before referencing it. Only a successful deployment and a
loadable `mod_magnet` enable an exact-path block with `auth.extern-authn` and
`magnet.attract-raw-url-to`; `mod_magnet` precedes `mod_auth`. The gate sets
`REMOTE_USER` only for a matching unexpired record and removes its cookie from
the forwarded request where the lighttpd release allows rewriting request
headers (1.4.59 does not; the cookie then reaches only the account's own UI
process, which ignores it). All faults decline the cookie and let Basic proceed.
Issuance or deployment failure likewise preserves today's Basic behavior.
The full panel-session block, when emitted, takes precedence: no second magnet
assignment overrides it. Password changes and simplified-UI stop revoke the
record file, even when no UI process is running. Password-change revocation
uses the same validated account-path runner as the account-file writer, without
a PTY; it must work even when `/dev/pts` is unavailable. Removal failure emits
a diagnostic on stderr while credential synchronization keeps its existing result.

## Security Review

The socket id is independent of the primary account password and application
token. No plaintext primary credential, new listener, public name or certificate
is introduced. Record ids are private to the account (0600); exposure of the file
exposes its live bearers, just as exposure of the existing panel-session file
does. Cookie values are neither logged nor passed to the backend. A stolen
bearer can admit its holder to this account's agent socket until expiry/revocation,
potentially exercising account-level
agent authority; it cannot authenticate SSH or other panel/WebDAV paths and
does not grant root. Path attributes alone are insufficient: both the rendered
condition and the gate enforce the exact path, rejecting suffixes and neighbours.
Duplicate cookie names, future dates, oversized/unreadable records and internal
faults leave `REMOTE_USER` unset. Basic credentials are still cleared before proxying.

Review of lighttpd's [CVE-2015-3200 authentication log injection](https://security-tracker.debian.org/tracker/CVE-2015-3200)
reinforces keeping credentials out of diagnostics. The upstream
[1.4.80 security notes](https://www.lighttpd.net/2025/08/13/1.4.80/)
cover HTTP/2 reset resource exhaustion (CVE-2025-8671); this cookie gate is not
a transport-level mitigation. Reads remain bounded and no network work is
added to the magnet callback. HTTP header parsing and the existing Basic policy
remain lighttpd's responsibility.

## Consequences

Accounts without session login now load `mod_magnet` for the Pikkumies mount
when its prerequisites pass, amending ADR 0053's byte-identical-off invariant.
There is one more credential record to expire and revoke. Hosts missing the
module or a successful deployment retain their original config bytes and Basic
authentication. Retire this separate mechanism when full panel session login
covers these sockets by default.

Renderer, Lua execution, launcher and revocation tests cover the boundaries.
The execution stub exposes no `lighty.c`, covers both request APIs, and rejects
last-character mismatches and short/long cookies while containing read/compare
faults. The machine test checks actual record removal and exact preservation of
the other account's record. A live loopback lighttpd test exercises an actual
WebSocket 101, Basic fallback
and neighbouring-zone 401s. These run on the testing VM/CI; devbox validation is
changed-file PHP syntax only. No live-host deployment was performed here.

## References

- GH #1326: Pikkumies socket authentication.
- ADR 0016: customer PHP remains inside the customer tree.
- ADR 0053: opt-in panel session login.
- ADR 0087: agent routes retain the panel authentication boundary.
- ADR 0128: Pikkumies account web UIs.
