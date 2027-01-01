# ADR 0421: Bound slow package installs with a caller deadline

Date: 2027-01-01
Category: architecture

## Status
Proposed

## Context

Issue #1484 reports selection-baseline installs cut off while unpacking on slow
disks under the shared 1200-second deadline. Recovery already configures dpkg,
repairs dependencies and retries; avoiding premature interruption reduces the
time spent with packages unpacked but not configured. ADR 0035 keeps command
class policy out of the shared deadline reader and owns process-group termination.

## Options Considered

- Keep 1200 seconds and rely on recovery: progressing installs can be interrupted
  again on their retry.
- Give four install calls a longer bounded deadline: reuse scoped overrides and
  leave recovery and other commands alone.
- Detect stalled progress: requires supervision and measured stall windows beyond
  this change, as discussed in ADR 0405.

## Decision

Use `pmssPackageInstallTimeoutSeconds()` beside the shared reader, returning
`max(PMSS_PACKAGE_INSTALL_TIMEOUT_MINIMUM, pmssCommandTimeoutSeconds(''))`, with
the named minimum set to 7200 seconds. Scope it through `pmssCommandWithTimeout()`
around the baseline install, its identical retry, its retry without the failed
source and the pinned remote deb helper's `dpkg -i` (including FileBot).
Closures preserve namespaced command runners and exact override restoration.
Recovery, purges, services, the shared 1200-second default and dist-upgrade's
separate override remain unchanged. Apt's generated `DPkg::Use-Pty "0"` keeps
dpkg in the process group reached by the deadline.

## Consequences

- Higher command overrides still apply. Zero, unset and small overrides give
  these four calls a 7200-second bound; zero no longer makes them unbounded.
- A genuinely hung install can hold the update, and disabled root cron, longer.
  Process-group termination, timeout-fire logging and recovery remain intact.
- Revisit this floor when progress supervision supplies measured stall windows.
  Hermetic tests record command deadlines, restoration and generated apt output;
  execution belongs on the testing machine.

## References

- PMSS #1484; ADR 0006; ADR 0035; ADR 0405.
- `docs/timeout-discipline.md`, `docs/contracts.md`, `docs/update.md`.
