# ADR 0111: Keep panel Authorization out of qBittorrent

Date: 2026-10-18
Category: security

## Status

Proposed (session-expiry amendment, Refs #1259; earlier decisions remain in force).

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

Superseded on 2026-12-24 by [the maintainer ruling](#panel-login-stays-on-every-catalog-route-2026-12-24-maintainer-ruling) and [Bearer catalog routes behind the panel login](#bearer-catalog-routes-behind-the-panel-login-2026-12-24-refs-1259-1241-1452): the decision below dropped the panel gate and no longer stands. The record is kept as it was.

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
reaches the app; the app's Bearer token does. Scryer is the only such row.
Copyparty and slskd keep the gate and the unconditional strip byte for byte,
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

The `bearerAuthorization` flag is only for a client with a measured Bearer use,
and the Scryer row alone carries it. A source read of the pinned releases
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

Status: Proposed. Superseded in part on 2026-12-24: the route is behind the panel gate again (see the sections of that date), so the exposure to the internet that these corrections describe no longer exists for Scryer.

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
   included (`scripts/lib/lighttpd/proxyRule.php`). Scryer is currently the
   only Bearer catalog row; Copyparty and slskd retain the panel gate and
   unconditional strip, and qui retains its existing forwarding behavior.

7. For session-cookie panel accounts (ADR 0053), Bearer delegation is read
   from `scripts/lib/lighttpd/panelSessionGate.lua`: any non-empty
   `Authorization` delegates to lighttpd's authentication path, where the
   Scryer route drops the panel gate. No browser journey on such an account
   is recorded.

## Panel login stays on every catalog route (2026-12-24, maintainer ruling)

The 2026-12-24 slskd change (Refs #1259) set `bearerAuthorization` on the slskd
row, which dropped the panel login from `/user-<user>/slskd/`. The maintainer
ruled on it, 2026-12-24T08:45:32Z (the timestamp of his Telegram message), verbatim: "Exactly, you broke it. The ADR is
everything is under user's panel and behind that login. You broke it completely.
The ADR should exist. You're simply ignoring it. We investigate, we yoga and make
lessons, make stuff findable, cross-linked, etc., and correct stuff."

Decision, from that ruling:

- A catalog or managed route may not drop the panel login. Every account app
  sits under the account's panel address and behind the panel login; an app's
  own login is a second gate behind it, never a replacement for it. A row flag
  that renders `auth.require = ()` for a route is not an allowed shape.
- The slskd change of 2026-12-24 (Refs #1259) was reverted on the same day.
- The Bearer catalog route decision of 2026-11-08 (Refs #1241, above) is
  superseded by this ruling, and so is the exposure analysis that rested on
  "no panel gate" (the sections of 2026-11-23 and 2026-12-01). Its reasoning
  (the panel session cookie of ADR 0053 is opt-in and leaves default accounts
  without a working path) describes a gap to close inside the gate, not a
  reason to remove the gate. The compliant shape already existed: the OpenClaw
  rule of ADR 0087 (amendment 2026-11-05, Refs #1229) keeps `auth.require`,
  refuses a Bearer request that lacks the panel session cookie, and lets a
  Bearer request pass for a user who is signed in to the panel. The section
  below applies it to the catalog rows.

## Bearer catalog routes behind the panel login (2026-12-24, Refs #1259, #1241, #1452)

Decision. A catalog row that sets `bearerAuthorization` (Scryer and slskd) keeps
the zone's `auth.require` and renders the shape of the ADR 0087 amendment
(`scripts/lib/lighttpd/proxyRule.php`):

- No route of a catalog row renders `auth.require = ()`.
- A `Basic ` header is removed after authentication, so the panel credential
  never reaches the app.
- A request with `Authorization: Bearer` and no `pmss_panel_session` cookie is
  refused with 403 by mod_access, before mod_auth, so the browser gets no Basic
  challenge and no password prompt. The cookie only skips that refusal; the gate
  still verifies the session, and a forged, expired or other account's cookie
  receives 401 with a Bearer challenge from the gate (session-expiry amendment below).
- A browser navigation (`Accept: text/html`) without the cookie gets a 302 to
  `/user-<user>/panelSessionLogin.php?return=/user-<user>/<app>/`. The gate
  also redirects GET/HEAD HTML requests with no live session on these app paths,
  including cached Basic credentials. The gate's return target is the escaped
  path without its query; the fragment's cookie-less redirect has a fixed target.
  The code is 302 because a 301 would stay in the browser's cache after sign-in.
- The app's own login stays behind the panel login as a second gate.

Account path. A default account has no session cookie, and nothing in the panel
or the CLIs sets `panelSessionLogin` (ADR 0053 left it as an operator-set key).
`pmssToggleAppPrepare` therefore calls `pmssToggleAppSessionLoginEnsure`: for a
row with the flag, on a host where `mod_magnet` loads, it writes
`panelSessionLogin: true` for that account into the root store, once, through
`UserConfigStore::setValue` (a whole-record write by the provisioning side
replaces the record, and the next stage run sets the key again). The key alone changes
nothing: the account's lighttpd config carries the session gate only once it is rendered
with the key, and no watchdog pass renders it for this change (`checkLighttpdInstances`
renders only for a missing config, the Docker proxy marker and persistent nginx 502s).
The stage therefore renders it right after the write, through
`pmssLighttpdWatchdogConfigRefresh` with `--strict --keep-identical` (ADR 0407), and the lighttpd
watchdog's "config newer than process" restart then loads it within the minute. When
the render fails the key is put back, so the store never says on while the config says
off, and the next stage run does both again. A failed gate copy is an incomplete
render after main-config and php.ini work. Keeping identical configs prevents
these retries from republishing unchanged bytes and restarting the web server.
ADR 0213, Decision 4: the account's own enable marker only switches on
its own app and, with it, its own panel's sign-in form; the value written is a
constant and the store sits outside the home. ADR 0053 is unchanged: cookie OR
Basic, API clients keep Basic, the setting stays on when the app is turned off,
and an operator who switches it off finds the stage turning it on again while a
Bearer app is enabled.

Other routes. rclone moves behind the gate: it checks the same account
credential itself (`--rc-htpasswd` on the account's htpasswd), the gate passes
the `Basic ` header to it unchanged (measured below), and nothing changes for a
user who types the password. The 2026-03-23 change (#363) that dropped the gate
for rclone assumed lighttpd consumes the header; the measurement says it does not.
Deluge keeps `auth.require = ()` for now (its own web login, and the legacy
`/deluge-<user>/` path lies outside the panel zone altogether). This ADR holds
the record of that exception: no open Deluge move issue was found in the
2026-12-30 verdict's search. Moving it behind the panel login is separate work
and is outside this build.

Consequences, stated plainly:

- A client that is not a browser and holds only the app's token cannot reach
  the app at the panel address any more: one request carries one
  `Authorization` header, and the gate needs Basic or the cookie. The SSH
  tunnel to the app's loopback port remains. Both apps were in this state
  before 2026-11-08 (#1089, #1241, #1259).
- A session ends after 30 minutes without a request (ADR 0053) while the
  browser keeps its cookie for up to 8 hours. Recovery follows the amendment
  below. A new sign-in replaces the account's one session file, so an older
  cookie of the same account stops working; explaining this is tracked on #1460.
- On a host without `mod_magnet` the account stays on the Basic-only config and
  the Bearer apps answer 403 until the package is installed; the stage retries
  every cycle. The route is never opened to make up for it. Turning such an app
  on is refused instead: `toggleApp.php` answers `start` with HTTP 409 and a
  message (`<App> needs a server update first ...`, shown in the app's row), and
  writes nothing, so no account is left with an app that cannot work. Turning an
  app off is never refused. Customer PHP cannot read `/scripts`, so
  `pmssToggleAppNeedsServerUpdate()` in `toggleAppRuntime.php` carries its own
  copy of the module path list; a test compares its answer with the root
  function's on the real host. An account that turned the app on before the
  update keeps the gated route and gets the package with the host's next update.
- ADR 0336, Decision 1: the Bearer rows sit inside the zone gate again, so the
  conflict #1452 describes does not arise for them.
- The hub's `access_token` query string is unchanged (#1451).

### Session-expiry recovery (2026-12-31, Refs #1259)

After the live-session check, only the exact first app segment `slskd`, `scryer`
or `openclaw` gets these decisions, in order: `Authorization` starting with
`Bearer ` receives 401 with `WWW-Authenticate: Bearer`; otherwise GET/HEAD with
`Accept: text/html` gets a 302 to the panel form with the escaped request path
as `return`. Query parameters are omitted. Cached Basic credentials do not
skip this redirect. Other requests retain their existing handling, including
Basic API clients, panel files such as `/slskd.php`, and both session-read-error
fallbacks. No recovery branch sets the user or removes `auth.require`.

Limits recorded by the approved 2026-12-30 verdict and earlier review evidence:

- Chromium drops cached Basic credentials on a 401 and asks for the panel
  password before the sign-in form appears; recovery can then need the app login.
- After the 8-hour cookie lifetime the browser drops the cookie, token calls
  get the route's 403, and manual reload recovers. Cookie lifetime is unchanged.
- An account unable to write its session file cannot open these apps until
  space is freed. Other panel pages still open with the password.
- A failed gate copy during a call setting both `--lighttpd-min-threads` and
  a larger disk quota stops the call before the quota increase. Raising the
  quota alone is unaffected.
- An already-open hub socket outliving the cookie is source-derived, unmeasured.
  This build does not claim a browser acceptance run through nginx, a real quota
  failure, or lighttpd 1.4.53 compatibility measurement. Those remain testing-host
  acceptance, including working slskd/Scryer and OpenClaw's recovery dialog.

Regression coverage executes the gate's request table and discovers the app
set from Bearer catalog rows plus installers rendering the session-cookie
refusal. The live route test covers stale sessions, cookie-less 403, exact
segments and Bearer challenges. Render tests cover failed-copy exit 1 with
identical config unpublished, continued php.ini work, and both toggle flags.
Devbox verification is changed-file PHP syntax only; execution stays on CI/the
testing machine. Rollback restores the earlier gate at the next successful
copy; a refused copy also delays rollback until the account can write again.

Verification. `scripts/lib/tests/development/PanelLoginAppRoutesLiveTest.php`
starts a private lighttpd 1.4.59 with the production per-user config for the
panel zone, the production fragments for Scryer, slskd and rclone, the session
gate loaded as production loads it, and a stand-in app, and sends real requests
with curl: Bearer without cookie, with a valid, a forged and another account's
cookie, Basic right and wrong, other Authorization schemes, HEAD, browser
navigation with and without cached Basic, the app's own sign-in and its token,
and rclone's Basic pass-through. It fails on the routes as they were before this
change. lighttpd 1.4.53 (the Debian 10 floor) was not measured; the ADR 0087
measurement of 2026-11-05 was on 1.4.69.

The journey with the real apps was walked on the standing QA VM (Debian 12,
lighttpd 1.4.69, headless Chromium, fresh Basic-only accounts) and found the
defect that the live-lighttpd test could not see (the account config was never
rendered after the key was set, above). On the fixed build, with no manual step:
Scryer reached the sign-in redirect 94 s after the click and slskd 100 s after;
panel sign-in, the app's own login, Bearer calls answered 200, the hub's
negotiate answered 200 with both websockets open, and a reload stayed signed in.
A browser holding a cached panel Basic credential got 403 on a Bearer call before
the cookie, a 302 to the sign-in form on navigation, and a working app after it.
A stale session behaved as described above. A host without the module answered
the Start action with 409 and wrote nothing. A package removed and selected for
install was installed by the canonical update, after which the account flipped
within two minutes. Not run: lighttpd 1.4.53, an account upgraded from the old
rule, a browser with a visible Basic dialog.
