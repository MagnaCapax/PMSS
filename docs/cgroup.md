# Cgroups (Resource Control) in PMSS

This document explains how PMSS configures Linux cgroups (via systemd) for per‑user resource control on Debian 10/11/12, how to inspect/apply limits, and how to tune defaults safely.

## Overview

- Production pins cgroup v1 on every Debian version (ADR 0019); v2 detection remains for portability.
- PMSS detects the kernel cgroup mode and renders a systemd user slice drop‑in accordingly:
  - v2: `etc/seedbox/config/template.cgroup.user-slice.v2.conf`
  - v1: `etc/seedbox/config/template.cgroup.user-slice.v1.conf`
- Admin drop‑ins are written to `/etc/systemd/system/user-.slice.d/15-pmss.conf`. Vendor paths are not used.
- An aggregate physical bound is written to `/etc/systemd/system/user.slice.d/15-pmss-aggregate.conf` from `etc/seedbox/config/template.cgroup.user-slice.aggregate.conf`: `MemoryMax` on `user.slice` = full RAM (MemTotal plus what the virtio balloon holds) minus `max(1536 MiB, min(10%, 1.25 x vm.min_free_kbytes + 512 MiB))` (24576 MiB at the 1 GiB min_free floor gives 22784 MiB). It bounds the sum of all tenants only and changes no per-account limit; see [ADR 0296](adr/0296-aggregate-memory-bound-on-the-user-slice.md). On cgroup v1, `scripts/cron/cgroupUserSliceMemswApply.php` sets `memory.memsw.limit_in_bytes` to that limit plus a swap headroom, so that a runaway tenant is killed once memory plus swap overflows (ADR 0298) while swap stays on top of the RAM bound: the headroom is a percentage of the system's swap, 50 by default, and per-host configuration in `/etc/seedbox/config/userSliceSwapPercent` (one whole number; 0 means no headroom, memory plus swap equal to the bound; above 100 means 100; missing or malformed means 50); see [ADR 0373](adr/0373-swap-headroom-on-top-of-the-user-slice-memory-bound.md). Rollback: delete the `15-pmss-aggregate.conf` drop-in and run `systemctl daemon-reload`; the cron then sets the memsw limit to unlimited.
- When policy defines descriptor caps, PMSS writes `/etc/systemd/system/user@.service.d/20-pmss-limits.conf` with `LimitNOFILE=soft:hard`.
- Root (user‑0.slice) is always unlimited. A boot + periodic check enforces this.

## Defaults & Policy

Defaults are computed conservatively with guardrails:

- MemoryHigh ≥ 250 MiB (floor) and ~10% of total RAM by default.
- MemoryMax = min(1.5 × MemoryHigh, 95% of total RAM).
- CPUWeight=200, IOWeight=200, TasksMax=4096.
- CPUQuota = 85% of Total Logical Cores (e.g., 1020% on a 12-thread system). Falls back to 600% if detection fails.

The policy lives in `/etc/seedbox/config/cgroup.policy.php` and comes from the
repository on every update. Every host runs the same policy: a setting changes in
this file in the repository and reaches hosts through the rolling update. Hosts
carry no local policy file, and a leftover `cgroup.policy.local.php` is ignored
([ADR 0233](adr/0233-no-host-local-cgroup-policy.md)).

Remaining TODOs: scheduler-aware IO auto-policy, burst allowances +
policy-level net shaping hints.

Guardrails always apply: MemoryHigh ≥ 250 MiB; MemoryMax ≤ 95% of RAM.

Policy integer projections share `pmssNumericInt()` in `scripts/lib/runtime/values.php`.
It retains PHP's numeric acceptance and native cast; callers retain positivity,
floors, caps and defaults. Exact unsigned counters keep their stricter parser.

BFQ kernel-weight reads and IO policy values reject raw NUL bytes before
whitespace normalization. Corrupt weights retain the unreadable `null` result;
corrupt policy fields are omitted independently, preserving valid siblings.
Ordinary whitespace, scalar policy conversions, property order and weight bounds
remain unchanged. `CgroupPolicyTextInputSafetyTest` covers these pure boundaries;
execution belongs on testing machines, with changed-file PHP syntax checks here.

Device discovery also checks mount paths, mount-source observations and sysfs
major:minor records for NUL bytes before trimming. Non-text command/read results
retain the existing unavailable result; explicit BFQ sources use the same raw-byte
guard before topology discovery. Valid whitespace normalization, command bytes,
partition-to-disk mapping and scheduler selection remain unchanged.
`CgroupDeviceObservationSafetyTest` intercepts commands, sysfs and topology probes;
execution belongs on testing machines, with changed-file PHP syntax checks here.

Partition discovery requires a nonempty, NUL-free string at the singleton
result's native list index before deriving the parent disk or reading its token.
The complete path must match `/sys/block/<disk>/<requested-device>/partition`,
with a plain disk name other than `.` or `..`. Unrelated roots, partition names,
suffixes and extra path components cannot redirect the token read.
Malformed singleton results use the existing unavailable `null` result; valid mapping
and empty, failed or ambiguous discovery keep their existing fallback behavior.
`CgroupPartitionDiscoverySafetyTest` intercepts discovery and both default and
injected reads; execution belongs on testing machines, with changed-file PHP lint here.

## Extension Status Matrix (#121)

Current state for the cgroup policy extension TODOs:

- **Per-device IO controls**: Implemented.
  - Global policy supports `mounts` entries (`ioWeight`, `readBw`, `writeBw`, `readIops`, `writeIops`) that are translated into `IODeviceWeight` and IO throttle directives.
  - `userConfigCgroup.php --apply --defaults` expands policy `mounts` entries to per-device IO properties when mount device resolution succeeds.
  - Per-user CLI supports `--device` + `--io-profile` and explicit IO bandwidth/IOPS flags.
  - Remaining gap: richer scheduler-aware auto-detection policy remains TODO.

- **Per-user io.cost exposure**: Implemented with scheduler guard.
  - Per-user knobs `ioCostQos` / `ioCostModel` map to `--io-cost-qos=...` / `--io-cost-model=...` on `userConfigCgroup.php`.
  - PMSS resolves `/home` to major:minor automatically and prefixes io.cost nested keys when the device token is omitted.
  - If an io.cost value includes an explicit major:minor token, it must match the resolved target device; mismatches are skipped.
  - io.cost writes are skipped when BFQ is active on any block scheduler queue (kernel-level incompatibility).
  - PMSS writes io.cost to root cgroup files (`/sys/fs/cgroup/io.cost.qos`, `/sys/fs/cgroup/io.cost.model`) and mirrors to the user slice path when the kernel exposes those files there.

- **NOFILE limits**: Implemented.
  - Policy keys `limitNoFileSoft` / `limitNoFileHard` are consumed during system prep.
  - PMSS writes `/etc/systemd/system/user@.service.d/20-pmss-limits.conf` with `LimitNOFILE=soft:hard` when both values are valid.

- **CPU/memory/tasks profile families**: Implemented.
  - Built-in CLI shorthands (`low`, `high`, `heavy`) remain available.
  - Policy can extend/override profile maps via `profiles.cpu`, `profiles.mem`, and `profiles.tasks` using positive numeric values.
  - `profiles.io` can extend/override IO profile shorthands (`--io-profile=<name>`) using `ioWeight`, `cpuWeight`, `tasksMax`, `readBw`, `writeBw`, `readIops`, and `writeIops`.
  - Invalid profile entries are ignored, preserving baseline behavior.

- **Per-user burst allowances**: Not implemented yet.
  - No time-boxed "temporary MemoryMax raise" workflow exists in current policy.

- **Network IO shaping hints in cgroup policy**: Not implemented yet.
  - Network shaping remains managed by FireQOS configuration and user traffic limit files, not cgroup policy keys.

### Pending backlog contracts (#121)

The remaining extension work is tracked as explicit backlog contracts so future
changes stay incremental and reviewable:

| Extension | Current state | Next contract before implementation | Guardrail to preserve |
| --- | --- | --- | --- |
| Per-user burst allowances | Pending | Define policy schema + expiry semantics for temporary `MemoryMax` raise in one ADR/issue step | Burst must be explicit opt-in and always time-bounded |
| Network shaping hints in policy | Pending | Define policy-to-FireQOS mapping and conflict resolution with existing traffic limit files | Existing FireQOS defaults remain authoritative until mapping is proven |
| Scheduler-aware IO auto-policy | Partially pending | Keep current mount-based IO controls; add scheduler detection only as additive hints | Never remove explicit per-device mounts policy behavior |

Reference point: `etc/seedbox/config/cgroup.policy.php` contains the live
extension TODO markers for these pending items.

## Per‑User Utility

`cgroup/Manager.php` retains the CLI lifecycle and public sizing methods.
`cliInput.php` parses options once; `profiles.php` applies selected profiles using
the policy file's flat fields. `ioPlan.php` resolves devices and plans guarded IO
writes, while `cliDisplay.php` renders help, configuration, counters, and plans.
Action checks and latency pairs stay inline in the CLI lifecycle; io.cost
major:minor lookup stays with its write planner and uses the shared policy validator.
There is no translated profile catalog or diagnostic-result envelope between
these modules. The CLI output, return codes, validation, and production v1 pin
(ADR 0019) remain unchanged; `UserCgroupUtilTest` locks profile/option output.

Numeric option validation rejects arrays, objects and resources before string
conversion, using the existing integer or integer/infinity refusal. Object
conversion hooks cannot supply option text. Scalar conversions, null-as-absent
options, latency positivity and validation order retain their existing results.
`CgroupCliInputSafetyTest` covers this boundary without host probes or cgroup
writes; execution stays on testing machines, with changed-file PHP syntax checks
on the devbox.

Shared systemd property readers treat overflowed time spans and CPU percentages
as unavailable (`null`). Both direct percentages and time-derived percentages
must round to a positive PHP integer before conversion. Finite time spans,
ordinary quota rounding, and direct-percentage precedence retain their existing
behavior; `SystemdSlicePropertiesCharacterizationTest` covers these boundaries.
NUL-containing captures return the requested keys with empty values before any
whitespace normalization. Standalone trailing-integer, time-span and CPU-quota
parsers likewise return `null` for NUL-containing selected values; a malformed
direct quota does not select the fallback time-derived quota. Valid whitespace,
device-qualified integers and direct-quota precedence keep their existing results.
The integer-property mapper also rejects NUL-containing selected values before
an optional default can hide corruption. A used default must be a native integer;
malformed defaults return `null` without conversion. Valid counters take precedence
over unused defaults, and missing-value handling with integer defaults is unchanged.
`SystemdPropertyIntegerEvidenceSafetyTest` covers these boundaries without host I/O;
execution stays on testing machines, with changed-file PHP syntax checks on the devbox.

Inspect and apply limits per user:

```
/scripts/util/userConfigCgroup.php USER [--status] [--config]
/scripts/util/userConfigCgroup.php USER --apply [--dry-run] [--defaults] [--cpu-weight=N] [--io-weight=N] [--tasks-max=N] [--memory-high=MiB] [--memory-max=MiB] [--cpu-quota-percent=N] [--io-latency-ms=MS] [--io-cost-qos=SETTING] [--io-cost-model=SETTING] [--device=/dev/DEV|/home] [--io-profile=hdd|nvme|bulk] [--io-read-bw=/dev/DEV:SIZED] [--io-write-bw=/dev/DEV:SIZED] [--io-read-iops=/dev/DEV:OPS] [--io-write-iops=/dev/DEV:OPS] [--wipe]
```

### Examples (explicit)

- Bandwidth limits:
  - `--io-read-bw=/dev/sda:5M --io-write-bw=/dev/sda:10M`
- IOPS limits:
  - `--io-read-iops=/dev/sda:100 --io-write-iops=/dev/sda:120`
- io.cost QoS/model:
  - `--io-cost-qos='enable=1 ctrl=user rpct=95.00 rlat=75000 wpct=95.00 wlat=150000 min=50.00 max=150.00'`
  - `--io-cost-model='ctrl=user model=linear rbps=834913556 rseqiops=93622 rrandiops=102913 wbps=618985353 wseqiops=72325 wrandiops=71025'`
- CPU/IO weights:
  - `--cpu-weight=200 --io-weight=200`
- Memory:
  - `--memory-high=600 --memory-max=900`
- Defaults from policy:
  - `--defaults` (loads `/etc/seedbox/config/cgroup.policy.php` and applies keys if present)

### Shorthand profiles

- `--device=/dev/sda --io-profile=hdd`
  - IOWeight=200; adds read/write bandwidth + IOPS throttles (5M/10M; 100/100)
- `--device=/home --io-profile=hdd`
  - Resolves the backing device for `/home` and applies the same throttles (uses `findmnt` or `PMSS_HOME_DEVICE` if set)
- `--io-profile=nvme`
  - No throttles by default; IOWeight=200 (weights often have limited effect on NVMe)
- `--io-profile=bulk`
  - Favor throughput: raises IOWeight (~500), CPUWeight (~300), TasksMax (~8192)
- `--cpu-profile=<name>`, `--mem-profile=<name>`, `--tasks-profile=<name>`
  - Uses built-in shorthands by default and policy-defined profile maps from `cgroup.policy.php` when provided.

### Behavior

- All flags are additive. If you pass only one flag (e.g., `--cpu-weight=300`), only that property is changed. Unspecified settings remain as they are.
- `userConfig.php` treats an explicit `IO_READ_IOPS` or `IO_WRITE_IOPS` value of `0` as a request to clear the matching `/home` systemd IOPS cap, so plan downgrades do not leave stale `IOReadIOPSMax` or `IOWriteIOPSMax` drop-ins behind.
- `--wipe` reverts the user slice (`systemctl revert user-UID.slice`) and sets MemoryHigh/Max to infinity and resets weights to defaults. It is rejected when mixed with resource, IO, defaults, or respect-existing modifier flags.
- `--dry-run` prints planned K=V and IO properties without changing the system.

## Per-account swap bound (cgroup v1)

Swap is not part of an account's RAM. On cgroup v1 systemd writes only `memory.limit_in_bytes` (MemoryMax), so an
account's `memory.memsw.limit_in_bytes` stays unlimited unless PMSS bounds it (PMSS#1137, ADR 0394; the `user.slice`
level is ADR 0373 and is not touched by this pass). `scripts/cron/cgroupAccountMemswApply.php` writes, for every
`user-<uid>.slice` of a managed account:

    memory.memsw.limit_in_bytes = MemoryMax + min(SwapTotal, clamp(swapFloorMiB, sold RAM / swapDivider, swapCeilMiB))

Sold RAM is the stored `ramMiB` of the account (the MemoryHigh basis, never MemoryMax; the live MemoryHigh stands in
when `ramMiB` is missing, an account with neither is skipped). Shipped values: divider 8, floor 500 MiB, ceiling
12288 MiB, so a 4000 MiB account may page 500 MiB and a 16000 MiB account 2000 MiB, never more than the installed swap.
The bound is a share of one account's memory plus swap, not a cure for a slow swap disk: where swap shares a spindle
or a busy system disk it caps how much one account can push there.

- **Per account:** `userConfig.php USER --swap-max-mib=MIB|infinity|auto` stores `swapMaxMiB` in the account's record. A
  whole number is the headroom in MiB (capped by the installed swap, 0 means RAM only), `infinity` removes the bound,
  `auto` returns to the host default. An invalid stored value is logged (`memsw.override_invalid`) and the default applies, never unlimited.
- **Per server:** the keys `swapEnabled` (false lifts every account's bound), `swapDivider`, `swapFloorMiB` and
  `swapCeilMiB` are in the shipped `cgroup.policy.php`. A server overrides one with an optional root-owned file of the
  same name under `/etc/seedbox/config/` holding one value (for example `swapDivider` containing `4`); updates never ship
  or remove these files. A value that is the wrong type, out of range, over 64 bytes, a link or owned by another user is
  refused and logged (`memsw.policy_invalid`, with the key, the value and the value used); the shipped value applies.
- **Kernel rules kept:** memory plus swap may not sit below the RAM limit (the target is never below the account's live
  or configured RAM limit, so the memory+swap limit is always written first), a value is never written below what the
  account held when it was read (an account over its bound is held at its usage plus 4 MiB and the value only falls as
  usage falls, so the write itself asks for no page cache reclaim; an allocation that outruns the slack makes the kernel
  refuse the write and the next run retries), and a RAM raise the kernel refused (systemd's MemoryMax above the live limit) is repaired
  by raising the memory+swap limit first. Runs at boot, every five minutes, after the slice step of `update.php` and
  after `userConfig.php` changes an account.
- **Consequence:** an account that uses its RAM limit plus its swap bound has processes killed inside its own slice
  instead of paging without limit. An account that is already above its bound the first time the pass finds it keeps
  what it holds: the hold above the RAM limit, at most 150 percent of the sold RAM and the installed swap, is stored as its
  own `swapMaxMiB` (`memsw.pin`, never replacing a stored value), so a reboot or a dip in usage does not drop it to the
  default (ADR 0394, amendment of 2026-12-28).
  `--swap-max-mib=auto` returns it to the default only while its usage is under it; a number lowers it. An account that
  is under its bound when found and later needs more still loses processes at the bound.
- **Rollback:** write `false` to `/etc/seedbox/config/swapEnabled` for one server (the next run lifts every account),
  or `cgroupAccountMemswApply.php --unlimit` for one run (`--user=NAME` for one account); `--dry-run` prints the plan.

## Direct bandwidth caps (v1)

`cgroup.bandwidthEnforce` in the shipped `cgroup.policy.php` defaults to `false`.
Setting it to boolean `true` enables explicit account JSON `IOReadBW`/`IOWriteBW`
caps in the existing `cgroupIopsLimitApply.php` pass (ADR 0345). There is no
host-local policy override. Mount/profile defaults are not copied into accounts.
Specs accept `/home:RATE` or `/dev/DEVICE:RATE`, with positive integer bytes/sec
and optional decimal `K`, `M`, `G`, `T` suffixes (1000-based, matching systemd).
The existing policy resolver maps `/home` or the named `/sys/block` device to
major:minor; unresolved explicit devices report an error instead of targeting `/home`.

Only changed values reach `blkio.throttle.{read,write}_bps_device`; successful
writes join the private cgroup apply audit. `--dry-run` previews changes and
`--census` never applies bandwidth. Empty, zero, malformed or removed specs leave
existing caps untouched, as does disabling this switch. Rollback therefore
requires explicitly clearing the affected device's bandwidth throttle after
disabling enforcement. Global defaults and existing IOPS behavior are unchanged.
Task placement and buffered-I/O limitations described below still apply; verify
process membership and actual throughput on a testing host before activation.

## Root Slice Safety

- Root slice (user‑0.slice) is never limited. PMSS installs an override and a repair job to enforce this:
  - At boot (after 20 seconds) and every 2 hours: `/scripts/cron/cgroupRootCheck.php` fixes limits if misconfigured.

## Aggregate I/O placement (v1)

On v1, blk-throttle does not propagate slice limits to child blkio groups.
The shipped `DefaultIOAccounting=yes` creates those groups for account scopes
and services, so populated slice throttle files alone do not prove enforcement.
BFQ weights remain hierarchical. ADR 0176 records the placement fix.

Before enabling it, run `/scripts/cron/cgroupIopsLimitApply.php --census` as root.
This read-only TSV report lists each configured account's computed read cap,
explicit write cap, recent read-IOPS P95, valid interval count and immediate
blkio child-directory count. `none` means no cap; `n/a` means unavailable data.
The existing direct-writer policy computes the caps, including explicit
overrides, storage-class floors and the md derivation exclusion.

P95 uses nearest rank over counter-delta rates in the last 24 hours from
`/var/log/pmss/metrics/<account>` and its uncompressed `.1` rotation. Each file
is limited to 16 MiB; larger/unreadable files are skipped. Timestamps use the
collector's local timezone. Duplicate timestamps are deduplicated; resets,
invalid counters and intervals over 15 minutes are omitted. These are
**slice-local** counters: child I/O can be missing before placement is fixed.
A low or zero P95 is not evidence that a cap is safe. Child-directory counts
include empty remnants and do not prove where processes run. Check actual
process membership and obtain representative uncapped measurements on testing
machines before planning rollout; the census does not authorize activation.

`cgroup.ioSlicePlacement` defaults to `true` ([ADR 0231](adr/0231-read-caps-enforced-by-default-and-contention-without-cap-stall.md)). There is no per-host opt-out ([ADR 0233](adr/0233-no-host-local-cgroup-policy.md)).

During runtime-template convergence on v1, PMSS installs
`/etc/systemd/system.conf.d/90-pmss-io-placement.conf` with
`DefaultIOAccounting=no` before its existing systemd reexec. Account slices keep
their explicit accounting and weights, while new scopes use the slice's blkio
group and share one aggregate cap. This also makes existing slice bandwidth
limits effective; inspect those values before activation. System services lose
default per-unit I/O accounting unless explicitly requested.

Already-running delegated user managers can retain their child blkio groups,
including rootless Docker and containers. Plan a user-manager restart or reboot
and verify membership before calling rollout complete. PMSS does not restart
accounts or move their processes automatically. Explicit I/O properties in
local unit drop-ins can still create child groups and require inspection.
Buffered-write limitations and the separate monthly-clamp persistence defect
are unchanged.

Setting the switch to `false` and running runtime-template convergence
removes only the PMSS placement drop-in before reexec, restoring the shipped
manager default. Unknown/v2 mode also removes that drop-in. Dry runs do not
create or remove it. No sysfs path guard or throttle validator is widened.

## I/O sharing observation and change history

Each full enforce cycle in the IOPS cron logs its allocation. Schema version 2 adds iowait windows and each account's `would_be` cap
using a separate all-account floor-charge pass as if IOReadIOPS were unset.
`proposed` retains its existing explicit/legacy behavior. Missing inputs make
`would_be` null; missing iowait alone never changes fallback or the 12/4/1 PSI
blend. The logged `iowait_blend`, `curb_factor` and `pool_uncurbed` describe
the curb applied to the pool.

Successful changed direct IOPS/BFQ writes append old/new values to the private
`/var/log/pmss/cgroup-apply.jsonl`. Dry runs, unchanged values, failed writes and
IOPS census produce no rows. Audit failures warn in syslog without changing
the cap or cycle outcome. Both audit and cycle logs are 0600 with daily/3650
compressed rotations and 50M splits. Mode `off` stops cycle output; successful
writes continue to audit independently.

Per-account metrics retain v1 counters and optionally read numeric some/full
I/O PSI avg300/totals from a UID-built hybrid unified path when present. This
does not add v2 enforcement or change billing. Missing interfaces omit keys.
Shared cgroup-v1 blkio and key/value counter readers skip NUL-containing rows
before trimming, retaining valid neighboring rows and later valid duplicates.
Zero counters, sentinel/overflow rejection, first numeric field precedence and
BFQ/throttle source selection remain unchanged for valid input.
`ResourceV1CounterInputSafetyTest` covers raw counter boundaries and both
collector projections with private fixtures; execution belongs on the testing VM.
Host iostat adds CPU and kernel contention observations after the legacy `time`
key, and never contains per-account rows.

`agentDiagnostics.php --json` includes static `io_sharing` probes for dynamic IOPS
mode/policy/log freshness, capacity and manager configuration, plus direct-slice
and all-descendant account task totals. Counts contain no account names or
PIDs. They complement the census: child-directory counts do not establish task
placement. Manager configuration and hybrid PSI likewise do not prove effective
blkio placement or safe cap values. See [ADR 0229](adr/0229-io-sharing-observation-and-audit-history.md)
and the [logging field map/read commands](observability/logging.md#io-sharing-observations).

## Enforced read IOPS rollout

[ADR 0230](adr/0230-enforced-read-iops-with-iowait-pool-curb.md) enforces read
caps in the existing IOPS cron; since [ADR 0231](adr/0231-read-caps-enforced-by-default-and-contention-without-cap-stall.md)
that is the shipped default on every host, with placement on. Running account
tasks reach the capped slice at the next user-manager restart or reboot; verify
membership before judging a host. The shipped mode is `auto`
([ADR 0271](adr/0271-read-caps-follow-the-kernel.md)): enforce on a kernel 6.12 or
newer with the cgroup v1 memory and blkio throttle controllers, off otherwise.
There is no host-local policy ([ADR 0233](adr/0233-no-host-local-cgroup-policy.md)).

A host still set to the removed `shadow` mode enforces.

The dynamic IOPS log-tail reader requires a native nonnegative size from the
verified open stream before calculating its 64 KiB tail offset. Missing or
malformed sizes return no records and close the acquired stream without seeking
or reading. Valid sizes retain the existing tail limit and partial-record rules.
Records are returned only after a native successful close; failed or malformed
close results discard the acquired records. Throwables retain their propagation
and normal cleanup precedence.
`DynamicIopsTailMetadataSafetyTest` covers these boundaries with memory streams;
execution stays on testing machines, with changed-file PHP syntax checks here.

The enforce-cycle log uses `pmssRunSnapshotLogTask()` from
`scripts/lib/runtime/snapshot.php`. A callback returning zero requires native
successful flush and close results for a stream it leaves open; otherwise the
task returns 1. Nonzero callback statuses retain precedence, and callbacks that
close their own stream retain responsibility for completion. Throwable cleanup
still restores the prior umask. `RuntimeSnapshotCompletionSafetyTest` covers
these completion boundaries with intercepted I/O and memory streams on the testing machine.

Enforcement requires a positive published read ceiling and ignores benchmarks.
Before applying the multiplier and iowait curb, the host base is at least 200
reads/s for HDD, 500 for SSD and 10,000 for NVMe. The NVMe pool floor
(`cgroup.readPoolFloors.nvme`) is separate from the 750 legacy per-account
floor ([ADR 0367](adr/0367-read-pool-never-sizes-below-the-storage-class-floor.md)).
Compare `passive_read_iops` with `host_read_iops` in the cycle log to see
whether the floor applied.

Caps cut the reads that ceiling measures, so while the mode is
`enforce` the published read IOPS may rise but never falls below the value kept
in the 0600 `/var/lib/pmss/io-ceiling-anchor.json`. The cache then records
`read_iops_anchored: true` and the anchor's original day. The first run anchors
the value already published. With the mode `off`,
the anchor follows measured demand. While enforced, an anchor older than 14 days decays 10% a day to half of its highest value, and measured demand above it replaces it (ADR 0239 update). The existing pressure pool is cut linearly from 0% at 50% blended iowait to
25% at 80% iowait. Missing iowait leaves the pool uncurbed. Each read cap is
the selected variant's `would_be`, bounded by a lower valid explicit cap.
Quota exponents 1.0 and 0.5 are supported; floor/ceiling/rounding stay shared.
This applies to md-backed `/home` too. Write caps retain legacy behavior;
v1 buffered-write throttling is outside this feature.

In enforce cycles, [ADR 0256](adr/0256-read-caps-are-work-conserving.md) water-fills
the pool by weighted max-min fairness over measured read demand, passing quiet
accounts' unused shares to readers while retaining today's share cap as a minimum.
`workConservingHeadroom` defaults to 3.0 and must be finite, at most 100, and satisfy
`headroom * PMSS_DYNAMIC_IOPS_EXCLUDE_RATIO > 1` to avoid cap oscillation. Unknown
rates or readers wanting more have unbounded demand, but no account's demand exceeds
its tier ceiling or explicit cap, so pool it cannot use goes to others. Each projection uses its own
charged pool; explicit caps, rounding and tier ceilings still apply.

The full pass runs every five minutes at second 50. At +100 and +200 seconds
`cgroupIopsLimitApply.php --demand` rechecks arrivals and raises or lowers
read caps against that same curbed pool (ADR 0256, #1448). It leaves
bandwidth, write IOPS, privacy repair, pressure, the HDD experiment and
the latency step to the full pass. It rechecks monthly budget holds and
writes only changed targets. Compare the private change audit with the
latest full allocation to see intermediate changes. Use `--demand --dry-run`
to preview eligible changes with the current interval and no state updates.
All mutating passes share the nonblocking `cgroupIopsLimitApply` cron lock.

The two short passes require an eligible kernel even in explicit enforce
mode. They skip an incomplete cohort or an unavailable, zero or stale pool.
The pool is valid only on the same device in the same five-minute clock
slot. A count baseline younger than 60 seconds or predating that pool
cannot authorise a change. A missing cap or counter reset leaves the
affected account alone. Rates cover the latest valid interval. At 20/s,
1,000 arrivals in 100 seconds qualify for spare share. A deep queue may
cross earlier. The measured rate alone cannot distinguish waiting from
requests already served.

The shipped mode is `auto` ([ADR 0271](adr/0271-read-caps-follow-the-kernel.md)). It
acts as `enforce` only on Linux 6.12 or later with the cgroup-v1 memory and blkio
controllers present: that kernel dispatches metadata ahead of the cap, and its v1 memory
controller keeps per-account memory limits. Elsewhere it acts as `off`, so Linux 6.1
hosts keep caps off ([ADR 0243](adr/0243-read-caps-off-by-default-after-the-linux-6-1-journal-stall.md)).

Preview with `/scripts/cron/cgroupIopsLimitApply.php --dry-run`; `--census`
also uses the selected enforce map without writing. `PMSS_DRY_RUN=1` suppresses
enforce writes and JSONL output. Inspect the actual device's
`blkio.throttle.read_iops_device`, the mode-0600 dynamic IOPS log's `read_caps`,
`pool_uncurbed`, `pool`, `curb_factor`, and the applied-change audit's
`source=dynamic-iops`. A cycle's `read_action=apply` records selected targets;
successful changed writes are recorded separately in the audit.

Fallback records `read_action=keep-kernel` and warns in syslog: no read caps
are written that cycle. Invalid settings, incomplete configs, exceptions and
failed cycle logging also keep kernel read caps; write-cap handling continues.
No fallback releases a cap by writing a large explicit placeholder.

Host iowait and PSI count tasks waiting in the throttle, so they rise under a
cap with the disk idle. The cycle therefore measures contention per account
slice in the hybrid unified hierarchy: an account that read at half or more of
what its cap delivers during the last cycle is left out (the throttle delivers
whole tens per 100 ms, so a bursty reader waits on its own cap well below its
average limit, #1249). The panel calls an account held only at 75% or more. An
account left out in the previous full cycle stays out one cycle more, since avg300 still carries that cycle.
Short observations retain exclusions and any 75% held signal until the next
full pass. Only the full pass appends a pressure row or counts an HDD probe cycle. While any account
is left out the pressure used is the largest full-I/O PSI outside them,
bounded by the host value. Each five-minute PSI and iowait sample is scaled by
that share before the 12/4/1 blends and the curb. With no account held the
host value is used unchanged. Records carry `contention` (`host`,
`contention`, `held`, `excluded`); state is the 0600
`/var/run/pmss/dynamic-iops-contention.json`. Judge HDD enforcement by delivered
reads; throttle wait contaminates host iowait and PSI.

PSI and blkio counter readers treat empty or NUL-containing paths as unavailable
(`null`) before attempting a filesystem read. Valid path bytes, parsed values
and read-failure fallbacks remain unchanged; `DynamicIopsContentionTest` records
the read boundary without accessing live kernel files.

On rotational or unknown non-solid `/home` (md arrays by their members), a
per-host A/B probe selects the multiplier (ADR 0238). Starting at `probeStartLo`
(5), it alternates hourly between L and 2L, within the busy/idle bounds. Each
block has `probeBlockCycles` (12) five-minute cycles and skips its first delta
for lag. The work is delivered read bytes per account slice (`blkio.throttle.io_service_bytes`).
Invalid counters, timing gaps, md sync or keep-kernel (missing ceiling or quota;
a missing PSI blend does not stop the probe, which does not use it)
cycles discard the block. Eleven (`probePairs`) adjacent valid pairs, in both
orders so a steady demand trend cancels, provide the
mean log work ratio. A gain above the gate, the larger of `probeGain` (0.10, as a
log ratio ln 1.1) and two standard errors of the pairs, raises L by sqrt(2). L falls
by sqrt(2) only on evidence: the low arm delivered more by the same gate, or an account
was held at its cap (ADR 0231) in more than half of the counted low-arm cycles and
the high arm delivered no more (mean at or below zero). Otherwise L holds: caps that
did not bind tested nothing, and a positive mean below the gate is an unproven gain.
L stays between busy and idle; at idle both arms are equal, nothing is tested and L holds. Boundaries have a stable
hostname hash offset. This is active enforcement on every HDD host with usable
inputs, with no host overrides. State survives reboot in the 0600
`/var/lib/pmss/dynamic-iops-probe.json` (`PMSS_DYNAMIC_IOPS_PROBE_STATE`). Records
carry `steer=probe` and `probe` with lo, hi, arm, block_cycle (zero based),
pairs_n, last_ratio (log ratio), decision, gate (set on a decision cycle), lo_cycles
and lo_held. Read-only
previews never write it.

Persisted probe block/observation epochs and contention observation epochs must
be non-negative before elapsed-time arithmetic. Negative probe epochs restart
the experiment; negative contention epochs supply no held baseline. Negative
read counters cannot establish delivered work or held reads. These guards keep
corrupt signed values, including the minimum integer, out of subtraction while
preserving zero and valid positive counters and epochs.

For a rotational virtio-blk `/home` disk or partition, the daily fleet record
can identify a solid-state plan (ADR 0237). Check its `tier` and `ts` against
the actual backing array. A current `M1000-SSD`, `M10G-SSD` or `M1000-NVMe`
record selects `pressure.media=ssd`, `pressure.media_source=fleet-tier` and
the SSD pool floor of 500. A VM does not inherit a dedicated NVMe pool from
the plan name. A missing or expired record (over three days) leaves the
guest on the HDD probe. No sysfs value is written.

On solid-state `/home` (`ssd`, `nvme`) multiplier steps follow a band of
`ssdLatencyLowX` (5) to `ssdLatencyHighX` (10) times a reference latency
(ADR 0237). The reference is the higher of the service group's median weekly
`/home` latency, passed at most once a day as the optional fifth argument of
`/scripts/util/remote/fleetCompare.php` (`groupIopingMs` in
`/var/lib/pmss/public/fleetCompare.json`, used for three days), and the disk's
own quiet floor, `ioping_floor_ms` in `/var/run/pmss/io-ceiling.json` (the
median of each day's 10th-percentile latency over the ceiling window). Records
carry `pressure.latency_reference_ms`. Latency is the mean of valid
`iopingHomeMs` probes in the last three five-minute samples. Below the band the
previous multiplier rises by `latencyStep` (1.1), above it falls by that factor,
and inside it holds. The 0600 `/var/run/pmss/dynamic-iops-steer.json`
records `time`, `device` (major:minor) and `pool` after a full allocation has
a complete map and is successfully logged. A retry in the same slot removes
the old pool before collection. Latency steering also records `multiplier`.
Without a seed from the last 15 minutes it starts from the PSI multiplier. Solid
state without a reference or latency keeps the PSI multiplier. Its records
carry `steer=latency` or `steer=pressure` and `pressure.latency_ms`.

The kernel delivers `10 * floor(cap / 10)` reads per second, so every cap is
rounded up to the next multiple of ten: the default floor of 15 is applied as 20.

Mode `off` stops enforcement. The next IOPS cycle restores available legacy
read limits (audit source: the legacy script) and clears the read cap of every
account with no configured or derived limit (`MAJ:MIN 0`, audit source
`dynamic-iops-off`). Placement has its own
rollback procedure above. No account configurations are rewritten.

### Qualifying read limits on a test host

1. Check the real backing store for a rotational virtio SSD and HDD control,
   the root-published tier and its timestamp. After a restart or sampling gap,
   confirm the first valid PSI sample permits SSD allocation. Verify HDD
   probe progress and the iowait curb independently.
2. On physical NVMe compare passive and floored host values, pool, charged
   shares and actual caps at idle and under contention. Check latency,
   peer throughput, fsync and journal progress against the old policy.
   The 10,000 base is a sizing choice. It does not measure device throughput.
3. On an eligible kernel start a quiet reader with one outstanding read,
   then repeat with a deeper queue and a busy neighbour. Observe how soon
   the cap rises and returns. A two-account fixture with a 1,600 pool and
   1% share gives 20 → 1,600 → 20 with an idle peer. A pinned peer keeps
   its weighted share. Repeat with explicit, tier and monthly limits.
4. Compare the live kernel cap, audit, panel and CLI after a raise, failed
   write and budget release. Check installed cron timings, overlapping runs,
   CPU and audit volume. Confirm a 6.1 or v2-only control skips short passes.
   Revert the two demand rows to isolate cadence. For a complete rollback,
   restore the previous policy, scripts, skeleton and cron together and
   verify convergence on the next full pass.

## Read limit in the panel and private slices

[ADR 0232](adr/0232-account-read-limit-status-and-private-slice-directories.md):
after applying or confirming a read cap, the writer publishes `~/.readLimit`
(root-owned 0640, account group). The Info tab shows the applied limit and
identifies the previous limit when high demand preceded a raise. This sample
comes from the last full publication or a changed short-pass cap. A status older
than 15 minutes shows nothing. In `userShowLimits --json`, compare the live
`read IOPS enforced` with the `read-limit` metrics under `disk I/O`. A sample of
17.8 requests/s at 20 reports 89% even after the limit rises to 3,200. The
counter measures arrivals and cannot prove how long reads waited.

Each full IOPS cron run makes every `user-UID.slice`
directory root:<account group> 0750 and `user.slice` 0711 in every hierarchy, so
an account reads only its own counters and limits. A slice systemd recreates is
open until the next run.

## Integration Hooks

- User creation applies defaults automatically:
  - `php /scripts/util/userConfigCgroup.php USER --apply --defaults`
  - Policy `mounts` entries are applied as per-device IO limits/weights when their backing devices can be resolved.
- update-step2 checks the live per-user `MemoryMax` against the stored `ramMiB` plan before marking a user refreshed; if the live cap is lower than the canonical plan, it reruns the same `userConfigCgroup.php --apply` command to restore the slice policy.
  Slice-health planning passes live values directly to the shared text parser,
  retaining its unreadable result for non-string observations without conversion
  hooks. Stored or derived memory expectations that cannot fit an integer byte
  count use the existing zero expectation and `missing_ram_baseline` result.
  Valid sizing and refresh commands remain unchanged.
  `UserCgroupSliceHealthInputSafetyTest` covers these boundaries without host
  probes; execution stays on the testing machine, with changed-file PHP lint here.
- update-step2 systemd preparation backs up per-UID `90-pmss-user.conf` and `99-pmss.conf` files, then renames them to `40-pmss-user-legacy.conf` and `41-pmss-legacy.conf`. Their contents remain lower-priority defaults, so canonical `50-*` property files win after reload. The scan includes orphaned UIDs and reloads once after the batch; unsafe targets or occupied destinations are logged and retained. The host-wide `user-.slice.d/99-pmss.conf` shadow is unchanged (ADR 0160).
- Per-user maintenance also repairs bare sub-MiB `MemoryMax=<N>` values with a matching suffixed `MemoryLimit=<N>M` sibling by appending the PMSS MiB suffix before reloading systemd. This repair applies to renamed defaults too.
- Cron refresh reapplies explicit io.latency/io.cost user knobs:
  - `/scripts/cron/cgroupPolicyRefresh.php` runs at boot and every 2 hours from `root.cron`.
- Cgroup-v1 BFQ hosts get a direct kernel weight refresh:
  - `/scripts/cron/cgroupBfqWeightApply.php` runs at boot and every 5 minutes from `root.cron`.
  - Policy refresh and update-step2 also run this writer after their per-user
    batches; update-step2 repeats it after later service setup, before and after
    restoring root cron, whose setup can also reload systemd. This restores
    bonus-adjusted weights overwritten by systemd
    without waiting for cron. Writer failures are logged and remain fail-soft; its
    existing runtime and BFQ guards still apply.
  - It keeps the systemd slice settings as the operator-facing source of truth, then writes
    `/sys/fs/cgroup/blkio/.../blkio.bfq.weight` directly so Debian 12/systemd 252
    BFQ translation caps do not collapse weights above `IOWeight=200`.
  - Users without explicit `IOWeight` use the shared BFQ RAM fallback curve.
    The fallback maps 128 GiB to base weight 250 so the documented 300%
    bonus path reaches the kernel cap of 1000 without collapsing earlier tiers.
    This direct kernel fallback is separate from the `userConfigCgroup.php`
    MemoryHigh-derived CPU/systemd weight helper.
- User termination clears slice overrides:
  - `systemctl revert user-UID.slice` before deleting OS user data.
  - After the final deletion attempt, both the account name and UID must be absent before removing that UID's directories in `/etc/systemd/system/` and `/etc/systemd/system.control/`. Cleanup refuses symlinks, non-regular entries and non-root-owned or writable targets, then reloads once after any removals. Failed cleanup/reload reports incomplete termination; dry runs retain files (ADR 0160).

## Options Reference (systemd/cgroup v2)

- CPU
  - `CPUWeight=1..10000` (relative CPU priority)
  - `CPUQuota=` (hard cap; the PMSS default sets 85% of total logical cores — see the defaults above and ADR 0003)
- Memory
  - `MemoryHigh=` (soft throttle on the unified hierarchy only; production runs cgroup v1, where systemd does not apply it, so `memory.soft_limit_in_bytes` stays at the unlimited sentinel and readers see only the `MemoryMax` ceiling, ADR 0298 and ADR 0019)
  - `MemoryMax=` (hard cap; the only per-account memory limit enforced on cgroup v1)
- Processes/Threads
  - `TasksMax=` (max processes/threads)
- File descriptors
  - `LimitNOFILE=soft:hard` via policy keys `limitNoFileSoft` and `limitNoFileHard`
- IO (weights and throttles)
  - `IOWeight=` (relative I/O weight)
  - `IOReadBandwidthMax=/dev/DEV SIZE` (strict read bandwidth)
  - `IOWriteBandwidthMax=/dev/DEV SIZE` (strict write bandwidth)
  - `IOReadIOPSMax=/dev/DEV OPS` (strict read IOPS)
  - `IOWriteIOPSMax=/dev/DEV OPS` (strict write IOPS)
  - `IODeviceLatencyTargetSec=/dev/DEV MSms` (latency target; cgroup v2 only)
  - `io.cost.qos` / `io.cost.model` (root-cgroup knobs; BFQ scheduler disables these)

## Notes

- IOWeight effectiveness depends on device scheduler. It works well with BFQ (HDDs), but is less effective with NVMe (none/mq‑deadline). Prefer strict throttles when needed.
- On cgroup-v1 BFQ hosts, systemd may translate any `IOWeight >= 200`
  to the same kernel `blkio.bfq.weight`. PMSS therefore uses
  `cgroupBfqWeightApply.php` to restore per-user kernel weights directly; the
  helper exits cleanly on cgroup-v2 hosts where `/sys/fs/cgroup/blkio` is absent.
- io.cost is skipped automatically when BFQ is active on any queue; PMSS logs a skip message rather than applying dead settings.
- cgroup v1 systems (Debian 10) use BlockIOAccounting and analogous memory/task settings. PMSS retains a v1 template and selection by kernel detection.
