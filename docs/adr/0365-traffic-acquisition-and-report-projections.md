# ADR 0365: Traffic acquisition and report projection boundaries

Date: 2026-12-05
Category: architecture

## Status

Status: Proposed

## Context

The traffic library mixed OUTPUT counter collection and decoding with its
statistics facade and amount formatter. The report acquisition module also
owned pure counter normalization and sorting. Rate calculation and terminal
columns maintained separate period definitions. Collection wrapped native
`exec`, and storage wrapped its injected logger in a private forwarding method.

## Options Considered

- Keep the mixed modules and independent period definitions.
- Add another statistics abstraction shared with resource metering, despite
  their different parsers, daily-window rules and persistence contracts.
- Retain the public includes and separate acquisition from pure projections,
  removing redundant adapters and sharing the rate period map (chosen).

## Decision

Keep `traffic.php`, `traffic/storage.php` and `traffic/report.php` as existing
include surfaces. `traffic/collection.php` owns OUTPUT acquisition and decoding.
`traffic/model.php` owns amount formatting, counter normalization, row sorting
and the ordered rate-period definition. Report acquisition and terminal rate
columns consume that same definition. Native `exec` and the injected storage
logger are called directly. Summary layouts share one output expression.

## Consequences

Two definition-only modules replace mixed ownership; no parallel implementation
or migration is retained. The statistics parser, aggregation, persistence guards,
commands, diagnostic bytes, output ordering and public helper signatures remain
unchanged. Rate divisors and column order now have one owner. The native-command
adapter, private logger adapter and duplicate period definition disappear.

`TrafficCollectionCharacterizationTest` locks acquisition order, warnings,
refusals, faults and decoded counters. `TrafficReportProjectionCharacterizationTest`
locks numeric projection, sorting, rate periods/scaling and summary text. Tests
run on the testing machine; devbox checks changed-file PHP syntax only.

## References

- [Traffic report boundaries](0157-traffic-report-model-and-output-boundaries.md)
- [Maintenance guide](../maintenance.md)
