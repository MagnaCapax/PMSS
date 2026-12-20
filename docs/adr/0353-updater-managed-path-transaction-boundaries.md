# ADR 0353: Updater managed-path transaction boundaries

Date: 2026-12-02
Category: architecture

## Status

Proposed

## Context

The updater's managed-path library combines validation, publication, convergence,
completion markers, removal and timestamped backup transactions. Convergence
duplicates its diagnostic/readiness completion for unchanged and written files.
Backup attempts duplicate removal for ordinary failures and thrown failures.
These are internal control paths, not separate operator workflows.

## Options Considered

- Keep the mixed library and its duplicate completion/retirement paths.
- Introduce writer objects or a generic transaction framework. Rejected: callers
  already share procedural APIs and need no new dispatch or transaction model.
- Retain the include and all public helpers, separate existing responsibilities,
  and consolidate their duplicate control paths. Chosen.

## Decision

Keep `scripts/lib/update/managedPath.php` as the supported include and completion
marker owner. It loads three internal siblings together:

- `managedPathWrite.php`: existing target checks, atomic publication and removal.
- `managedPathRefresh.php`: convergence and installation diagnostics.
- `managedPathBackup.php`: timestamped acquisition and backup-before-write.

Convergence derives its changed result from the byte comparison, retains the
different validation paths for unchanged/written targets, and commits diagnostics
and readiness once. Four single-use option aliases disappear; mode conversion
still precedes owner/group conversion, and null defaults and string casts retain
their existing meaning. Diagnostic failures
still leave readiness false, even after a completed write.

Each backup attempt keeps the existing source and destination close lifetimes.
Successful publication clears the existing destination ownership sentinel;
otherwise `finally` removes only a copy acquired by that attempt. This replaces
the catch/remove/rethrow path and the separate ordinary-failure removal. Source
validation, nonblocking opens, inode comparisons, exclusive creation, full-copy
and close checks, mode application and ten collision attempts remain intact.
No alternate implementation or compatibility dispatcher remains.

## Behavior Lock and Verification

`ManagedPathRefreshCharacterizationTest` snapshots ordered probes, both result
channels, binary/empty bytes, defaults/overrides, diagnostics and original thrown
failures. `ManagedPathTransactionCharacterizationTest` locks all nine facade
helpers and snapshots backup-before-write bytes, modes, failures and logging.
The existing `ManagedPathBackupSafetyTest` keeps its fault expectations unchanged
and loads the moved implementations into its interception namespace. Existing
source assertions now inspect each implementation's actual owner.

Only changed-file PHP syntax checks and deleted-symbol searches run on the devbox.
The lane/testing machine executes the behavior locks; no live managed-file write
or dry-run provisioning is executed here.

The completion marker refuses empty or NUL-containing source paths before reading,
and NUL-containing version observations before trimming. These cases use the
existing missing/empty-version warning and false result without publishing a
marker. `ManagedPathVersionInputSafetyTest` intercepts reads and writes to cover
these refusals, normal trimming, publication results and propagated failures.

Backup opens also require live streams, using the existing runtime stream guard.
Matching, target acquisition and metadata callbacks may retire an acquired stream;
copying requires both handles to remain live. Cleanup closes only live streams,
and a retired stream cannot satisfy the existing successful-close requirement.
`ManagedPathBackupStreamSafetyTest` covers invalid opens, unrelated resources,
retirement and original callback faults for direct backups and backup-before-write.
Successful copies, warning text, permissions and exclusive-copy removal retain
their existing policy. No new public interface or ownership model is introduced.

The final source `fstat()` must also report a regular-file mode before copying.
An integer mode alone does not certify the file type, even after the earlier
opened-inode check. Non-regular or absent type bits use the existing failed-backup
cleanup and warning, preventing replacement of the original managed file.
`ManagedPathBackupCloseSafetyTest` covers these refusals through both entry points,
including empty sources, while retaining regular-file permissions and close order.

## Security Review

The relevant attack vectors are path substitution, symlinks, substituted FIFOs,
short copies and metadata/publication failures. PHP's historical pathname-NUL
bypass [CVE-2015-2348](https://bugs.php.net/bug.php?id=69207) reinforces retaining
the existing path guards. The [PHP fopen contract](https://www.php.net/manual/en/function.fopen.php)
documents exclusive creation and nonblocking opens; their existing modes remain.

Backup contents can contain service configuration, so exposure has the same
blast radius as the source configuration. Existing source modes, destination
checks and payload-free diagnostics remain unchanged. The refactor neither
handles primary/service credentials nor changes their separation or storage.
Owner/group forwarding, secret permissions, redaction behavior, listening ports
and web endpoints retain their existing contracts. The lower-level writer and
account/root-stage authorization boundaries in ADR 0164 are untouched.

## Consequences

The three sibling modules must ship with the facade. All public signatures,
return values, warning bytes, backup names, partial-failure behavior and exception
precedence remain stable. Two duplicated control paths and four transient option
aliases disappear; runtime source is smaller despite the module headers/includes.
Critical-config retention remains a separate subsystem under ADR 0201 because
its naming, permissions and failure contracts differ.

## References

- [ADR 0164](0164-managed-file-writer-module-boundaries.md)
- [ADR 0201](0201-critical-config-backup-responsibility-boundaries.md)
- `docs/security/operational-safety.md`
- `docs/security/testing.md`
