# ADR 0087: Separate per-user OpenClaw installer

Date: 2026-10-07
Category: security

## Status

Accepted

## Context

OpenClaw is a chat-driven agent that can execute commands as its account. Its
gateway needs a Node version newer than the existing per-user AI tools pin.
It does not support the URL subpath contract of the media stack. On a shared
host, loopback alone does not isolate accounts: any local account can connect
to another account's loopback listener. The OpenClaw token grants the same
effective authority as shell access to the account.

## Options Considered

- Add it to the media-stack installer and proxy it: incompatible with its URL
  contract and expands an existing installer.
- Use a per-user systemd unit: the user manager is not a reliable PMSS
  dependency (ADR 0027).
- Give it a separate per-user installer, port reservation, and user crontab
  watchdog: keeps installation opt-in while using existing PMSS mechanics.

## Decision

`etc/skel/bin/install-openclaw` is a separate customer-run PHP installer. PHP
fits the multi-step checksum, npm, configuration, credential, and cron work
under the repository language policy. It is self-contained and has no
operator-tree includes (ADR 0016). The updater distributes it with the other
per-account commands. It never alters the media-stack or AI-tools installers.

The existing media-stack port catalog reserves an OpenClaw port for every
account during lighttpd apply, without creating a proxy. The marker is
`~/.media-stack-port-openclaw`; a missing or invalid marker prevents install
and start. The gateway binds loopback on that port. Its 256-bit token is
generated per account, kept in a mode-0600 environment file, and referenced
by OpenClaw configuration rather than copied into the main config or argv.
Only explicit `status --show-token` reveals it. Onboarding skips channels by
default; users must configure their own provider and channel access. A bot
credential must be restricted to one owner because anyone who can message
the bot can exercise the account's shell authority.

The user's own crontab gets an `@reboot` and every-minute check line. The
check gives up after five consecutive failed launches until manual `start` or
until a PMSS update replaces the installer, which may carry the repair.
`uninstall` removes only marked cron lines and program files; `--purge` also
removes account-local OpenClaw state. No root-owned service or user systemd
unit is involved.

## Security review

OpenClaw's published gateway SSRF advisory
[CVE-2026-26322](https://github.com/openclaw/openclaw/security/advisories/GHSA-g6q9-8fvw-f7rf)
and local token-leak advisory
[GHSA-v3j7-34xh-6g3w](https://github.com/openclaw/openclaw/security/advisories/GHSA-v3j7-34xh-6g3w)
show that trusted gateway callers and local listeners are meaningful attack
surfaces. A leaked gateway or bot token grants account-level access through
the agent; it does not grant root directly. Token bytes stay out of command
lines and routine output. The credential file is private from creation and
checked before each start. The gateway binds only loopback and receives no
public lighttpd endpoint. The installer does not reuse any primary account
password or provision a model-provider key.

## Consequences

All accounts reserve one additional port even without installing OpenClaw.
Users supply their own model credentials and explicitly opt into a chat
channel. A full PMSS update must publish the port marker before installation.
The local dry run is PHP lint and hermetic development tests; a live host still
needs an account-owned install, gateway health check, cron reboot check, and
SSH tunnel check after deployment.

## Placement (2026-10-08)

New per-account installers ship in `~/bin`, which is on PATH. The existing
`install-media-stack.sh` and `install-ai-tools.sh` stay in the home root for
now because the web panel, restart path, and customer-facing documentation
invoke them there. The old `~/install-openclaw.php` is removed on refresh
unless the account's crontab still runs it.

## Amendment: browser access and account profile (2026-10-20)

OpenClaw 2026.10.5 was verified to support the full account base path. Install
and repeat install configure `gateway.controlUi.basePath` as
`/user-<user>/openclaw`, `gateway.publicOrigin` as `https://<server hostname>`
(the panel's `gethostname()` source), and `gateway.trustedProxies` as
`["127.0.0.1"]`. Proxy trust supplies attribution only: gateway authentication
remains token mode. No Host-header origin fallback is enabled.

The customer-opted `~/.lighttpd/custom.d/openclaw.conf` keeps the full prefix
for HTTP and websocket upgrades and retains the account Basic-auth realm.
Ownership follows ADR 0032: the account installer owns this optional fragment.
Install/uninstall restart only the account's lighttpd and php-cgi, then probe
the local panel. Failed verification removes the fragment and restarts the
panel again. Repeat installs preserve onboarding, providers and tokens.
The private `pmss-stopped` marker makes an explicit stop persist across cron.

Configure uses the shared managed app row and background launcher, with
explicit consent for account command execution and AI credit usage. The
existing Apps endpoint routes control and Open requests. Open runs
`dashboard --json --no-open` with the private gateway environment, validates
`browserUrl`, and rewrites the origin and websocket `gatewayUrl` to canonical
HTTPS/WSS URLs. The bootstrap token/profile remain single-use (ten-minute
handoff); the long-lived gateway token never enters a URL or routine output.
The handoff is never logged or written to disk; the redirect sends
`Cache-Control: no-store`. Another panel hostname can require one extra
Basic-auth prompt at the canonical hostname.

The Control UI's X-Frame-Options DENY and CSP frame-ancestors none prevent iframe
embedding. The panel's OpenClaw tab stays in-page at `configure.php#apps`
(ADR 0021); the row's Open button opens the UI separately. Bearer-authenticated
UI requests originally received 401 from Basic auth; the 2026-11-05 amendment
below changes the rejection to avoid repeated browser challenges while keeping
the realm intact.

`addUser.php --app-profile=openclaw` writes `.rtorrentDisable` as the account,
skips rTorrent startup and Pikkumies preinstall, and queues the account-owned
installer inside the user's slice only with at least 2048 MiB RAM, 60000 free
file-quota slots, and no existing `~/.openclaw`. Root never writes OpenClaw state.
Default provisioning is unchanged. Missing quota data skips this automatic
preinstall with a reason; manual installs retain their existing quota policy.

Installs without a valid Virsilipas key write private `pmss-provider-pending`.
The minute check performs no provider work without that marker. With it, a
valid key and an unset primary model adopt `virsilipas/default` using the
`CUSTOM_API_KEY` environment secret reference, write `pmss-virsilipas`, remove
pending, and restart once. A user-selected primary removes pending without
changing the provider. Unreadable configuration waits for repair.

Security review includes upstream's
[scope advisory GHSA-qjpc-qf9m-xwmr](https://github.com/openclaw/openclaw/security/advisories/GHSA-qjpc-qf9m-xwmr)
and [pairing bypass GHSA-vvgp-4c28-m3jm](https://github.com/openclaw/openclaw/security/advisories/GHSA-vvgp-4c28-m3jm).
These concern trusted-proxy authentication; this integration retains token mode
and the account realm. A stolen gateway/bootstrap credential grants the
account's shell authority through the agent. No primary password is collected,
stored, or reused. Service secrets and provider markers are mode 0600; launch
logs use a private umask. The gateway binds loopback and is exposed remotely
only through the existing authenticated panel route.

Delivery adds `www/userOpenClaw.php` to `pmssUserUpdateFiles()`. Existing-home
guiv healing also needs that exact flat filename in the billing-side allowlist
and sync list (ADRs 0099/0100); this repository does not change billing code.
Absent helper delivery returns a short unavailable message. Hermetic tests
cover fragment equality, rollback, handoff validation, late-provider decisions,
shared rows, tab detection and provisioning gates. After deployment, verify
browser chat/websocket handoff, panel recovery, start/stop, late-key adoption,
and the read-only system tests on a QA account.

## Amendment: supervisor-owned updates (2026-10-21)

`install-openclaw update` owns runtime replacement under the existing action
lock. Upstream self-update fails under PMSS's private `/proc` mount because
root-owned ancestors are invisible, leaving hard-linked runtime trees behind.
Changing host privacy settings or patching upstream process validation is
rejected. The installer instead requires usage within the soft file limit and
60,000 file slots under the hard limit (the swap is transient and the soft
limit has a grace period; measured peaks 49,505 and 50,139 extra files),
stops the verified gateway, removes only owned,
non-symlink `openclaw-update-runtime-*` direct children of the private lib
directory, and reuses the install npm command and private Node PATH. Missing
quota information retains manual install's best-effort policy.

Doctor then repairs and migrates state with the private gateway environment
before PMSS restarts the gateway. Both npm and Doctor failure attempt a restart
before reporting the original failure; runtime rollback is not promised after
a partial npm failure. No persistent stop marker is written during the update.
Onboarding and provider configuration are not repeated.

The gateway and installer-run CLI set `OPENCLAW_SUPERVISOR_MODE=external` and
`OPENCLAW_SERVICE_REPAIR_POLICY=external`. The generated CLI wrapper exports
supervisor mode too, so upstream refuses self-update and directs customers to
their supervisor. Both update and repeat install rewrite the wrapper, so older installs gain the export. The npm package's
2026.10.5 `docs/cli/gateway/restart-and-supervision.md` and foreground CLI
registration were checked: native service mutation is refused, while the
foreground `gateway run` PMSS uses remains available.

The existing SSRF (CVE-2026-26322) and local token-disclosure
(GHSA-v3j7-34xh-6g3w) advisories remain relevant: exposure grants the account's
agent/shell authority, not root directly. Updates reuse the separate random
service token from the account-owned private environment file; no primary
password is read or reused. Doctor gets secrets only in its environment and
its captured output is not printed. npm uses the existing install environment
and diagnostics. Token permissions, loopback binding and the authenticated
panel exposure remain as specified above. Hermetic checks exercise quota
boundaries, debris selection and symlinks, supervisor exports and recovery
attempts. A live update on a QA account on 2026-10-21 passed for the same
version and for 2026.10.5 to a beta release, with the gateway healthy after.

## Amendment: no consent step before Turn on (2026-10-24)

The browser confirm that asked the customer to accept account command access and AI
credit use before Turn on is removed from Configure and from the Welcome tile. The
operator ruled on 2026-10-24 against "accepting terms before action in our own
service": one click starts the app. The tile and the Apps row still describe it as
"AI agent with shell access; uses your Pulsed Media AI credits by default". Turn off
and the pmss-stopped marker are unchanged, and the installer already ran
non-interactively with `install --yes` from the panel.

## Amendment: update refreshes the pinned Node (2026-10-26)

`install-openclaw update` now runs the same pinned Node step as a fresh
install, after stopping the gateway and before npm. Before this, only a fresh
install downloaded Node: a repeat `install` skips onboarding, and `update`
reused whatever runtime was present, so a pin bump never reached existing
accounts. The step is a no-op when the private runtime already reports the
pinned version. Otherwise the archive is downloaded and its SHA256 checked
before the old runtime is moved aside. A failed download, check or extraction
removes its staging directory, keeps the old runtime, and goes through the
update's existing restart-then-report path. The swap holds both Node trees for
a moment (about 5,900 extra entries for 24.22.1), well inside the 60,000-file
preflight.

The pin moves to 24.22.1, the 24.x security release that fixes
CVE-2026-111497, an out-of-bounds write in the bundled Brotli decoder.

## Amendment 2027-01-02: values come from stdout alone

OpenClaw prints a security warning on stderr when its Node is older than the
latest security release. The installer read the sign-in mode from stdout and
stderr together, so that one line turned a correct `token` into "Gateway token
authentication is not configured" and the gateway never started (#1378). The
sign-in mode and the dashboard handoff are now read from stdout alone, and a
failed call reports what the CLI said. The sign-in requirement is unchanged.

The pin moves to 24.24.0, the 24.x security release of 2026-12-07.

## Amendment 2026-10-28: data-defined account app profiles

[ADR 0197](0197-account-creation-app-profiles-as-data.md) supersedes the
creation-time Pikkumies exclusion in the earlier amendment. The `openclaw`
profile now enables Pikkumies and rootless Docker alongside OpenClaw, with
rTorrent disabled. Pikkumies retains its 400 MiB floor and Docker its 245 MiB
floor; an explicit `--docker-enabled` wins over profile defaults. OpenClaw's
2048 MiB, 60000 free files, absent state and installer gates, account/slice
launch and credential/exposure boundaries remain unchanged. Failed gates
log their reason and leave account creation available.

The flag accepts the keys of `scripts/lib/user/appProfiles.php`, defaulting to
the seedbox `default` profile when omitted. Creation applies those definitions
through the shared app-switch registry; PMSS knows apps and profiles, never
products. No existing account is migrated by this creation-only policy.

## Amendment 2026-11-05: challenge-free Bearer rejection (Refs #1229)

The issue's browser/lighttpd reproduction reports that a Bearer request answered
with a Basic challenge repeats password prompts and disrupts Chromium's cached
Basic login for later websocket upgrades. Stripping Basic alone does not address
that challenge. Removing the realm is rejected: gateway access grants the agent
shell authority over the account.

The OpenClaw fragment now denies Bearer requests lacking `pmss_panel_session`
with 403 through `mod_access`, which precedes `mod_auth`. Cookie presence skips
only this additional deny; the existing session gate must still verify it, and
an invalid cookie falls back to Basic authentication. No `auth.require` override
is added. Basic headers are removed after authentication before proxying, as in
ADR 0111; Bearer headers remain available to authenticated session users.
Changing module order can restore the challenge but cannot open the route.

The watchdog refreshes only the byte-identical previous fragment under its
action lock, using the existing reserved port and rollback/restart path. Current,
edited, missing and symlinked fragments are untouched. Stopped accounts wait
until checks resume. No new service, public name, port or route is introduced.

Security review rechecked upstream's
[gateway SSRF advisory, CVE-2026-26322](https://github.com/openclaw/openclaw/security/advisories/GHSA-g6q9-8fvw-f7rf)
and [trusted-proxy pairing bypass](https://github.com/openclaw/openclaw/security/advisories/GHSA-vvgp-4c28-m3jm).
These describe tool-driven outbound connections and an authenticated node's
pairing bypass. The integration retains token mode, device checks and loopback
binds. Gateway secrets remain independent random service credentials in private
mode-0600 files; no credential storage, logging or URL handoff changes are made.
A leaked gateway credential can exercise account shell authority, while a leaked
primary credential additionally exposes account login; stripping Basic reduces
the primary credential's exposure to gateway HTTP handling.

Bearer-based Control UI configuration, avatars, media and browser screenshots
remain unavailable without panel session login or an SSH tunnel. Hermetic
regressions pin the scoped header rules, unchanged proxy transport, retained
realm and one-time refresh. Only PHP syntax checks run on the dev box. Before
rollout, verify Chromium and Safari with the real UI over HTTPS: one login
challenge, a stable websocket for ten minutes, a challenge-free 403 for Bearer
without a cookie, 401 for wrong Basic or forged session credentials, and valid
session plus Bearer reaching the gateway. The issue's reproduction used a mock
gateway and did not cover Safari; this change does not establish those results.
Recheck at OpenClaw upgrades. Rollback requires restoring the prior fragment
on refreshed accounts and restores the old challenge and credential forwarding.
