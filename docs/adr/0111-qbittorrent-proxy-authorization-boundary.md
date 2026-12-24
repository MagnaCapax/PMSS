# ADR 0111: Keep panel Authorization out of qBittorrent

Date: 2026-10-18
Category: security

## Status

Accepted.

## Context

The per-user lighttpd proxy requires panel Basic authentication for the private
qBittorrent URL. Its request header previously reached the backend. qBittorrent
5.2 and later can use that header for its own Basic login, so a different WebUI
password yields an unauthorized response instead of the WebUI login form.
When credentials match, the backend accepts the panel credential without its
own login prompt. The backend can manage the account's torrent data. Forwarding
the account credential also expands its exposure to the app's request handling;
this path does not intentionally log the header or change secret file modes.

The qBittorrent project documents cookie-based WebUI sessions and Basic login
from the `Authorization` header. Its public security page lists no published
advisories at this decision date; this is not a claim that older releases lack
vulnerabilities. The request-header boundary is useful regardless of version.

## Options considered

- Keep forwarding the header: preserves automatic native login but couples two
  credentials and prevents independently configured WebUI logins.
- Document a custom fragment: fixes only accounts that install the override.
- Remove the header only inside the managed qBittorrent proxy rule: retains
  panel authentication while allowing the app to own its login session.

## Decision

Use lighttpd `setenv.set-request-header` with a blank `Authorization` value in
the qBittorrent rule only. Lighttpd documents that a blank value removes the
request header. The existing `auth.require` panel gate stays in place. Other
proxy fragments and their auth behavior remain unchanged.

## Consequences

Native installs whose WebUI credentials match the panel credentials may show
the qBittorrent login form once per WebUI session. A WebUI login that differs
from the panel login now works through the managed URL. The change does not
alter qBittorrent credentials, listener binds, permissions, or logging.
Verify the rendered fragment and a panel-authenticated, separate-credential
WebUI login on a canary host before fleet rollout. Reverting the fragment
restores the old forwarding behavior; it also restores the credential exposure.

## References

- [qBittorrent WebUI API authentication](https://github.com/qbittorrent/qBittorrent/wiki/WebUI-API-%28qBittorrent-4.1%29)
- [qBittorrent Basic authentication](https://github.com/qbittorrent/qBittorrent/wiki/Basic-Authentication-%28%E2%89%A5v5.2.0%29)
- [qBittorrent security page](https://github.com/qbittorrent/qBittorrent/security)
- [lighttpd mod_setenv](https://redmine.lighttpd.net/projects/lighttpd/wiki/Mod_setenv)
- ADR 0009 (per-user proxy ownership) and ADR 0102 (native WebUI credentials)

## Catalog proxy extension (2026-11-01, Refs #1089)

Copyparty, slskd and Scryer also have independent service logins. Their catalog
rows now opt into `stripAuthorization`; the generic proxy rule consumes that
flag with a default of false. This applies the same credential boundary while
retaining the inherited panel Basic-Auth gate. qui keeps its existing forwarding
behavior. Forwarding the panel credential or disabling panel authentication was
rejected: neither is necessary for the app's own login and session cookies.

Copyparty's HTTP/HTTPS scheme conditionals repeat the removal in their header
maps. Lighttpd's [mod_setenv configuration merge](https://github.com/lighttpd/lighttpd1.4/blob/lighttpd-1.4.69/src/mod_setenv.c)
replaces the parent header map when a nested condition sets the same directive;
setting only the scheme there would otherwise restore credential forwarding.
The scheme header continues to come from the trusted-hop request scheme (ADR 0153).

Security review rechecked Copyparty's [browser-session advisory](https://github.com/9001/copyparty/security/advisories/GHSA-rcp6-88mm-9vgf)
and [file/dirkey advisory, CVE-2026-70657](https://github.com/9001/copyparty/security/advisories/GHSA-x5pq-m9p8-f4vx).
These cover browser script execution and unintended file access. The upstream
[slskd](https://github.com/slskd/slskd/security) and
[Scryer](https://github.com/scryer-media/scryer/security) security pages showed no
published advisories at review time; that does not establish absence of CVEs.
Known exposure paths include app web/API actions, shared files, slskd's peer
listener and Scryer's configured download/indexer integrations. A leaked app
login exposes app data and actions under the account UID; leaking the forwarded
primary credential could additionally expose the panel and account shell access.

Source review confirms service passwords remain separately generated random
values in mode-0600 account files outside the web root. This change adds no
credential logging, secret storage, listener, DNS name or public route. Existing
loopback web binds, URL prefixes, cookie handling and validation remain intact.
Normal managed-fragment refresh applies the change without rotating app logins.
Regression fixtures cover each catalog route and both Copyparty scheme maps.
Before rollout, verify rejected requests without panel credentials and a
panel-authenticated login with a distinct app password on a testing host; no
runtime or dry-run probe was executed on the dev box. Rollback removes the three
catalog flags, restoring the previous forwarding behavior and exposure.

## Bearer catalog routes (2026-11-08, Refs #1241)

The 2026-11-01 extension assumed each catalog app keeps its session in cookies.
Scryer does not. Its web client sends `Authorization: Bearer <token>` on every
GraphQL call after sign-in and keeps the token in browser storage
([urql-client.ts](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/apps/scryer-web/lib/graphql/urql-client.ts),
[auth-session-persistence.ts](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/apps/scryer-web/lib/utils/auth-session-persistence.ts)).
A request carries one `Authorization` header, so the token replaces the
browser's cached panel Basic credential and the inherited `auth.require` gate
answers 401 before the proxy. The unconditional strip would also remove the
token from any request that did pass. Measured on a throwaway account
(Scryer 0.21.17, lighttpd 1.4.59): sign-in succeeded, the first-run password
change and every later call got the panel's 401, and the app fell back to its
sign-in page; the same steps through an SSH tunnel to the loopback port worked.

Options considered:

- Keep the gate: the app stays unusable at its panel address.
- Gate only requests without a Bearer header: the condition is a header the
  client chooses, so it exposes the same surface as no gate and adds a failure
  mode.
- Keep the gate and run Scryer with `SCRYER_AUTH_ENABLED=false`: rejected.
  Scryer listens on TCP loopback only (no Unix socket in 0.21.17), and every
  account on a node shares loopback, so other accounts would reach it with no
  login at all.
- Panel session cookie (ADR 0053): opt-in and off by default, and a cookie-only
  gate for Bearer calls is the OpenClaw design (ADR 0087, #1229). It leaves
  default accounts without a working path.
- Drop the panel gate on this path and remove only a Basic header: chosen.

Decision: catalog rows may set `bearerAuthorization`. The generic rule then
renders `auth.require = ()` and a nested `$REQUEST_HEADER["Authorization"] =~
"^Basic "` condition that blanks the header. A cached panel credential never
reaches the app; the app's Bearer token does. Scryer was the only such row
until slskd joined it on 2026-12-24 ([slskd Bearer route](#slskd-bearer-route-2026-12-24-refs-1259)).
Copyparty keeps the gate and the unconditional strip byte for byte,
and qui is unchanged. The construct is already used by the OpenClaw proxy and
requires lighttpd 1.4.46, below the Debian 10 floor (1.4.53). If a Bearer row
ever sets `forwardedProtoHeader`, its scheme maps replace this header map and
must repeat the Basic-only removal.

Security consequences, stated plainly: Scryer's own login becomes the only gate
for `/user-<user>/scryer/` from the internet. The trailing-slash redirect stays
behind the panel gate. Unauthenticated requests reach the router described in
[Scryer Bearer route: exposure corrections](#scryer-bearer-route-exposure-corrections-2026-12-01-refs-1241).
Scryer answers an invalid Bearer token and any non-Bearer scheme
with 401 and never falls back to an anonymous actor
([middleware.rs](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/crates/scryer/src/middleware.rs)).
Before this change every other account on the node could already reach the
loopback port without the panel gate, so Scryer's login was already the only
barrier against co-tenants; this adds internet reachability of that login.
PMSS renders `SCRYER_AUTH_ENABLED=true` and `SCRYER_DISABLE_DEFAULT_ADMIN=true`
and seeds a 48-hex-character random temporary password that Scryer requires the
owner to replace at first sign-in. Scryer limits sign-in to 5 attempts per
60 seconds per client key and 20 failures per 300 seconds per principal
([rate_limit.rs](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/crates/scryer/src/rate_limit.rs)).
Behind lighttpd every request arrives from 127.0.0.1 and no trusted proxy is
configured, so the per-key bucket is shared per instance: guessing stays slow,
but a stranger can hold the owner's sign-in in that bucket while guessing.
Trusting forwarded addresses was not configured, because a client-supplied
`X-Forwarded-For` would then let a guesser rotate the key. This lockout risk is
accepted; its extent is corrected in
[Scryer Bearer route: exposure corrections](#scryer-bearer-route-exposure-corrections-2026-12-01-refs-1241).
Scryer's
[security page](https://github.com/scryer-media/scryer/security) listed no
advisories on 2026-11-08, and its security policy targets fixes at the latest
published release, patching older ones only when warranted. The 0.21.17 pin is
already behind upstream (0.21.24 and 0.22.x exist), and without the panel gate
a stale pin is internet-facing, so keeping the pin current matters more than
before. A pin bump must re-run the first-run journey through the panel address:
from 0.21.23 a fresh instance asks for an in-app authentication choice (#1237),
and without the panel gate the first visitor must not be able to answer it with
"no authentication". A comment at the pin in `scripts/lib/update/apps/scryer.php`
points back here.

Verification is the browser journey, not the rendered rule: sign in through
the panel address, finish the first-run password change, reload, load an
authenticated page, go to the panel and back. Rollback removes the row flag;
the next managed-fragment refresh restores the gate on each node.

### Pin-bump credential verification (2026-11-18, Refs #1242)

Status: Proposed.

The pre-bump first-run journey on a testing host also confirms that Scryer
creates its database at the catalog's `credentialStore` path and, after forcing
a repair on the started instance (for example by changing `scryer.pw` to mode
0644), the saved Login remains byte-identical and still signs in before the
owner changes it in-app (ADR 0101).

## Copyparty and qui: measured, no Bearer (2026-11-23, Refs #1260)

The `bearerAuthorization` flag is only for a client with a measured Bearer use.
The Scryer row carried it alone until slskd met that bar (2026-12-24, below). A source read of the pinned releases
(Copyparty 1.20.26, qui 1.32.0; no browser capture) found both web clients
cookie-only. Copyparty's upload scripts set only `Content-Type` and `X-Up2k-*`
headers, its session is the `cppwd` cookie, and the server parses `Authorization`
as Basic in `HttpCli.run()` (first 100 KB of `httpcli.py` read; no `bearer` string there). qui's `web/src/lib/api.ts` sets no `Authorization` header and
sends cookies (`credentials: "include"`); its API clients use `X-API-Key`.
Neither row gets the flag: it would drop the panel gate on that route and leave
the app's own login as the only barrier. Re-run this check on a pin bump of
either app, and before any change here run a post-sign-in request at the panel
address on the new pin.

## Scryer Bearer route: exposure corrections (2026-12-01, Refs #1241)

Status: Proposed.

These corrections describe the pinned 0.21.17 release from upstream source;
the rate-limit outcomes below were not run live. They amend the exposure
record above without changing the proxy, app configuration or version pin.

1. The whole web router is reachable without the panel gate
   ([main.rs](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/crates/scryer/src/main.rs)):

   - No login check: `/health`, `/health/ready`, web UI assets,
     `/images/titles/{title_id}/{kind}/{variant}` and
     `/images/media/{token}/{variant}`.
   - App credential: `/graphql` and `/graphql/ws` use app authentication,
     except operations Scryer allows without a user, such as sign-in and first
     run. The Sonarr/Radarr-compatible API under `/compat/` uses an API key;
     `/metrics` uses an API key and is mounted outside the HTTP rate limiter;
     `/backups/{filename}/download` uses a ticket;
     `/api/media-server-avatars/…` and `/api/indexer-search/artifacts` require
     a full signed-in session.
   - Own checks, not audited here: `/oauth/…`,
     `/.well-known/oauth-authorization-server` and `/authless-client`.

2. Each HTTP GraphQL operation is charged to an address key before
   authentication. With no trusted proxy configured, all callers behind
   lighttpd, and other accounts on loopback, share that key. Defaults per
   60 seconds are sign-in 5, mutation 120, search 30 and other API 300;
   environment settings can tune them, but PMSS sets none. A sustained
   unauthenticated flood therefore gets signed-in HTTP GraphQL requests of
   the same class refused. This is an availability exposure; other accounts
   already had this reach over loopback. This is source-derived, not run live
   ([middleware.rs](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/crates/scryer/src/middleware.rs),
   [rate_limit.rs](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/crates/scryer/src/rate_limit.rs),
   [rate_limit_proxy_policy.rs](https://github.com/scryer-media/scryer/blob/scryer-v0.21.17/crates/scryer-application/src/rate_limit_proxy_policy.rs)).

3. A held sign-in bucket refuses a correct password. A second bucket counts
   failed sign-ins per submitted name (20 per 300 seconds), independent of
   address and checked before the password. PMSS sets that name to the account
   name visible in the URL. The proxy cannot remove this lockout. These are
   source-derived outcomes from the middleware and rate-limit sources above,
   not a live lockout canary.

4. No loopback address is trusted as a proxy. Trusting one lets any direct
   local client, including other accounts, choose its own address key through
   its supplied forwarded-address header. This scopes the forwarded-address
   rationale above to local clients. The per-name failure bucket limits
   password guessing either way.

5. The first published release with the first-run authentication choice is
   0.21.23 (new databases only; no 0.21.22 release is listed). A bump to it or
   later depends on #1237. No upstream advisory was listed on 2026-11-30 on the
   [security page](https://github.com/scryer-media/scryer/security). The
   [0.23.0 release notes](https://github.com/scryer-media/scryer/releases/tag/scryer-v0.23.0)
   (2026-11-22) carry a Security section with SQLite and plugin-runtime updates
   past published vulnerabilities. An advisory or such a section is grounds
   for that bump.

6. `bearerAuthorization` belongs together with `stripAuthorization`. Alone,
   the flag drops the panel gate and removes no header, so a cached panel
   Basic credential reaches the app. With `forwardedProtoHeader` added, the
   current scheme maps blank every `Authorization` header, the app's token
   included (`scripts/lib/lighttpd/proxyRule.php`). Scryer and, from
   2026-12-24, slskd are the Bearer catalog rows; Copyparty retains the panel
   gate and unconditional strip, and qui retains its existing forwarding behavior.

7. For session-cookie panel accounts (ADR 0053), Bearer delegation is read
   from `scripts/lib/lighttpd/panelSessionGate.lua`: any non-empty
   `Authorization` delegates to lighttpd's authentication path, where the
   Scryer route drops the panel gate. No browser journey on such an account
   is recorded.

## slskd Bearer route (2026-12-24, Refs #1259)

slskd's web client attaches `Authorization: Bearer <jwt>` to every API request
after sign-in unless passthrough mode is on
([api.js](https://github.com/slskd/slskd/blob/0.26.1/src/web/src/lib/api.js)),
and its SignalR hub client hands the same token to `accessTokenFactory`
([hubFactory.js](https://github.com/slskd/slskd/blob/0.26.1/src/web/src/lib/hubFactory.js)).
Behind the panel gate the token met the panel's 401, so sign-in succeeded, the
post-login session check failed, the hub never connected, and the app fell back
to its sign-in page or showed "Lost connection"; the SSH tunnel to the loopback
port was the only working route (#1089, #1259).
That is the measured Bearer use the flag requires, so the slskd row now sets
`bearerAuthorization` next to `stripAuthorization`. It renders the same rule as
Scryer's: no panel gate on `/user-<user>/slskd/`, a panel Basic header removed,
the trailing-slash redirect still gated.

Options considered, besides the ones rejected for Scryer above:

- Keep the gate: the listed app stays broken at its listed address.
- Turn slskd's login off behind the gate and serve it on a per-account socket:
  rejected. slskd 0.26.1 always binds its TCP listener and adds a socket next to
  it ([Program.cs](https://github.com/slskd/slskd/blob/0.26.1/src/slskd/Program.cs)
  `UseKestrel`), so a login-free slskd would be open to every account on the node.
- Pin `metrics.enabled: false` and `feature.swagger: false` in the managed YAML:
  not done here. Any change to the rendered `slskd.yml` fails the bootstrap's
  byte compare and draws a new web password on every enabled account (ADR 0101),
  while the flag alone leaves `slskd.yml` byte for byte as it was. The pins
  would guard only keys the owner writes into a mode-600 file.

Security consequences, stated plainly:

- slskd's own login is the only gate for the path from the internet. Other
  accounts on the node could already reach the loopback port without the panel
  gate; this adds internet reach of the same login.
- slskd has no sign-in lockout or rate limit. `SessionController.Login`
  compares the configured name and password and answers a JWT or 401, and
  `Program.cs` adds no rate limiter. Guessing is bounded only by the secret:
  PMSS renders a password of 24 random bytes (48 hex characters,
  `etc/skel/www/toggleAppRuntime.php`) and the user name is the account name
  shown in the URL. Scryer's lockout analysis does not carry over: no stranger
  can hold the owner's sign-in, and nothing slows a guesser.
- Routes served without a token: `GET api/v0/session/enabled` and the login
  `POST` (the only two `[AllowAnonymous]` actions among the 0.26.1
  controllers), `/health`, and the static web UI. All five hubs and the other
  controllers carry `[Authorize]`. slskd registers no fallback authorization
  policy, so a future action without the attribute would be anonymous.
- The hub token travels in the query string. A browser cannot set
  `Authorization` on WebSocket or Server-Sent Events requests, so SignalR sends
  the JWT as `access_token` for those transports and slskd reads it there on
  `/hub` paths. The full request line, token included, is written to two logs:
  the account's own lighttpd access log, capped at 30 days (ADR 0337), and the
  host's nginx access log, which ADR 0337 does not cover and which follows the
  Debian packaging stanza (daily, 14 generations, created `0640 www-data adm`).
  A logged token is usable until slskd next starts (it draws a new signing key
  at each start) or for its lifetime, 7 days by default. Removing query-string
  credentials from the host log is a separate platform change.
- The owner file `~/.config/slskd/slskd.env` is the owner's own input. The
  launcher sources it only when it is a regular file owned by the account at
  mode 600 that parses as shell. Keys the managed YAML leaves unset pass
  through, including `SLSKD_METRICS` (`/metrics`, default credentials
  `slskd:slskd`), `SLSKD_METRICS_NO_AUTH`, `SLSKD_SWAGGER` (`/swagger`, no
  authorization), `SLSKD_API_KEY` (an Administrator-role key with no expiry),
  the JWT key and lifetime, remote configuration and remote file management.
  The panel gate fenced these; now only slskd's own checks do. The managed YAML
  keeps `web.authentication.disabled: false`, and YAML outranks the
  environment, but YAML cannot cancel an owner-set API key or signing key.
- The pin is internet-facing. At 0.26.1 it is one release behind 0.26.2, and
  slskd's [security page](https://github.com/slskd/slskd/security) listed no
  advisories when this was decided, which is not proof that none exist. A pin
  bump re-runs this anonymous-surface audit from the new tag's source
  (`SessionController`, `Program.cs`, `docs/config.md`) and the journey below;
  a comment at the pin in `scripts/lib/update/apps/slskd.php` points here. The
  0.26.2 bump is its own change.

Verification is a browser journey at the panel address on a testing host, for
a fresh account and for an account still on the old rule after the canonical
update: sign in, a live hub with no "Lost connection" banner, reload, a panel
round trip, a junk Bearer answered by slskd's own 401 rather than the panel
realm, and the panel root and other app paths still at the panel's 401.
Rollback removes the row flag; the next managed-fragment refresh restores the
gate on each node.
