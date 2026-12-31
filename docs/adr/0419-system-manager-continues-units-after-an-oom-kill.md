# ADR 0419: System manager continues units after an OOM kill

Date: 2026-12-31
Category: architecture

## Status
Proposed

## Context
The reviewed measurements on #1335 show systemd stopping other processes in a
unit after one process is OOM-killed on cgroup v2. The recorded survival counts
are runs where the other processes survived, not individual process counts:

| cgroup v2 case | Without the setting | With `DefaultOOMPolicy=continue` |
| --- | --- | --- |
| Sibling in a service scope | 0 of 6 | 5 of 5 |
| Second Docker container | 0 of 5 | 5 of 5 |
| Process started from the web panel path | 0 of 3 | 5 of 5 |
| System service with `Restart=on-failure`, main process kept | 0 of 3 | 5 of 5 |
| Exhaustion at the shared slice limit | 0 of 3 | 5 of 5 |

On cgroup v1, siblings survived in 2 of 2 stage-1 runs without the setting and
5 of 5 runs with it. These are the issue's reviewed results, not new build-time
measurements. The kernel memory limit and victim selection stay the same;
systemd's response to the kill changes on the unified hierarchy.

## Options Considered
- Retain the default whole-unit stop: leaves the measured v2 failure in place.
- Set a policy at each service launch: scope policy is unavailable on Debian 11
  with systemd 247, so this cannot cover the supported launch path consistently.
- Set the system manager's default in its existing template (chosen).

## Decision
Set `DefaultOOMPolicy=continue` after `DefaultTasksMax=65535` in
`etc/seedbox/config/template.systemd.system.conf`, before its final comment.
The existing update path copies this template to `/etc/systemd/system.conf` and
reexecutes the manager. A regression test requires exactly one active directive
with the value `continue`.

This fixes a measured defect on the defensive v2 path permitted by ADR 0019:
it adds no writer, applier or cgroup-mode branch. The production cgroup v1 boot
pin stays, ADR 0019 is unchanged, and #1335 remains open. Pinned hosts retain
their existing OOM behavior. No tenant memory bound, validation check or
`hidepid=2` policy changes.

This is the system manager's default only. Units with their own OOM policy or
delegation retain their behavior. The per-user manager is not covered; neither
`user.conf`, the service launcher, watchdogs nor Docker/runc settings change.

## Consequences
- A single OOM kill no longer causes the system manager to stop the remaining
  processes in a unit that uses this default on cgroup v2.
- Processes that a whole-unit stop would clear can remain, including containers
  after a killed `dockerd` (#1491) and an old PHP pool after a killed web server
  (#1495). The Docker lifecycle evidence used SIGKILL, not an actual OOM kill;
  continued memory pressure can cause another kill.
- Rollback is a revert delivered through the update run (ADR 0272). It restores
  the previous default but does not clear processes already left behind.
- Reconsidering the pin still requires #1491, cgroup-mode detection on Debian 13
  (#1494), #1495, persistent panel OOM status (#1512), a per-account swap bound
  on v2 (#1137), and I/O checks on real disks, including md RAID/BFQ fairness.

## References
- [Issue #1335](https://github.com/MagnaCapax/PMSS/issues/1335), including the
  [measured counts](https://github.com/MagnaCapax/PMSS/issues/1335#issuecomment-8068283223)
  and the 2026-12-31 review verdict.
- [ADR 0019: Production cgroup v1 pin](0019-production-cgroup-v1-pin.md).
- [ADR 0272: Changes reach a server only through update](0272-pmss-changes-reach-a-server-only-through-update.md).
