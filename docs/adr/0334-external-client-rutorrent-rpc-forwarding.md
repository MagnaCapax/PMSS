# ADR 0334: Owner-authenticated external ruTorrent RPC forwarding

Date: 2026-11-23
Category: security

## Status

Accepted; runtime verification pending. Delivery over an existing account through two
full updates (PHP 7.3 included) and isolation between separate accounts have no
recorded run yet; the trust rule for the bundled ruTorrent tree is open as #1264.

## Context

The rTorrent store default in ADR 0146 uses the trusted/untrusted SCGI model
introduced in 0.16.9. The rpc plugin and httprpc raw branch forward client XML
as untrusted, rejecting external clients' `system.hostname` checks and
`load.start`/`load.raw_start` additions. System 0.9.8 builds have no such filter
and must retain their existing request bytes.

The panel Basic password is also the account system password. Every account
has a login shell: its credential holder can already run commands as that UID.
Browser requests and release labels built by external clients still must not
become trusted command syntax. In 0.16.25 an unquoted load argument containing
whitespace can discard that argument and every later argument.

## Options Considered

- Trust either raw door unconditionally: exposes browser-driven requests and
  all command families; rejected.
- Inspect only a method name: misses nested calls and executable load arguments;
  rejected.
- Share a sender predicate and a parsed, fixed-method/value policy: chosen.
  Other requests keep the exact legacy untrusted send.

## Decision

Both doors use `php/pmssRpcForward.php`, wholly inside the customer tree
(ADR 0016). A missing helper or companion module, unavailable XML parser,
exception or parsing doubt falls back to the original body with `trusted=false`.
Response handling and the rpc door's existing execute/import rejection remain
intact. No other doors change.

Before XML inspection, require POST, the web server's own record of a Basic
login (`AUTH_TYPE=Basic`), `REMOTE_USER` equal to the effective account UID's
name, exactly `text/xml` without parameters, no Origin or Sec-Fetch-* header,
no `pmss_panel_session` cookie (the marker in `panelSessionStore.php`) and no
`PMSS_PANEL_AUTH` variable (set by the panel session gate). The web server
remains the authentication authority: an Authorization header or a PHP_AUTH_*
value is client-chosen and never counts as evidence. Only then read the
version: the cached `rTorrentSettings::get()->iVersion` when it is 0.16 or
newer, otherwise one untrusted `system.client_version` question to the daemon
(0.16 allows that getter untrusted; an account whose panel was never opened has
no cached version). Trust requires `iVersion >= 0x1000`; older builds and any
unreadable answer keep the original bytes.

Parse a methodCall or system.multicall, rejecting DTDs/entities, namespaces,
attributes, duplicate members, unsupported types and ambiguous structures.
Disable entity loading and network access, bound decoded nesting, and restore
libxml state. Rebuild trusted XML from parsed values. Each multicall member
must put methodName before params and independently qualify. Nested
system.multicall is outside the policy.

Use explicit getter names for d/t/f/p/system, including hostname and client/API
versions, plus the eight standard load variants. Never trust a namespace prefix.
Getter multicall wrappers accept only argument-free fixed getter expressions.
Unknown methods, mutators, filters, execute families, import/try_import and Lua
remain untrusted.

Loads require an empty target and a string source (base64 is also accepted for
raw loads). Trailing strings may name only directory, custom/custom1–5 and
priority setters. Parse literal argument lists, reject every dollar sign and
control byte, enforce setter arity, and rebuild each value inside double quotes
with backslash/quote escaping. Backticks remain literal; no shell is started.
Unquoted semicolons, incomplete quotes/escapes and extra commands fail promotion.
`d.directory.set` requires an absolute home-contained path without dot segments
and with existing ancestors resolving inside the home. Missing descendants
are allowed; dangling and outward symlinks are refused.

Deliver all four customer modules through `pmssUserUpdateFiles()`. Append exact
include/send replacements for both doors to the compatibility catalog. Publish
these new entries through `pmssWriteManagedFile()` with existing mode/owner/group
and a checked write result. The legacy patch writer's result contract stays
unchanged, and the existing entries keep their order: the new ones are appended.
The four appended entries, their anchors and the skeleton reconstruction are
checked separately.

## Threat Model and Consequences

Upstream documents XML-RPC as capable of executing commands with the rTorrent
UID's privileges. A compromised external client's account password already
exposes that account's SSH, panel, files and processes; this grants no root or
cross-account capability. Browser ambient Basic credentials, session-only
requests, mixed multicalls and client-controlled release text must not gain
trust implicitly. Modern browser scripts cannot remove Fetch headers; older
browsers remain subject to the content-type, Origin and cookie checks.

Security-history review included ruTorrent's datadir symlink escape,
CVE-2026-121546, and its upstream fix. Existing directory ancestors are resolved
here for the same reason. An account can still race its own links; PHP and
rTorrent run as that account, whose shell already has that filesystem authority.
The directory check is not a new OS sandbox.

No credentials are stored/generated or copied from primary to service storage.
No new logs contain passwords, Authorization headers or request bodies; existing
optional ruTorrent RPC logging is unchanged. Secret-file permissions, listeners,
public names, certificates and routes do not change. Account isolation continues
to depend on per-user PHP/rTorrent and the hardened updater writer boundaries.

Unsupported clients keep the existing untrusted behavior and may still receive
filter errors. Removing or omitting the helper restores that behavior. Delivery
needs no restart or replacement of customer configuration.

Hermetic tests cover sender refusals, old-version byte retention, method and
multicall rejection, spaced labels, dollar signs, quotes/backticks, directory and
symlink escapes, partial delivery, metadata and idempotence. Run them on the
testing machine. Devbox validation is changed-file `php -l` only; real external
clients and 0.9.8/0.16.25 SCGI checks remain deployment follow-up.

## References

- [Upstream XML-RPC privilege warning](https://github.com/rakshasa/rtorrent-doc/blob/master/RPC-Setup-XMLRPC.md)
- [rTorrent 0.16.9 trust model](https://github.com/rakshasa/rtorrent/releases/tag/v0.16.9)
- [0.16.25 command parser](https://github.com/rakshasa/rtorrent/blob/v0.16.25/src/rpc/parse_commands.cc)
- [0.16.25 literal parser](https://github.com/rakshasa/rtorrent/blob/v0.16.25/src/rpc/parse.cc)
- [CVE-2026-121546 upstream symlink fix](https://github.com/Novik/ruTorrent/commit/2059ff12464b2ce14fd0f53df8d6b19fb6b8a5eb)
- ADRs 0016, 0053 and 0146.
