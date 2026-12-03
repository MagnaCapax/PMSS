# ADR 0361: Separate account-integrity collection and finding projection

Date: 2026-12-03
Category: architecture

## Status
Proposed

## Context
The schema-1 report from ADR 0356 combines defaults, bounded source collection,
name filtering, ranking, JSON assembly and human rendering in one module.
Account and failed-su rankings repeat filtering, sorting and capping, while
account totals are recalculated inside the sort comparator. Passwd findings and
the final report also maintain separate local variables for each name list.

## Options Considered
- Retain the mixed report module: smallest immediate footprint, duplicated
  ranking and mixed responsibilities remain.
- Generalize every log reader: would obscure distinct budget, freshness,
  rotation and partial-source policies.
- Separate collection from projection behind the existing include and share
  only the identical ranking lifecycle.

## Decision
Keep `accountIntegrity/report.php` as the public include and ordered controller.
Move acquisition and ownership-summary interpretation to `collection.php` and
ranking/text rendering to `findings.php`. Preserve every existing helper name.
Use one filtering/ranking/capping path with account-specific default counters,
computing scores once before sorting. Classify and assemble name findings in
ordered maps. Decode ownership summaries through one size decision, and reuse
the existing timestamp conversion for ISO auth stamps.

## Consequences
- Source order, exception handling, name policy, rejection numbering, limits,
  schema key order and human output remain unchanged.
- Ranking retains an additional score map, avoiding repeated account-total sums.
- The bounded tail reader stays in `logs.php`; its existing namespace fault
  fixtures continue loading the same source. No parallel collector is retained.
- Characterization locks ranking, schema/text bytes, ownership size/type limits,
  deadline checks and callback faults. Tests run only on the testing machine;
  devbox verification uses changed-file PHP syntax checks and symbol inspection.

## References
- [ADR 0356](0356-account-integrity-report.md)
- [Report contract](../contracts.md#account-integrity--scriptsutilaccountintegrityphp)
