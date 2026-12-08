# ADR 0371: Separate root-guard catalogs and process acquisition

Date: 2026-12-08
Category: architecture

## Status

Proposed

## Context

The root-process guard combined executable catalogs, path classification, proc
reads, selection and signaling in one 259-line library. Standard executable
locations repeated the consumer-install path traversal. Audit orchestration
also maintained a finding counter separately from the already collected array,
and built predicate text through mutable intermediate state.

The facade is also required by torrent-client identity and WebUI process
classification. Its include path, helper names and constants must remain stable.

## Options Considered

- Keep the combined library: retains duplicate traversal and mixed responsibilities.
- Introduce scanner classes or a configurable backend: adds concepts and migration.
- Separate existing helpers by responsibility and reuse the existing classifier:
  keeps one implementation of each operation and the original public surface.

## Decision

Keep `scripts/lib/arrRootGuard.php` as the include and scan/audit facade.
`arrRootGuard/catalog.php` owns the three unchanged catalogs and executable path
classification. `arrRootGuard/proc.php` owns UID, TCP socket and descriptor reads.
The facade loads both directly after its existing runtime dependency.

Standard locations reuse `pmssRootGuardAppForExe()` with a single named path
group. Predicate labels project directly from the two existing booleans. Audit
returns the size of its finding array and invokes the selected signal callable
through one call site. No helper or constant is removed or renamed.

Preserve all selection guards, catalog entries, proc-read order, finding field
order, predicate order, audit bytes and signal-group leadership checks from
[ADR 0037](0037-root-guard-alerts-for-consumer-processes.md).

## Consequences

- The complete runtime subsystem has 175 code-bearing lines versus 185 before
  the split (excluding comments, blank lines and opening tags); physical runtime
  lines decrease from 259 to 252 across three files, each below 150 lines.
- Duplicate classification traversal, mutable predicate assembly, manual finding
  counting and duplicate signal-call dispatch disappear. Two focused includes
  replace the mixed implementation without introducing another selection policy.
- Three characterization fixtures lock path boundaries, scan snapshots and read
  order, exact audit output, callback failures and group leadership. They use
  intercepted proc/signal calls; tests execute on the testing machine. Local
  verification is changed-file PHP syntax and source/reference review only.

## References

- [Root guard behavior](0037-root-guard-alerts-for-consumer-processes.md)
- [Process group signaling](0035-command-timeouts-must-signal-the-process-group.md)
- [Root guard contract](../contracts.md)
