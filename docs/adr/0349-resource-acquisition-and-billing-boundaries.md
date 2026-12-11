# ADR 0349: Separate resource acquisition responsibilities and unify IO baseline invalidation

Date: 2026-11-30
Category: architecture

## Status

Proposed

## Context

ADR 0161 established one cgroup-v1 acquisition traversal for billing and telemetry.
Its source file also held counter parsing, home-device discovery and blkio source
selection. The hierarchy facade held the v1 billing projection. These existing
responsibilities can be isolated without introducing another collector or policy.

The billing logger zeroed IO deltas separately for source/scope changes and
integer-counter decreases. Both protect monthly IOPS enforcement from treating
a cumulative counter as one interval. The interval-ceiling map independently
enumerated the same four IO fields used by these reset paths.

## Options Considered

- Retain the mixed source library and independent reset paths.
- Introduce collector objects or another acquisition implementation, increasing
  concepts and requiring callers to migrate.
- Move the existing responsibilities behind their existing includes and use one
  ordered IO ceiling map and one baseline invalidation path (chosen).

## Decision

`resources/v1.php` keeps the source catalog and ordered acquisition traversal.
`v1Counters.php` owns scalar and key/value parsing, `v1Devices.php` owns home-device
discovery and key normalization, and `v1Blkio.php` owns blkio totals and BFQ-first
selection. `v1Billing.php` owns the existing billing projection and is loaded by
`counters.php`. No public helper is removed or renamed, and no parallel acquisition
implementation remains.

`log.php` derives IO ceilings from the existing ordered delta-field schema. One
reset path handles source changes, scope changes and labelled integer-counter
decreases. A reset still covers all four IO deltas and leaves CPU and the already
persisted baseline intact. String baselines retain their existing generic delta
semantics; only integer baselines trigger the decrease guard.

## Consequences

Counter thresholds, NUL rejection, duplicate-row policy, file-read order, device
scope, BFQ/throttle fallback, mixed-family writes, payload order and legacy
unlabelled behavior stay unchanged. Metrics retain partial IO; billing retains
its atomic IO group. The systemd fallback and cgroup-v1 production pin remain.

Both acquisition selectors and key/value field selectors preflight their complete
lists before key conversion or counter reads. A non-string, non-integer entry
returns the existing empty result without acquiring a partial sample or invoking
object conversion. String/integer selectors, duplicates, unknown fields, empty
lists and the null acquisition default retain their existing behavior.
`ResourceFieldSelectionInputSafetyTest` intercepts acquisition operations and
covers malformed entries and unchanged selection behavior without host reads.

Blkio source selection also preflights both custom counter filenames. Empty or
NUL-containing names return the existing unavailable `null` result before either
source is read, including when BFQ could otherwise short-circuit the fallback.
Valid filename bytes, directory concatenation, device scope and source precedence
stay unchanged. `ResourceBlkioDirectoryInputSafetyTest` covers refusals and valid
custom names with intercepted counter reads on the testing machine.

The source library becomes four focused files, with the billing projection
separate from hierarchy dispatch. This adds include edges but no new policy,
configuration or deployment migration. Two independent reset paths become one;
the separately maintained IO ceiling-field enumeration disappears.

`ResourceAcquisitionCharacterizationTest` locks private-file collector snapshots,
custom selectors and both projections. `ResourceBaselineCharacterizationTest`
locks typed previous values, source/scope changes, persisted state and legacy
unlabelled counters. Existing reader and state tests remain unchanged. Tests run
on the testing machine; devbox verification is changed-file PHP syntax checking.

## Further simplification boundary

The acquisition traversal is already shared; its two consumers are not duplicate
collectors. `metrics.php` retains partial IO and removes billing-only source,
scope and hierarchical-memory fields. `v1Billing.php` requires both operation
counters before projecting the IO group and prefers hierarchical memory totals,
including zero, over local readings. `ResourceLogHelpersTest` characterizes the
missing-operation refusal. Combining these projections must retain those
different completeness policies; replacing absent operations with zero would
change accounting rather than remove an implementation concept.

The 2026-12-11 selection review also inspected aggregation and report projection.
`accumulator.php` already shares rolling-window and daily-bucket accumulation.
`payload.php` validates stored window values as finite numbers, defaulting missing
legacy operation counters to zero, while optional current memory/task readings
retain direct float casts and zero defaults. Combining these conversions would
need to preserve both policies. No safe, substantial net-negative arc was
established within the run's 20-file/2,000-line budget, so the uncertainty stop
applied before implementation. Runtime LOC delta 0; concepts delta 0; no new
behavior lock. The simplification goal remains unmet. Test execution stays on the
testing machine/CI; only documentation diff/whitespace review applies here.

## References

- [Shared v1 acquisition](0161-resource-cgroup-v1-acquisition.md)
- [Counter/state separation](0078-resource-counter-and-state-boundaries.md)
- [BFQ-first accounting and reseeding](0045-per-user-blkio-accounting-bfq-first-with-enforcement-reseed-guard.md)
