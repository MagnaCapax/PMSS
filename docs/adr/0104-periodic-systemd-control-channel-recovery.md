# ADR 0104: Periodic systemd control-channel recovery

Date: 2026-10-17
Category: architecture

Status: Proposed

## Context
An active `dbus` or `systemd-logind` unit does not prove its D-Bus control
channel works. When that channel wedges between PMSS updates, PAM session
creation can fail for SSH and cron across a host. The existing service guard
checks unit state, so it cannot identify this failure.

## Options Considered
- Keep detection in update preflights: leaves the gap between maintenance runs.
- Restart on unit state: the reported failure presents active units.
- Probe the functional channel from root cron and recover only on failure: chosen.

## Decision
Root cron runs a host-level check every 15 minutes. It requires a nonempty
`systemctl show --property=Version` result and a successful `loginctl
list-sessions` call. Each probe has a 15-second deadline. A failed probe runs
`daemon-reexec`, then restarts D-Bus and logind in that order. Each action has a
45-second deadline and stops the sequence on failure. The check probes again
after recovery, logs every attempt and result, and uses a lock to avoid overlap.

## Consequences
- A detected wedge can recover between updates without relying on unit state.
- A persistent wedge can cause one recovery attempt per 15-minute run; the
  dedicated cron log exposes repeated attempts for investigation.
- An unavailable cron daemon cannot run this check; cron availability remains
  covered by the existing service setup and guardrails.

## Failure-record amendment (2026-12-14, #1402)

The root cron entry records detection before its first failure log call, using
`pmssRuntimeDir() . '/systemd-control-channel-failure.json'` (normally
`/var/run/pmss/systemd-control-channel-failure.json`). The mode-0644 JSON record
contains integer `consecutive_failures`, `first_failed_at`, `last_failed_at`
(epoch seconds for timestamps), and string `reason` (`systemctl_version` or
`loginctl_sessions`). Missing or invalid prior state starts at count 1;
subsequent detections preserve the first timestamp. A missing directory is
created with mode 0700; an existing directory retains its mode. Writes use the
shared atomic JSON writer. Both successful paths silently clear the record;
failure paths leave it. I/O failure logs one warning without changing recovery
or exit codes. The injectable library callback defaults to no record I/O.

`systemTest` adds one system-only row after CLI-symlink checks: missing state
is OK with “no failure record”, unreadable or invalid state is WARN, and every
valid record is ERR with all four fields and `systemdControlChannelCheck.log`.
It reads stored evidence, avoiding a live probe that could block on PID 1.
Text-report exit codes and the recovery sequence remain unchanged.

Runtime state survives checks within the boot but disappears on the curing
reboot; the cron log retains history. A held check lock leaves the last record
visible even when later ticks skip. A hang in the very first probe, before
detection, remains unrecorded. No new cron entry, poller, threshold or setting
is introduced. Hermetic coverage includes record lifecycle, I/O failure,
write-before-log ordering, cron wiring and all reader grades; it runs on the
testing machine, with changed-file PHP syntax checks on the devbox.

## References
- Issue #1078
- `etc/seedbox/config/root.cron`
- `scripts/lib/systemdControlChannel.php`
