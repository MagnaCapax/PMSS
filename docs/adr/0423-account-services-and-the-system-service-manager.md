# ADR 0423: The system service manager is a root interface

Date: 2027-01-02
Category: architecture

## Status
Accepted

## Context
ADR 0118 keeps account names private on shared hosts. Session units are named after accounts, and `systemd-run`
uses the command line as a unit's description unless one is given. Both are part of what the system service manager
answers about, over the system bus and through the unit files under `/run/systemd/transient`.

## Options Considered
- Keep the earlier per-method deny list: looking up single units and
  reading their properties stays open to every account.
- Allow only an account's own units: a bus policy cannot express "own".
- Close the destination, its signals and the transient unit folder to non-root
  callers, and give account services one fixed description.

## Decision
- The system bus policy denies every non-root call to `org.freedesktop.systemd1`
  and delivery of its signals. Root is covered by the vendor root policy.
- Two exceptions keep each account's own `systemd --user` manager working:
  `Manager.AttachProcessesToUnit`, which it calls to move its own processes
  into its scopes, and the `Agent.Released` signal, which it listens for on
  legacy cgroup v1. The method refuses processes the caller does not own, and
  neither carries a unit description.
- `/run/systemd/transient` is `0750 root:root`, applied by update and at boot.
- Account services start with the description `PMSS account service`.
- After the bus reload the update asks for the service manager as the account `nobody`. An answered call ends the
  run as failed, because a rule file that does not parse is skipped without failing the reload.

## Consequences
- System unit queries (`systemctl status`, `is-active` and similar) are for root. `systemctl --user` and rootless
  Docker use the account's own manager.
- The panel reads resource use from cgroup files and VPN state from interfaces, so it has no caller on this bus.
- A unit keeps the description it started with until it restarts.

## References
- ADR 0118; ADR 0027; `scripts/lib/update/systemPrep/dbusPolicyHardening.php`;
  `scripts/lib/user/serviceLaunch.php`.