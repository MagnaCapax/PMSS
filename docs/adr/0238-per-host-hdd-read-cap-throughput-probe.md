# ADR 0238: Per-host HDD read-cap throughput probe

Date: 2026-11-07
Category: architecture

## Status
Accepted. Supersedes ADR 0236 for rotational and unknown non-solid storage.
Solid state retains ADR 0237. Applies through normal rolling updates with the
same software and policy on every host; no overrides or shadow mode.

## Context
Measurements on production hard-disk hosts on 2026-11-07 (iostat history and the enforce log, read over SSH) show:

- The HDD band's ioping median is cache dominated: 0.2 ms on a used array.
- Seedbox reads are 200–580 KiB. Read wait is 9–20 ms at low disk load and
  29–72 ms busier, while delivered MB/s keeps rising. A fixed read-wait band
  was tried and reverted.
- A multiplier step from 2 to 10 raised delivered read MB/s 1.6–2.4 times on
  three hard-disk hosts and lowered PSI full.
- Consecutive 15-minute windows at a constant multiplier vary by a median
  7–19 percent and p90 26–53 percent. A 1.1-times step is invisible in that
  throughput noise; a twofold step is visible when averaged over blocks.

The objective is each server's tightest multiplier whose doubling buys less
than ten percent more delivered reads, with continued adaptation to demand.

## Options Considered
- Fixed band on ioping median: rejected; cached reads do not measure the
  throughput limit.
- Fixed band on device read wait: rejected; larger reads have higher service
  times and delivered throughput still rises beyond the proposed band.
- Per-step throughput hill-climb: rejected; small steps are invisible under
  workload noise.
- Passive per-host knee from history: rejected; workload mix confounds cause
  and effect.
- Paired hourly blocks at a twofold multiplier difference: chosen; a deliberate
  change measures delivered work on each server without another I/O probe.

## Decision
`scripts/lib/cgroup/dynamicIopsProbe.php` contains pure transitions, wired through
the existing enforce cycle. For `hdd`, including unknown non-solid storage,
alternate low L and high min(idleMultiplier, 2L). Start L at `probeStartLo` (5),
bounded by busyMultiplier and idleMultiplier. At idle both arms are idle, so a host
whose caps do not bind runs at the loosest setting with no hours spent at a worse
one; at idle nothing is tested, so L holds there (below).

Each block spans `probeBlockCycles` (12, validated 4–48) five-minute cycles.
Clock-aligned boundaries are offset by crc32(gethostname()) modulo that cycle
count, so neighboring guests need not switch together. The first cycle's delta
is omitted for lag. Sum delivered read byte deltas (`blkio.throttle.io_service_bytes`)
for account slices present at both endpoints, read by `pmssBlkioReadCount` in the
contention observer. Bytes are the throughput an account sees. Counting read
operations was tried first: on the first production pairs it disagreed with bytes
by more than the gate on three of five hosts, and on one host where loosening gave
33 percent more read MB/s it counted 6 percent more reads, so the probe would have
kept the tighter setting. A saved state without `metric: bytes` starts a fresh experiment. An account
appearing partway through a block contributes only after two observations.

Missing previous counts, a reset, md sync, elapsed time
outside 240–420 seconds, skipped cycles or an allocation fallback discard the
block. Alternation continues. The existing iostat history supplies md-sync
evidence. Ceiling and quota guards still keep kernel caps unchanged. The
missing-pressure guard stays only where the multiplier comes from the PSI blend
(pressure and solid-state steering): one late iostat sample empties a bucket and
voids the blend for an hour, which on a stalled array kept kernel caps on 20–45
percent of cycles, so it no longer stops a probe host.

When a valid block immediately follows a valid block of the other arm, append
ln(work_hi/work_lo), provided both are positive. Pairs run in both orders (low
then high, high then low), so a steady rise or fall in demand over the hours
cancels instead of reading as a gain. At `probePairs` (11, validated 2–24)
pairs, twelve blocks, compare their mean with a gate: the larger of ln(1 + `probeGain`)
(0.10, validated 0.01–1) and two standard errors of those pairs, so a gain must also
exceed the host's own hour-to-hour demand noise. Above it, multiply L by sqrt(2). Divide L by sqrt(2) only on
evidence that the tighter arm costs nothing: the mean is below minus the gate (the low arm delivered more, as a thrashing array does), or an
account was held at its cap (the contention rule of ADR 0231) in more than half
of the counted low-arm cycles since the last decision and the mean is at or
below zero, so the low caps were binding and loosening them delivered no more.
A positive mean below the gate is a gain too small to prove, not evidence that
tighter is free. A host whose caps bind most of the time would otherwise lower
L on every gain it could not yet prove. At idle both arms
are equal and nothing is tested, so binding caps there hold L instead of sending
it down and back up every day. Otherwise hold L: caps that did not
bind tested nothing, and lowering on that would walk a lightly used host to the
tightest multiplier, where the next busy period stays capped until twelve more
hours of pairs raise it. Clear pairs and the held counters after each decision;
the block measured at the old L does not pair with the next. Partial blocks at
first startup cannot contribute a pair.

Persist lo, arm, block_start, block_work, block_samples, last_counts, pairs and
pending_work in `/var/lib/pmss/dynamic-iops-probe.json`, mode 0600; the env
path is `PMSS_DYNAMIC_IOPS_PROBE_STATE`. An additional last_time records actual
elapsed seconds across observations and reboot. Null block_work marks a
discarded block. Missing, corrupt or incompatible state starts fresh at 5.
Read-only and PMSS_DRY_RUN previews never write state.

The dynamic-iops JSONL record carries `steer=probe` and probe fields lo, hi, arm,
block_cycle (zero based), pairs_n, last_ratio (log ratio), gate (on a decision cycle), decision (raise/lower
or null). Retire latencyLowMs and latencyHighMs; latencyStep remains in use by
the unchanged solid-state band of ADR 0237.

## Consequences
- HDD caps alternate by twofold each hour by design. Under uninterrupted valid
  evidence a decision occurs about every twelve hours; discarded blocks and
  reboot gaps extend convergence. Learned L and completed pairs survive reboot.
- Work uses read bytes at the block layer, so readahead an application never
  uses still counts, and demand changes can still affect pairs. Eleven pairs over twelve hours reduce noise; continuous retesting follows
  demand changes.
- The first partial/invalid block is discarded, and zero-work blocks cannot
  claim a gain. Missing ceiling or quota evidence still keeps kernel caps; a
  missing PSI blend does not, since the probe does not use it.
- No new packages, host configuration overrides or active disk reads are added.
- Fixture coverage includes gain/bounds, invalid blocks, account arrivals,
  offsets, a steady demand trend, corrupt state, previews and unchanged
  solid-state steering. Checks
  and tests run on the orchestrator/testing VM; none run in this development lane.

## References
- [Cgroup policy](../cgroup.md)
- [ADR 0236](0236-read-cap-multiplier-follows-a-read-latency-band-on-rotational-storage.md)
- [ADR 0237](0237-read-cap-multiplier-on-solid-state-follows-a-band-tied-to-the-group-median-latency.md)

## Amendment 2026-12-25: partial pressure history and the HDD curb (#1449)

ADR 0177's dated amendment replaces the all-windows blend requirement for both
PSI and iowait. The hour-long invalidation described above no longer applies
when the newest bucket is valid: longer incomplete windows are omitted and
the remaining 12/4/1 weights are renormalised. Probe steering remains exempt
from the missing-PSI guard, including when the newest PSI sample is absent.
The probe's arm selection, state and work-pair validity rules are unchanged.

This also changes enforcing HDD hosts. Previously a hole could leave the
iowait blend null while probe allocation continued with curb factor 1. Now
valid newest iowait still curbs that pool: at 80% or above the factor is 0.75,
so such a holed cycle's pool is 25% smaller than before. With missing newest
iowait the factor remains 1. The frequency and workload impact of this change
must be measured; it is not solely a solid-state recovery fix.

Hardware acceptance must include a probe-steered HDD host with a historical
hole and high iowait. Check `steer=probe`, the actual probe multiplier,
`iowait_blend`, `curb_factor`, `pool_uncurbed`, `pool`, selected caps and kernel
read caps. Verify the 0.75 ratio at full curb, continued probe operation and
delivered throughput/account responsiveness, plus the existing exemption when
newest PSI is absent. Do not infer kernel enforcement from `apply` alone.

Release ordering: ship #1449 before or together with #1445. Virtual SSD guests
currently classified as HDD use the probe exemption; reclassifying them as
SSD/NVMe exposes the pressure/latency guard. This patch does not change media
detection or resolve #1445. When that correction is accepted, repeat the
first-sample and historical-hole checks on a reclassified guest, with both
latency-reference and pressure-only steering, and verify its storage-class floor.
