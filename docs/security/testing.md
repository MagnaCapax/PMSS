# Security Testing Guidelines

Security for PMSS emphasizes defense-in-depth on a shared host.

## Negative Tests
- Invalid/edge inputs for parsers (spec parsing, config readers) must return safe defaults or explicit errors.
- Root-cleanup apply helpers enforce the CLI's existing 50 MB journal minimum
  and ADR 0357's 90% security-log floor for direct callers. Undersized journal
  targets skip only the vacuum class; lower security floors and unknown capacity
  cannot authorize security-log removal. `RootCleanupApplyInputSafetyTest`
  intercepts commands and filesystem probes, checks valid boundaries and exact
  diagnostics, and retains the real root-use calculation. Run it on the testing
  VM/CI; devbox verification is changed-file PHP syntax only.
- Deleted-executable observations in `scripts/lib/runtime/processExe.php` require
  native nonnegative UID metadata at both ownership checks and NUL-free executable
  and matching namespace links. Malformed evidence retains the existing no-drift
  result; valid reads retain their order, prefix policy and final owner recheck
  (ADR 0314). `RuntimeProcessExeEvidenceSafetyTest` intercepts the default stat and
  link readers without inspecting host processes. Execute it on the testing VM/CI;
  devbox verification is changed-file PHP syntax only.
- Resource metering's `pmssResourceLogManagedUserUids()` skips non-scalar list
  entries before string conversion or UID lookup. `ResourceManagedUserInputSafetyTest`
  covers arrays, objects, live/closed resources and continuation to valid entries
  in `scripts/lib/resources/log.php`. Scalar conversions, username validation and
  positive-integer UID filtering retain their contracts; execution stays on the
  testing machine, with changed-file PHP syntax checks on the devbox.
- File writes must fail safely (temp files, backups, atomic replace) and restore on error.
- Managed backup acquisition in `scripts/lib/update/managedPathBackup.php` requires
  native integer modes in both the path snapshot and matched-stream metadata.
  Unknown metadata retains the existing open warning, closes any acquired source
  and skips destination creation and copying. `ManagedPathBackupSafetyTest` covers
  missing fields, malformed values, non-regular types and valid regular modes
  with memory streams. Run it on the testing VM/CI; devbox checks syntax only.
- Managed backup opens transfer only live streams. Retirement during matching,
  destination acquisition, metadata reads, copying or destination closure cannot
  authorize publication or managed-file replacement. Cleanup skips retired handles,
  preserves callback throwables and removes only an exclusively acquired copy.
  `ManagedPathBackupStreamSafetyTest` checks invalid opens, unrelated resources,
  retirement, exception/error identity, copied bytes and existing diagnostics with
  memory streams. Successful backup behavior remains covered by the transaction
  characterization suite. Run these tests on the testing VM/CI; devbox checks syntax.
- Regular-file readers share `pmssRegularFileOpenVerified()` in `runtime/filesystemStream.php`.
  It snapshots or accepts an existing regular inode, opens with `rbn`, checks device/inode
  identity, and closes rejected streams. Callers retain path, owner, link-count, size,
  EOF and parsing rules; fault fixtures load the stream module beside their I/O shims.
- Native device/inode checks share `pmssFilesystemStatHasIdentity()` across locks,
  verified opens, benchmark reservations/cleanup and log writes. Ownership,
  file-type and stream-lifetime policy stays with each caller.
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
Web-root copy/rollback, reservation preflight, relay cleanup and status-capture
fixtures share `testing/FunctionObservationTestCase.php` for ordered reflected
assembly, retaining import lists, conditional shims and strict declarations.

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

The mode-4 recheck at `cfff77ba5` inventoried 5,513 tracked paths and selected
3,717 source files by extension, PHP prefix or shebang, including bundled and
extensionless sources. Variable-normalized three- and four-significant-line
windows across 1,094 paths outside selected bundled and test/harness trees
(95- and 115-byte minimums) found 14 and 12 overlapping three-file groups.
Matches included facade preflights, iterator construction, imports and frontend
setup; fingerprints do not establish equivalence or exclude other duplication.
Ownership inspection, release manifests, fixture copying and standalone snapshot
validation retain different traversal responsibilities. Reading the three
facades and `PanelFacadeLoaderCompatibilityTest::testLegacyLoaderLoadsCompleteGroupsInOrder()`
reconfirmed [ADR 0322](../adr/0322-panel-facade-legacy-loader-compatibility.md):
the legacy loader must work without the batch API or a newly delivered helper.
The architectural stop applies; no consolidation was implemented. Cumulative
runtime LOC delta 0; concepts delta 0; the simplification objective remains unmet.
Cooling-period and protected harness files are unchanged. Documentation whitespace
review applies; no PHP/shell files or symbols changed, and tests remain on CI/the VM.

The duplicate account command cleanup remains blocked by the delivery prerequisite
in [ADR 0022](../adr/0022-guiv-delivered-customer-files-must-be-self-contained.md)
and `docs/TODO.md`. Before extraction, retain the memory-stream fault coverage in
`AccountAgentCommandCleanupSafetyTest`, `DockerLsioSeedCaptureSafetyTest`,
`ToggleAppQuiCommandCleanupSafetyTest` and `HermesStartCleanupSafetyTest`.
The first three terminate then reap a still-owned child; Hermes only reaps it.
Verify pipe-count differences, close-before-reap ordering, already-reaped handles
and later-cleanup throwable precedence on a testing machine. Passing those
fixtures does not establish the external panel allowlist or helper delivery order.

The 2026-12-11 mode-4 recheck inventoried 5,460 tracked paths and selected
3,743 source paths by extension, PHP prefix or PHP/shell shebang. Five-significant-line
windows (170-byte minimum, variable normalization) across 2,345 paths outside
selected bundled and protected harness directories found 31 overlapping three-file
groups, including test imports, embedded fixture shims and facade fallbacks.
A separate variable-normalized function-body pass across 2,588 `.php` files
selected only bundled ruTorrent methods at its 140-byte minimum. These fingerprints
do not establish equivalence or exclude smaller or structurally different duplication.
Reading all three facades and `PanelFacadeLoaderCompatibilityTest` reconfirmed
[ADR 0322](../adr/0322-panel-facade-legacy-loader-compatibility.md): legacy-loader
delivery must work without the batch API or a newly delivered shared dependency.
The architectural stop applies; consolidation remains unmet. Cumulative runtime
LOC delta 0; concepts delta 0. No runtime, cooling-period or protected harness files
changed; no symbols were deleted or renamed. Documentation whitespace review
applies; PHP/shell syntax checks are inapplicable and tests remain on CI/the VM.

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

The 2026-12-12 recheck inventoried 5,480 tracked paths and selected 3,685 source
candidates by PHP/shell/JavaScript extension, embedded PHP or shebang. Three-line
variable-normalized windows (80-byte minimum) across 1,092 candidates outside
named bundled, test and testing-support trees found 19 overlapping three-file
groups. PHP-body comparison including embedded fixtures covered 13,923 bodies
of at least 20 tokens and found 19 three-file groups after variable/literal
normalization. Source review of the three command runners, Hermes launcher,
local support pipe closer and skeleton manifest reconfirmed the prerequisite
above: delivery closure is unproven, and first-close-fault propagation cannot
replace later-cleanup-fault precedence. The architectural stop applies; no
extraction or behavior lock was added. Cumulative runtime LOC delta 0; concepts
delta 0; consolidation remains unmet. Documentation diff/whitespace review
applies; no code or symbols changed, and tests remain on CI/the testing VM.

The mode-4 recheck at `8f13f51f9` selected 3,702 sources among 5,499 tracked
paths by PHP/shell/JavaScript/include extension, PHP prefix or shell shebang.
Six-significant-line exact windows outside bundled, test and protected harness
trees again selected the three terminate/reap callers above. Reading their
surrounding cleanup reconfirmed the two-pipe/three-pipe distinction and unresolved
ADR 0022 delivery prerequisite. These scan thresholds do not exclude other
duplication. The architectural stop leaves consolidation unmet: cumulative runtime
LOC delta 0; concepts delta 0. No code or symbols changed; documentation whitespace
review applies, and tests remain on CI/the testing VM.

## Socket-probe consolidation boundary

The 2026-12-10 whole-tree DRY survey inventoried 3,654 source paths by
PHP/shell/JavaScript extension, PHP prefix or language shebang. Four-line
variable/literal-normalized windows across 1,070 runtime candidates found 21
three-file groups, including imports, launcher scaffolding, iterator setup and
the facade preflights retained by ADR 0322. A five-token-shingle comparison of
2,790 PHP function bodies (35–1,600 tokens, Jaccard similarity at least 0.43)
also selected socket probes. These thresholds do not establish equivalence or
exclude other duplication.

`pmssTransmissionSocketLive()` in `etc/skel/www/transmissionLaunch.php` and the
default socket callback in `scripts/lib/user/transmissionSettings.php` connect
with a fixed 0.05-second timeout. `pmssPikkumiesOpenSocketLive()` in
`etc/skel/www/pikkumiesOpen.php` first checks path existence and accepts a timeout
defaulting to 0.3 seconds. Preserve those probe orders and timeout contracts.
[ADR 0016](../adr/0016-customer-php-tree-separation-from-operator-scripts.md)
also prevents sharing an operator include with customer PHP. No substantial,
safe consolidation was established; the architectural stop applies. Runtime LOC
delta 0; concepts delta 0; consolidation remains unmet. No runtime, cooling-period
or protected harness files changed. Documentation diff/whitespace review applies;
no PHP/shell syntax checks or deleted-symbol searches apply. Tests stay on CI/the VM.

The next 2026-12-11 recheck inventoried 5,472 tracked paths and selected 3,676
sources by extension, PHP prefix or shebang. Three-line variable-normalized
windows (75-byte minimum) across 1,089 paths outside selected bundled/test trees
found 19 overlapping three-file groups. PHP body comparisons, including embedded
fixtures, covered 2,319 paths and 19,316 declarations; 23 three-file groups reached
20 tokens after variable/literal normalization. A fuzzy pass over 2,697 named
runtime bodies (35–1,500 tokens, five-token shingles, identifier/variable/literal
normalization, Jaccard similarity at least 0.42) found 114 pairs and 11 components
spanning three files. These fingerprints do not establish equivalence or exclude
other duplication. Socket review additionally confirmed that `console.php` is
explicitly self-contained and probes existence before connecting for 0.5 seconds;
`BrowserConsoleArtifactsTest` requires it to remain include-free. The panel
facades and `PanelFacadeLoaderCompatibilityTest` retain ADR 0322's legacy-loader
delivery prerequisite. The architectural stop applies: no extraction, runtime
LOC delta 0, concepts delta 0; consolidation remains unmet. Cooling-period and
protected harness files remain untouched. Only this record changed; no symbols
were removed or renamed, so PHP/shell syntax checks and deleted-symbol searches
are inapplicable. Tests remain on CI/the testing VM.

## Proc-status consolidation boundary

The 2026-12-11 mode-4 survey at `b5d381c02` inventoried 5,463 tracked paths
and selected 3,668 source paths by extension, PHP prefix or language shebang.
Five-significant-line windows (170-byte minimum, variable normalization) across
2,315 paths outside selected bundled and protected harness trees found 27
three-file groups. A separate 45-token variable/literal-normalized PHP pass
selected the proc-status UID checks; fingerprints do not establish equivalence
or exclude other duplication.

Reading `configureTorrentClientsProcess.php`, `qbittorrentAccountProcess.php`
and `transmissionLaunch.php` under `etc/skel/www/`, plus the operator qBittorrent
copy, confirmed the distinct native-launch and config-writer policies already
recorded in [docs/TODO.md](../TODO.md). The shared UID parser still requires
customer-helper delivery proof under [ADR 0022](../adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
The architectural stop applies; consolidation remains unmet. Cumulative runtime
LOC delta 0; concepts delta 0. Only this audit record changed; no symbols were
deleted or renamed. Documentation diff/whitespace review applies; PHP/shell syntax
checks are inapplicable and tests remain on CI/the testing VM.

## Fixture fingerprint review

The mode-4 survey at `b14f71fdf` inventoried 5,499 tracked paths and selected
3,703 source files by extension, PHP prefix or shebang. After selected bundled
path exclusions, eight-significant-line comparisons across 2,412 PHP, shell and
JavaScript files found no exact three-file group. Variable-normalized five-line
windows (170-byte minimum) found 23 groups, including imports and known facade
fallbacks. These thresholds do not exclude other duplication.

PHP body comparison including embedded heredocs also selected fixture factories.
Normalizing an entire heredoc as one literal hides different child shims:
`BlockDeviceLeavesObservationSafetyTest` intercepts topology discovery, while
`RuntimeFileReadMetadataSafetyTest` intercepts verified reads and closure evidence.
Both already compose shared process/input helpers and the namespace loader.
Compare embedded source before treating constructor shape as duplicate behavior,
as described in [the refactoring guide](../refactoring.md).

No safe, substantial extraction was established within the cooling-period and
protected-harness restrictions; the uncertainty stop applies. Consolidation
remains unmet. Cumulative runtime LOC delta 0; concepts delta 0. No runtime files
or symbols changed. Documentation diff/whitespace review applies; PHP/shell
syntax checks are inapplicable and tests remain on CI/the testing VM.

The 2026-12-14 mode-4 recheck inventoried 5,542 tracked files and selected
3,746 PHP, shell and JavaScript source paths by extension, PHP prefix or shebang,
including bundled and extensionless sources. Variable-normalized six-significant-
line windows (140-byte minimum) found 605 overlapping three-file groups;
12 spanned three paths outside selected bundled and test/testing trees.
Comparing 4,009 embedded fixture function bodies also matched three customer
close adapters already delegating to `pmssTestingMemoryStreamClose()`.
These fingerprints neither establish interchangeable behavior nor exclude other
duplication. The inspected facade fallbacks retain [ADR 0322's delivery
prerequisite](../adr/0322-panel-facade-legacy-loader-compatibility.md), and
`PanelFacadeLoaderCompatibilityTest` requires the batch API to remain absent
with the legacy loader. The architectural stop applies: no consolidation was
implemented; runtime LOC delta 0; concepts delta 0. Only this record changed;
tests remain on the testing VM/CI and protected paths remain untouched.

The 2026-12-20 mode-3 devbox survey ranked runtime PHP sizes beyond the supplied
recent-file candidates and inspected cgroup planning/allocation, installer
helpers, diagnostics, statistics, storage reports, media-stack observation and
SCGI modules. Storage tables already share section traversal; SCGI separates
codec, transport and queue observations. These inspections established no safe,
substantial net-negative arc within 20 files/2,000 changed lines. Decomposing
`etc/skel/www/index.php` also retains ADR 0022's delivery prerequisite: its remote
frame payload is evaluated on load, while the local skeleton manifest cannot
establish external retrieval allowlisting or helper delivery order. The tracked
tree contains no `retrieve.php`, `guiFrames.php` or `framesV2.php` implementation.
The architectural stop applies. Runtime LOC delta: 0; concepts delta: 0; no
behavior lock added; the simplification objective remains unmet. Only this record
changed; cooling-period and protected harness files remain untouched. Verification
is documentation diff/whitespace review; test execution stays on the testing VM/CI.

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

