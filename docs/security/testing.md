# Security Testing Guidelines

Security for PMSS emphasizes defense-in-depth on a shared host.

## Negative Tests
- Invalid/edge inputs for parsers (spec parsing, config readers) must return safe defaults or explicit errors.
- Resource metering's `pmssResourceLogManagedUserUids()` skips non-scalar list
  entries before string conversion or UID lookup. `ResourceManagedUserInputSafetyTest`
  covers arrays, objects, live/closed resources and continuation to valid entries
  in `scripts/lib/resources/log.php`. Scalar conversions, username validation and
  positive-integer UID filtering retain their contracts; execution stays on the
  testing machine, with changed-file PHP syntax checks on the devbox.
- File writes must fail safely (temp files, backups, atomic replace) and restore on error.
- Regular-file readers share `pmssRegularFileOpenVerified()` in `runtime/filesystemStream.php`.
  It snapshots or accepts an existing regular inode, opens with `rbn`, checks device/inode
  identity, and closes rejected streams. Callers retain path, owner, link-count, size,
  EOF and parsing rules; fault fixtures load the stream module beside their I/O shims.
- Masked file opens share `pmssFileOpenWithUmask()` in `runtime/filesystemStream.php`.
  Logging, staging, rebuild probes, restart audits and support snapshots retain their
  open modes, masks and path guards; fault fixtures load the real helper beside their I/O shims.
- Shared-log creation in `scripts/lib/log/append.php` requires successful stream
  closure before authorizing an append. A false close returns `false` before
  further inspection; open-failure recovery, ownership/mode guards and thrown
  close faults retain their existing behavior. `LogUmaskSafetyTest` covers false
  closes across creation modes and caller masks without filesystem writes.
- Directory and support snapshot creation restore the caller's umask in `finally`,
  including when `mkdir` or exclusive `fopen` throws. `CreationUmaskSafetyTest`
  injects exceptions, errors and false returns without creating host files;
  successful modes, diagnostics and return values retain their contracts.
  Run these fixtures only on testing machines.
- Failed support snapshot writes and flushes attempt partial-file removal even
  when stream closure throws. `SupportSnapshotCleanupSafetyTest` injects single
  and combined failures with memory streams and intercepted unlink calls.
  Successful snapshots stay in place; write/flush throwables propagate when
  closure succeeds, while close throwables retain precedence when unlink succeeds.
  Run these fixtures only on testing machines.
- Local support mail owns the child and its pipes before validating pipe handles.
  Cleanup attempts process reaping even when a pipe close throws; a lone throwable
  propagates unchanged, while a reaping throwable retains normal `finally` precedence.
  `SupportSendmailCleanupSafetyTest` covers missing/invalid pipes, validation,
  write/read faults and combined close/reap faults with memory streams and fake
  process operations. Existing command bytes, message bytes and exit diagnostics
  remain covered. Run these fixtures only on testing machines.
- Network-affecting helpers (iptables rendering, FireQOS config) must degrade to no-op rather than partial application.
- Boot-default activation follows successful managed writes: failed fstab writes
  must not trigger a `/proc` remount, and failed GRUB defaults writes must not
  trigger `update-grub`. `BootDefaultsEnsureTest` covers refused targets, missing
  files, unchanged files, and successful updates with dry-run command profiles.

## Hermeticity
- Development tests MUST NOT mutate the real filesystem or network. Use temp dirs and environment overrides (e.g., `PMSS_OS_RELEASE_PATH`, `PMSS_APT_SOURCES_PATH`).

Process cleanup fixtures export memory-stream primitives from
`scripts/lib/testing/processFixture.php` into their interception namespaces.
Callers retain launch/I/O shims, fault cases and expected traces; leak observation
precedes native fixture cleanup. These fixtures run only on testing machines.
Torrent-client operation-lock and WebUI marker fixtures use the same case,
observation and stream primitives; their I/O shims, rollback cases, throwable
identity checks and expected traces stay at the callers.

Timeout finalization in `runtime/commandTimeoutClose.php`, loaded through
`runtime/commandTimeout.php`, uses the shared terminate-and-reap helper so a
termination throwable cannot skip reaping. `RuntimeCommandTimeoutCleanupSafetyTest`
injects termination, reaping, clock and logging faults with memory streams.
It checks original throwable identity, later cleanup-fault precedence and the
unchanged 124/137 results and logging arguments. Run it only on testing machines;
local verification remains changed-file PHP syntax and source-reference checks.

Non-process fault fixtures reuse `pmssTestingOperationCapture()` from
`scripts/lib/testing/filesystem.php` for result and original-throwable capture.
Child fixtures export it into their interception namespace; argument references,
event traces, error formatting and resource cleanup remain caller-owned.

## Customer command cleanup consolidation prerequisite

The duplicate account command cleanup remains blocked by the delivery prerequisite
in [ADR 0022](../adr/0022-guiv-delivered-customer-files-must-be-self-contained.md)
and `docs/TODO.md`. Before extraction, retain the memory-stream fault coverage in
`AccountAgentCommandCleanupSafetyTest`, `DockerLsioSeedCaptureSafetyTest`,
`ToggleAppQuiCommandCleanupSafetyTest` and `HermesStartCleanupSafetyTest`.
The first three terminate then reap a still-owned child; Hermes only reaps it.
Verify pipe-count differences, close-before-reap ordering, already-reaped handles
and later-cleanup throwable precedence on a testing machine. Passing those
fixtures does not establish the external panel allowlist or helper delivery order.

The latest 2026-12-09 tracked-tree DRY survey inventoried 3,630 PHP, shell,
JavaScript and prefix-detected source paths. Eight-significant-line windows across
2,313 paths outside selected bundled trees (180-byte minimum, variable
normalization) found five overlapping three-file groups in panel-loader fallbacks.
Shorter token windows outside test and bundled trees also selected these
terminate/reap blocks. Reading the three cleanup callers, the Hermes launcher,
ADR 0022 and the existing `docs/TODO.md` prerequisite confirmed that the local
skeleton manifest cannot establish external panel delivery closure. The existing customer-support
`pmssSupportLocalProcessPipesClose()` and operator `pmssProcessPipesClose()`
retry live streams and propagate the first
close throwable; these callers' nested `finally` blocks instead retain later
cleanup-fault precedence. Neither helper is an interchangeable replacement.
The architectural stop rule ended extraction; runtime LOC and concepts deltas
remain zero, and the consolidation objective remains unmet. The scan thresholds
do not establish absence of other duplication. Syntax checks and deleted-symbol
searches do not apply to this documentation-only record;
execution remains on CI/the testing VM.

## Production Probes (read-only)
- Validate presence/versions of binaries and services.
- Confirm repo sources and apt metadata hashes when safe.

## Checklists
- Inputs validated and sanitized.
- Paths normalized; no traversal.
- Operator path-occupancy checks use `pmssPathExistsOrLink()` from the existing
  runtime filesystem facade. Recreation, suspension, account UI identity cleanup,
  legacy htpasswd lookup and ACME contact lookup retain dangling links as occupied.
  Their type, owner, inode and permission checks remain at the callers. The ACME
  contact fixture also checks that a dangling configured path suppresses fallback.
- Commands routed through `runStep()` with logs and rc checks.
- Permissions set conservatively; no world-writable artifacts.

