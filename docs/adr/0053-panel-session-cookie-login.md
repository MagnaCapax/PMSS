# ADR 0053: Panel Session-Cookie Login Is Opt-In and Falls Back to Basic Auth

Date: 2026-09-04
Category: security

## Status
Proposed (session-expiry amendment, Refs #1259; earlier decisions remain in force).

## Context
The per-user panel is currently protected by lighttpd Basic auth against the
user's own `~/.lighttpd/.htpasswd`. Browser Basic-auth prompts are a poor login
experience, but nginx must stay a lightweight proxy (ADR 0009), WebDAV must stay
lighttpd-owned, and customer-facing PHP must not execute operator-only `/scripts`
code (ADR 0016).

The replacement mechanism also has a deployment-order risk: lighttpd config tests
fail if `magnet.attract-raw-url-to` points at a missing Lua file. A direct
`/scripts/lib/...` reference is not usable by per-user lighttpd either, because
`/scripts` is intentionally `750 root:root`.

## Decision
Add panel session-cookie login as a per-user opt-in capability, disabled by
default through the `panelSessionLogin` key in
`/etc/seedbox/config/users/<user>.json`.

The full panel-session block is emitted only when all three gates pass:

1. The user's `panelSessionLogin` flag is true.
2. `mod_magnet` is loadable on the host.
3. The Lua gate has been deployed to the user's readable
   `~/.lighttpd/panelSessionGate.lua`.

When active, the `/user-<user>/` block loads `mod_magnet`, enables
`auth.extern-authn`, and runs the Lua gate. A valid session cookie sets
`REMOTE_USER=<user>` so the existing `auth.require` rule accepts the request.
Without a valid cookie, Basic auth remains authoritative except for the exact
`slskd`, `scryer` and `openclaw` app segments (ADR 0111, session-expiry amendment):
Bearer requests receive 401 with a Bearer challenge; otherwise GET/HEAD HTML
requests go to the panel sign-in form even with cached Basic credentials.
Neither branch authenticates the request. Elsewhere browser HTML requests
without credentials are redirected to the customer-tree login page; other
requests continue into the current Basic challenge path. `/webdav-<user>/`
remains a separate Basic-only `auth.require` zone and is never routed through Lua.

The handoff depends on `mod_magnet` being listed before `mod_auth` and on
`auth.extern-authn = "enable"` in the gate's block;
`PanelSessionLiveHandoffTest.php` measures both dependencies with real lighttpd requests.

The login/logout PHP lives in `etc/skel/www/` and is synced to existing users by
the normal skeleton file flow. It validates passwords only against the existing
per-user htpasswd file with constant-time hash comparison, using `crypt()` for
its supported formats and a local Apache MD5-crypt calculation for legacy
`$apr1$` entries. It writes one flat per-user
session file under `~/.lighttpd/` with mode `0600`, regenerates the session id on
successful login, requires a CSRF token for POST, and emits a host-scoped cookie
with `Secure`, `HttpOnly`, and `SameSite=Lax`.

Password changes write bcrypt (`$2y$`) to the per-user htpasswd file so
lighttpd, the PHP panel verifier, and rclone can all use the new entry. Existing
`$apr1$` entries are verified in place, without being rewritten by an update or
login, so Configure saves and opt-in session login work before the next password
change writes a bcrypt entry. Unsuspend replaces a populated account web-login
line only with a `$2b$` or `$2y$` shadow hash; missing or empty account lines still
receive the shadow hash (proposed ADR 0117 amendment, GH #1334).

Logout acts only for the session owner (Amended 2026-11): the logout page stays a
public handler in the Lua gate so a signed-in owner can reach it, and it checks
for itself. Without a live session cookie it redirects to the login page and
changes nothing; a GET with one shows a sign-out form; only a POST with the live
cookie and the session's CSRF token deletes the session, clears the cookie and
stops the account's agent web UIs. The login page is public and shows the live
session's CSRF token, so that token alone is no proof of a session.

## Invariants
- **Full panel login stays opt-in:** absent/false `panelSessionLogin` keeps the
  Basic panel zone. Amended 2026-12-25 (GH #1326, ADR 0404): accounts mounting
  Pikkumies also load `mod_magnet` and add an exact `/user-<user>/pikkumies/ws`
  accept-only cookie block when its separate gate deploys and the module is
  loadable. Browser scripts cannot set the upgrade's Basic header; the zone
  itself must remain intact. Without those prerequisites, config bytes remain
  identical to the earlier Basic-only render.
  The socket record holds the id itself in an account-owned 0600 file, like
  the panel-session record: lighttpd 1.4.59 has no `lighty.c` hashing helpers.
  Its gate compares all 64 bytes in pure Lua after checking lengths (ADR 0404).
- **Conditional magnet emit:** the full panel-session block still requires
  opt-in, a loadable module and its deployed gate. The scoped socket block has
  its own deployment prerequisite and never emits alongside the full block,
  where a second `magnet.attract-raw-url-to` would override the session gate.
- **Deploy before reference:** the renderer references only the per-user deployed
  Lua path, and directory preparation copies that file before rendering can emit
  the magnet directive.
- **Session lifetime:** issuing a form token or recording a rejected login must
  preserve an existing session's creation and last-seen times. Only a successful
  login starts a new lifetime. The gate records accepted cookie requests.
- **One owner per field:** PHP publishes and deletes the record under one lock; the gate only
  overwrites the `seen` digits in place (Amended 2026-12, below).

## Overlapping requests (Amended 2026-12, GH #1459)
Refresh, replacement and sign-out can overlap: a page loads many assets at once, and the login and
sign-out pages run in php-cgi workers beside the lighttpd process that runs the gate. The record
has two kinds of writer, and each field has one owner:

- **PHP owns the record.** Login, sign-out, form-token creation and the failed-sign-in count publish
  or delete it only inside an exclusive `flock` on `~/.lighttpd/panel-session.lock` (mode 0600), and
  read the record again inside the lock, so none of them acts on a read another request has replaced.
  A request that cannot take the lock within 2 seconds changes nothing and answers 503. Publishing
  stays an atomic replacement, so a reader never sees a partial record. There is one record per
  account: a second login replaces the first, and the first cookie stops working at once.
- **The gate owns only the idle clock.** It opens the record `r+` (which fails when the record is
  missing), checks the cookie id and both lifetimes on that handle, and overwrites the ten `seen`
  digits in place. It never creates, truncates, renames or deletes, and takes no lock. The write
  lands on the inode it validated: a record that is signed out or replaced after the read is another
  inode by then, so the late write is lost and the current record stays as published. That is the
  freshness check at the point of publication, which an atomic rename alone cannot give (a rename
  also creates the path). The record keeps its owner and mode 0600.
- **Fixed width.** `seen` is stored as ten digits, zero padded. A record whose `seen` is not exactly one
  ten-digit line is still honoured for authentication and never refreshed in place.
- **Idle and absolute limits.** Every accepted cookie request advances the idle clock, automatic
  polling included, and none moves `created`, so the 8-hour absolute limit holds however long a
  page keeps polling. The clock advances at most once per 60 seconds, which keeps parallel asset
  loads from rewriting the record; a session can therefore end up to 60 seconds before the 30-minute
  idle limit counted from its last request, never after it.
- **Deployment.** Records written before this amendment already carry ten-digit `seen` values and
  are refreshed by the new gate. While an update is still rolling out, old and new files can run
  side by side; every combination still authenticates, and the overlap guarantees hold once both
  are in place.

## Security Analysis
The primary credential remains the existing account password hash in htpasswd;
there is no second password store and no plaintext primary credential. The new
session value is a random bearer token, scoped to one host/path by omitting
`Domain` and using `Path=/user-<user>/`, and stored only in the user's own
`~/.lighttpd/panel-session`.
ADR 0151 amends the no-second-password-store statement for an optional temporary agent bcrypt entry in that same htpasswd file.

The main attack surfaces are session theft, CSRF/login CSRF, credential guessing,
header smuggling/auth bypass classes in HTTP servers, and accidental policy drift
between nginx/lighttpd. Mitigations are host/path-scoped cookies with standard
flags, POST CSRF tokens, session id regeneration after authentication, bounded
absolute and idle lifetimes, no password/session-id logging, and the cookie-OR-
Basic spine that preserves the existing htpasswd `auth.require` rule. If the Lua
gate cannot read the session file, it falls back to Basic instead of failing the
request pipeline.
The two session-read-error exits precede app recovery and retain that fallback.

## Legacy htpasswd verification (2026-10-31, GH #1093)

PHP `crypt()` cannot calculate Apache's `$apr1$` dialect. The customer helper
therefore calculates that legacy format in PHP and retains the same full-hash
`hash_equals()` password gate. Malformed apr1 hashes and NUL-containing apr1
passwords fail closed. Other formats retain their existing `crypt()` path.
Fixed OpenSSL-generated vectors cover both the verifier and its Configure/login
callers; tests require no external hashing tool at runtime.

Alternatives considered: invoking htpasswd would depend on customer PHP process
permissions and introduce a credential transport; migrating from shadow would
assume the panel and Unix credentials match. Local verification adds neither
dependency. The existing skeleton manifest already delivers this helper.

Security review: legacy MD5 hashes permit cheap offline guessing if the existing
account-owned htpasswd file is exposed; a recovered account password can expose
the panel, account files and any SSH access using that password. This change
creates no credential store, service credential, file permission change or public
listener. New password writes remain bcrypt. Review of lighttpd's
[CVE-2015-3200](https://security-tracker.debian.org/tracker/CVE-2015-3200)
(authentication log injection) and
[CVE-2011-4362](https://security-tracker.debian.org/tracker/CVE-2011-4362)
(authentication parser out-of-bounds read) reinforces keeping this calculation
independent of HTTP header decoding and keeping passwords/hashes out of logs.
Existing CSRF, cookie, session-file mode and account/service separation guards
remain in their current callers.

## Consequences
- Positive: the full panel login remains opt-in; the exact socket-cookie block
  is the bounded exception described above and does not change `auth.require`.
- Positive: browser login improves without moving auth policy into nginx or PHP
  alone; static assets and proxied apps are still gated before handlers run.
- Positive: Phase-1-lag hosts without `lighttpd-mod-magnet` keep valid Basic-only
  configs.
- Trade-off: the Lua gate must stay small because mod_magnet runs in lighttpd's
  request path. It performs only bounded flat-file reads/writes and delegates
  credential verification to existing components.

## References
- GH #855: opt-in panel session-cookie login.
- GH #854 / commit `d995c18a`: add `lighttpd-mod-magnet` to dpkg baselines.
- ADR 0009: nginx lightweight reverse proxy.
- ADR 0016: customer PHP tree separation from operator `/scripts`.
- ADR 0032: PMSS-managed per-user lighttpd config belongs in the template.
- OWASP Session Management Cheat Sheet.
- OWASP CSRF Prevention Cheat Sheet.
- lighttpd `mod_magnet` and `mod_auth` documentation/source.
- [Apache password formats](https://httpd.apache.org/docs/2.4/misc/password_encryptions.html): apr1 encoding.
- [OpenSSL passwd](https://docs.openssl.org/4.1/man1/openssl-passwd/): independent apr1 fixture generation.
