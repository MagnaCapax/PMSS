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
account.

## Options Considered

- Keep the measured ceiling alone: idle hosts keep pinning accounts at the floor.
- Use the storage benchmark when the ceiling is low: ADR 0230 rejected it, a
  page-cached fio figure can exceed real disk IOPS by orders of magnitude.
- Treat a ceiling below a threshold as missing: drops caps on exactly the hosts
  that are filling up.
- Size the pool from the larger of the measured ceiling and the class floor of
  the `/home` media: chosen.

## Decision

In enforce mode the pool's host figure is `max(measured ceiling, class floor)`
when the measured ceiling is above zero, with the floor taken from
`pmssCgroupPolicyReadIopsClassFloor()` for the media the cycle resolved
(`pressure.media`, set for md-backed `/home` too). A missing or zero ceiling
keeps the `missing-ceiling` fallback. The cycle record keeps
`passive_read_iops` as measured; `host_read_iops` shows the figure used.
This amends ADR 0230's "published ceiling alone"; its benchmark exclusion stands.

## Consequences

- An idle host gives each account at least the class floor's share of a real
  pool instead of the per-account minimum.
- A host whose measured ceiling is above the floor is unchanged.
- The NVMe floor is marked a placeholder in the shipped policy; this decision
  inherits that value.
