# ADR 0049: In-script pmssLockFileAcquire is the canonical cron concurrency lock

Date: 2026-09-02
Category: architecture

## Status
Accepted

## Context
PMSS cron entrypoints that must not overlap have been guarded two different ways,
with no decision record adjudicating which is canonical:

- **In-script lock** — the script calls `pmssLockFileAcquire(pmssRuntimeLockPath('pmss-<name>.lock'), true)`
  (from `scripts/lib/runtime/locks.php`, "shared by CLI tools and cron entrypoints"), and on
  acquire-failure logs "already running; skipping" and `exit(0)`. Used by 9+ scripts
  (trafficLog, userTrackerCleaner, update-step2, usageAlertsNotify, and others).
- **Outer cron `flock`** — `etc/seedbox/config/root.cron` wraps the invocation in
  `flock -xn ... pmss-<name>.lock /scripts/cron/<name>.php`. Used by 6 scripts
  (updateQuotas, checkRootlessDocker, trafficIngressLog, trafficLimits, trafficStats,
  trafficIngressStats).

The two mechanisms are not equivalent. The outer cron `flock` only guards the cron
invocation path — a manual or test run of the script (`php /scripts/cron/<name>.php`) gets
NO concurrency protection. The in-script lock guards every invocation path and is
symlink/device-safe and handle-verified.

Having both mechanisms present is actively dangerous when they target the same lock path:
commit `cff1c67a` (2026-09-01, Refs #850) added an outer `flock` on `pmss-trafficLog.lock`
to a script that already self-locked on that exact path. The outer `flock` held the lock for
the whole child run, so trafficLog's own `pmssLockFileAcquire()` failed every invocation and
the script skipped 100% of runs — silently disabling egress traffic accounting and, through
it, egress traffic-limit enforcement, fleet-wide. Reverted in `261bd3e9`.

## Options Considered
- Option A - keep both mechanisms, chosen per-script. Preserves current behavior but leaves
  the double-lock collision class live and the choice undocumented (the state that produced #850).
- Option B - standardize on the outer cron `flock`. Rejected: it does not protect manual/test
  invocations, and the lock is expressed as bespoke per-line strings in root.cron (six slightly
  different invocations, each a place to get the lock path wrong).
- Option C - standardize on the in-script `pmssLockFileAcquire`, remove the outer cron `flock`
  wrappers, and for genuinely idempotent scripts (overlapping runs are safe) drop the wrapper
  without adding a lock rather than gold-plating one on.

## Decision
Choose Option C. The canonical concurrency-lock for a PMSS cron entrypoint is the in-script
`pmssLockFileAcquire(pmssRuntimeLockPath('pmss-<name>.lock'), true)` idiom. A cron entrypoint
that can overlap harmfully self-locks internally; the outer cron `flock` wrapper is not used.
A script whose work is genuinely idempotent (e.g. systemd IPAccounting cumulative+delta
counters) needs no lock at all and carries neither.

Cron entrypoints share `pmssCronLockAcquire()` in `runtime/locks.php` for this
acquire-or-skip sequence. It retains the `pmss-<name>.lock` path and non-blocking
primitive; callers retain the returned stream for their entire run. Callbacks
preserve legacy logging and exit statuses, and watchdogs retain their existing
`pmssUserWatchdogLockAcquire()` descriptor-export step for child services.

The rootless Docker watchdog exports its acquired cron lock through
`pmssLockHandleExportChildCloseFds()` before any `runCommand()` call (Refs #949).
The shared shell wrapper closes that descriptor before launching child helpers,
so long-lived Docker daemons cannot retain the watchdog lock after it exits.
This prevents new leaks; existing inherited locks remain held until every
process retaining the descriptor exits.

The account watchdog lock and the account creation and rebuild locks are opened with mode
`ce` (close-on-exec), as the permission lock already is. No child keeps them, whichever
launcher starts it. A job the run leaves behind, such as a documentation fill, can run for
an hour; a rebuild lock it kept would refuse every restart of that account. Other locks keep
mode `c` until each caller is checked. `AccountLockReleaseTest` covers the three locks.

Lock acquisition rejects empty modes, modes containing NUL bytes, and all
`w`-prefixed modes before opening the target or creating its parent directory.
Opening with `w` would truncate stored state before `flock()` could reject a
competing acquisition. Rejection returns `false` with `busy=false`, following
the existing invalid-input failure path. Non-truncating modes, including the
default `c` and counter-state `c+`, retain their creation and contention behavior.
`RuntimeLockSafetyTest` covers preserved contents, untouched missing paths,
busy-handle policies, and ordinary lock creation and release.

`scripts/lib/tests/development/CronDoubleLockGuardTest.php` (commit `ad6e852a`) enforces the
load-bearing invariant deterministically in CI: no `root.cron` cron script is BOTH
outer-`flock`-wrapped AND self-locking on the same lock path. That test makes the #850
collision class structurally impossible regardless of migration progress.

The migration of the 6 currently-outer-`flock` scripts to this convention (add the in-script
lock where a lock is needed, drop the outer `flock`, one script per commit, verifying each
script's idempotency and updating the existing flock-asserting tests) is tracked in issue #853.

## Consequences
- Traffic aggregation runs its no-argument account loop inside the locked cron
  process (Refs #890). Detached traffic workers would re-enter the same lock and
  skip aggregation. Both ingress and egress use `TrafficStatsProcessor`, which
  filters discovered entries through its existing validator, including base-user
  mapping for localnet series. Explicit single-account invocations retain their
  validation and processing path.
- Resource aggregation follows the same model. `ResourceStatsProcessor` runs inline
  (`$detachedWorkers = false`) and keeps its `resourceStats.lock` for the whole
  no-argument run; the shared loop now takes the run-lock hook for inline processors
  too. Detached per-account workers held the lock only through the descriptor they
  inherited, so serialization depended on that leak, and one hung worker made later
  runs skip without a message. A busy lock is now logged, and each run logs a start
  line, its account count, duration and slowest account. The lock stays at
  `<runtime dir>/resourceStats.lock` rather than `pmssRuntimeLockPath()` for now: the
  first run after the update must exclude workers the previous code started, which
  still hold the old path. Moving it is a separate change with the one-run overlap the
  2026-09-24 amendment describes.
- Positive: one lock mechanism, protecting every invocation path (cron, manual, test), not
  only the cron path.
- Positive: the #850 double-lock collision class is eliminated structurally (guard test) and
  by convention (never two locks on one path).
- Positive: removes bespoke per-line `flock` lock-path strings from root.cron; the lock lives
  next to the code that needs it.
- Negative: a migration is required (#853); it touches billing/quota cron code and must be
  done per-script with idempotency verification, so it is deliberately staged, not swept.
- Negative: existing tests that assert the outer `flock` is present
  (`scripts/lib/tests/development/updateQuotasGuardTest.php`) must be updated to the
  in-script-lock expectation as each script migrates, or CI breaks.
- Follow-ups: complete the #853 migration; `updateQuotasGuardTest.php` assertions updated
  per-script; this ADR governs new cron entrypoints from now (self-lock in-script, never wrap
  in an outer `flock` on the same path).

## References
- Issue #850 (the double-lock incident) and #853 (the migration)
- Commits: `cff1c67a` (introduced the collision), `261bd3e9` (reverted trafficLog's), `ad6e852a` (guard test)
- `scripts/lib/runtime/locks.php` (`pmssLockFileAcquire`), `scripts/cron/trafficLog.php` (the model idiom)
- Prior cron-guard precedents: commits Refs #456 (updateQuotas), #756 (checkRootlessDocker)

## Amendment 2026-10-14: lighttpd account post-check status

The no-argument lighttpd cron invocation retains its busy-lock exit 0 and skip line.
The updater's single-account invocation returns 75 on the same busy lock so its
opt-in step policy records `SKIP`, not a successful check. Both modes keep one
shared lock; no wait or second account lock is introduced. Other cron jobs and
ordinary command failures keep their existing exit and logging behavior.

## Amendment 2026-09-24: lock location

Runtime locks resolve through `pmssRuntimeLockPath()` / `pmssRuntimeLockDir()` to the
root-owned `/run/pmss/locks` directory (0700, created or tightened on use; `flock()` needs
no write access, so other accounts must not be able to open the lock files at all; the
`/run/pmss` parent stays 0755 because customer-side code reads other state there), not to the shared
`/run/lock` or `/tmp`. Every caller of these helpers runs as root (`/scripts` is 0750 root),
so their lock entries belong in a directory only root controls.
Bespoke lock paths (addUser, userTrackerCleaner, the web-root reconcile lock default,
processWatchdog.sh) now use the same directory. Cleanup steps also remove legacy entries in
`/run/lock` and `/tmp`. `PMSS_RUNTIME_LOCK_DIR` overrides the directory for hermetic tests.
During the update that ships this change, a process still holding a lock at the old path does
not exclude one run of the new code; that overlap is one run long.
