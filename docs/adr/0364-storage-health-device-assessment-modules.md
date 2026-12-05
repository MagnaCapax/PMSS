# ADR 0364: Consolidate storage-health device assessment modules

Date: 2026-12-05
Category: architecture
Status: Proposed

## Context

Device assessment spans two small acquisition modules, a parser and a mixed
metrics module. The metrics module combines inventory eligibility, record
construction, finding status and parsing algorithms. The report already has a
pure model module. Maintaining these overlapping boundaries adds module paths
without providing separate policies or lifetimes.

## Options Considered

- Retain the fragmented modules and their existing dependency graph.
- Introduce a generic probe interpreter with configurable backend policies.
- Consolidate acquisition, interpretation and record modeling using existing
  function contracts.

## Decision

Keep the stable `storageHealth.php` facade and all public function signatures.
`deviceProbe.php` owns SMART/NVMe acquisition and inventory eligibility.
`deviceParse.php` owns text parsing, ordered metric matching, thresholds and
counter-growth findings. `reportModel.php` owns record construction, finding
status and report selection. Both interpretation and modeling remain usable
without the acquisition facade.

This replaces the internal module layout in ADR 0173: remove the separate SMART,
NVMe and mixed metrics files, retaining no forwarding files or second
implementations. Phase 1 replaces the complete scripts tree before phase 2;
in-tree callers and source-reading tests migrate together in this change.
External callers should continue including the documented facade.

## Consequences

Five device/model modules become three, with no new dispatch abstraction.
Function bodies, validation, probe commands, deadlines, refusal order, history
handling and serialized field order are preserved. SMART's combined streams and
bitmask exits remain distinct from NVMe's successful-stdout policy.

Existing payload snapshots and intercepted probe matrices retain their expected
results. Additional characterization locks standalone parsing/model loading and
complete ordered records. Only changed-file PHP syntax checks run on the devbox;
execution belongs on the testing machine.

## References

- [Storage device parsing boundaries](0173-storage-device-parsing-boundaries.md)
- [Storage contracts](../contracts.md#logging--json-events)
- [Scripts-tree replacement](../update.md#phase-1--scriptsupdatephp)
