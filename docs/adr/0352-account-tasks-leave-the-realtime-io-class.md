# ADR 0352: Account tasks leave the realtime I/O class in one update pass

Date: 2026-12-01
Category: architecture

## Status
Accepted

## Context
`root.cron` gives root's own shells the realtime I/O class (`ionice -c1`). The line now selects
by real uid, so nothing else is promoted. A task promoted under the older line keeps its class,
and so does every task it started, until that task ends. Long-lived shells and multiplexer
sessions of accounts can therefore still hold the class on a host that has not restarted them.
Which tasks those are is a per-task check (uids, thread, class) that does not fit a
`ps | awk | xargs` line, and since nothing promotes account tasks any more the leftovers need
one pass per host, not a pass that repeats for as long as the host runs.

## Options Considered
- Wait for the tasks to end. Rejected: long-lived shells keep the class for months.
- A `scripts/cron` job every ten minutes. Rejected: it would fork one `ionice` per account task
  on every run for as long as the host lives, to find nothing after the first run.
- One more `ps | awk | xargs ionice` line. Rejected: `ps` does not show the I/O class, so a line
  cannot tell a realtime task from any other and would reset every account task.
- A one-time step inside the update run (chosen, ADR 0272): the update already runs once per
  release, at the update pace, and a one-time host change is a step inside it.

## Decision
`update-step2.php` calls `pmssIoPriorityAccountDemoteUpdateStep()` after root cron has been
restored and the completion markers are written, as a soft-fail step. It walks `/proc`. For each
task whose real, effective, saved and filesystem uid are all at or above the account floor (1000),
and that is not pid 1, pid 2 or a child of pid 2, it reads the class with `ionice -p`. A task found
in the realtime class is put in best-effort level 4 and read again. Before changing a task the step
reads its status a second time, so a reused id is skipped; a task that ended in between is not a
failure. Threads are handled one by one, because the class is a per-thread setting. Tasks that
already hold another class are not touched, so a second pass changes nothing.

One `ionice` call reads one task: its manual page documents `-p PID` as a single id and the class
line it prints (`realtime: prio 2`) names no id, so with several ids in one call the lines could not
be matched to ids when one of them ended. The cost is one short call per account task, once per host.

The pass is bounded: no more than 20000 tasks and 120 seconds, checked before each call. When it
stops at either limit the log says so and the step records `resume <pid>` (the last process it
finished) under `/var/lib/pmss/ioPriorityAccountDemote`; the next update continues after that
process. A pass that finished without a failed change records `done` and later updates return at
once. A failed change, or a task that still exists but whose class could not be read, records nothing, so the next update repeats the pass from the same place.
`PMSS_DRY_RUN` lists what it would change and records nothing.

The step never fails the update: it catches every error, logs a warning and returns 0. The update
log carries at most 50 lines naming the changed tasks, plus one summary line with the totals.

## Consequences
- After one finished pass no account task holds the realtime class; root's own shells keep it.
- The record is written by the update itself and is no host switch in the sense of ADR 0272.
- A task started later from a root shell that holds the class (an operator's own `su` session, for
  example) inherits it and is not found by a later update: the pass runs once per host, and the line
  that promotes by real uid no longer promotes account tasks directly.
- A single process with more than 20000 threads cannot be finished within the task limit.
- Tests: `IoPriorityAccountDemoteTest` runs the walk and the step against a fake `/proc`.

## References
- `scripts/lib/update/ioPriorityAccountDemote.php`, `scripts/util/update-step2.php`, `etc/seedbox/config/root.cron`
- ADR 0272: PMSS changes reach a host only through its update run.
