# ADR 0374: Separate the direct IOPS cycle and share throttle outcome handling

Date: 2026-12-09
Category: architecture

## Status
Proposed

## Context

The direct IOPS cron combined CLI dispatch with allocation, monthly budget
reconciliation, census and account writes. Its positive-cap reporting duplicated
the bandwidth applier's counters, diagnostics and audit. Budget release and
dynamic-off policy separately handled the same read-clear outcome.

These similarities do not make the low-level writers interchangeable. IOPS
retains legacy non-false write acceptance and different set/clear convergence;
bandwidth requires complete writes, rejects unreadable captures and honors
environment-only dry runs. A budget release also checks the recorded cap before
clearing and audits that recorded value even if the second kernel read differs.

## Options Considered

- Keep the cron and duplicated outcome controllers: policy changes still need
  multiple reviews of equivalent accounting.
- Unify the low-level writers: changes the distinct contracts in ADRs 0249 and
  0345 and risks relaxing validation.
- Extract the cycle and share only outcome handling and read clearing: selected.

## Decision

Keep the executable cron as strict flag dispatch and exit-status forwarding.
`scripts/lib/cgroup/directIopsCycle.php` owns the complete existing cycle.
`directThrottleApply.php` owns positive-cap reporting and read-cap clearing;
the bandwidth facade keeps its public API and both low-level writers stay intact.

The reporting helper retains unit-specific preview labels and the caller's
preview permission: IOPS prints only for its CLI dry-run state; bandwidth also
prints when its writer detects the environment flag. Audit sources remain the
original cron/bandwidth names or the existing dynamic/budget reasons.
Budget records are retired after successful release and before dynamic-off
clearing, retaining both UID lookups and their error accounting.

## Consequences

- Positive-cap reporting controllers fall from two to one; read-clear outcome
  controllers fall from two to one: concepts delta -2. Neither old implementation
  remains alongside the shared helpers. Incidental tuple and path aliases disappear.
- Runtime code lines, excluding comments and blanks, fall from 223 to 218 (-5).
  The affected runtime files fall from 285 to 270 physical lines (-15), including
  replacement of the executable's implementation commentary with boundary guidance.
- The 150-line cycle remains ordered explicitly rather than introducing a plan
  schema or a generic kernel writer. The reporting helper passes the existing
  diagnostic and audit fields explicitly.
- `CgroupThrottleApplyCharacterizationTest` locks 23 reporting/clear cases and
  strict CLI dispatch. Existing allocation, budget, census, audit and bandwidth
  fixtures follow the moved body and retain their in-memory host interception.
  Shared harness files remain untouched. Execution belongs on the testing VM/CI;
  devbox verification is changed-file PHP syntax and source-reference review.
- Reverting the commit restores the original cron and reporting bodies without
  migrating state, configuration, commands or customer files.

## Security Review

The cgroup-v1 release-agent history, including CVE-2022-0492, makes target
confinement essential. Both writer allowlists, positive-UID checks, root gate,
slice privacy ordering and private audit publication remain unchanged. An
incorrect cap or target can affect account I/O availability; the existing writer
tests and the recorded-cap trace lock those boundaries. This refactor handles no
account or service credentials, secret files, authentication or network exposure.
It adds no listener, endpoint or permission change; logs keep their existing fields.

## References

- [Direct enforcement boundaries](0249-direct-cgroup-enforcement-boundaries.md)
- [Monthly budget hold and release](0325-monthly-iops-budget-held-read-cap.md)
- [Opt-in bandwidth caps](0345-opt-in-direct-account-bandwidth-caps.md)
- [Debian CVE-2022-0492 record](https://security-tracker.debian.org/tracker/CVE-2022-0492)
- [Kernel blkio controller](https://www.kernel.org/doc/html/latest/admin-guide/cgroup-v1/blkio-controller.html)
