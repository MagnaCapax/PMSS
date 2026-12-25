# ADR 0405: The permission pass of one account is sized from its entry count

Date: 2026-12-25
Category: architecture

## Status
Accepted. Refines [ADR 0006](0006-update-step2-user-loop-and-observability.md) (the 1200 s command failsafe) and
[ADR 0275](0275-user-maintenance-queue-and-account-boundaries.md) (the account queue). Takes the shape of
[ADR 0273](0273-post-install-benchmark-deadline-and-idle-evidence.md), a deadline sized from the work around one
`PMSS_COMMAND_TIMEOUT` override. The walks of `userPermissions.php` and their symlink and race rules
([ADR 0281](0281-account-permission-convergence-boundaries.md), [ADR 0282](0282-account-permission-walk-filesystem-boundaries.md))
are not touched.

## Context

update-step2 runs `scripts/util/userPermissions.php` for every account, and a second time after a web-root restore. The pass
walks the whole home as root and as the account. Its cost follows the number of entries and the latency of the array:

- A busy bare-metal host walked about 3,100 entries per second with an idle-class `find` that stats every entry (ADR 0359).
- A 4 to 6 million file account on a 4-drive RAID5 took about 77 minutes per pass at io PSI full 47 to 61 (2026-12-12; the file
  count and the 77 minutes are estimates from sampled walks), and a media-stack walk on another host stalled about 35 minutes
  (2026-12-19). That is roughly 0.8 to 1.2 ms per entry.
- A 7.04 million entry account on a virtual guest with a saturated disk (io pressure about 47, steal 22 to 37 percent): its
  pass (the one after a web-root restore) waited at least 2 h 11 min for the per-account lock behind another `userPermissions.php`
  process on the same home that the update did not start, then walked, and was still running 5 h 34 min after it started
  (2026-12-25, read live). That is at least 2.8 ms per entry of wall time, lock wait included, and the deadline counts wall time.
  A rate of 2 ms per entry, twice the slowest of the figures above, would have cut it at 4.25 hours, in the middle of its walk;
  it is why the rate is 5 ms.

The deadlines were flat: `PMSS_USER_PERMISSIONS_TIMEOUT` or 900 s for the account refresh, and the 1200 s command default
for the pass after a web-root restore (`webRootReconcile.php`). An account of about one million entries or more could not finish.
At the refresh the timeout threw, the account was skipped and no refresh marker was written; at the restore it ended the
account's environment refresh before any handler ran. The next update started the same walk from zero. Public thread:
PMSS#1268.

While the account was skipped nothing started its lighttpd. update-step2 removes root cron for the whole phase 2, the per-account
lighttpd instance check sits after the environment step that threw, and the all-account recovery runs only after the last
account.

## Options Considered

- Flat deadline, as before: ends progressing work. A timeout is protective only for a process that stopped or would never end.
- No deadline: a wedged FUSE mount or a stalled walk holds the update and root cron off without end. Hosts that carry
  `PMSS_COMMAND_TIMEOUT=0` show it.
- Deadline from the entry count (chosen), with a protective ceiling.
- Stall-based deadline from process progress: the right end state, but it needs a supervisor beside the shared command runner,
  `/proc` probes and a stall window nobody has measured. Revisit with the telemetry below.
- Persisted adaptive budget, background continuation, `ionice` class change, splitting the pass into fast and slow phases:
  state with new failure modes, a process that outlives the update, a throttle change with no measurement, and a reorder of
  the security-sensitive converge (generic directory modes must come before the explicit ones).

## Decision

`scripts/lib/update/users/permissionsBudget.php` returns the deadline: the base (`PMSS_USER_PERMISSIONS_TIMEOUT` or 900 s for the
refresh, the effective command deadline for the pass after a restore) plus 5 ms per entry, the entry count being the account's
inodes in `repquota -u -n /home` (`pmssQuotaLiveRows()`). It is never below the base and never above 86400 s, unless the base
itself is higher. In the update the base is never 0: the refresh already takes `PMSS_USER_PERMISSIONS_TIMEOUT` or 900 s (a 0 is
900 s there), and the pass after a restore, whose base is the effective `PMSS_COMMAND_TIMEOUT`, takes the 1200 s command default when that is 0.
A host that still carries `PMSS_COMMAND_TIMEOUT=0` from an old migration (a migration tool wrote it on many hosts) ran that pass
without any deadline, and root cron stayed off for the length of the walk. An unknown count (quota off, no report, no account) keeps the base, so
nothing changes where the count is not known. Both update-step2 callers set it through `pmssCommandWithTimeout()` and restore the caller's value. The reconciler is shared with the
cron GUI watchdog, which holds no root cron off: it keeps the plain command deadline (`pmssUserReconcileWebRoot()` takes the
update flow as an argument that only `pmssUpdateUserEnvironment()` sets).
The pass logs `userPermissions: deadline Ns for E entries (base Bs)` to the account's log, so the next change of the rate is made
from measured passes.

5 ms is about 1.8 times the slowest measured wall time per entry (at least 2.8 ms); it is one host, and the pass was still
running when read, so the real figure may be higher. The 24 h ceiling is protective and is not measured: an
account can raise its own count up to its file quota, and the pass holds root cron off.

When the environment step of an account throws or returns false (the restore pass that timed out is the second case: the account
ends as `web-root-reconcile-failed` before any handler ran), `pmssUserMaintenanceAccountRefresh()` runs that account's lighttpd
instance check, the job the removed root cron would have done, and then raises the skip as before. A check that fails does not
replace it. The checker stops the lighttpd of a suspended or moved account itself, so no aborted account is started by it.

A lighttpd that is still down after its account's turn (not parked, not disabled, no process) is noted with the time 900 s ahead, the
checker's own start backoff, and `pmssUpdateAllUsers()` runs the same per-account check again before each following account once
that time has passed, until the lighttpd runs or the queue ends; the all-account recovery after the queue stays the last try.
The retry is only that check: it restores no root cron (`/run/pmss-root-cron-disabled` keeps its meaning, so the rc.local
permission sweep guard of 9823a6b44 holds), starts no sweep and takes no per-account permission lock.

## Consequences

- An account of 1 million entries gets 5900 s, 4.2 million 21700 s, 7 million 35900 s. An account that still exceeds its deadline is
  skipped as before and retried at the next update; nothing carries partial progress.
- An account cannot raise its own count without limit: its inodes are capped by its file quota (hard limit 1.25 times
  `quotaGiB * ratio`, ratio 500 by default, `quotaFilesPerGiB.php`). At the default ratio an account needs a disk quota of about
  27 TiB to reach the 24 h ceiling, so the hold a customer can cause follows what the customer pays for; a host that raises the ratio
  moves that point.
- A large account holds update-step2, and root cron with it, for as long as its pass runs: up to 24 h. The other accounts' refresh
  waits behind it when it sorts early. Processing slow accounts last, and not running the pass twice in one flow (the restore pass and
  the refresh pass walk the same home), are open and not part of this change.
- A host with no quota report (quota off) has no count, so its large accounts keep the base deadline and still time out. Only a
  progress-based deadline reaches them; it stays an option once the logged counts and passes show the rate.
- One account can now run two passes in one update (the restore pass and the refresh pass), so its worst case is twice the ceiling.
  The report is read once per account and run; a quota report that hangs costs its 20 s deadline once per account.
- A pass that exceeds the ceiling, or hangs on a mount that never answers (PMSS#1268), is still killed, later than before: a hung
  pass of a 7 million entry account now holds the update for about 10 hours where the flat deadline held it for 15 minutes. That is the
  price of a size-derived figure for work that cannot be told from a stalled pass; the stall-based deadline above removes it and
  is the follow-up.
- Where the count is known, a progressing pass is cut only when it exceeds 5 ms per entry. The one measured slow pass (at least 2.8 ms, not yet ended) is inside it so far.
- The cron GUI watchdog is unchanged: it keeps the plain command deadline, 0 included.
- The update does not remove a persisted `PMSS_COMMAND_TIMEOUT` line from the hosts (PMSS#1374 proposed it and was closed: the file is
  host runtime configuration). This change only stops the permission pass from depending on it; every other step of the update on
  such a host still runs without a deadline. An operator who wants no deadline on the permission pass sets
  `PMSS_USER_PERMISSIONS_TIMEOUT` (refresh) or `PMSS_COMMAND_TIMEOUT` (restore pass) to a large value.
- The retry costs one checker run per down account per 900 s of the queue, a fraction of the once-a-minute run root cron makes in
  normal operation. An account that cannot start at all is retried until the queue ends.
- An account whose refresh aborted now gets its lighttpd check. The check still comes after the pass in the account's flow, so
  a lighttpd that was already down waits for the pass, now up to the larger deadline; moving the check ahead of a slow pass is not
  part of this change.

## References
- PMSS#1268; [ADR 0359](0359-account-home-ownership-scan.md) (measured walk rate); [ADR 0273](0273-post-install-benchmark-deadline-and-idle-evidence.md)
- `scripts/lib/update/users/permissionsBudget.php`, `permissions.php`, `webRootReconcile.php`, `maintenanceAccount.php`
- `scripts/lib/tests/development/UserPermissionsDeadlineTest.php`, `UserMaintenanceFlowCharacterizationTest.php`, `userWebRootReconcilePermissionsTest.php`
