# ADR 0369: Cgroup resource sizing without CLI dependencies

Date: 2026-12-06
Category: architecture

## Status
Proposed

## Context
The cgroup CLI Manager owns three pure sizing methods alongside CLI parsing,
host observations and apply orchestration. Bonus CPU weighting and account
slice-health checks include the entire Manager to reuse only those calculations.
Scalar property projection also assigns explicit options and derived defaults
through separate branches, carrying a nullable memory watermark into a second
nullable weight calculation.

The shared host user.slice template has a different sizing policy, including
different MemoryMax bounds. Its calculation remains separate. Production stays
on cgroup v1 under ADR 0019.

## Options Considered
- Retain the CLI dependency for non-CLI sizing consumers.
- Copy the calculations into the consumers, creating parallel implementations.
- Add a pure sizing base and inherit the existing Manager methods from it.

## Decision
`cgroup/ResourceSizing.php` owns the existing public instance `computeSetProps()`
and static `calculateWeightFromMemory()` and `computeMemoryProperties()` methods.
Manager inherits them with their existing names, visibility and signatures.
Bonus CPU weighting and slice-health expectations load and use ResourceSizing
directly. The base has no includes, state, host interface or constructor.

Memory sizing supplies a defaults map only when requested. One ordered scalar
projection selects explicit values over those defaults, retaining null fallback,
zero overrides and integer casts. CPU quota handling retains its empty-string
clear sentinel and positive-only emission. There is one sizing implementation;
no delegating wrappers, alternate calculator or migration path is retained.

The two explicit/default scalar assignment paths become one: concepts delta -1.
The sizing responsibility already existed; extracting it removes CLI dependencies
from both non-CLI consumers. Runtime code lines, excluding blank lines and
comments across the four runtime files, decrease from 236 to 227 (delta -9).

## Consequences
- Manager callers and production probes retain the inherited public sizing API.
- Property insertion order, types, memory floors/caps, weight curves, IO ceiling,
  CPU quota sentinels and legacy casts retain their contracts. CLI validation,
  target selection, root checks, commands and failure handling stay in Manager's
  existing orchestration and plan modules (ADR 0175).
- The new base is an additional class boundary. Reflection reports it as the
  declaring class of the three sizing methods.
- The bonus-weight test explicitly includes Manager for its compatibility
  comparisons instead of depending on the bonus helper's former transitive include.
- Characterization checks explicit expected arrays through ResourceSizing and
  Manager, memory and weight boundaries, quota casts and isolated sizing loading.
  Existing CLI snapshots retain end-to-end output and command-order coverage.
- Devbox verification is changed-file PHP syntax checks and moved-symbol/source
  reference review. Behavior tests and dry-run rehearsals run on the testing VM
  and CI; no runtime code is executed on the devbox.

## References
- [Cgroup plan handoff](0175-cgroup-cli-plan-handoff.md)
- [Production cgroup v1 pin](0019-production-cgroup-v1-pin.md)
- [Architecture overview](../architecture.md)
