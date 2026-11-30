# ADR 0350: Restore tenant-readable configuration before phase two

Date: 2026-11-30
Category: architecture
Status: Proposed

## Context

Snapshot staging strips other-access from `/etc/seedbox`. The later phase-two
permission pass follows package work and per-user maintenance, leaving `localnet`
and `version` unreadable during that interval. The bootstrap's free-space
preflight can also abort before phase two starts, leaving those modes in place
(Refs #1148).

## Options Considered

- Remove `/etc/seedbox` from staging hardening. Rejected because delivered files
  outside `config/` would retain other-access before the permission helper runs.
- Restore only on failures. This leaves configuration unreadable during updates.
- Run the existing best-effort helper after the self-update block. Chosen to
  reuse the established permission policy before upgrades and phase-two preflight.

## Decision

For non-dry runs, call `restorePermissionsBestEffort('snapshot staging')` after
the self-update block closes, before `maybeRunDistUpgrade()` and
`runUpdateStep2()`. A refreshed child skips staging but still reaches this call.
Keep the staging strip, scripts-only restore and phase-two failure recovery.
Keep the helper inside the standalone bootstrap, as required by ADR 0158.

## Consequences

- The existing helper restores tenant-readable config earlier, preserving its
  private-record exclusion (ADR 0132) and final service-secret hardening (ADR 0276).
- Helper failures remain warnings; missing helpers leave permissions closed.
  Exits between the strip and the new call, and hard kills, remain uncovered.
- Scripts-only updates run the existing idempotent permission helper twice.
- A hermetic source-order test checks the self-update boundary, dry-run guard
  and ordering before upgrades and phase two. It runs on the testing machine;
  devbox verification is changed-file PHP syntax checking only.
- Before issue closure, an isolated machine must sample starting modes, then
  sample once per second as an unprivileged account through a full update and
  its per-user loop: config traversal and `localnet`/`version` readability must
  have no closed interval over 30 seconds; per-user records must remain
  unreadable at every sample. Repeat with forced free-space preflight failure,
  expecting no closed time after the abort. Source ordering alone is insufficient.

## References

- [Snapshot lifecycle](0158-bootstrap-snapshot-lifecycle-boundaries.md)
- [Private config records](0132-config-record-permissions.md)
- [System permission policy and security review](0276-system-permission-policy-and-execution-boundaries.md)
- [Updater workflow](../update.md)
