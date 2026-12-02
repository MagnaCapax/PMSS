# ADR 0354: Statistics acquisition boundaries

Date: 2026-12-02
Category: architecture

## Status
Proposed

## Context

The operator statistics collector mixes quota snapshots, optional cgroup counters,
rTorrent RPC probes and payload assembly. Usage alerts need only its quota reader
and percentage calculation. Context paths repeat environment selection and
fallback dispatch for four fields, including a separate value adapter whose
blank/missing fallback is already handled by the path resolver.

## Options Considered

- Keep the mixed collector: preserves unnecessary coupling for quota consumers.
- Add a generic probe framework: introduces dispatch policy for unrelated inputs.
- Separate existing acquisition responsibilities and share path resolution: chosen.

## Decision

Keep `stats/collect.php` as the existing collection include and payload assembler.
Move quota snapshots and percentages to `stats/quota.php`, optional cgroup probes
to `stats/cgroup.php`, and rTorrent probes to `stats/rtorrent.php`. Usage alerts
load the quota module directly. The cgroup module retains the existing fallback;
this decision adds no cgroup-v2 behavior or production deployment support.

Resolve context paths through one ordered default table. Derive the existing
environment names from the context keys and let the existing path resolver own
blank/missing fallback. Remove the redundant value adapter and its fallback branch.

## Consequences

Acquisition has one implementation per input boundary. Quota consumers no longer
load cgroup/RPC collection or payload assembly. The collection include and public
measurement helpers retain their contracts; the internal context value adapter
is removed. Two cgroup scratch values are consumed directly in their payload fields.

Characterization covers path precedence and key order, quota snapshots, legacy
cgroup conversions, RPC arguments and every thrown-probe boundary. Devbox checks
are changed-file PHP syntax and deleted-symbol searches; execution belongs on the
testing machine. No service state, credential, port or permission policy changes.

## References

- [Statistics contracts](../contracts.md)
- [ADR 0098: Customer terminal commands](0098-customer-terminal-commands-reuse-panel-helpers.md)
