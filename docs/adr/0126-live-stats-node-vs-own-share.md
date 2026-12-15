# ADR 0126: Live stats — node total versus the customer's own share

Date: 2026-10-17
Category: architecture

## Status

Proposed (prototype validated on a playground host; discussion in MagnaCapax/PMSS#1071).

## Context

"Is my box slow, or is the node?" is a frequent support question. Customers can
see their own counters (`stats.php`, `~/.resourceData`, `~/.trafficData`) but
not how those relate to the whole node, and there is no 24 h trend. The raw
inputs mostly exist already: `resourceLog.php`, `trafficLog.php` and
`trafficIngressLog.php` write per-user five-minute samples. Missing are the
node totals in the same shape (CPU time, RAM in use, network bytes).

## Options Considered

- Read live counters on every page view: needs privileged data, costs CPU per
  request and cannot give averages. Rejected.
- Third-party monitoring daemon (netdata, see #3): new service and attack
  surface per node. Rejected.
- Sample once per second or minute: needless load. The data already exists at
  five-minute resolution, which is enough for 15 min / 1 h / 24 h averages.
- Reuse the existing five-minute logs and add only the node totals, kept in a
  fixed-size ring buffer: selected.

## Decision

`scripts/cron/liveStatsLog.php` runs at minute 1 of every five-minute slot,
after the collectors it depends on. It does not read or flush any per-user
counter itself; it reads only the newest line of the existing per-user logs
(ignoring lines older than seven minutes) and three node files
(`/proc/stat`, `/proc/meminfo`, `/proc/net/dev` of the interface `detectPrimaryInterface()` returns; `PMSS_LIVESTATS_IFACE` overrides it for hosts whose PMSS network config names another NIC).

Each run appends one sample to two kinds of ring buffers (288 slots, 24 h):

- `/var/lib/pmss/public/node-live.json` — node sums only, world-readable, same
  pattern as `host-pressure.json`.
- `/var/lib/pmss/live/<user>.json` — that user's samples, `root:<user> 0640`
  inside a `root:root 0711` directory (users cannot list it).

Account samples optionally carry `thr` (the runtime marker's cap in Mbit/s) and `thr_mtime` (its modification time) only while a marker exists; Welcome trusts only its own newest sample, no more than 15 minutes old, and rejects missing, malformed or future-dated throttle facts (Refs #910).

The customer panel (`etc/skel/www/statsLive.php`) reads
those two files and renders averages for 15 min, 1 h and 24 h plus a 24 h trend
as server-side SVG. No JavaScript, no polling, no `/scripts` access (ADR 0016).

Network samples add `tx_capacity` and `rx_capacity` in Mbit/s (zero means
unknown). Both use the sampled interface's detected link speed; egress is
also bounded by its configured shaping rate, or uses that rate alone when
detection is unavailable. A different `PMSS_LIVESTATS_IFACE` never inherits
the configured interface's shaping rate. The guessed `getLinkSpeed()` fallback
is not a capacity. Bars and the 24 h trend use the latest sample's capacity
as their fixed scale, with fills clipped at 100%. Unknown capacity, including
older samples without these fields, leaves the numbers visible and hides the
network bars and trend lines (Refs #1141). Each affected average cell and trend
cell displays "Capacity not sampled yet" instead of an unexplained blank; numeric
rates remain visible. This applies independently to each direction, including
undetected inbound speed and a latest sample without capacity after earlier
samples carried it. No older capacity or guessed scale is substituted (Refs #1253).

Privacy rule: a customer sees the node total and their own numbers, never
another customer's samples. Ring files are not placed in `/home/<user>` so a
tenant cannot replace them with a symlink that a root writer would follow.

Scope: cgroup v1 production hosts (ADR 0019). No v2-specific code is added; the
per-user samples come from the logs that already handle the cgroup mode.

## Consequences

- One small cron job per host; the per-account cost is two short log-tail reads
  and one JSON rewrite. Revisit if hosts carry thousands of accounts.
- Disk: about 21 KB per account (288 samples), rewritten every five minutes.
- A user log line is counted once: a line at or before the previous sample's time
  is ignored, so an early, repeated or late collector run never double counts.
  If a collector finishes after minute 1, its value lands in the next slot.
- Ring files of accounts that no longer exist are removed on each run, so a
  re-used username does not inherit another tenant's history.
- Node CPU/RAM/network are host-wide, so the share of a customer is a share of
  host capacity, not of their quota. Quota-relative figures stay in `stats.php`.
- `www-data` is part of the managed account list and gets a ring file as well.
- Log timestamps are local time; a DST fall-back hour can hide one slot of user
  values (the node totals are unaffected).
- Log-tail reads return the existing unavailable result (`null`) when file size,
  seek, or read fails, and reject NUL-containing paths before filesystem calls.
  Opened streams close even when those operations throw; the original exception
  propagates. Successful tail selection and partial-line handling are unchanged.
- The tail stream read is capped at 1024 bytes even when a concurrent append
  makes the size check stale. Stable-file results and incomplete-line rejection
  retain their existing behavior. `LiveStatsLastLineSafetyTest` covers growth
  and exact-budget boundaries; fixtures run only on testing machines.
- Tail acquisition opens non-blocking and matches the opened device/inode to a
  regular-file snapshot before seeking or reading. Missing metadata and file
  substitutions return `null`; acquired streams close on refusals and metadata
  exceptions. Hard-linked regular logs, tail bytes, growth handling and parsing
  keep their prior behavior. `LiveStatsLastLineSafetyTest` injects these failures
  without opening host logs.
