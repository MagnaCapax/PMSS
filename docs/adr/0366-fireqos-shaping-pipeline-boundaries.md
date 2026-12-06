# ADR 0366: FireQOS shaping pipeline boundaries

Date: 2026-12-05
Category: architecture
Status: Proposed

## Context

The FireQOS include combined trusted account-cap acquisition, template projection,
applied-state parsing and service activation. The traffic-limit cron separately
owned drift descriptions, network rebuilds and post-rebuild verification. Two
account traversals rendered the parent and leaf UID matches; two more traversals
described additions/changes and removals. The hourly reader repeated the same
unknown-state conversion before and after the rebuild.

## Options Considered

- Retain both mixed orchestration sites and their duplicate traversals.
- Introduce a new shaping state model and migrate consumers to it; this adds a
  representation without improving the existing UID/cap contract.
- Retain public helpers and their input records, separating existing responsibilities
  and consolidating ordered projections within the shaping subsystem.

## Decision

Keep acquisition and the stable include in `network/fireqos.php`.
`fireqosRender.php` owns template projection, applied-cap parsing and drift text;
`fireqosApply.php` owns publication, activation and failed-policy retirement;
`fireqosReconcile.php` owns the hourly observe/rebuild/verify sequence. The cron
invokes that sequence after completing account throttle reconciliation.

Build parent matches and leaf classes in one traversal, retaining all parents
before all leaves. Replace paired token/value lists with one ordered map while
keeping sequential replacement. Describe drift through the ordered union of
desired and installed account keys. Use one reader for both hourly observations.
There is one implementation of each responsibility, with no alternate mode.

## Consequences

- Existing helper names, includes, caps, command bytes and stdout remain stable.
- Localnet interpolation still precedes account probes. Missing, unreadable and
  empty templates retain their distinct handling. Loose convergence comparison
  and strict diagnostic comparison remain distinct.
- Root runtime markers remain authoritative; UID validation, verified reads,
  permissions, publication gates and failed-activation retirement stay unchanged.
- Three bounded internal modules replace responsibilities previously embedded
  in the facade and cron; consumers continue using the facade.
- Characterization locks rendered bytes, replacement cascading, acquisition order,
  activation failures, diagnostics and post-rebuild verification. Tests execute on
  testing machines; local verification checks changed-file PHP syntax only.

UID command output and verified cap-marker contents are checked as text before
decimal parsing. Non-text observations cannot invoke conversion hooks or invent
a numeric UID/cap: they retain the skipped-account or configured-cap fallback.
Native command/read failures, valid text, raw NUL rejection, integer bounds,
root-owner verification, read limits and later-account processing stay unchanged.
`NetworkFireqosObservationTypeSafetyTest` intercepts these boundaries and checks
non-consumption of objects and streams; its execution belongs on the testing VM.

## Security Review

The upstream tutorial identifies FireQOS configurations as shell scripts. A
configuration-write compromise therefore has the invoking operator's execution
privileges; retaining trusted inputs and guarded publication matters. The related
FireHOL CVE-2005-0225 concerned predictable temporary files and symlink-based file
overwrite, rather than a newly identified FireQOS flaw. This refactor retains the
existing atomic writer and does not introduce temporary-file handling.

No account or service credentials are read, stored or logged by this pipeline.
The cap resolver retains its validated username, integer UID and root-marker
reads. Publication retains 0755 configuration directories, 0700 log directories
and 0644 policy files; diagnostics retain their existing fields. Activation only
invokes the existing local shaping command, with no added bind, port or endpoint.
The characterization fixtures intercept host operations and verify publication
modes, command quoting, early refusals and failed-policy retirement order.

## References

- [ADR 0113: UID-based upload throttles](0113-per-user-upload-throttle-enforcement.md)
- [Refactoring guidance](../refactoring.md)
- [FireQOS upstream tutorial](https://firehol.org/tutorial/fireqos-new-user/)
- [Debian CVE-2005-0225 record](https://security-tracker.debian.org/tracker/CVE-2005-0225)
