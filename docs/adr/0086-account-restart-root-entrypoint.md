# ADR 0086: Root entry point for one account restart

Date: 2026-10-06
Category: security

## Status

Accepted

## Context

Billing needs to restart one account when its panel is unavailable. The old
`killall -9 -u` path stops customer-managed media-stack apps; their watchdog
only observes. A root entry point can also accidentally run customer-writable
code as root or interrupt an in-progress home rebuild.

## Options Considered

- Keep the forced kill: leaves media-stack services down.
- Make the media-stack watchdog restart apps: changes its policy for every user.
- Add a scoped root CLI with account-owned signals and starts: restores the
  selected account without changing watchdog policy.

## Decision

`restartUser.php USERNAME` validates the account and owned home, rejects a
suspension marker, then holds the recreate and restart locks through the run.
It reads real UIDs from `/proc`, preserves the user's service manager, and sends
TERM then KILL through `pmssBuildUserShellCommand()`. It starts rTorrent,
existing media-stack apps when marked installed, and lighttpd last. Other apps
remain with their existing check crons. It logs one JSON outcome per invocation.
After the detached rTorrent launch, it waits for a stable account-owned rTorrent
PID using the existing watchdog probe, which accepts the `rtorrent main` process
name. The account-owned media-stack start has a 300-second deadline and a
10-second kill grace. A timeout records a media-stack failure and leaves the
lighttpd start in the sequence; customer-script children may outlive that limit.
The account-owned media-stack start runs through `pmssBuildUserServiceShellCommand()`
so its apps enter `user-UID.slice` under the ADR 0023 service-launch rule; a
2026-10-07 production check found plain `su` had left them in root's session scope.

The media-stack command has one definition in the customer skeleton. The panel
loads its per-user copy; the root CLI loads only the root-owned `/etc/skel` copy
through a `scripts/lib` bridge. This preserves ADR 0016's `/scripts` boundary
and avoids executing a customer-writable PHP file as root. The customer's home
installer itself runs only as that account. No account or service credentials
are read or logged. This change does not alter service binds or web endpoints;
the existing lighttpd and media-stack exposure policy remains in force. The
lighttpd DoS history in [CVE-2022-30780](https://nvd.nist.gov/vuln/detail/CVE-2022-30780) reinforces keeping launch privilege
scoped to the customer account.

## Consequences

The billing backend must invoke the root-only CLI with one validated username.
A start failure is recorded but does not prevent later starts. A restart is
verified on a live host by checking that the account's rTorrent, media stack,
and lighttpd processes are running again and by reading
`/var/log/pmss/restartUser.log`.

## Final cleanup safety follow-up (2026-11-16)

The CLI attempts both lock closes and child-descriptor export removal even when
audit logging or an earlier close throws. Audit reporting still runs with both
locks held; restart closes before recreate, then the export is removed. Ordinary
messages, audit records, refusal results and exit codes retain their contracts.
Lone exceptions and errors propagate unchanged; combined cleanup faults retain
PHP's normal `finally` precedence. No authentication, credential, permission,
service-launch or exposure policy changes.

`RestartUserFinalCleanupSafetyTest` isolates the CLI body with memory streams and
recording boundaries, covering audit failures, both close failures, export faults,
combined faults and runs without acquired locks. Execution stays on the testing
machine; devbox verification checks changed-file PHP syntax only. No service or
provisioning dry run executes on the devbox.

## Opt-out and in-flight start follow-up (2026-12-01)

Three restart-path defects surfaced after a host reboot, where `restartUser.php` returned
`restart failed: rtorrent` while the account's services were in fact fine.

- **Opt-out.** An account carrying the `.rtorrentDisable` marker (the customer stopped rTorrent in the
  panel) is not started and not recorded as failed. The marker test is the one `checkRtorrent.php`
  uses (`is_link` first, then `is_file`; ADR 0213 Decision 4). The audit record gains `skipped`, which
  lists `rtorrent` for such an account, so the row shows the skip was by opt-out.
- **Busy start lock.** `startRtorrent` takes `pmss-startRtorrent-<user>.lock` with close-on-busy, which
  returns false when the lock is busy, so its "already running; skipping" branch (exit 0) could never run
  and a concurrent start exited 1 as a lock failure. A busy lock now takes the skip branch and exits 0;
  a lock that cannot be opened at all still refuses with exit 1. The launcher also exports its lock
  descriptor to the child-close list (as `startLighttpd` does), so the screen, executor and rTorrent it
  launches do not keep the lock: it means "a start is in flight", not "rTorrent is alive".
- **In-flight start.** Before signalling the account's processes, `restartUser` takes the same
  `startRtorrent` lock, waiting up to 90 seconds for a running start to finish. It holds the lock across the
  stop, exports its descriptor to the kill child, and releases it before its own `startRtorrent`. A wait
  that runs out proceeds as before (the restart never blocks on it). This keeps the watchdog's start from
  being killed and counted toward the four-failure quarantine of the customer's `.rtorrent.rc.custom`
  (ADR 0219). A watchdog pass starting in the instant between the release and the restart's own start is
  not excluded; the restart then sees a busy lock and its own start skips.

Callers of `startRtorrent` read its exit status as: the watchdog (`rtorrentProcessStart`) logs it and the
escalation path treats 0 as a completed start, `unsuspend.php` logs it, `appSwitch.php` schedules the start
and ignores it, and `restartUser` requires 0 and then checks for a running rTorrent. Exit 0 on a busy lock
matches the other skip exits of the launcher (rTorrent or executor already present, rTorrent never
appeared). Tests: `RestartUserTest`, `RtorrentLaunchFailureTest`; the `restart.php` marker reference is in
the `HomeFilesDisplayOnlyContractTest` allowlist. No credential, permission or exposure policy changes.
