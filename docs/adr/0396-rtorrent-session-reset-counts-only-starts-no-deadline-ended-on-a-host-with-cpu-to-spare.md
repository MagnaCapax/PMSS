# ADR 0396: The automatic session reset counts only starts no deadline ended, on a host with CPU to spare

Date: 2026-12-25
Category: architecture

## Status
Accepted. Extends ADR 0215.

## Context
ADR 0215 keeps the automatic session reset from firing on storage and account-probe
failures. It does not cover a host that cannot give the account CPU time. After a
guest reboot on an overcommitted hypervisor, starts run into their own deadlines: the
330 second limit on `startRtorrent`, the 60 second launcher, or one of the 10 and 15
second commands it runs as the account.

The source counts such a start as a crash. `rtorrentProcessStart` wrote the start
marker after every start, whatever ended it. `pmssCheckRtorrentHandleMissingProcess`
adds one failure per pass while that marker exists and neither rTorrent nor its executor
runs, and the third failure renames `~/session` (`PMSS_RTORRENT_START_FAILURE_SESSION_RESET`).
Every deadline of a watchdog command also opens the account's 15 minute backoff window, so
three counted failures arrive about fifty minutes after the first start. The window has
lapsed by the time the counting pass runs, so that pass cannot tell a deadline from a crash.

Observed on one guest on 2026-12-25, after a reboot: steal 59 to 85 percent,
CPU pressure (some, avg60) about 78 percent. The watchdog log read "timed out; skipping
starts and probes for 15 minutes", then "startRtorrent ... completed (rc=1)", then
"persistent failure N/6", pass after pass, until an account's healthy session was set
aside about an hour after boot. An earlier case on the same guest set a session of more
than a thousand torrents aside the same way. Refs #1223.

## Options Considered
- Raise the threshold of three: tunes a count that cannot tell the two cases apart.
- Give `startRtorrent` an exit code for a deadline: changes the exit codes callers
  of `/scripts/startRtorrent` rely on, and a deadline inside the launcher only reaches its
  caller as the backoff window it opens.
- Decide in the counting pass from the backoff marker: the window has lapsed by then.
- Count only starts with positive evidence of a corrupt session: needs rTorrent's own
  error output, which the executor does not keep. Not done; see Consequences.
- Decide when the start ends, and gate the reset on measured host starvation (chosen).
  ADR 0301 rejected pressure as a trigger for a reboot, because a busy host shows it too.
  Here it only delays a step, so a false reading costs a delay and never an action.

## Decision
1. After the launcher returns, `rtorrentProcessStart` flags the watchdog start marker
   `uncounted` when the launcher's own deadline fired (`timed_out`), when the account's
   rTorrent backoff window is open (none was open when the start began, so an open one
   means a command inside the start hit its deadline), or when the host is CPU starved at
   that moment (point 2). One line says why. On the next pass the watchdog still logs
   "rTorrent still missing after start attempt; persistent failure N/6 (the start was not
   counted)" to the account log, so integrity reports and monitoring see the failure, but
   it does not advance the counter. Earlier counted failures keep their count.
2. `pmssCheckRtorrentSessionResetHostStarvation()` (`sessionResetLoad.php`) answers with
   a reason when CPU pressure (`/proc/pressure/cpu`, some, avg60) is at least 40 percent,
   or when steal is at least 25 percent. Steal is the 120 second average the diskIostat
   cron publishes in `/var/run/pmss/iostat` while that snapshot is at most 10 minutes
   old, otherwise a one second `/proc/stat` sample; guest pressure does not count time
   the hypervisor takes away, which is why steal is read on its own. A load that cannot
   be measured counts as starved, like any failed measurement in ADR 0215; a kernel
   without pressure files is judged on steal alone. One verdict serves 30 seconds, so a
   pass over many accounts measures once.
3. The preflight of ADR 0215 asks for the verdict after the free-space checks and before
   the account probe, and defers with `session reset deferred: <reason>`. This covers
   failures counted on a healthy host before it starved. The watchdog keeps starting the
   account; only the reset waits.
4. The two limits are judgment, named constants. Basis: the newest stored diagnostics
   snapshot of each host on 2026-12-25 read CPU pressure p50 1.4, p90 22, p95 43, p99 87
   and steal p50 0.3, p90 29, the same 120 second average the gate reads. About 5 percent
   of the hosts sat at or above 40 on pressure and about one in seven of those with a
   steal reading at or above 25: a reset on such a host waits while it does. The sample is
   biased toward hosts that were being investigated. The starved guest read 78 and 59 to 85.

Unchanged: the threshold of three, the escalation at six, the reset marker, the path,
ownership and symlink guards, the account probe, and the operator command
`rtorrentSessionReset.php`.

## Consequences
- A session is set aside only after three failed starts that no deadline and no starved
  host ended, on a host that is not starved when the reset is decided. How a start that
  fails without a deadline gets counted is unchanged: in executor mode a crashed rTorrent
  is restarted by the executor and the counter clears, so only a start that leaves no
  process reaches it. That blind spot is older than this change.
- A deadline-ended start no longer advances the counter, so an account whose every start
  ends on a deadline never reaches the escalation at six. It is still bounded: each deadline
  opens a 15 minute window in which the account is not started, and every pass logs the
  start as not counted.
- Starts continue; a start that follows a deadline waits out the window first. A host that
  stays above a limit keeps resets deferred for as long, with one log line per pass naming
  the reading, and the operator command resets one account at once.
- Outcome tests run whole watchdog episodes on a real home and real markers
  (`RtorrentStartDeadlineSessionResetTest`); the launcher and the host load verdict are
  the only stand-ins. Run them on the testing machine.

## References
- Refs #1223
- [ADR 0215](0215-rtorrent-session-reset-environment-preflight.md)
- [ADR 0212](0212-rtorrent-watchdog-transition-boundaries.md)
- [Script contracts](../contracts.md)
