# ADR 0140: Recalculate quotas during updates only when enforcement is off

Date: 2026-10-22
Category: architecture
Status: Accepted

## Context

Every update ran `quotaFix.php` from `update-step2.php`: `quotaoff -av`, `quotacheck -avugmn`, `quotaon -av`. On large `/home` arrays the cycle takes 10 to 17 minutes. `quotacheck` reads the quota limits when it starts and writes them back with the recounted usage when it ends, so a limit set while it runs is overwritten. A new account created in that window has no limit at all; an existing account keeps its previous limit. Provisioning and remote management set limits at any time, independently of updates.

Such losses were observed in production, each with its limit write inside a recalculation window. A host that updates several times a day also has enforcement off for every cycle.

`/home` is mounted with journaled quota (`usrjquota`, `grpjquota`, `jqfmt=vfsv1`, ensured by `pmssEnsureQuotaOptions`). The journal keeps usage consistent across crashes, so a recount on a host whose quota has stayed on since its last completed recount has nothing to repair.

## Options Considered

- Keep the cycle on every update and re-apply limits afterwards. The account JSON is not an authoritative limit source (limit changes can arrive outside it), so this could also overwrite correct limits.
- Serialize limit writes against the cycle with a lock. Limit writers outside PMSS do not take PMSS locks, and the enforcement-off window remains.
- Run the cycle during updates only when it can have something to repair.

## Decision

`update-step2.php` decides with `pmssQuotaHomeRecalculationNeeded()` before its quota-mount step, and runs `quotaFix.php` only when that returns true:

- the completion stamp `<state dir>/quota-recalculation.complete` is missing (the last cycle was killed, failed or never ran), or
- `quotaon -p /home` reports fewer quota types on than `/home` declares in fstab, or
- `/home` declares no quota types, or fstab cannot be read (the previous always-run behaviour).

The decision is taken before the quota-mount step because its remount turns journaled quota back on when it was off, without recounting usage. quotaFix removes the stamp before `quotaoff` and writes it only after a run with no critical failure and every declared type verified on. Run directly, quotaFix always runs the full cycle.

## Consequences

- Updates on healthy hosts no longer drop limits set during the update and no longer switch enforcement off.
- A cycle that is killed (the 1200 s step timeout) or fails leaves no stamp, so the next update recalculates even if a reboot or remount has turned quota back on in between.
- The first update with this change runs the cycle once, because no stamp exists yet.
- Usage recounts on a host whose last cycle completed and whose quota stayed on now happen only through a manual `quotaFix.php` run.
- Hosts that need the cycle still have the same race during that run.
- A `quotaon -p` exit status that undercounts enabled types makes the cycle run, which is the previous behaviour.

## References

- `scripts/util/quotaFix.php`, `scripts/lib/quota/state.php` (`pmssQuotaHomeRecalculationNeeded`).
- ADR 0013: ext4 native quota migration deferred.

## Amendment: an interrupted cycle re-enables quota on its way out

A cycle killed by the 1200 s step deadline left quota off for every account until the next update, which could be weeks away on a host that updates rarely: limits unenforced and usage frozen, not only stale. quotaFix now arms `pmssQuotaFixRestoreArm()` before `quotaoff`. A SIGTERM, SIGINT or SIGHUP becomes a normal exit (with pcntl), and a shutdown function runs `pmssQuotaFixEnforcementRestore()`: it removes the temporary files an interrupted `quotacheck` leaves and runs `quotaon -av`, which switches journaled quota back on with the previous counts. The completion stamp stays absent, so the next update still recounts. The restore is disarmed once quotaFix's own `quotaon` has run. A SIGKILL that lands before the restore finishes (the update step escalates 5 s after SIGTERM) leaves the earlier behaviour. The recount itself still needs to finish within the step deadline on a slow host; that is not changed here.

## Amendment: remember observed enforcement loss (2026-12-25, #1453)

The December 24 investigation and verdict agree on reusing the missing completion
stamp as the sole "recount owed" state. Their proposed predicates differ:
`pmssQuotaHomeRecalculationNeeded()` also returns true for unreadable fstab and
zero declared types. Those are update-time fallback policies, not evidence that
enforcement was lost, so cron must not use that boolean to delete a good stamp.

`updateQuotas.php` calls `pmssQuotaHomeRecalculationInvalidate()` before account
discovery, under its existing non-blocking cron lock and after exporting the lock
descriptor for child closure (ADR 0049). It first requires an existing stamp,
then reuses the declared-type reader. Unreadable fstab, a missing `/home` entry
and zero declared types preserve the stamp without running commands. It queries
`quotaon -p /home` first; healthy or inconclusive counts stop there. Only a valid
shortfall needs `mountpoint -q /home` before stamp removal. Both commands use
the existing 20-second report deadline and process-group runner, including its
kill grace. Only a mounted `/home` and a conclusive enabled-count shortfall remove
the stamp. The successful removal is logged to `updateQuotas.log`. No recount,
quota toggle, new cron entry, state file or setting is introduced.

This ordering removes one command launch from each healthy per-minute pass.
The observer validates raw captures directly instead of wrapping the maintenance
count normalizer and mapping failures to a synthetic count of 255. It keeps the
shared fstab parser, process runner, deadline, lock and stamp; no additional
capture abstraction is needed. Update-time count normalization is unchanged.

The observer rejects malformed results, stderr diagnostics, empty/NUL-containing
quota output and exit statuses outside the quota count range 0..3 (user, group,
project). Launch failure uses 255, not 1, so it cannot look like partial
enforcement. Failed or timed-out probes preserve the stamp and log a warning;
unlink failure also logs a warning without claiming invalidation. The stamp is
re-statted before unlink: a stamp removed or replaced during the probes is left
alone. The cron lock serializes observers, not manual quotaFix runs; the stat
check reduces that race but does not make stat/unlink atomic.

An uptime grace period is deliberately omitted. A bounded positive mountpoint
check addresses the known non-mountpoint-zero ambiguity directly, without
guessing how many minutes boot recovery takes. A mounted filesystem sampled
before boot enables quotas can still trigger a recount. The mount and quota
queries are not an atomic filesystem snapshot, and the existing count comparison
does not identify which types are enabled when extra undeclared types are on.
Healthy hosts retain their stamp and their update skip. Update eligibility and
quotaFix's removal/completion rules otherwise stay unchanged.

Limits and follow-on work:

- Sampling misses off intervals between cron passes, while cron is stopped, and
  while PMSS is not running (including rescue-system repairs). An interval seen
  only while `/home` is unmounted is inconclusive and leaves the stamp intact.
- Already-affected hosts whose quota is back on retain their old stamp; this
  patch does not repair historical drift. They still need a deliberate
  `quotaFix.php` run. Drift while enforcement remains on is also out of scope.
- Invalidation schedules no job: the recount waits for the next update, with no
  upper bound on that wait. This is detection/persistence, not immediate relief
  for accounts blocked by a stale usage counter.
- #970 remains the independent completion/retry dependency: a slow recount can
  still exceed update-step2's 1200-second deadline on every update. Its November
  29 re-scope calls for a retry outside that deadline, consuming this same missing
  stamp, not a du-versus-repquota scanner. This patch can ship before that work,
  but cannot promise a completed recount without it.
- quotaFix still has no array-rebuild/readiness gate. A later update may recount
  while an array is rebuilding, and any recount retains the lost-limit race
  described above and interrupted-quota-file risk in ADR 0159.

Hermetic coverage executes the observer and cron with temporary fstab/stamp
files, injected command results and PATH tools: healthy skips, off/on persistence,
unknown declarations, absent stamps, mount/probe failures, timeout with partial
output, unlink failure, concurrent stamp replacement, cron lock contention and
child descriptor closure. Live Debian boot ordering and real unmounted/quota-off
transitions still require a disposable quota-enabled test machine; simulated
results do not establish those kernel/quota-tools behaviours.
