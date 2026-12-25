# ADR 0367: The read pool never sizes below the storage-class floor

Date: 2026-12-06
Category: architecture
Status: Proposed

## Context

ADR 0230 sizes the enforced read pool "from the published ceiling alone": the
daily p95 host read IOPS over the last complete days, times the
pressure multiplier. A host whose disks were nearly idle for a week publishes a
ceiling of a fraction of one read per second (0.22 and 0.37 were read on two
hosts in December 2026). Any value above zero enforces, so the pool becomes a
few reads per second, the floor charge leaves nothing to share, and every
account sits at its floor (20) on an idle disk. The ceiling then cannot rise,
because the caps hold reads below it (#1361). A ceiling of exactly zero already
takes the `missing-ceiling` fallback.

`cgroup.readIopsClassFloors` (hdd 200, ssd 500, nvme 750) already states, per
storage class, the read rate the derived-cap path treats as safe for one
account. On the NVMe host in #1431 the published ceiling was 147.82 reads/s.
At the idle multiplier the 750 floor gave the whole host 7,500 reads/s and a
14.42% share rounded to 1,100. Another sampled NVMe host delivered about
15,500 reads/s at its published daily p95. Neither figure measures capacity.

## Options Considered

- Keep the measured ceiling alone: idle hosts keep pinning accounts at the floor.
- Use the storage benchmark when the ceiling is low. ADR 0230 excludes it.
  Even with direct I/O, the file job can read unwritten extents as zeros
  without exercising the device (ADR 0085).
- Treat a ceiling below a threshold as missing: drops caps on exactly the hosts
  that are filling up.
- Raise the NVMe class floor. This also raises legacy per-account caps and
  changes the sum-of-floors guard, including when dynamic enforcement is off.
- Give the host pool a separate minimum, bounded below by the class floor.

## Decision

Amended 2026-12-25 (#1431). In enforce mode, a finite positive published
ceiling gives a host base of `max(ceiling, class floor, pool floor)` for
the resolved `pressure.media`, including md-backed `/home`. Unknown media
gets no floor. Missing, nonpositive or nonfinite ceilings keep
`missing-ceiling`. The cycle logs the published value in `passive_read_iops`
and the base in `host_read_iops`. The floor never enters the published ceiling
or its anchor. ADR 0230 still governs capacity inputs.

`cgroup.readPoolFloors` defaults to 10,000 reads/s for NVMe only. Absent
media keys take their defaults. Invalid values and settings below the
class floor use the class floor. The NVMe choice draws on drive ratings and the 15,500
observation in [#1431](https://github.com/MagnaCapax/PMSS/issues/1431#issuecomment-8049483389).
At 10× idle the resulting 100,000 pool is about 6.45× that observation,
within #1154's intended 5–10× range. This is a tuning estimate.

## Consequences

- The larger pool still respects tier ceilings, explicit limits and monthly
  budget holds. Small shares may still sit at the per-account minimum.
- A host whose measured ceiling is above the floor is unchanged.
- At the shipped NVMe floor, the minimum pool before account floor charges
  is 15,000 (10,000 × 2 × 0.75) under the full iowait curb. The 14.42%
  idle share rounds to 14,000 before account limits. The legacy NVMe floor
  stays 750.
- One sustained reader can now put more load on a slow device. Check
  neighbour latency and throughput under contention on a qualifying kernel.
  For calibration compare idle, read-only raw-device 4K results (ADR 0085)
  with delivered device reads. Revisit the pool floor if neighbours regress.
