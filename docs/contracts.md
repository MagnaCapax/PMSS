# PMSS Function and Script Contracts

This document captures “contract-style” behavior for key functions and scripts
so future agents can safely reuse or reimplement them. It focuses on inputs,
outputs, side-effects, error behaviors, environment flags, and external
touchpoints (files/commands).

Use it as a quick reference when modifying or calling into PMSS from automation
or tests.

## Conventions
- Paths, commands, and env vars shown are literal unless noted.
- “Output” refers to return value or generated data on disk.
- “Side-effects” list filesystem/network/process changes.
- Errors are fail-soft unless a helper explicitly exits/fatal.

---

## Updater Bootstrap (Phase 1) – `scripts/update.php`

Signature: refer to file for full source; highlights below.

- parseArguments(array $argv): array
  - Inputs: CLI args; supports `<spec>`, `--dry-run`, `--dist-upgrade=<max>`, `--scripts-only`,
    `--repo=<url>`, `--branch=<name>`, and internal `--skip-self-update`.
  - Output: array keys: `dry_run` (bool), `dist_upgrade` (bool|string), `scripts_only` (bool),
    `skip_self_update` (bool), `spec` (string), `repo` (?string), `branch` (?string).
  - Side-effects: `--help|-h` prints usage and `exit(0)`.
  - One spelling table distinguishes exact flags from `=` values. Repeated options
    use the last value; the first non-option becomes the spec. Repo/branch values
    are trimmed, while the dist-upgrade value retains its original bytes. Unknown
    options retain positional handling, and `--scriptonly` remains accepted.

- storedSpec(): string
  - Reads `/etc/seedbox/config/version`, strips `@<timestamp>`, trims. Empty when missing.

- normaliseSpec(string $spec): string
  - Accepts loose input (e.g., `git main`, `release 2025-01-01`, bare `dev` branch,
    URLs) and returns normalized spec (`git/...` or `release:...`) or `''` if invalid.

- parseSpec(string $spec): array
  - Parses normalized spec into: `type` (`git|release`), `repo`, `branch`, `pin` (date).
  - On mismatch: `fatal(..., EXIT_PARSE)`.
  - Git and release decoding fill the same ordered record. URL sources retain
    last-colon splitting and treat branch `0` as `main`; non-URL sources split at
    the first colon and retain branch `0`. Date-pin syntax is not calendar validation.

- createWorkdir(): string
  - Creates 0700 temp dir; `fatal(EXIT_FETCH)` if mkdir fails.

- resolveLatestRelease(): string
  - Fetches GitHub latest release tag; `fatal(EXIT_FETCH)` on HTTP/parse failure.

- fetchSnapshot(array $spec, string $tmp): string
  - For `release`: `curl` tarball and `tar -xzf` into `$tmp`.
  - For `git`: shallow clone with branch; dated pins fetch complete history and
    detach at the first commit selected by `rev-list --before` from the cloned HEAD.
    Incomplete history or no matching commit is fatal before staging.
  - Output: fetched version label for guard/log visibility (e.g., resolved `release:<tag>`).
  - Errors: `runFatal(EXIT_FETCH)` on failure.

- pmssBuildVersionSpec(array $spec): string
  - Builds the canonical recorded spec (`release[:tag]`, `git/<branch>[:pin]`, or custom repo form).

- pmssFetchedVersionLine(array $spec, string $fetchedVersion, string $tmp): string
  - Adds the cloned git commit timestamp to unpinned git fetched-version labels when `.git` metadata is present.
  - Leaves release labels and pinned git labels unchanged.

- pmssVersionMoveDecision(string $installedVersion, string $fetchedVersion, bool $explicitTarget): array
  - Parses orderable dates from release tags, git pins, or recorded unpinned git timestamps.
  - Output: `allowed`, `ordering` (`backward|forward|same|indeterminate`), and parsed order dates.
  - Fail-open contract: indeterminate ordering returns `allowed=true`.

- pmssGuardSnapshotVersionMove(string $fetchedVersion, bool $explicitTarget): void
  - Reads `/etc/seedbox/config/version`, logs the installed-version → fetched-version transition, and emits `snapshot_version_transition`.
  - Fatal `EXIT_FETCH` only when an unpinned target is proven older than the installed marker.

- stageSnapshot(string $tmp, bool $dryRun): void
  - Copies `scripts/`, `etc/`, `var/` from `$tmp` into live FS.
  - Wipes `/scripts/*`; clears `/etc/skel/*` when snapshot contains `etc/skel/`.
  - Post-copy (non-dry-run): chmod hardening; `flattenScriptsLayout()`.
  - Errors: `runFatal(EXIT_COPY)` on copy/chmod failures.

- flattenScriptsLayout(): void
  - If `/scripts/scripts` exists, copies its contents up and removes nested folder.

- collectCommitHash(string $tmp): string → `git rev-parse HEAD` or `''`.

- recordVersion(string $spec, array $details, bool $dryRun): void
  - Writes `/etc/seedbox/config/version` and pretty JSON `version.meta` (skipped in dry-run).

- cleanup(string $path): void → rm -rf `$path` best-effort.

- maybeSelfUpdate(array $argv, bool $dryRun, bool $skipSelfUpdate, string $originalHash): bool
  - If `update.php` hash changed after staging, re-invokes itself with `--skip-self-update`.

- currentUpdaterHash(): string → SHA-256 of the current file or `''`.

- runUpdateStep2(bool $dryRun): void
  - Exports `PMSS_JSON_LOG` path and keeps `PMSS_CORRELATION_ID` available for phase 2/child processes; dry-run or missing file emits `update_step2_skipped`.
  - Else runs `/scripts/util/update-step2.php`, logs start/end + duration, and on non-zero exit makes a best-effort `scripts/util/setupPermissions.php` pass before `fatal`.

- maybeRunDistUpgrade(bool|string $distUpgrade): void
  - If enabled, runs `pmssRunDistUpgrade(<max>)` from `scripts/lib/update/distUpgrade.php` and logs start/end events.
  - Restores root cron unless restoration is deferred to update-step2.

- bootstrapMain(array $argv): void
  - Orchestrator: ensure root → parse/normalize/parse spec → workdir fetch → stage →
    record version → cleanup → self-update handoff → dist-upgrade (optional) →
    run phase 2 or scripts-only path → log completion with duration.
- Update lock: uses `PMSS_UPDATE_LOCK_FILE=/var/lib/pmss/update.lock` with a
  bounded non-blocking exclusive flock. It sets `PMSS_UPDATE_LOCK_ENV=1` when
  held so child re-exec skips re-acquiring. Emits JSON events
  `update_lock_wait`, `update_lock_busy`, `update_lock_busy_skip`,
  `update_lock_acquired`, and `update_lock_released`. If the lock remains busy
  after the bounded wait, the updater logs a warning and exits successfully
  without staging so fleet orchestration does not hang on stale inherited FDs.

Environment flags consumed: `PMSS_CORRELATION_ID` (generated early when missing; inherited by phase 2 and child commands).

Logs: `/var/log/pmss/update.php.log` (stdout mirror) and JSON `/var/log/pmss-update.jsonl` (`pmss_correlation_id` included on JSON events).

---

## Runtime Execution & Profiling

- `pmssParseSizeToBytes()` requires the captured unit to exist in its binary
  scaling table before arithmetic. Unknown text units return the existing `null`
  result without an undefined-key warning or an unscaled measurement. Empty-unit
  byte counts, case-insensitive supported units, grammar options and overflow
  handling retain their behavior. `RuntimeSizeCaptureSafetyTest` exercises these
  boundaries with intercepted captures on the testing machine (ADR 0220).

- `pmssRuntimeLockPath()` requires native integer `0` from its forbidden-byte
  scan before resolving the lock directory. Failed or malformed matcher results
  throw the existing `Unsafe runtime lock basename` exception before directory
  probes or mutations. Leading-slash normalization, accepted basename bytes,
  ordinary rejections and observation throwables retain their behavior (ADR 0049).
  `RuntimeLockBasenameMatcherSafetyTest` covers these boundaries with intercepted
  observations; execution belongs on the testing machine.

- `pmssCronLockAcquire()` propagates path-resolution, default/custom acquisition
  and busy-callback throwables unchanged. Early failures bypass later callbacks;
  successful acquisition transfers the same live stream without changing its
  offset or bytes. `RuntimeLockResultSafetyTest` arms later boundaries with pending
  faults and checks fresh-call recovery for both acquisition routes (ADR 0049).
  Runtime behavior is unchanged; execution stays on the testing machine.

- Fork diagnostics in `runtime/commandDiagnostics.php` recheck directory-handle
  lifetime before each process-scan read and before cleanup. A handle retired
  during a read leaves the process count unavailable (`n/a`), without another
  read or close. Read exceptions retain their identity; a surviving handle is
  still closed. Normal counts, scan order and diagnostic text remain unchanged.
  `RuntimeForkDiagnosticsLifetimeSafetyTest` covers retirement during entries,
  EOF and exceptions with memory streams; execution stays on the testing machine.
  Kernel and cgroup reads require native `true` readability evidence; cgroup
  selection also requires a native `true` directory probe. Malformed results
  retain unavailable fields or skip the candidate without acquiring its data.
  Native probes retain diagnostic bytes, read limits and candidate order.
  `RuntimeForkDiagnosticsAvailabilitySafetyTest` covers these gates without host
  probes; execution stays on the testing machine, with changed-file PHP lint here.
  Identity probes require native integers: a positive PID and nonnegative UIDs.
  Failed or malformed probes use the existing omitted-ID or `n/a` fallback,
  without conversion hooks or stream consumption. Valid IDs, root UID zero,
  optional-probe order and exception propagation stay unchanged.
  `RuntimeForkDiagnosticsIdentitySafetyTest` intercepts these observations;
  execution stays on the testing machine, with changed-file PHP lint here.
  Memory-counter and cgroup-event extraction requires native integer `1` from
  the matcher before consuming captures. Failed, absent or malformed match
  evidence omits only the affected field, even with plausible captures present.
  Native matching preserves diagnostic bytes, field order and valid siblings;
  matcher throwables propagate unchanged. `RuntimeForkDiagnosticsMatcherSafetyTest`
  covers these boundaries without host probes on the testing machine.

- `pmssCliEntrypointScriptResolve()` requires nonempty, NUL-free canonical path
  strings before probing a base directory or target script. Directory/file probes
  must return native `true`; malformed observations retain the existing base or
  script resolution exception without conversion hooks or partial delegation.
  Valid canonical paths retain their bytes, probe order, root refusal and subtree
  containment. `RuntimeCliResolutionEvidenceSafetyTest` intercepts acquisition
  with memory-only inputs; execution stays on the testing machine, with changed-file
  PHP syntax checks on the devbox.

- `pmssCgroupSelfEntries()` in `scripts/lib/runtime/system.php` requires NUL-free
  string rows from the membership-file read before normalization. Any non-string
  or NUL-containing row invalidates the snapshot, returning `[]`; the diagnostic
  selector `pmssCgroupSelfPath()` then returns `''`. Conversion hooks and streams
  are not consumed. Valid rows retain controller filtering, whitespace trimming,
  slash normalization, first hierarchy-zero selection and last-entry fallback;
  ordinary malformed text rows remain skipped. `RuntimeCgroupMembershipInputSafetyTest`
  intercepts file reads; execution belongs on testing machines.

- `scripts/lib/user/directories.php` retains `pmssEnsureDir()`,
  `pmssEnsureUserHomeDir()` and `pmssAccountDirectoryEnsure()` through its loaded
  account and managed-directory modules (ADR 0258). Validation and ancestor
  authority routing precede mutations. Account paths execute as that account;
  the managed traversal retains root-owner and writable-ancestor refusals.
  Leaf mode repair precedes UID/GID inspection; both IDs are read before either
  ownership repair, owner precedes group, and one successful repair logs once.
  Failed metadata changes retain the existing fail-soft result; throwables
  propagate without a fabricated success note. Creation restores umask before
  logging, returning or propagating a failure.

- `pmssConfigAssignments(iterable $lines)` yields `name => value` assignments
  split at the first `=`. Missing separators are skipped; empty fields,
  whitespace, control bytes and duplicate assignments are preserved. Systemd,
  cgroup CLI and rTorrent callers retain their own filtering and value policy.

- `pmssUserSliceMemswWrite()` reports success only after a complete stdin write,
  successful pipe closure and child exit zero. Pipe closure and reaping are
  attempted in nested `finally` blocks even when I/O throws; lone throwables
  propagate unchanged and combined faults retain PHP's `finally` precedence.
  The sysfs command, timeout, newline and successful result remain unchanged
  (ADR 0298). `UserSliceMemswWriteSafetyTest` covers failures with memory streams
  and fake process operations; execution stays on testing machines.

- `pmssSerializedArrayDecode()` decodes legacy serialized payloads with class
  instantiation disabled and returns only arrays, or `null` for malformed and
  non-array payloads. Regular-file reads and both serialized I/O history readers
  share this decoder; file guards, record limits, timestamps and rotation order
  stay with the callers. Nested object placeholders retain PHP's existing
  incomplete-class representation.

- `pmssRootStageFileWrite()` keeps its boolean result and accepts an optional
  sixth by-reference failure string. Success clears it; failure sets
  `stage=<step> rc=<status>`. PHP/pre-launch failures use `not-started`; publish
  failures include the shell exit status. Stages distinguish context, parent,
  mkdir, stage-check, open, write/flush, owner, group, mode, single-regular,
  immutable-clear, publish-stderr, publish-launch, publish and immutable-set.
  Publication captures stderr through a private unlinked temporary descriptor;
  only its first 300 bytes, with control characters replaced, reach the failure
  string. File content is never captured; stdout is discarded. Treat the reason
  as log text only.
  Parent containment, pinned inode, same-device and single-link checks remain.
  Pre-publication failure leaves the old file intact; an immutable-set failure
  occurs after replacement, as before. Cleanup and immutable restoration on
  refused publication retain their existing behavior.
  Managed metadata logs append the reason. Serialized-target failure callbacks
  retain the path as their first argument and receive an optional second reason
  for root-stage failures; traffic/resource logs append it when present.
  `pmssRootStagePublishRun()` also owns its child through thrown reaping faults:
  it attempts termination and reaping only while that child remains acquired,
  then runs the existing bounded stderr inspection and closure. A termination
  fault cannot skip reaping or stderr cleanup; already-reaped children remain
  untouched. Lone throwables propagate unchanged, and combined cleanup faults
  retain PHP's normal `finally` precedence. Commands, ordinary boolean results,
  failure text, private capture permissions and content redaction stay unchanged.
  `RootStagePublishCleanupSafetyTest` covers these lifetimes with memory streams
  and fake process operations; execution stays on testing machines.

- `pmssAccountPathRun()` preserves its boolean result and optional timeout flag.
  Its optional eighth argument receives failure text with a stage, child exit
  status (or `not-started`), and at most the first 300 bytes of stderr with
  control characters replaced. Success clears the text. Treat it as log text,
  never as machine input. Validation, stderr setup and launch failures remain
  distinct from child, stdin and timeout failures.
  Stderr uses a private, unlinked temporary-file descriptor so a noisy child
  cannot deadlock stdin streaming; stdout and input content are never captured.
  Account-file replacement and permission-repair failure logs include the text.
  Existing path/identity guards, process isolation and timeout behavior remain.

- Command launch builds one export statement for inherited PATH and unattended
  package variables, retaining their order, quoting and existing shell bytes.
  Assignment-to-exec rewriting requires both nonempty string captures after a
  native match success; malformed or missing captures leave the command intact.
  Inherited PATH requires a string observation before syntax checks or quoting;
  malformed observations retain the absent-PATH behavior without conversion.
  `RuntimeCommandInvocationCaptureSafetyTest` covers these boundaries without
  launching commands; execution belongs on the testing machine.
  Single-caller command/log adapters are folded into Chromium installation,
  post-install benchmark logging and the local transfer statistics probe;
  shared quoting, sanitization and aggregate-probe helpers remain authoritative.

- Account command capture has three distinct contracts: `pmssAgentRun()` returns
  `[exitCode, mergedOutput]` and accepts an environment; `pmssDockerLsioSeedCapture()`
  requires a complete stdin write and returns stdout only on exit zero, discarding
  stderr; `pmssToggleAppQuiAccountCommand()` returns `[success, stdoutThenStderr]`
  after feeding its service credential on stdin. Exceptional cleanup attempts
  remaining pipe closes, then termination and reaping of the still-owned child,
  preserving PHP's throwable precedence. The first two helpers live in the
  account `bin/` tree; the panel helper lives in `www/`. Shared cleanup must retain
  those contracts and establish guiv delivery closure before adding a required
  dependency across these files (ADR 0022); updater inventory alone is insufficient.
  The similar PID-capture cleanup in `pmssHermesStart()` closes three pipes and
  reaps the still-owned launcher without terminating it. A common cleanup helper
  must preserve this separate lifecycle rather than apply the capture helpers'
  terminate-then-reap policy to every caller.

- `pmssCliReturnWithStderr(string $message, int $exitCode = 1): int` writes the
  message verbatim to stderr and returns the supplied code. CLI failure paths
  return its result or pass it to `exit()`; it never adds a newline, writes to
  stdout, or terminates execution itself.

- `pmssFileWriteComplete()` returns `false` for empty or NUL-containing paths
  before invoking a writer. Success requires a native integer count equal to the
  payload's byte length, including zero for an empty payload. Malformed counts
  return `false` without conversion or consuming resources; writer exceptions
  and errors propagate unchanged without retries or fallback to another writer.
  Native flags and the callback's two arguments retain their contracts.
  `RuntimeFileWriteInputSafetyTest` intercepts both writers with memory-only
  malformed-result and fault scenarios; execution stays on the testing VM/CI.
- `pmssInodeSafeRewriteRegularFile()` returns `false` for NUL-containing roots
  or destination paths before filesystem access or the rewrite callback. Valid
  paths retain their containment, inode, metadata and in-place write semantics.
  `InodeSafeRewriteInputSafetyTest` covers refusals and accepted rewrites;
  execution stays on testing machines.
- `pmssFileOpenWithUmask()` returns `false` for empty or NUL-containing paths
  or modes before changing umask or invoking the opener. Valid arguments pass
  through unchanged; the caller's umask is restored on success, failed opens,
  exceptions and errors. Successful streams remain caller-owned.
- `pmssReadRegularFileContentsVerified()` returns `null` for a `PHP_INT_MAX` byte limit, whose one-byte overread would overflow the stream length; valid bounded reads retain their content and metadata contract.
  Bounded reads require a native nonnegative opened-inode size within the limit
  before consuming the stream. Both read policies require literal `true` from
  closure before returning contents or metadata; malformed evidence retains the
  existing `null` result. Unbounded pseudo-file reads retain their size-independent
  behavior. `RuntimeFileReadMetadataSafetyTest` covers these boundaries with memory
  streams; execution stays on the testing machine. Rejected-size cases also arm
  pending read exceptions and errors, vary cleanup success, failure and throwable
  identity, and require a fresh successful read after each refusal. Metadata stays
  cleared and acquired streams are released without reaching the armed read.
  If a metadata or read callback retires the acquired stream, both policies
  reject its contents and metadata without closing it again. Boundary faults
  retain their original identity. `RuntimeFileReadAcquisitionSafetyTest` covers
  these lifetimes through the real opener and reader with memory-only I/O.
  It also covers close exceptions and errors after failed stat observations,
  inode mismatches and link-count refusals: no read, metadata publication or retry.
- `pmssHostnameRead()` returns the caller's unmodified default for empty or
  NUL-containing paths before file I/O, failed reads, and NUL-containing contents.
  Ordinary contents retain trimming and caller-owned hostname validation.
  `RuntimeHostnameInputSafetyTest` covers refused paths with intercepted reads
  and valid content with private fixtures; execution stays on testing machines.
- `pmssProcMeminfoFieldsRead()` omits counters above `PHP_INT_MAX` before casting;
  an invalid duplicate leaves any prior valid field intact. Representable values,
  leading zeroes, unitless counters, and valid duplicate ordering are unchanged.
  `pmssProcMeminfoTotalMiBRead()` retains its zero fallback when `MemTotal` is
  missing or overflowed. `RuntimeTest` covers these file-boundary cases.
  NUL-containing rows are skipped before numeric matching, preserving valid
  siblings and prior valid duplicates. `RuntimeMeminfoInputSafetyTest` covers
  corruption positions, total-memory fallbacks and ordinary field ordering.

- `scripts/util/lighttpdSymlinkRepair.php USERNAME` is an explicit root-only
  recovery command for `.lighttpd/upload`, `access.log`, and `error.log` links.
  It requires an account-owned real home and a successful, non-exhausted live
  quota probe before changing links. Repairs run as the account and never touch
  link targets. A failed repair stops before service startup; a successful run
  calls `startLighttpd`. `PMSS_DRY_RUN=1` reports the link names without changes.
  `LighttpdSymlinkRepairCliTest` retains the real CLI includes and command runner
  while isolating account probes, repairs and the service executable. It covers
  startup status propagation, dry runs, quota/repair refusals and repeat runs.

- `killProcess()` rejects NUL bytes in the original process name before trimming,
  so malformed names cannot select a process for `pkill -x`. Ordinary surrounding
  whitespace still normalizes to the same exact binary name. An optional effective
  UID scopes every probe and signal, including SIGKILL escalation; negative UIDs
  skip without running commands. Omitted UIDs preserve the all-owner behavior.

- `pmssCheckDirectoriesEnsureDirectory()` requires the managed path itself to
  be a real directory before changing ownership or mode. A symlink or other
  occupied path logs a warning and returns `false` without changing its target.
  Both runtime and public directory checks reject NUL-containing paths before
  PHP filesystem calls, leaving later directories in the cron list reachable.

- `pmssSystemStatsAppendLogLine(string $path, string $line): bool` appends one
  newline-terminated system stats record. It returns `true` only when the full
  record was written; failed and short writes return `false` for the cron warning.

- `pmssUnsignedDecimalIntParse(string $raw): ?int` accepts only untrimmed unsigned
  decimal strings whose value fits `PHP_INT_MAX`. Zero and leading zeroes are
  valid; malformed or oversized values return `null`. Callers own their
  default, minimum, and error behavior.

- `pmssEnvReadDigits(string $envKey): ?int` accepts only raw unsigned decimal environment values, retaining zero, leading zeroes, and PHP integer-cast saturation. Unset, empty, signed, fractional, or whitespace-containing values return `null`; callers retain their existing defaults and zero policy.

- `pmssDirectoryEntriesRead(string $path): array|false` removes only `.` and `..`
  from a suppressed `scandir()`, preserving keys, order, and `false` on failure.
  Every observed entry must be a nonempty string without NUL bytes or `/` before
  filtering. A malformed entry refuses the entire scan as `false`, without
  conversion hooks or partial child lists. Native filenames, including whitespace,
  backslashes and duplicates, retain their literal bytes and keys.
  `RuntimeDirectoryEntriesTest` covers intercepted observations and scan faults;
  execution stays on the testing machine, with changed-file PHP syntax checks here.
  Callers own path/symlink validation and whether scan failures may be ignored.

- Private temporary acquisition in `runtime/filesystemTemp.php` attempts cleanup
  in `finally` when file scope or directory mode/scope verification fails or
  throws an exception or error. File cleanup retains its regular-file guard;
  directory cleanup remains a best-effort empty-directory `rmdir()`.
  Successful calls transfer ownership to the caller. Existing null results,
  prefixes, paths and modes remain unchanged. `PrivateTempAcquisitionSafetyTest`
  injects acquisition faults without filesystem writes on the testing machine.
  `PrivateTempDirectoryCleanupSafetyTest` additionally covers failed empty-directory
  cleanup, validation and cleanup throwable identity/precedence, and successful
  ownership transfer bypassing cleanup. Refused directories receive one best-effort
  `rmdir()` attempt, without retries or recursive fallback; runtime behavior is unchanged.
  Canonical base/file/directory observations must be nonempty NUL-free strings
  before further path probes, ownership transfer or recursive removal. Malformed
  observations retain null/failure results, existing diagnostics and guarded
  candidate cleanup without invoking conversion hooks. Valid scope checks and
  removal commands remain unchanged. `PrivateTempCanonicalInputSafetyTest`
  intercepts these boundaries; execution stays on the testing machine.
  Type/writability probes require native `true`, and symlink probes require
  native `false`, before allocation, ownership transfer or recursive removal.
  Malformed probe results retain guarded candidate cleanup and the existing
  null/failure results. Native boolean results and operation order are unchanged.
  `PrivateTempProbeEvidenceSafetyTest` intercepts these observations without host I/O.
  Allocation-scope, canonical-input and removal-status suites also arm downstream
  exceptions and errors after refused observations. Refused allocations never reach
  candidate probes or cleanup; malformed canonical text retains required cleanup
  and diagnostics without later probes or execution. A removal scope refusal
  bypasses both executors and the missing-executor diagnostic. Runtime behavior
  is unchanged; changed-file PHP syntax is checked here, with test execution on
  the testing machine/CI (ADR 0167).

- `pmssUserFileStatIsSingleRegular()` and its customer-local support copy require
  a native integer mode before applying the file-type mask. Missing or malformed
  modes return `false` without numeric coercion, conversion hooks or bitwise
  faults. Native integer file types, permission bits and the strict single-link
  requirement retain their behavior. `RegularFileStatModeSafetyTest` exercises
  both copies and their readers' refusal and cleanup paths with memory streams;
  execution belongs on the testing machine, with changed-file PHP syntax checks here.

- `pmssLockFileHandleMatchesPath($handle, string $path, ?array $pathStat=null, ?array &$handleStat=null): bool`
  confirms matching device/inode metadata; supplied path snapshots can reuse
  returned handle metadata. Invalid/closed handles and unreadable metadata return false.
  Both the operator matcher and its customer-local support copy recheck the
  borrowed stream after path and metadata probes. Retirement returns `false`
  with null output metadata before later probes or stale evidence publication;
  probe throwables and ownership of surviving streams remain unchanged.
  `RuntimeFileIdentityLifetimeSafetyTest` exercises both copies on testing machines.
  Observed lock-path matching in both copies requires native integer device and
  inode fields before comparison; malformed identities retain the false result
  without coercion. Native signed identities, supplied-snapshot comparison,
  output metadata and borrowed-stream ownership retain their contracts.
  `RuntimeLockPathMetadataSafetyTest` covers both independently delivered matchers;
  execution stays on the testing machine, with changed-file PHP syntax checks here.

- `pmssStreamHandleIsOpen($handle): bool` accepts only live stream resources.
  Lock, snapshot, TTY, and command-pipe callers keep their existing failure results
  for closed handles and resources of other types.

- Lock descriptor discovery in `runtime/lockDescriptors.php` requires native
  `true` directory evidence and representable unsigned decimal entry names before
  inode probes. Unusable directory evidence clears the child-close export;
  overflowing names are skipped without probing or saturating to another fd.
  Shell-prefix parsing rejects NUL-corrupted tokens before whitespace trimming.
  Valid aliases, sorted unique exports, prefix bounds/order and caller ownership
  remain unchanged (ADR 0049). `RuntimeLockDescriptorInputSafetyTest` intercepts
  observations with memory streams; execution stays on the testing machine,
  with changed-file PHP syntax checks on the devbox.

- `pmssRegularFileOpenVerified()` rejects empty and NUL-containing paths before
  metadata lookup or open, including when a caller supplies a regular-file snapshot.
  Observed and supplied snapshots require a native integer mode before bitwise
  file-type checks or opening; malformed modes retain the `false` result.
  Rejection returns `false` and clears the output metadata. Valid paths retain
  their exact bytes, nonblocking open, inode verification and stream ownership.
  `RegularFileAcquisitionSafetyTest` covers these boundaries on the testing machine.
  `RegularFileSnapshotIdentitySafetyTest` also checks both independently delivered
  openers against container-valued mode, device and inode fields. Rejected snapshots
  clear stale metadata before opening, without converting objects, consuming streams
  or taking ownership of caller resources; execution stays on the testing VM/CI.
  The snapshot and `RegularFileOpenBoundarySafetyTest` refusal cases also arm later
  open, inode-probe and cleanup operations with exceptions and errors. Refused
  evidence must still return `false`, clear metadata and stop at the same event
  prefix without consuming caller resources. Runtime behavior remains unchanged.

- `pmssStreamWriteAll($handle, string $payload): bool` checks for an open stream
  before each write, including partial-write retries. Invalid or closed handles
  return `false` without consuming other resource types; empty payloads retain
  their no-I/O `true` result. The support wrapper retains its contextual
  `RuntimeException` on failure and reads timeout metadata only from live streams.
  Both the operator writer and `pmssSupportLocalStreamWriteAll()` require native
  positive integer progress bounded by the remaining buffer before offset
  arithmetic. Impossible counts retain the `false` failure result without
  flushing or closing the caller's stream. `RuntimeStreamWriteCountSafetyTest`
  exercises the same malformed, oversized and valid partial-write cases against
  both independently loaded copies on the testing machine.
  Both copies also require a live handle after their final write before
  reporting success. Retirement during a complete write retains the `false`
  failure result; empty payloads still perform no I/O and return `true`.
  `RuntimeStreamWriteLifetimeSafetyTest` covers retirement, throwable identity,
  exact suffixes and caller ownership using intercepted memory-stream writes.
  `SupportStreamWriteFailureSafetyTest` loads the real support wrapper and local
  writer together, covering committed bytes before refused progress, timeout
  wording, retirement before diagnostics and exact write/metadata fault identity.
  Surviving streams accept a later binary write at the existing cursor; successful
  writes leave diagnostic faults pending. Runtime behavior, runtime LOC and
  concepts are unchanged. Devbox checks PHP syntax; execution stays on the testing VM/CI.

- `pmssWriteManagedPathFileWithBackup()` leaves an existing managed file intact
  when its timestamped backup cannot be created. The backup helper accepts a
  copy only when it contains the full source file; incomplete copies are removed.

- Atomic user-file replacements publish only after the requested mode and any
  applicable owner/group changes succeed on the temporary file. Invalid modes
  or failed metadata operations return `false`, leave the existing destination
  intact, and remove the temporary file. Valid writes keep their prior bytes,
  ownership, and mode.
  Account-owned replacements compare bytes as the account before creating a
  temporary entry. Identical content with the requested owner, primary group,
  mode and single link returns success without changing the file or parent
  directory mtime. Content or metadata differences retain atomic replacement;
  path, identity and link checks still apply (Refs #1088).

  Root-stage writes attempt to restore a successfully cleared old immutable inode when
  publication fails or throws, including during command construction. Restoration
  retains the old device/inode guard; successful publication protects the new
  inode instead. Stage cleanup follows restoration even when restoration throws.
  Ordinary results and failure text stay unchanged; lone throwables propagate,
  with PHP's normal `finally` precedence for combined cleanup faults (ADR 0164).
  A failed staging-stream close returns `false` at the existing write stage,
  before metadata changes, immutable clearing or publication. The old destination
  remains intact; unpublished-file and empty stage-directory cleanup is attempted.

- Lock lifecycle helpers close streams when handle validation, lock acquisition,
  or explicit unlocking throws. The original throwable propagates; successful
  acquisition still transfers ownership to the caller, including the legacy
  open-but-busy result when `closeOnBusy=false`. `RuntimeLockSafetyTest` covers
  exception cleanup and ordinary creation, contention, and release behavior.
  Acquisition requires native `true` from `flock()`; malformed observations use
  the existing busy result and close the stream unless busy retention was
  explicitly requested. `RuntimeLockAcquisitionEvidenceSafetyTest` covers this
  gate, native booleans, lock flags and exception cleanup with memory streams
  on the testing machine; devbox verification checks changed-file PHP syntax only.

- `pmssRuntimeLockDir()` rejects empty normalized overrides and symlinked lock
  roots. An explicit override must be a directory after creation. The default
  path retains its legacy return behavior if an unprivileged caller cannot
  create it; ordinary existing directories retain their path and mode behavior.

- `pmssLockHandleWritePid($handle): bool`
  - Rewinds before truncating, preserving the previous PID if seeking fails.
  - Its shared payload writer requires native `true` from seek, truncation and
    flush; malformed observations return `false` before any later I/O stage.
    `RuntimeLockPayloadEvidenceSafetyTest` covers these boundaries with memory
    streams; execution stays on the testing machine, with changed-file PHP lint here.
  - Stops on failed seek, truncation, incomplete write, or flush and returns
    `false`; successful writes retain the decimal PID without a newline.
  - The caller retains ownership of the stream and its lock on every result.
    Writes are in-place: a write/flush failure after truncation cannot restore
    the previous contents. `RuntimeLockSafetyTest` injects each I/O failure.

- Runtime availability probes require literal `true` from `is_executable()` in
  `pmssCommandPath()` and `is_dir()` in `pmssSystemdRuntimeAvailable()`.
  Malformed observations retain the unavailable empty-path/false results without
  coercion or conversion hooks. Native booleans, lookup command bytes, path
  normalization and probe order retain their contracts.
  `RuntimeAvailabilityProbeSafetyTest` intercepts these probes with memory-only
  inputs; execution stays on the testing machine, with changed-file PHP lint here.

- `pmssSystemdUnitState(string $action, string $unit): ?string`
  - Unsupported actions, unavailable systemd runtime and unsafe unit names retain
    the `null` result without executing a state query, in that evaluation order.
  - State captures must be NUL-free strings before trimming. Non-text and corrupt
    captures use the existing empty-string fallback without conversion hooks or
    consuming input streams. Native empty/false/null captures keep that fallback.
  - Valid text retains whitespace trimming, unknown states and exact query bytes.
    `RuntimeSystemdStateCaptureSafetyTest` intercepts runtime and shell probes;
    execution stays on the testing machine, with changed-file PHP syntax checks here.

- `pmssProcessCloseExitCode($process, $lastStatus=null): int`
  - Closes only process resources; invalid, closed, and other resource types
    use the existing `-1` fallback without consuming or closing unrelated streams.
  - A non-negative integer `exitcode` from the last observed status replaces
    only a `-1` close result. Native process exit codes retain precedence.
  - Malformed close observations return `-1` without integer coercion or using
    the last status to certify them. `RuntimeProcessCloseResultSafetyTest`
    intercepts process closure with memory streams and covers native precedence,
    malformed results, unconsumed input resources and original throwable identity.
    Rejected handles also skip pending close faults while retaining cached integer
    fallbacks. Resource-type probe faults preserve exact identity ahead of pending
    close faults; malformed cached status containers remain unconsumed. Recovery
    calls verify that subsequent valid closes retain their result and ownership.
    Tests run on the testing machine; devbox checks changed-file PHP syntax only.

- Command-timeout group discovery requires a native child PID greater than 1.
  The signal helper independently refuses group IDs at or below 1 and retains
  direct-child termination, preventing negation of 1 from becoming a broadcast
  `kill(-1)` request (ADR 0035). Valid group leadership, TERM/KILL delivery,
  fallback order and timeout results retain their contracts.
  `RuntimeCommandGroupObservationSafetyTest` covers PID 1 refusal and PID 2
  acceptance with intercepted process operations; tests run on testing machines.

- Failed command-pipe setup attempts pipe closure, optional child termination,
  and process reaping in that order, even if an earlier cleanup stage throws.
  This cleanup also runs when stdin closure or nonblocking setup throws before
  setup can report its result; ownership transfers only after all pipes are ready.
  A lone throwable propagates unchanged; a later cleanup throwable takes
  precedence under PHP's normal `finally` rules. Ordinary pipe failures retain
  their result fields and caller-selected exit code; successful capture is
  unchanged. `RuntimeCommandFailureCleanupSafetyTest` injects cleanup faults
  with memory streams and process stubs on the testing machine.

- Command-pipe closure retries each live stream once and attempts every remaining
  close before reporting failure. A stream still open after both nonthrowing
  attempts raises `RuntimeException('Unable to close command pipe')` unless an
  earlier close already threw. The first failure retains precedence; thrown
  exceptions/errors retain their identity. A false result after actual closure
  remains harmless, and invalid or already-closed handles stay untouched.
  `RuntimeCommandPipeCloseRetrySafetyTest` covers exhausted retries, recovery,
  operation order and mixed failure precedence with memory streams. Tests run on
  the testing machine; devbox checks changed-file PHP syntax only (ADR 0220).

- Command output draining treats a failed `fread()` like a failed `stream_select()`:
  it stops polling, retains captured bytes, appends the caller's optional stream
  diagnostic once and leaves `timed_out` false. Empty reads still allow polling;
  successful capture, tail limits and mirroring retain their behavior. The caller
  retains ownership of both streams. `RuntimeCommandPipeReadSafetyTest` intercepts
  reads and readiness with memory streams; execution stays on the testing machine.
  Read results must also fit the requested 8192-byte chunk before capture or
  mirroring. Oversized text uses the same stream-failure result, retaining prior
  bytes and caller ownership. `RuntimeCommandPipeObservationSafetyTest` covers
  oversized text and binary chunks alongside valid empty, short and full reads;
  tail limits and mirror sinks remain unchanged for valid observations.
  EOF observations must be native booleans before either channel is selected for
  reading or considered complete. Malformed observations use the same stream-failure
  result without another poll or read. `RuntimeCommandPipeEofSafetyTest` covers both
  channels, retained bytes, tail limits, mirroring and native EOF combinations with
  memory streams; execution stays on the testing machine.

- Ready command capture also releases pipes and reaps its child when collection,
  polling or finalization throws. A still-open child uses the existing bounded
  child/group termination helper before reaping; a process already closed before
  a logging fault is never signalled or closed again. Nested cleanup attempts
  continue after faults, with PHP's normal cleanup-exception precedence. Normal
  results and polling policies remain unchanged. These paths are covered by
  `RuntimeCommandCaptureCleanupSafetyTest` using memory streams on the testing
  machine; no command or signal is issued by its process fixtures.

- `pmssNetworkPortParseDigits($value, int $min=1, int $max=65535): ?int`
  - Accepts integers or whitespace-trimmed decimal strings within the requested
    port range; malformed inputs return `null` without output.
  - Rejects NUL bytes before trimming. `pmssReadRegularFileNetworkPort()` passes
    raw file contents through this same guard, retaining regular-file and
    symlink checks. Valid ports, leading zeroes, whitespace, and bounds retain
    their existing behavior.

- runCommand(string $cmd, bool $verbose=false, ?callable $logger=null, bool $inheritTty=false, array $skipExitCodes=[]): int
  - `pmssCommandWithTimeout(int $seconds, callable $callback, array $arguments=[])` scopes updater command deadlines and restores the exact prior override (including unset/empty) on return or throwable; callers retain their policies and command runners.
  - Spawns `/bin/bash -lc <cmd>` via `proc_open`, streams stdout/stderr, returns rc.
  - Exposes `$GLOBALS['PMSS_LAST_COMMAND_OUTPUT']` with `stdout`/`stderr`.
  - Timeout: defaults to 1200s; `PMSS_COMMAND_TIMEOUT` overrides it for every command class (0 = none), with no shared apt/dpkg floor.
  - `pmssPackageInstallTimeoutSeconds()` returns the greater of `PMSS_PACKAGE_INSTALL_TIMEOUT_MINIMUM` (7200s) and the shared deadline. Only the three selection-baseline install attempts and `pmssInstallPinnedRemoteDebPackage()`'s `dpkg -i` scope this caller deadline through `pmssCommandWithTimeout()`. Even `PMSS_COMMAND_TIMEOUT=0` gives these four calls a 7200s bound; higher overrides remain effective. Recovery, purge and service commands retain the caller's override, which is restored afterwards. Dist-upgrade retains its separate deadline and override.
  - Timeout termination: sends SIGTERM first, then SIGKILL after a 5s grace period when the child lingers. Timeout fires append structured `timeout_fired` JSONL to `PMSS_TIMEOUT_FIRE_LOG` or `/var/log/pmss-timeout-fires.jsonl`.
  - When `$inheritTty=true` and stdin/stdout/stderr are TTYs, inherits the terminal for interactive prompts; output capture is disabled (`stdout`/`stderr` set to empty strings).
  - On non-zero rc, logs warning with 300-char stderr excerpt unless the caller declared that exact rc in `$skipExitCodes`. Timeout warnings remain visible.

- runStep(string $description, string $command, array $skipExitCodes=[]): int
  - Honors `PMSS_DRY_RUN=1` (rc=0, status=SKIP); logs `[OK|ERR|SKIP <secs> rc=<n>] ...`.
  - Records profile entry with duration, rc, and 300-char stdout/stderr excerpts.
  - A declared skip rc records `SKIP` and returns the raw rc; undeclared non-zero codes still record `ERR`.

- runUserStep(string $user, string $description, string $command, array $skipExitCodes=[]): int
  - Same as `runStep` but prefixes description with `[user:<name>]` in logs and
    the emitted JSON event. After emission, the in-memory profile entry's
    description is restored to the caller's unprefixed description.

- aptCmd(string $args): string
  - Returns apt-get command prefix with non-interactive dpkg options.
- pmssIopingAverageMs(?string $target): ?float
  - Runs the canonical `ioping -c 60 -i 0.1 -w 12 -D <target>` probe (60 s hard
    timeout) and parses the summary average in milliseconds. Missing binaries,
    empty targets, malformed output and a probe killed at the timeout return
    `null`.
  - Summary and request-sample captures require a finite, nonnegative numeric
    magnitude and a recognized `us`, `ms` or `s` unit (case-insensitive) before
    unit conversion. Unusable text retains `null` for an average or skips only
    the malformed request row. Native matching, zero, sample order and conversion
    overflow behavior remain unchanged. `RuntimeIopingCaptureSafetyTest` covers
    substituted capture contents without running probes; execution stays on the
    testing machine, with changed-file PHP syntax checks on the devbox.
- pmssIopingMedianMs(?string $target, bool $keep = false): ?float
  - Uses the same direct-I/O probe, parses per-request latency samples, and
    returns their median in milliseconds. Falls back to the summary average
    when older/stubbed output lacks individual sample lines. A slow disk stops
    at the 12 s work time with fewer samples; a probe killed at the 60 s
    timeout keeps its completed samples plus one censored 60000 ms sample, so
    it reads slow instead of null. `$keep` adds `-k` (reuse `ioping.tmp` in a
    directory target); the host statistics probe passes it (ADR 0274).
- pmssIopingMedianMsFromSamples(array $values): ?float
  - Requires every sample to be a finite numeric scalar before sorting; malformed
    containers, nonnumeric values and non-finite conversions return `null` for
    the whole set. Finite integers, floats and numeric strings retain numeric
    ordering, odd/even rounding and overflow-safe averaging without mutating
    the input. `IopingMedianInputSafetyTest` covers this boundary without probes;
    execution stays on the testing machine, with changed-file PHP lint here.
    Selecting middle samples also requires native `true` from sorting. Failed
    or malformed sort results return `null` even after partial mutation;
    sorting exceptions and errors propagate unchanged. `IopingMedianSortSafetyTest`
    intercepts sorting to cover these refusals, untouched caller arrays and
    native successful medians without launching a probe.
- pmssSystemStatsIopingMs(string $path): string
  - Formats the host-stats ioping latency as `<n.n>ms`, or `na` when the probe yields
    nothing. Under `PMSS_TEST_MODE` it returns `na` without launching ioping, so the
    collector stays hermetic and as fast as its shortened sampling window.
    Empty or NUL-containing paths return `na` before directory inspection.
    Directory evidence must be native `true` before starting ioping; malformed
    observations retain `na` without launching the probe.
- pmssSystemStatsHostPressureSnapshotWrite(string $path, array $stats, ?int $timestamp=null): bool
  - Atomically writes a mode-0644 customer-readable JSON snapshot containing
    only timestamp, five-minute full I/O PSI, and `/home` ioping latency.
  - Rejects unsafe/symlinked targets through the shared managed-file writer.
  - Metric parsing rejects raw NUL bytes before trimming or removing units,
    using `null` for the affected metric while preserving its valid sibling.
    Valid scalar conversions, whitespace, suffixes and JSON fields are unchanged.

- pmssRecordProfile(array $entry): void → lazily initializes `$GLOBALS['PMSS_PROFILE']`, appends the entry, and emits JSON `step` event.
- Profiling keeps the existing `runtime/profile.php` and `runtime/commands.php`
  includes and public helper signatures. Capture, callable invocation and report
  projection have separate definition-only modules (ADR 0217). Normalization and
  counting share a traversal; the raw store remains unchanged. Command rows keep
  raw status/excerpts, while summaries retain normalized fields and their order.
- `pmssRunProfiledStep()` records `OK`/rc=0 for every normal callable return,
  including `false`, `null` and nonzero integers; it returns that value unchanged.
  A thrown callable records `ERR`/rc=1 before propagation. Unlike shell steps,
  callable profiles do not interpret return values as exit codes or skip codes.
  `pmssRunProfiledCallable()` dispatches a thrown failure to classification only
  after that profile is recorded; an empty classification rethrows the same
  throwable. `ProfileBoundariesCharacterizationTest` executes these contracts,
  including return values, event order and ordered batch invocation.
- pmssProfileSummary(): void → logs status counts and top 5 durations; writes full JSON to `PMSS_PROFILE_OUTPUT` or `(<PMSS_JSON_LOG>.profile.json)`.
  - Rejects malformed paths and symlinked targets or parents before preparing report directories or writing the report.
  - If JSON encoding fails, leaves any existing report untouched and creates no
    report directories. Directory preparation failures skip the write. These
    failures remain best-effort; valid report bytes and summary logs are unchanged.
  - Failed or short report writes emit a warning while the summary remains
    best-effort.

---

## Logging & JSON Events

- `pmssRestartUserLogWrite()` requires native integer device and inode fields
  in both open-handle and pathname snapshots, and a native regular-file mode
  in the pathname snapshot, before permission changes, locking or appending.
  Missing or malformed evidence retains the existing `false` result and closes
  the acquired stream. Valid signed integer identities, JSON bytes, creation-only
  permission work and cleanup order remain unchanged.
  `RestartUserLogMetadataSafetyTest` covers these boundaries with memory streams;
  execution stays on testing machines, with changed-file PHP syntax checks here.

- `pmssLogStreamIsFile()` rejects empty or NUL-containing destination paths
  before metadata probes. It requires non-null device and inode fields in both
  observations before identifying the console stream with the log file, so an
  incomplete snapshot cannot suppress console mirroring. Valid observations
  retain strict comparison, the zero-inode refusal and existing deduplication.
  The borrowed stream is rechecked after each metadata observation; retirement
  returns false without certifying stale identities or closing another stream.
  `LogStreamLifetimeSafetyTest` covers both retirement boundaries, throwable
  identity and surviving caller ownership with memory streams.
  `LogStdoutDuplicateTest` covers these boundaries with isolated metadata probes;
  execution remains on testing machines.

- Storage-health device parsers share ordered metric matching and threshold
  evaluation. SMART processes each line in order, including overlapping matches;
  NVMe searches the complete output once per field. Thresholds select one flag
  per metric, highest applicable wear tier first. Successful snapshot commands,
  eligibility, history typing, field order and flag order remain stable.
  Pure parsing and finding helpers load independently of the runtime facade.
  `deviceProbe.php` owns both device acquisition entrypoints and inventory type
  checks; `deviceParse.php` owns text parsing, thresholds and counter growth.
  The pure `reportModel.php` owns record metadata, finding status and report
  selection. Callers keep using `storageHealth.php`; public function names,
  return shapes, probe order and payload bytes remain unchanged. Internal device
  modules are replaced as part of the full scripts-tree update, with no legacy
  module copies retained (ADR 0364).
  The report CLI rejects NUL-containing JSONL paths before filesystem probes or
  history reads, retaining its missing-snapshot stderr diagnostic and exit code.
  Empty or absent `--json` values still select the default log; valid path bytes,
  raw/empty report output and read ordering remain unchanged.
  `StorageHealthReportPathSafetyTest` intercepts the boundaries without host I/O;
  execution stays on testing machines, with changed-file PHP syntax checks here.
  NVMe snapshots parse stdout only after a zero command exit status. Failed,
  locked, and timed-out probes return the existing `null` unavailable result,
  including when they captured partial metrics; empty or NUL-containing successful
  output also retains that result before parsing. NUL-free unknown text, whitespace
  and first-match metric precedence remain unchanged.
  `StorageHealthSnapshotNvmeTest` covers these boundaries
  and the successful payloads.
  Device captures validate their result containers and consumed fields before
  parsing or concatenation. SMART requires an integer status and both string
  streams; malformed results retain `smartctl_empty`. NVMe and RAID require
  integer zero status and string stdout, retaining `null` or an unknown bitmap
  on malformed results. Later RAID arrays remain eligible for collection.
  Valid SMART bitmask exits, lock findings, timeouts and unused capture fields
  retain their handling. `StorageHealthCaptureResultSafetyTest` covers these
  boundaries with intercepted probes; execution stays on testing machines.
  The shared `lsblk` inventory reader likewise requires an array capture with
  integer zero status and string stdout before parsing; malformed fields retain
  the empty inventory without conversion hooks or warnings. Unused stderr fields,
  valid inventory payloads, command bytes and the 30-second timeout are unchanged.
  `StorageHealthInventoryInputSafetyTest` covers this acquisition boundary.
  The latest-entry reader rejects non-null non-scalar timestamps before replacing
  a history key, so malformed JSON containers cannot displace usable records or
  reach report string casts. Missing/null timestamps, scalar conversions, record
  order and later valid replacements retain their handling.
  `StorageHealthHistoryTimestampSafetyTest` covers ingestion and report selection
  with intercepted JSONL traversal; execution stays on testing machines.
  The same guard covers top-level report text metadata: severity, disk name/size/model
  and RAID array/level/state/detail/operation/message. A malformed array field is
  refused even when a device field supplies the history key. Scalar/null metadata,
  missing fields and unconsumed extension fields retain their existing handling.
  `StorageHealthHistoryMetadataSafetyTest` covers refusal before replacement,
  continued traversal and later valid recovery without host probes.
  Nested report values receive the same protection before replacing history:
  SMART health text, filesystem percentage text and displayed flag elements
  reject non-null containers. Filesystem free bytes require numeric or boolean
  operands before division. Missing/null values, scalar text, numeric strings,
  ignored containers and unconsumed extension data retain their handling.
  `StorageHealthHistoryNestedSafetyTest` covers retained records, later recovery,
  exact table cells and traversal without filesystem or device probes.
  SMART/NVMe inventory checks share scalar/null metadata handling before any
  conversions or probes. Device finalization deduplicates flags; RAID status
  derivation preserves repeated activity flags and existing payload key order.
  The report's pure model retains mixed SMART/NVMe encounter order, applies the
  device filter only to disks, and excludes filesystem timestamps while retaining
  unknown-kind timestamps. All table sections share rendering, with unchanged
  widths, markers, units, disk sorting, RAID messages and blank lines.
  `StorageHealthReportModelCharacterizationTest` and
  `StorageHealthReportTableCharacterizationTest` lock these contracts; execution
  stays on testing machines.
  The RAID performance summary skips non-array records, non-null non-scalar
  severity/array/operation fields, and flags containing non-scalar non-null values
  before offset access or string conversion. Flags may retain their legacy scalar
  form; object/resource flag containers are unavailable. Later valid findings
  remain eligible, with scalar/null defaults, bitmap-only warnings, selection
  order and notice payloads unchanged. `storageHealthPerformanceStatusTest`
  covers these boundaries without host probes; execution stays on the testing VM.

- `pmssStorageHealthSnapshotSpace()` requires native integer device IDs from
  both `/home` and `/` before their inequality can authorize a `/home` space
  probe. Missing or malformed native stat metadata and injected IDs retain the
  existing `home_not_separate_mount` warning with empty metrics; later mounts
  remain eligible. Valid integer IDs, probe order, command bytes and payloads
  stay unchanged. `StorageHealthSpaceDeviceEvidenceSafetyTest` intercepts native
  stat and capture operations; execution belongs on testing machines.

- `pmssStorageHealthSpaceParse()` accepts `stat` counters only when each fits
  a PHP integer and the usable-block sum and both byte products fit as well.
  Unrepresentable samples return `null`; the snapshot retains its existing
  `space_unreadable` warning and continues collecting later mounts. Representable
  samples keep their formulas, rounding, field order and severity thresholds.
  `StorageHealthSpaceArithmeticSafetyTest` covers these boundaries with pure
  parsing and injected capture callbacks; execution stays on testing machines.
  Successful matching must also supply an array with all six textual counter
  captures before decoding or destructuring. Malformed or incomplete captures
  retain the same unavailable result without conversion hooks or partial metrics.
  `StorageHealthSpaceCaptureSafetyTest` covers these observations, native payloads,
  later-mount collection and matcher throwables without host probes.

- `pmssMediaStackWatchdogStatusWrite()` encodes before allocating a temporary
  file and publishes only a complete write. Encoding, write, mode, or rename
  failures leave the previous status untouched; unpublished files are removed
  even when filesystem operations throw. Successful JSON bytes and mode 0644
  remain unchanged, and exceptions continue to propagate.

- Iostat input boundaries (`scripts/lib/diskIostat.php`):
  - The default runner requires a native array capture, integer status and, on
    success, string stdout before parsing or supplemental probes. Malformed
    containers are rejected before offset lookup, including array-access hooks.
    Malformed captures and fields use the existing collection-failure diagnostic
    with status 1 and cron exit code 0;
    no snapshot is published and conversion hooks are not invoked. Native
    nonzero statuses retain their diagnostic precedence, and unused stderr
    does not affect acceptance. Valid text bytes, the 180-second deadline and
    injected-runner behavior remain unchanged. `DiskIostatCaptureEvidenceSafetyTest`
    covers the boundary on the testing machine; devbox checks syntax only.
  - The facade retains command execution and collection order. `diskIostat/sample.php`
    uses one latest-report selector for both disk and CPU projections: each final
    header resets its row, disk selection requires `grp1` followed by whitespace,
    and CPU selection consumes the first nonempty row. Disk strings/zero defaults
    and bounded nullable CPU percentages remain separate policies; whole-capture
    NUL refusal precedes either selection. `diskIostat/snapshot.php` owns the
    three-output preflight and ordered snapshot/history writes. Public helpers,
    include paths, serialized bytes, diagnostics and failure boundaries remain
    unchanged. `DiskIostatReportCharacterizationTest` and
    `DiskIostatSnapshotCharacterizationTest` lock these contracts on the testing VM;
    devbox verification checks changed-file PHP syntax only.
  - `pmssDiskIostatParseCpuFields()` reads the last avg-cpu report by header
    name and returns nullable CPU percentages separately from the eight disk
    fields. Malformed CPU data never discards the disk sample.
  - Assembly appends CPU iowait/busy/steal/idle, some-I/O PSI avg300, blocked
    tasks, dirty/writeback KiB and md-sync activity strictly after `time`.
    The original fourteen keys retain order, values and types. These are host
    observations only; the public record contains no per-account data.
  - `/home` leaf selection uses the shared block-device walk. An incomplete
    topology falls back to the discovered-device list; BFQ policy may still
    report active when a readable leaf proves BFQ despite another failed branch.
  - Device-name validation matches the entire input, rejecting final newlines.
    Empty or NUL-containing discovery paths return the existing empty list.
  - NUL-containing executable paths raise `RuntimeException` before shell
    quoting, using the cron's existing catch-and-report path. Valid device
    names, executable quoting, discovery ordering, and empty-list fallback
    remain unchanged.
  - PSI `full avg300` accepts a complete unsigned decimal value only. Malformed
    or unrepresentable values return `null` (no signal); valid samples retain
    their float result.
  - Both PSI readers reject empty or NUL-containing selectors before readability
    or content probes, retaining their `na` and `null` fallbacks. Contention reads
    reject unusable proc roots before composing paths and return all five fields
    as `null`. The system-stats journal reader likewise rejects an empty or
    NUL-containing mountinfo, sysfs or journal path before its first read.
    Empty or NUL-containing sysfs link observations return `na` before journal
    discovery or basename extraction; corruption in a link prefix cannot certify
    a device through its valid-looking final component.
    Valid paths retain their bytes, probe order, field order and formatting.
    `HostStatsObservationPathSafetyTest` intercepts acquisition to cover these
    boundaries; `HostStatsProbeInputSafetyTest` covers latency selectors and
    journal link observations. Execution stays on the testing machine.
    PSI readability likewise requires native `true`; malformed observations keep
    the existing `na`/`null` results without reading a pressure record.
    `HostStatsAvailabilityProbeSafetyTest` covers both PSI gates and the ioping
    directory gate, including probe order, valid forwarding and throwable identity.

- pmssRunSnapshotLogTask(string $scriptName, string $envKey, string $defaultLogPath, callable $callback): int
  - Empty or NUL-containing resolved log paths return 1 before creating parent
    directories or opening a file; the callback is skipped and the prior umask
    is restored. Valid defaults and environment overrides retain append behavior.
  - Opens the snapshot log for append and runs the callback under an exclusive
    lock when `flock` is available. Failed mode enforcement or a failed lock
    returns 1 without collecting or writing a snapshot, matching directory/open
    failures.
  - Successful runs retain the callback return code and log format; the stream
    closes and the previous umask is restored even when the callback throws.
    Environments without `flock` retain the legacy unlocked fallback.
  - The four memory-only snapshot boundary fixtures share `RuntimeSnapshotFixture`
    for host-state stubs and callback/result capture. Generated callbacks remain
    in each child's namespace so early closure reaches its intercepted `fclose`.
    Fault injection, expected traces, binary payloads and assertions stay local;
    execute these fixtures on the testing machine.

## Agent Diagnostics – `scripts/util/agentDiagnostics.php`

- pmssAgentDiagnosticsMain(array $argv): int
  - Inputs: `--json`, `--pretty`, `--user USERNAME`, `--support`, `--help`.
  - Output: text report by default, or JSON envelope with `timestamp`, `hostname`, `version`, `user`, and `sections`.
  - Support view (ADR 0418): `--support` returns no other account name and no file or folder name: `users` is `{count}`, `resources` and `traffic.users` hold only the asked account's row, `user_processes`, `user_disk`, `user_identity`, `motd`, `storage.fstab`, `users.consistency` and `users.integrity` are absent, and `user_settings` keeps numbers and booleans.
  - `host_support`: `home_mounted`, `home_read_only`, `listening` (`ftp`, `ssh`, `http`, `https`), `failed_units`, `reboot_required`, `transfers_running`, `update_running`, `vpn` (`wireguard`, `openvpn`); `null` where a probe failed.
  - `account_support` (with `--user`): `login` (`exists`, `shell`, `password`, `expired`, `suspended_marker`), `home` (`exists`, `owner_matches`, `mode`, `htpasswd_present`, `nginx_user_config_present`), `auth_failures_24h` (`ssh`, `ftp`), `transfer_running`; for an existing account also `processes` (fixed labels: `count`, `oldest_s`, `rss_kib`), `rtorrent` (`open_files`, `open_files_limit`, `control_socket_answers`), `user_manager`, `rutorrent_http`.
  - Side-effects: none intended; collects read-only command and file snapshots.
  - Validation: requires root outside `PMSS_TEST_MODE=1`; `--user` is validated through managed-user selection before per-user sections run.
  - Per-user metrics: `user_metrics_latest` reads the current JSONL tail; `user_metrics_24h_ago` reads the 289th line from the end of the newest uncompressed rotation plus the live log. With less history it returns the oldest available line; callers use its `ts` to determine the actual interval.
  - Per-user network relay: `user_net_relay` is a one-shot JSON list for the account's exact-name `slirp4netns` processes, selected and rechecked by effective UID, or `[]` when absent. Each row contains `pid`, `threads`, `rss_bytes`, cumulative `cpu_ticks` (utime + stime), `clock_ticks_per_second`, `timestamp` (Unix seconds with fractional precision), `start_ticks` (process start since boot) and `open_descriptors` (count only; `null` when unreadable). Exited or reused PIDs are omitted; samples are approximate, not atomic. For the same host boot, PID and start counter, single-core CPU percent is `100 * delta(cpu_ticks) / clock_ticks_per_second / delta(timestamp)`; discard nonpositive time intervals or decreasing counters. The plain command does not depend on the diagnostics script-root setting and reads no descriptor targets, target file contents or command arguments.
  - Quota ratio: `storage.quota_files_per_gib` is the effective files-per-GiB ratio of the host (500 without a usable `/etc/seedbox/config/quotaFilesPerGiB`) and `storage.quota_files_per_gib_file_present` is `yes` or `no` for the file's existence (ADR 0342).
  - Quota enforcement: `quota_status.raw` is the verbatim output of `quotaon -ap 2>&1`, the kernel's per-device on/off quota state (`-p` prints state and changes nothing). Quota configuration that looks right while enforcement is off shows here as `... is off`; the section is host-level, not per account.
  - md write path: `storage.md_write_path` maps each `/sys/block/md<N>` (root override `PMSS_AGENT_DIAGNOSTICS_SYSFS_BLOCK_PATH`) to `stripe_cache_size`, `stripe_cache_active`, array `inflight` (`read`, `write`) and `members` (each `slaves/*` entry's `inflight`, `null` when absent); `null` also for an absent or malformed attribute (raid0/1/10 have no stripe cache), `{}` decoded as `[]` when no array exists. Plain sysfs reads of the md show handlers, which take only spinlocks, so a stalled array does not block them. One sample shows where writes queue; separating a stall from a busy array takes two samples seconds apart, taken by the consumer.
  - Host CPU and balloon: `system.cpu_steal` is `{"steal_pct": float|null, "time": int|null}`, the `cpuStealPct` and `time` of the newest diskIostat sample in `/var/run/pmss/iostat` (a 120 s average written every 5 minutes; both `null` when the sample is missing or unreadable), the share of CPU the hypervisor withheld from a VM guest. `system.balloon_held_mib` is `pmssBalloonHeldMiB()`, the guest memory the hypervisor's balloon holds (`0` without a balloon driver, `unknown` when the read fails).
  - Scalar wrapping shares one projection: file reads preserve raw whitespace and ignore command formats/fallbacks; text commands trim stdout and use their fallback only when empty. Integer, line and JSON command formats return before wrapping.

- `cgroup.docker_daemon_config` / `scripts/util/dockerDaemonConfigCheck.php`
  - Root-only outside test mode; requires the home mount, enumerates with
    `pmssManagedHomeUsersList()` (without constructing `users`), and filters with
    `pmssUserDockerEnabled()`. No account file or directory is changed, and no
    Docker store or `data-root` is inspected. Always emits JSON; an empty account
    list emits its zero counts before exiting 1 (also counted in stderr for the
    parent diagnostics error record), otherwise exits 0, including findings.
  - Reports `hierarchy`, account counts (`enumerated`, `docker_enabled`, `checked`,
    `unchecked`), `daemon_state_available`, and only accounts with `findings`:
    `name`, fixed `codes`, `daemon_state`. No account-written values or parser text.
  - Codes: `unchecked` (lookup/home/read unavailable, wrong file owner, hardlink or
    file over 1 MiB), `config_dir_not_directory`, `config_dir_foreign_owner`,
    `unsafe_config_file`, `invalid_json`, `lossy_json`, `exec_opts_not_cgroupfs`.
    The shared `pmssUserRootlessDockerConfigDecision()` applies the start policy
    before the lossless JSON check, preserving the converge's no-change exemption.
    Effective `exec-opts` must be a JSON list of exact cgroupfs/systemd driver
    entries ending in cgroupfs; unchanged files retain object/list distinctions.
  - v1 daemon state is `not_applicable`; unknown hierarchy or failed process query
    is `unknown`. v2 uses one bounded `ps -C dockerd -o uid=,etimes=` snapshot:
    states are `running`/`not_running`. `running_without_config` and
    `file_newer_than_daemon` (opened-file mtime > oldest UID daemon start + 2 s)
    are notes, not proof: accounts control mtime. Exit 1 with empty ps output means
    none running; other failed or malformed observations remain unknown.
  - Limits: the file is judged as the start-path converge would leave it, so a
    lone systemd entry reads clear on v1 although Docker rejects it until
    maintenance appends cgroupfs. A clear account does not prove containers run:
    other daemon keys are not validated.

---

- pmssLogDir(): string → `PMSS_LOG_DIR` or `/var/log/pmss`.
- pmssRuntimeDir(): string → `PMSS_RUNTIME_DIR` or `/var/run/pmss`.
- pmssStateDir(): string → `PMSS_STATE_DIR` or `/var/lib/pmss`.
- pmssJsonLogPath(): string → cached `PMSS_JSON_LOG` or `''`.
- pmssCorrelationId(bool $createIfMissing=true): string → resolves `PMSS_CORRELATION_ID`; generates `<UTC timestamp>-<host>-<hex>` when missing.
- pmssLogJson(array $payload): void → appends JSONL with added `ts` and `pmss_correlation_id` if path configured.
- logMessage(string $message, array $context=[]): void → writes to `PMSS_LOG_FILE` (default `pmssLogDir()/update.log`), mirrors to stdout, and emits a JSON `log` event when JSON logging is configured.
- logmsg(string $message): void → legacy updater entry point; once `scripts/lib/update.php` bootstraps structured logging it forwards to `logMessage()` so older modules keep the shared logger contract.
- pmssUserLog(string $user, string $message): void → appends to `/var/log/pmss/users/<user>.log` (migrates legacy `/var/log/pmss/user`), no-ops when not running as root; mirrors to `users.log`/`users.jsonl` when lifecycle helpers are available.
- pmssListManagedUsersResult(string $command): array → returns `exitCode` and sanitized `users`; NUL-containing command paths return exit code 1 with an empty user list before command execution.
- pmssApplyRsyslogKernelInputRateLimit(?callable $logger=null, ?callable $runner=null): void
  - Converges the stock Debian `module(load="imklog")` declaration in `/etc/rsyslog.conf` to a 10-second/2000-message input rate limit, preserving every other distro/operator-owned line (ADR 0047).
  - Validates a temporary full-config candidate with `rsyslogd -N1`, keeps a timestamped backup, atomically replaces the original while preserving metadata, and restarts rsyslog only after a successful change.
  - Nonstandard/custom imklog declarations, unreadable or unsafe paths, and validation failures are preserved with a warning. `PMSS_RSYSLOG_CONFIG_PATH` and the runner callback support hermetic tests.

- pmssLogPolicyHealthCollect(?callable $read=null, ?int $rootBytes=null, ?int $now=null): array
  - Read-only managed log-policy comparison and content-age observation (ADR 0293).
    Missing/ambiguous evidence warns; no remediation. Injected reads, capacity and
    clock allow hermetic fixtures. Journald substitutions share the installer helper.
  - `scripts/cron/logPolicyHealthSnapshot.php [--json <path>]` appends one JSONL
    observation (default `/var/log/pmss/log-policy-health.jsonl`), twice daily via
    root cron. Success is silent with exit 0, including warning findings; output
    failures use stderr and exit 1. It preserves storage snapshot/report contracts.
  - Content-age limit defaults to four weeks; per-host `logPolicyMaxAgeWeeks` under
    `/etc/seedbox/config` accepts 1–520. Invalid values warn and retain the default.

---

## Account Integrity – `scripts/util/accountIntegrity.php`

- `accountIntegrity.php [--json]` (ADR 0356); also `users.integrity` of `agentDiagnostics.php --json`.
  - Output: with `--json`, one line of JSON and nothing else on stdout; without it a short text summary. Exit 0 whenever a report was printed, partial included.
  - Read-only and bounded: no `/etc/shadow`, no home contents, no writes; log files are read from the end (per-account logs 256 KiB, `checkLighttpdInstances`, `checkRtorrent`, `checkGui` and `checkRootlessDocker` logs 512 KiB, `auth.log` and `auth.log.1` 4 MiB), links and compressed rotations are skipped, and the run stops reading after 25 seconds.
  - `pmssAccountIntegrityTailRead()` returns `null` for nonpositive byte caps or empty/NUL-containing paths before filesystem access or offset arithmetic. Positive caps retain tail bytes, partial-line removal, metadata and stream cleanup; `AccountIntegrityTailInputSafetyTest` covers both boundaries with intercepted I/O and memory streams on the testing machine.
  - Successful tail metadata requires a native nonnegative integer size before seeking or reading. Malformed observations return `null` and close the acquired stream; native `fstat()` failure retains the legacy zero-offset read fallback, and close-result handling is unchanged. `AccountIntegrityTailMetadataSafetyTest` covers these boundaries and valid offset arithmetic with memory streams on the testing machine.
  - Tail modification times accept native integers, including negative timestamps; native `filemtime()` failure retains the zero fallback. Other observation types return `null` after stream cleanup instead of being converted into freshness evidence. The same metadata fixture covers full and truncated tails, timestamp boundaries and malformed observations on the testing machine.
  - Schema 1: `schema`, `generated_at` (Unix seconds), `window_seconds` (86400), `uid0_nonroot` and `low_uid_home` (names; `null` when `/etc/passwd` is unreadable), `passwd_only` and `home_only` (the `checkUsers.php` lists; `null` when the comparison failed), `start_failures` (account → `restart_failed`, `rtorrent_missing`, `uid_unresolved`, `home_unsafe`; accounts with a count only, largest total first, at most 200), `failed_su` (target → count of `FAILED SU` lines in the window, at most 50), `ownership_scan` (`null` or `{mtime, summary}` from `/var/lib/pmss/ownership-scan/summary.json`, summary replaced by `{"error":"too_large"|"not_json"}` when over 32 KiB or not JSON), `partial` (sources not read in full: `passwd`, `consistency`, `users-logs`, `shared-logs`, `auth.log`, `ownership_scan`, `time-budget`) and `rejected_names`.
  - Windows: per-account log lines and `checkGui` skip lines carry a `[Y-m-d H:i:s]` stamp in the PHP default timezone and count only inside the last 24 hours; `Unable to resolve uid for user service launch: NAME` lines in the other shared logs carry no stamp and count only when the log was written inside the window; `auth.log` stamps are ISO-8601 with an offset or the classic syslog form (current year assumed, previous year when that lands over a day ahead).
  - Names: output names match `^[A-Za-z0-9._-]{1,64}$`; a dropped name is counted in `rejected_names`, and an unnamable uid 0 or system-uid entry is kept as `invalid-name-N`.
  - `checkUsers.php` shares `pmssUserConsistencyCompare()` (`scripts/lib/user/consistency.php`); its stdout and exit behaviour are unchanged.

The schema-1 report also includes `file_watch`: `null` when no summary exists,
otherwise `{mtime, summary}` from `/var/lib/pmss/file-watch/summary.json`. The
same 32 KiB reader and `too_large` / `not_json` results used for `ownership_scan`
apply. A present file that cannot be read adds `file_watch` to `partial`.
The text report includes `file watch: none|present`. The command's test-root
branch reads `file-watch.json` beside `ownership.json`.

`scripts/cron/accountFileWatch.php [--stop|--help]` (ADR 0422) runs as root.
The default invocation takes the file-watch state lock without waiting and
returns 0 quietly if it is held. It performs two passes, 30 seconds apart,
and returns 0/1 according to the last pass. Test mode omits the interval.
`--stop` waits up to 60 seconds for the lock, removes the pin directory and
publishes `off`, retaining saved rows. No cron line or updater call
starts it, and there is no host-file switch (ADR 0272).

The collector publishes `pmssStateDir()/file-watch/summary.json`, mode 0600
(root:root; current user in test mode), inside a 0700 directory. Schema 1:

| Field | Meaning |
| --- | --- |
| `schema` | 1 |
| `status`, `reason` | `on` or `off` with null reason; `unavailable` with `load-failed`, `home-unreadable` or `read-failed` |
| `checked_epoch`, `object`, `pass_ms` | Unix seconds, sidecar SHA-256, elapsed pass milliseconds |
| `not_stored`, `too_deep`, `own_seen` | Kernel counters 0, 1, 2 respectively |
| `rows_total`, `rows` | Merged row count before truncation, then at most 100 rows ordered by newest `last_epoch`; the encoded summary is bounded to 32768 bytes |

Each row contains `account`, `account_uid`, `home`, `home_uid`, `how`
(`open|held`), `kind` (`crossing|home-owner`), `count`, `first_epoch`,
`last_epoch`, `pid`, and `program` (a fixed diagnostics label or `other`).
`home-owner` means the folder is the account's own passwd home (same inode
number) and had `home_uid` as its owner when it was used. Current names resolve through passwd and subuid; unknown IDs
are `#<id>`. A resolved account owning the observed home is dropped.
Boot-relative times use the first `/proc/uptime` number to obtain epoch seconds.
Counts add by account name, home name, `how` and `kind`; earliest first and latest
last times survive, with PID and program from the latest observation.

Publication precedes deletion of collected pair keys, which is one
`bpftool batch` run. Failed publication
deletes nothing. Unavailable passes retain the saved rows. One counts-only
line is printed when a new row appears or the status changes, without names.
Fixture paths use `PMSS_STATE_DIR`, `PMSS_HOME_DIR`, `PMSS_SUBUID_PATH`,
`PMSS_FILE_WATCH_PIN` and `PMSS_FILE_WATCH_UPTIME_PATH`; the production pin
directory is `/sys/fs/bpf/pmss-file-watch`.

## APT Repository Management

- pmssLoadRepoTemplate(string $codename, ?callable $logger=null): string
  - Loads `/etc/seedbox/config/template.sources.<codename>` (or `PMSS_CONFIG_DIR`).
  - Rejects names that are not a single alphanumeric-led filename component before reading a template.
  - Returns trimmed content with trailing `\n`, or `''` and logs when missing/empty.

- pmssSafeWriteSources(string $content, string $label, ?callable $logger=null): bool
  - Uses `PMSS_APT_SOURCES_PATH` (default `/etc/apt/sources.list`), backs up current sources to `.pmss-backup` (best-effort), writes new content or restores on failure.
  - A write counts as complete only when its byte count matches the requested content; short target writes use the existing restore path.

- pmssUpdateAptSources(string $distroName, int $distroVersion, string $currentHash, array $repos, ?callable $logger=null): void
  - Dispatches by distro: Debian uses `pmssUpdateAptSourcesDebian`; Ubuntu logs unsupported.

- pmssUpdateAptSourcesDebian(int $version, string $currentHash, array $repos, callable $log): void
  - Applies templates for Jessie/Buster/Bullseye/Bookworm/Trixie; compares hash, writes via `pmssSafeWriteSources`, and logs “Applied ...” or “already correct”. Jessie also writes an apt conf to ignore release dates and cleans cache.

- pmssEnsureMediaareaRepository(): void → removes legacy MediaArea `.list/.sources` files and ensures the MediaArea signing key exists at `/etc/apt/trusted.gpg.d/mediaarea.asc` (override: `PMSS_APT_MEDIAAREA_KEY_PATH`); best-effort fetch unless `PMSS_DRY_RUN=1`.
- pmssEnsureSonarrKey(): void → ensures Sonarr keyring material exists at `/etc/apt/keyrings/sonarr.gpg` (overrides: `PMSS_APT_KEYRING_DIR`, `PMSS_APT_SONARR_KEY_PATH`), rewrites legacy Sonarr/NzbDrone `deb` lines with `signed-by=...`, and removes `/etc/apt/trusted.gpg.d/sonarr.gpg` when scoping succeeds (overrides: `PMSS_APT_SONARR_LEGACY_KEY_PATH`, `PMSS_APT_SOURCES_LIST_D_PATH`).
- pmssEnsureDockerRepository(): void → ensures Docker deb822 source + keyring exist under `/etc/apt/sources.list.d/docker.sources` and `/etc/apt/keyrings/docker.gpg`.
- pmssRepositoryUpdatePlan(string $distroName, int $distroVersion, ?callable $logger=null): array
  - `mode=reuse` (unknown version) or `mode=update` with current hash and loaded templates.
- pmssRefreshRepositories(string $distroName, int $distroVersion, ?callable $logger=null): bool
  - Ensures MediaArea/Docker/Sonarr repo prerequisites, computes plan; runs `apt-get update` either way, with template write on update; updates `/var/lib/apt/periodic/update-success-stamp` only on success.

---

## Environment & Dpkg Baselines

- Deluge compatibility patch publication (`scripts/lib/update/apps/delugePatches.php`)
  rechecks that the target is a regular non-symlink file before writing, in case
  it changed after the read. Missing or replaced targets use the existing warning
  and `false` result without calling the writer. `file_put_contents()` must report
  the complete payload length; failed, zero, or short writes use the same failure
  path, while complete writes retain the existing bytes and success result.

- pmssConfigureAptNonInteractive(?callable $logger=null): void
  - Ensures `/etc/apt/apt.conf.d/90pmss-noninteractive` matches known content; logs SKIP/Updated; 0644.

- pmssAptRunClean(?callable $logger=null, ?callable $runner=null): bool
  - Default execution rejects `exec()` returning `false` even with a zero exit
    status or partial output; logs a warning and returns false without aborting
    the update. Successful string results, nonzero-exit diagnostics, exception
    handling and the injected runner contract retain their existing behavior.

- pmssCompletePendingDpkg(): void
  - Runs `dpkg --configure -a`. On error: unmask `proftpd.service` (systemd) and retry proftpd package configure.

- pmssApplyDpkgSelections(?int $distroVersion=null): bool
  - Picks selection file (`selections-debian<version>.txt`, fallback to newest validated baseline, then generic `selections.txt`). Debian 13 remains on the Debian 12 validated fallback until its own baseline is captured and replay-validated.
  - `apt-get update`, `apt-cache dumpavail | dpkg --merge-avail`.
  - Sanitizes lines to `pkg<TAB>state`, ignoring malformed entries; uses temp file.
  - `dpkg --set-selections < file` then `apt-get dselect-upgrade -y`; retries with `--fix-broken`.
  - Returns true on successful apply+install; logs warnings.

- pmssMigrateLegacyLocalnet(): void → move `/etc/seedbox/localnet` to `/etc/seedbox/config/localnet` once.

---

## System Preparation

- `pmssBalloonHeldMiB()` rejects NUL-containing vmstat rows and unrepresentable
  balloon counters through its existing zero fallback. Valid counters retain
  last-value precedence, missing-counter zeroes and the nonnegative page delta;
  dividing pages directly by 256 avoids overflowing an intermediate KiB count.
- `pmssMinFreeMiB()` uses the shared checked integer-file reader before converting
  KiB to MiB. NUL-containing, oversized, zero or unreadable values retain the
  1024 MiB fallback. Valid whitespace, leading zeroes, truncation and environment
  override precedence remain unchanged. `HostMemoryObservationSafetyTest` covers
  these readers using private files; execution stays on testing machines.

- pmssTotalCpuThreads(): int
  - Honors `PMSS_TOTAL_CPU_THREADS`, including zero; otherwise counts line-anchored
    `processor:` fields in `/proc/cpuinfo` via `pmssCpuInfoThreadCount()`.
  - CPU model-name text does not contribute to the count. Missing or unmatched
    cpuinfo retains the nonnegative `nproc` fallback.

- pmssHomeInodeDensityCheck(?callable $logger=null, string $path='/home', int $warnThresholdBytes=262144): void
  - Inputs: mounted filesystem path, optional logger, warning threshold in bytes per inode.
  - Output: logs `[OK]`, `[WARN]`, or `[SKIP]` only; no return value.
  - Side-effects: runs `stat -f -c "%S %b %c" <path>` through `runStep()` and emits `home_inode_density` JSON when JSON logging is enabled.
  - Errors: fail-soft; missing path, stat failure, malformed output, or zero values log warning/skip and never abort update-step2.

- pmssEnsureLegacySysctlBaseline(?callable $logger=null, ?string $targetOverride=null, bool $reload=true, ?string $modulesLoadOverride=null): void
  - Writes `/etc/sysctl.d/99-pmss.conf` (override path) with the PMSS-owned hardware-aware baseline.
  - Sets `fs.inotify.max_queued_events` to 65536 for bursty media library monitoring.
  - Reserves the PMSS port-manager service band from kernel ephemeral source-port selection via `net.ipv4.ip_local_reserved_ports`.
  - Ensures `/etc/modules-load.d/pmss-bbr.conf` contains `tcp_bbr` (override path).
  - Respects operator-owned keys from `/etc/sysctl.d/90-pmss-overrides.conf` and records the applied profile under the `sysctl` section in `/etc/seedbox/config/hardware.json`.
  - When `$reload=true`, runs `sysctl --system` to apply the baseline.
  - `pmssSysctlManagedContentRefresh()` compares existing and requested content
    after `trim()`. A safe target with only surrounding whitespace differences
    returns `[true, true]`, retains its bytes and mode, and logs the skip message.
    Unsafe matching targets return `[false, false]` without reporting convergence.
    Changed content returns `[false, writeSucceeded]`.
  - This differs from `pmssRefreshManagedPathFile()`, which compares exact bytes
    and returns a changed flag separately from its success output parameter.
    Consolidation must preserve both equality and outcome contracts; replacing
    the sysctl helper with the generic helper directly changes behavior.

- pmssEnsureSystemdDbusDisclosureHardening(?callable $logger=null): void
  - Converges ordered PMSS-owned artifacts from one registry: systemd1 and login1 D-Bus restrictions, tmpfiles policies for `/run/systemd/{users,sessions,transient}` and `/var/lib/systemd/linger`, and logind drop-ins.
  - `/var/lib/systemd/linger` is `0751`: linger flags are named after accounts, so the folder is traversable but not listable. The same holds for `/etc/nginx/conf.d`, set by the nginx global setup.
  - Closes the systemd1 destination and its signals to non-root callers, except the user manager's `AttachProcessesToUnit` call and `Agent.Released` signal (ADR 0423), keeps the destination-wide login1 deny with self-PID exceptions, and mode `0750` runtime-directory policies.
  - Each artifact remains independently fail-soft; changed D-Bus policy reloads `dbus`, while changed tmpfiles policy is applied immediately outside test mode.
  - `pmssSystemdManagerRuleCheck` then calls the service manager as `nobody`. An answered call sets `PMSS_ACCESS_RULES_LOADED` false, and update-step2 ends with exit 1 and no completion stamps.

---

## Distro Detection

- pmssDetectDistro(): array
  - Returns `['name'=>string,'version'=>int,'codename'=>string]`.
  - Prefers `VERSION_CODENAME`; maps codename→version; mismatches log “trusting codename”. Falls back to `lsb_release` or defaults.

- pmssVersionFromCodename(string $codename): int → Debian codename→major mapping; unknown→0.

---

## User Environment Orchestration – `scripts/lib/update/users.php` and submodules

- User transfer – `scripts/util/userTransfer.php`
  - The `userTransfer.php` facade owns CLI setup, credentials and shutdown/finally
    cleanup. `userTransfer/execution.php` owns the ordered authenticated transfer;
    its config and hold flags remain shared with the caller so failures retain
    the same cleanup state. `dockerScripts.php` owns container handover as well
    as its payload builders. `remoteScripts.php` owns scratch layout, payloads,
    allocation and lexical cleanup guards; `transferRuntime.php` still exports
    those helpers through its original include. There is one implementation of
    each phase. Command bytes, modes, diagnostics, recovery behavior and return
    codes remain unchanged. `UserTransferExecutionCharacterizationTest` locks
    failure prefixes, hold flags, namespace fallback, private writes and pass
    arguments; existing Docker and post-setup fixtures retain their assertions.
    Characterization executes on the testing VM/CI; devbox checks syntax only.
  - Before the final pass, the target Eternals hold gets at most three attempts
    with the same expiry. Each failure logs an account-level Eternals listing
    bounded to 5 seconds (then a 2-second kill grace) and 8192 captured bytes,
    including the hold and listing exit codes. Listing failure does not prevent
    retries or replace the hold result. Exhausted retries abort before final
    copying; existing source-release and target-hold cleanup still applies (#1333).
  - Before the first main pass of a migration (never with `--update`), when the source
    home has `~/.mcxPikkumies`, the target's own checkout, usually the clone its
    preinstall made at account creation, is renamed to `~/.mcxPikkumies.kept-<UTC>`
    as the account, unless its HEAD equals the source's (read by the identity
    probe). The main passes then copy the source checkout whole, with its HEAD,
    index, edits and untracked files, so its updates fast-forward; copied over a
    newer clone, the clone's added files sat untracked and stopped every update.
    The target's `pikkumies/local` is copied back into the new folder, so a held
    target keeps its hold marker. Nothing is deleted: the account owner may remove
    the kept folder, and a re-run over the copied checkout renames nothing, while
    a re-run after the source moved to a newer commit keeps one more. A preinstall
    still running (its processes carry `PIKKUMIES_SKIP_HERMES=1`, except the
    installer's background `docs-fill`, which only sleeps and fills documentation)
    is waited for up to 600 s; if it is still running, a warning is logged and the
    checkout stays in place. A failed read or rename refuses the transfer before
    any data pass (#1400).
  - Metadata helpers retain their public names and original includes while
    session decoding, category preservation and aggregate probe interpretation
    live in focused modules (ADR 0223). Bencode retains its nine-digit length
    limit, length normalization, identical-name bypass and partial replacement
    count on failure. Qt retains its two-digit hex escape limit and null result
    for the rejected `-1` QString length. Category probe order and script bytes
    remain unchanged; characterization tests perform no command execution.
  - Normal migrations refuse a previously completed source host/account pair
    before authentication, and refuse target regular files newer than the newest
    source file before the first rsync pass. `--force` explicitly permits these
    two overwrite risks and logs a warning; existing home, ownership and receiver
    guards still apply. Missing/malformed completion state and failed/incomplete
    timestamp probes fail closed, including unreadable source files in the
    compatibility namespace path. Timestamp scans use `find -P -xdev`, preserve
    fractional precision and emit no customer paths.
  - Successful normal migrations save a UTC timestamp under
    `userTransferCompleted["<lowercase-source-host>/<remote-account>"]` in the
    canonical root-owned user store, preserving earlier sources. A failed save
    returns nonzero without reporting completion. Dry runs check stored history but perform no
    timestamp scans or completion writes. Fresh provisioning files or clock skew
    can trigger the age guard on a first migration; review before using `--force`.
    No records are backfilled, and DNS aliases are distinct source keys (ADR 0214).
  - An unfinished move is finished by running the same command again (ADR 0411).
    A move (not `--update` or a dry run) records `userTransferStarted["<lowercase-source-host>/<remote-account>"]`
    (target wall-clock seconds with microseconds, a decimal string) in the same
    root-owned store after the age guard passed and before the first write into
    the home; later runs never move it, a failed write or malformed map refuses.
    A run without `--force` whose source key has a start record and no
    completion record resumes: it skips the age guard, its main pass adds
    `--update` (a target file newer than the source's copy is kept), and the final
    pass is unchanged (the source's volatile state, as on a first run). Before the
    first `--update` pass it restores, without `--update`, the regular files whose
    ctime is not later than the recorded start (untouched since the move began, so
    provisioning copies), minus every path with a main-pass-excluded ancestor or
    under a final-pass tree; the list is scanned as the account, filtered in PHP,
    kept in the private scratch root and fed to the account rsync on standard input
    (`--from0 --files-from=- --ignore-missing-args`). A failed scan or restore
    refuses before the main passes; paths are never logged. Completion removes the
    start record; a start record of another source key is not a resume; `--force` copies as
    before and records the start.
  - `--update` pulls again in place into an account in use on the target (ADR 0412):
    a completed source or a target with newer files is not refused, and the main
    and final passes both add rsync `--update` into `/home/LOCAL_USERNAME/` (a newer
    target file is kept, nothing is deleted). Nothing is handed over (no Eternals
    holds, no Docker stop or start, no Pikkumies checkout set-aside); post-transfer
    setup runs. It writes no start record, records completion on success, is refused
    with `--force`, and is refused on an unfinished move (the same command
    without it resumes). The completed and newer-target refusals name `--update` (and
    `--force`).
  - `--into` is removed (ADR 0414). Bare, split-value and `=value` forms fail before
    network access, naming the in-place routes: rerun the same command without it
    to resume an unfinished move (ADR 0411), or add `--update` for an account already
    in use on this server (ADR 0412). All passes receive into the home root.
    Folders made by earlier runs remain untouched as customer data.
  - `--bwlimit KIBPS` (or `--bwlimit=KIBPS`) adds `--bwlimit=KIBPS` to every
    rsync pass, an integer 1..10000000 in KiB/s; rsync forwards it to the source
    sender. Omitted, rsync runs unlimited and the configuration shape is
    unchanged. Invalid values are refused before network access (ADR 0225).
  - Receiver runs as the target account inside a user namespace and a private
    mount view with filesystem paths outside the target home read-only; the
    read-only remounts skip the host mount-table write (`mount -n`), so a mount
    that carries a userspace option works. Source
    subordinate IDs map to the target allocation; unmappable ownership fails
    the transfer. A target that holds fewer subordinate IDs than the source
    first receives the difference through `usermod --add-subuids` and
    `--add-subgids`, from a span that overlaps no other account's range; a
    grant that cannot be made or verified stops the transfer before any copy
    (ADR 0415). Both
    rsync passes exclude `.billingId`, `.billingServiceId`, and
    `.billingClientId`; target provisioning records service identity in the
    target's root store (ADR 0152); the client ID is present once recorded there.
  - The source's root user store (`/etc/seedbox/config/users/<user>.json`) is
    not copied. The pull authenticates as the account and cannot read it, and
    no value is taken from the account's files (ADR 0213). The target store
    holds what the provisioning backend sends when the target account is
    created and afterwards; a value recorded only on the source node (an upload
    cap or bonus traffic set by hand) is set again on the target.
  - Main rsync excludes server-specific torrent client configs such as
    `~/.config/qBittorrent/qBittorrent.conf`. These and other home-level state
    exclusions are anchored to the transfer root, so nested customer files and
    directories with the same names still copy. Only `*.pmss-tmp-*` matches at
    every depth.
  - Final rsync copies session data but excludes the source host's
    `session/rtorrent.lock`; the target keeps its own runtime lock.
    It also excludes `/.lighttpd/custom.d/pmss-qbittorrent.conf`, keeping the
    target's generated proxy paired with its retained qBittorrent config and
    port. Other `custom` and `custom.d` fragments still copy; the exclusion
    is anchored to the home root.
  - Both rsync passes use `-H` (in `-aHAX`) to preserve hardlinks among the files
    copied in each pass, including across final-pass source roots. Rsync tracks
    hardlinks in memory; large file counts can increase memory and CPU use.
    Links split across separate passes are outside this guarantee (Refs #977).
  - Both rsync passes use one `--one-file-system`: recursion leaves separate
    filesystems as empty mount directories; same-device bind mounts still copy.
    Explicit source roots retain rsync's normal per-source filesystem boundary.
    Source and target home statistics use `du -sbx` and `find -xdev`; the existing
    completeness threshold remains advisory. Nested different-device mount
    counts and filesystem types are logged without customer paths; unavailable
    mount information does not fail the probe (ADR 0127).
  - Post-transfer qBittorrent category preservation reads only category-bearing
    source metadata into the private scratch directory, prefers a non-empty
    source `categories.json`, and falls back to legacy `Session\Categories` from
    `qBittorrent.conf`.
  - Output: merges missing category entries into
    `~/.config/qBittorrent/categories.json` without overwriting existing local
    category names; `/home/<remoteUser>/...` save paths are rewritten to
    `/home/<localUser>/...` when usernames differ.
  - Side-effects: writes the merged JSON with mode `0600` before the existing
    `userPermissions.php` normalization step fixes final ownership.
  - Cross-username transfers hard-fail after normalization unless the `data`
    payload is target-owned and readable/traversable by the local account.
  - Post-transfer rTorrent restart requests honour a regular or linked
    `~/.rtorrentDisable` marker before creating `www/.rtorrentRestart` or
    executing the restart consumer, including dry runs. An existing restart
    request is left untouched. Missing markers and directory entries retain
    the normal restart flow, matching the watchdog's opt-out predicate (Refs #869).
    The restart runs through the slice-aware service launcher, so the rTorrent it
    leaves running counts against the account's own limits.
  - After permissions and client selections converge, enabled native qBittorrent
    receives SIGTERM so its watchdog reloads the copied sessions on the next pass.
    Missing, linked or non-file `.qbittorrentEnable` markers skip the request;
    dry runs never signal. The shared native identity gate excludes Docker
    mount namespaces and other accounts and rechecks each PID before signaling.
  - Errors: fail-soft; invalid/missing category metadata logs a warning or info
    line and does not abort the transfer.

- pmssUpdateAllUsers(string $rutorrentIndexSha): array
  - Enumerates provisioned users from `users::listHomeUsers(true)`, runs per-user maintenance, and returns summary keys in order: `total`, `processed`, `skipped`, `skip_reasons`.
  - Provisioning evidence is a canonical config path (even malformed), an entry in
    either legacy aggregate shape, or a legacy `.rtorrent.rc` path. Dangling links
    count as evidence. Ordinary login accounts without any evidence are excluded
    before counting; damaged PMSS accounts still reach existing repair/validation.
    The default `listHomeUsers()` discovery contract remains unchanged.
  - Emits end-of-loop summary log line `Processed N of M users` and JSON event `user_maintenance_summary`.
  - The original include loads resume storage, legacy CPU-quota repair and account
    convergence from `users/refreshState.php`, `legacyCpuQuota.php` and
    `maintenanceAccount.php` (ADR 0275). The single queue owns catching and summary
    accounting; the account helper returns the existing lighttpd-incomplete flag.
  - Calls `pmssUpdateUserEnvironment()` first, then applies linger/rootless-Docker wiring and optional post-refresh checks for each valid user.
  - Before marking a user refreshed, repairs stale per-user systemd drop-ins with bare sub-MiB `MemoryMax=<N>` values and matching suffixed `MemoryLimit=<N>M` siblings by appending the PMSS MiB suffix and reloading systemd.
  - Catches per-user throwables (including permission-step timeouts), logs warning, skips that user, and continues remaining users.
  - After each account's turn, notes the account when its lighttpd should run (not parked, not disabled) and has no process; before each following account it runs that account's lighttpd instance check again once 900 s have passed since the note (`pmssUserMaintenanceLighttpdDownNote()`, `pmssUserMaintenanceLighttpdRetryDue()`, ADR 0405), until the lighttpd runs or the queue ends. The retry restores no root cron and starts no permission sweep.

- pmssUpdateUserEnvironment(string $user, string $rutorrentIndexSha='', ?string &$reason=null): bool
  - Builds the minimal web-root context and reconciles the web root before
    active-tenant context gating; suspended users remain excluded.
  - Returns false when the web-root context, reconciliation, or active-tenant
    context is invalid, and true only after reconciliation and all handlers
    complete successfully. Callers must not mark refresh success on false.
  - When provided, `$reason` receives a stable predicate slug for false results such as `invalid-username`, `home-missing`, `home-symlink`, `home-outside-root`, `suspended`, `rtorrent-rc-missing`, `data-dir-missing`, or `web-root-reconcile-failed`.
  - Runs handlers in order: HTTP, skeleton, ruTorrent themes, ruTorrent refresh,
    plugin maintenance, then permissions.
    Each handler consumes `['user','home','user_esc','rutorrent_index_sha']`.
  - After handlers and torrent-client convergence, checks the delivered media-stack
    panel pair against the skeleton using bounded regular-file reads and PHP
    parsing without execution. Missing, unsafe, mismatched or malformed files
    return false with reason `media-stack-panel-delivery-failed`, preventing an
    update completion marker; provisioning and recreation use this same pass (#953).
  - This readback covers exactly `mediaStack.php` and `userMediaStackPanel.php`.
    Extracting required panel siblings must extend readback and
    `UserMediaStackPanelDeliveryTest` to those dependencies, as well as establish
    external retrieval allowlisting and dependency-before-caller delivery under
    ADR 0022. Passing the two-file check or adding skeleton inventory entries
    alone does not establish delivery closure (see `docs/TODO.md`).
  - After ordinary handlers, before torrent-client convergence, repairs the missing
    ruTorrent getplugins compression switch (#1454). Failure returns false with
    `rutorrent-compression-delivery-failed`; no refresh marker may be published.
    The existing version-based resume gate remains unchanged: a new PMSS version
    reaches the repair; same-version completed accounts retain their normal skip.
- pmssUserWatchdogProcessRunning(string $username, string $processName): bool
  - Requires a successful `pgrep` result and at least one normalized positive PID
    whose `/proc/<pid>/status` does not confirm state `Z`. Zombie-only matches
    cannot suppress service recovery (#1305). Unavailable or unrecognized status
    retains the conservative running result to avoid duplicate daemon starts.
- pmssUserWatchdogSnapshotRead(string $procRoot='/proc'): array
  - Reads each `/proc/<pid>/status` once and returns process names by effective uid and
    PID. Unreadable or malformed tasks are left out. Starts no process.
- pmssUserWatchdogSnapshotPids(array $snapshot, string $username, string $namePattern, string $procRoot='/proc'): array
  - Returns the account's snapshot PIDs whose name matches the PCRE pattern, after each
    one is read again and is the same live, non-zombie task. Any failed re-read returns
    `[]`. An empty result means "ask `pgrep`"; callers must not read it as "stopped"
    (ADR 0211 amendment, #1438).
- pmssUserWatchdogSnapshotTasks(array $snapshot, string $username, string $namePattern, string $procRoot='/proc'): array
  - The same confirmed matches as PID => name.
- pmssUserWatchdogOldestStartTime(array $pids, string $procRoot='/proc'): ?float
  - Oldest readable kernel start time among the PIDs, or null.
    `pmssUserWatchdogProcessStartTime()` uses it for its live `pgrep` matches.
- rtorrentProcessHealthyFromSnapshot(array $snapshot, string $user, string $procRoot='/proc'): ?array
  - Returns `executor` (`php`, `screen`, `all`) and `rtorrent` PIDs only for one client,
    one screen and one PHP executor; null means "observe live". Reads at most 4096
    bytes of each command line; a longer one, or a PID that changed during the read,
    also returns null.
- pmssUserWatchdogLockAcquire(string $path)
  - Acquires one non-blocking, close-on-exec watchdog lock, so no child keeps it. It
    also exports the descriptor list for launchers that close descriptors by number.
- pmssUserWatchdogEnsureServices(string $username, array $serviceSpecs, array $runningStates=[], bool $startInBackoff=false): array
  - `$startInBackoff` (default false) skips both reads of the service's 15-minute timeout backoff, only for a spec with
    neither `crashLoop` nor `securedMarker`; the lighttpd retry (ADR 0035 amendment, Refs #1286) is the only caller.
  - Starts missing service specs after applying the exported lock-fd close prefix;
    the watchdog parent retains its lock while long-lived daemons cannot inherit it.
  - Redirects service-start stdin, stdout and stderr to `/dev/null` before the
    command runs, including compound commands. Daemons cannot retain the capture
    pipes and delay parent exit or lock release (#905). Start notices, user logs,
    command deadlines and timeout backoff remain active; launch output is discarded.
- qBittorrent toggle and watchdog diagnostics
  - A stopped account whose configuration preparation fails keeps launch blocked
    and emits a warning each watchdog pass to the cron, per-user and optional JSON
    logs. This includes absent `~/.config/qBittorrent` directories; diagnostics
    point to that path and the panel notice without reading private notice bytes
    as root. Configuration paths and files are not recreated by this fallback
    (#1336).
  - Operator and customer version-probe profile cleanup attempts the final
    non-recursive `rmdir()` even when traversal or entry removal throws.
    The existing unreadable-directory exception handling and link policy stay
    intact. Lone exceptions/errors propagate unchanged; combined cleanup faults
    retain PHP's `finally` precedence. `QbittorrentBuildProfileCleanupSafetyTest`
    covers both copies with intercepted filesystem operations on testing machines.
  - Operator and customer stopped-config locks attempt stream closure even if
    unlocking throws. Resolver launches own their acquired lock through setup,
    resolution, notices and start callbacks; callers supplying a held lock keep
    ownership. Busy-result differences, retries, messages and successful launch
    behavior are preserved. Lone throwables propagate unchanged; later cleanup
    throwables retain PHP's normal `finally` precedence.
    `QbittorrentConfigLockCleanupSafetyTest` covers these paths with memory
    streams and intercepted operations; execution stays on testing machines.
  - Native stops in password sync, port repair, upload-throttle reconciliation
    and the panel use executable identity rather than process-name kills.
    Operator stops admit managed install/store/account paths and exclude unreadable
    executable links; both operator and panel selectors accept the kernel's
    ` (deleted)` suffix. Launcher liveness retains UID/name/mount-namespace checks
    for user-built clients (ADR 0106), so an unlabelled rootless Docker guest alone
    cannot satisfy native liveness. Suspension still stops all matching clients.
    `QbittorrentNativeIsolationTest` covers these #984 regression boundaries.
  - Native watchdog port convergence treats `~/.qbittorrentPort` as a request to
    the root port manager (ADR 0213). A free, unreserved preference within
    2000–38000 replaces the reservation under the allocator lock; rejected
    preferences restore the home copy from the reservation. Allocation or managed
    write failure defers launch. Running config drift uses SIGTERM and waits for
    exit before restoration and the existing strict config writer. The managed
    proxy fragment is the lighttpd watchdog's: it renders the route for the port
    the account's own qBittorrent listens on (see PMSS-managed proxy fragments), and
    lighttpd's existing freshness check activates changed routes. Docker
    watchdog exclusion and customer fragment precedence remain in force (#1226).
  - Native watchdog passes report a foreign IPv4 UID listening on the assigned
    WebUI port, including while the torrent daemon remains running. Matching
    file/config ports also perform this observation in `pmssQbittorrentPortEnsure()`.
    One `/proc/net/tcp` snapshot is shared per process; only loopback/wildcard
    listeners with a foreign UID and a socket inode produce a structured
    `user_port` / `collision` warning. Same-UID listeners, unrelated interfaces,
    absent listeners and unreadable tables are inconclusive. Docker clients keep
    their existing watchdog exclusion. This is detection only for #1091:
    automatic reassignment, rollback and bounded recovery remain unimplemented.
    Observation does not change the reconciler's return contract or service state.
  - A failed enable-marker write returns HTTP 500 before attempting a start.
    Password-sync prerequisite and failure branches write reason-only PHP error-log entries.
  - The qBittorrent watchdog reports a count of accounts skipped for a missing
    enable marker on each run; other service watchdogs retain their prior output.
  - A missing WebUI port in a readable nonempty config with a valid assignment
    triggers native SIGTERM before running-client observation. After exit, the
    existing account-identity restore step repairs the absent port and loopback
    address under the switch lock, after pending-save promotion. Present ports
    keep their existing behavior; the strict PortEnsure contract is unchanged.
  - Upload-throttle drift is compared without writing. After native SIGTERM, the
    watchdog rechecks liveness and writes only while stopped; a slow shutdown
    defers the write and start to a later pass. The selected build chooses the
    upload-limit key (ADR 0182); unknown builds fall back to Meta migration 2.
    The historical `pmssQbittorrentUploadThrottleConfig`,
    `pmssQbittorrentUploadThrottleNeedsUpdate` and `pmssQbittorrentApplyUploadThrottle`
    APIs retain exact-value updates, dual-schema seeding for unknown legacy or
    uninitialized builds, and explicit unlimited zero preservation. They use the
    same transformer and stopped account writer as the watchdog's cap policy.
    Watchdog/launch convergence preserves stricter customer limits and removes
    only a recorded PMSS cap; saved unlimited zero never causes a restart loop.
    `userConfig.php` leaves a live client's settings untouched so the watchdog
    can still detect drift from the stored `uploadThrottleKib` value (root user
    store; `.torrentThrottle` in the home is its display copy).
- Deluge upload-throttle reconciliation (`scripts/lib/user/deluge.php`, `delugeUploadThrottle.php`)
  - `pmssDelugeUploadThrottleNeedsUpdate()` compares without writing. The watchdog
    stops on drift, rechecks daemon exit and applies managed settings and the cap
    only while stopped; slow shutdown defers both writes and starts.
  - Positive `uploadThrottleKib` values retain exact-value enforcement, with
    numeric integer/float equality. Without a cap, customer limits are preserved.
    Only a value matching `/etc/seedbox/runtime/delugeUploadThrottle/<account>`
    is reset to unlimited; the root-owned record is then removed. Provisioning
    records template caps too. Existing unrecorded caps are not guessed (ADR 0288).
- pmssCredentialProcessRun(string $command, ?string $credential, ?array &$output=null, bool $stderrOnly=false, ?float $timeout=null, array $ops=[]): int
  - Passes credentials only on stdin. Capture merges stdout/stderr by default;
    stderr-only capture leaves stdout inherited so generated credentials never
    enter provisioning diagnostics. Uncaptured console descriptors are inherited
    without PHP stream casts or seeks, including with a deadline.
  - An optional timeout bounds execution and captured pipe draining, kills the
    child process group on expiry and returns 124. Clock/pause operations remain
    injectable. The fourth argument remains the historical stderr-only boolean.
- pmssUserSystemdWatchdogRunUser(string $username, string $homeRoot='/home', string $lingerRoot='/var/lib/systemd/linger', ?callable $probe=null, ?callable $accountLookup=null): ?array
  - Runs from the existing two-minute all-users cron and observes only accounts with
    linger, an account-authored `~/.config/systemd/user/*.service`, and cgroup v1.
    The PMSS-managed `docker.service` does not establish customer-unit intent.
  - Publishes `~/.systemd-user-status.json` atomically with mode 0644. A second
    consecutive inactive manager probe changes `pending` to `degraded`; probe
    failures publish `unknown`. It never starts, restarts, enables, or disables a unit.
  - Publication rejects failed encoding before allocating a temporary file and
    requires a complete write before rename. Failed writes, chmod, or rename
    preserve the previous snapshot and clean up the unpublished temporary file,
    including when those operations throw; the original throwable propagates.
  - New homes contain `~/.config/systemd/user/` from the skeleton as a safe default;
    this does not make parent-directory unit misplacement impossible.
- pmssUserReconcileWebRoot(array $ctx, ?callable $logger=null): bool
  - Converges one user's managed web root under a per-user lock, preserving
    customer-owned paths and refusing unsafe symlinks or conflicting path types.
  - Reads skeleton files in the caller and streams complete bytes to temporary
    files created and published as the account, keeping `/etc/skel` root-only.
  - When files were restored, runs `userPermissions.php` after config regeneration
    to preserve ownership classes (ADR 0046), including root-owned ruTorrent
    `conf/config.php`. A nonzero repair result returns false with summary reason
    `permissions-failed`; a merge that restores no files does not run the repair.
  - A failed directory scan stops validation, ownership traversal, or skeleton
    copying; an unreadable existing root cannot be classified as empty.
  - Emits one structured summary log line per locked run with `reason`, `mode`,
    `files_restored`, `duration_ms`, and `preserved_conflict` fields.
- pmssEnsureLingerAndDocker(string $user): void
  - Enables linger + rootless Docker wiring for the user.
  - `lingerEnabled` is an independent, default-off opt-in: when true, maintenance enables linger even if rootless Docker is disabled.
  - Skips and attempts `userDocker.php stop` when user config `dockerEnabled` is false (default true, but defaults false for Storage Box product payloads) or the effective RAM floor for Docker is below 245 MiB; an active linger opt-in is retained.
  - Rootless Docker `daemon.json` convergence refuses symlinked or non-regular config targets before writing. An existing config that cannot be read returns `read_failed` and is left intact, including when invalid JSON replacement is enabled. Changes are installed through a temporary file with mode 0600. For a populated Docker data-root, or one whose contents cannot be scanned, maintenance preserves the storage driver and containerd snapshotter settings. For an empty store on Debian 10/11 with `fuse-overlayfs` available, it disables Docker's containerd image store so the classic rootless graphdriver honours `storage-driver`. With the `bridge_mtu` policy (65520, ADR 0204; update maintenance sets it only when the installed `docker-ce` is 24 or later), it fills `default-network-opts.bridge."com.docker.network.driver.mtu"` when it is missing, in a file that exists or is written anyway; the MTU alone never creates the file, and `mtu` (the default bridge) is never set. Account values are kept, and a non-object value (a JSON list included) is left as it is, so only an explicit value opts out; a deleted key is filled again on the next run. Removing the policy does not remove keys already written. A config whose decoded form would not re-encode to the same JSON (for example a nested empty object that would become `[]`) is left untouched and returns `lossy_json`; a file that is exactly `{}` is filled normally.
- `scripts/util/userDocker.php USER ACTION`
  - `stop` and `restart` pass `XDG_RUNTIME_DIR` when using a user systemd unit; a disabled `dockerEnabled` policy uses `systemctl --user disable --now` so the unit does not remain enabled.
  - Root-context `start` and `restart` launch the non-systemd rootless daemon through the slice-aware service launcher; same-UID invocations remain direct.
  - `stop` signals the account's dockerd first and polls for up to 20 seconds before stopping its user unit, wrapper, and rootlesskit. A non-zero user-unit stop result is logged and the signal path continues. Remaining account-owned Docker PIDs receive SIGKILL only after the 30-second deadline, then process state is verified.
  - A failed or unknown process check, or surviving Docker PIDs, returns non-zero; `restart` does not continue into the start path after an unsuccessful stop.

Sub-handlers:
- pmssBuildUserContext(string $user, string $rutorrentIndexSha='', ?string &$reason=null): ?array → validates `/home/<user>` with `.rtorrent.rc`, `data`, and no `www-disabled`; returns context or null with an optional reject-reason slug.
- pmssUserConfigureHttp(array $ctx): void → configure lighttpd per-user (including php.ini `error_log` through the account file writer, preserving unrelated directives and comments; an existing root-owned regular entry retains its managed-writer fallback), reserve/adopt native media-stack ports through the shared port manager, refresh the PMSS-managed qBittorrent subset only when no same-UID `qbittorrent-nox` runs (or the preceding WebUI auth reconciler issued SIGKILL), refresh Deluge fleet safety limits, create `.tmp` and `.irssi` (config copied from skel as the account only after directory creation succeeds), and `www/recycle` with perms/ownership. A failed UID lookup defers the qBittorrent managed write; running clients are logged as deferred, so a client found running on every pass keeps its own values. The separate WebUI auth reconciler still runs first. Successful managed writes log changed section/key names only, including removals and listen-address fill; unchanged configs log nothing. Does not repair previously flattened php.ini files.

- pmssReadTorrentThrottle(string $username): ?int → reads a bounded, singly linked regular entry and accepts only a non-negative decimal within the PHP integer range; production also requires the opened entry to have the managed owner and an expected group.
- pmssIntegerSettingFileRead(string $path, callable $parser, int $default=0): int → reads a bounded, singly linked regular entry before passing its text to the setting parser; missing or invalid entries use the caller's default.
- pmssUserApplySkeletonFiles(array $ctx): void → copies fixed list of skel files and quota plugin files into user tree using `updateUserFile()`; force-refreshes legacy `~/www/index.php` copies missing the PHP 8.2 `frameData` initialization; deletes `~/www/phpXplorer`.
- pmssUserUpdateThemes(array $ctx): void → ensures named themes exist under `rutorrent/plugins/theme/themes/` (copied from skel), fixes ownership.
- pmssUserUpgradeRutorrent(array $ctx): void → if user’s ruTorrent index.html SHA != skeleton (and no existing backup), backups to `oldRutorrent-3`, copies fresh from skel, restores config, and either re-links the ADR-0041 durable share store or copies an unmigrated real share directory forward. Preservation failures abort that user’s maintenance before it can be marked refreshed; successful runs regenerate config and normalize ownership/modes.
- pmssUserMaintainRutorrentPhpCompatibility(array $ctx): void → applies idempotent compatibility patches to writable per-user ruTorrent PHP files. The throttle plugin's `MAX_SPEED` and previously zeroed pin calls converge to `327625*1024` bytes/s so named channels receive quota; its existing zero-rate guards preserve nonzero global rates. This restores the historical roughly 2.68 Gbit/s ceiling in each direction (ADR 0287).
- pmssUserMigrateRutorrentCompression(array $ctx): bool → bounded repair of existing
  `conf/config.php` only (ADRs 0036/0213). Reads at most 1 MiB from a safe,
  single-link regular file; never includes account PHP. A single real `// for php`
  comment anchors the additive switch; existing compression-policy mentions win.
  Preserves customised values and owner/group/mode through the atomic writer;
  root-owned files use the reserved-block-capable root stage. Refuses unsupported
  metadata and unknown layouts rather than regenerating. Missing files and dry
  runs are no-ops; refused reads/writes return false and log without config data.
  `access.ini` is never read or written. Compression still requires zlib and client
  negotiation and does not guarantee every plugin response fits 64 KiB.
- pmssUserEnsurePlugins(array $ctx): void → removes deprecated `cpuload`, ensures `unpack` plugin exists and has proper perms, removes legacy `retrackers.dat`, and creates torrents/RSS settings dirs.
  - The `users/rutorrent.php` include loads account execution/staging, asset repair,
    tree upgrade and ordered compatibility edits from `rutorrentAccount.php`,
    `rutorrentAssets.php`, `rutorrentUpgrade.php` and `rutorrentCompatibility.php`
    (ADR 0351). Handler order, per-patch writes and upgrade failure boundaries stay
    unchanged; the RPC compatibility catalog retains its separate byte snapshot.
- pmssUserRefreshPermissions(array $ctx): void
  - Runs `userPermissions.php` with optional `ionice -c3` wrapper when available.
  - Applies a per-user timeout by temporarily setting `PMSS_COMMAND_TIMEOUT` for that command only. The base is `PMSS_USER_PERMISSIONS_TIMEOUT` (default 900s); `pmssUserPermissionsDeadline()` (`users/permissionsBudget.php`, ADR 0405) adds 5 ms per entry of the account's `repquota -u -n /home` inode count, never above 86400 s unless the base is higher; an unknown count keeps the base, and the count is logged to the account log.
  - Throws `RuntimeException` when permission refresh times out so caller can skip that user and continue the queue. The skipped account still gets its lighttpd instance check (`pmssUserMaintenanceLighttpdCheckAfterAbort()`) before the exception reaches the queue.
  - The pass after a web-root restore (`pmssUserReconcileWebRoot()`, third argument `$updateFlow` true only from `pmssUpdateUserEnvironment()`) runs under the same size-derived deadline, with the effective `PMSS_COMMAND_TIMEOUT` as its base, or the 1200 s command default when that is 0 (a host with a leftover `PMSS_COMMAND_TIMEOUT=0` is not unbounded). The cron GUI watchdog calls it without the flag and keeps the plain command deadline.
  - Seeds absent `~/.rtorrent.rc.custom` files and refreshes known legacy hashes from skel through the atomic user-file writer (customer ownership, mode `0640`). Preserves customized files, symlinks and non-regular targets; dry runs leave files untouched.
- pmssUserPatchWritableFile(string $path, callable $patcher): void
  - Reads an existing writable tenant file, applies the content transformer, and
    atomically replaces changed content while preserving existing mode and
    ownership metadata.
  - Unsafe, missing, empty, or unchanged files are ignored; failed replacement
    leaves the previous file in place.
  - Only changed string results are published, including an empty replacement;
    non-string transformer results are ignored without conversion. Boundary
    throwables propagate unchanged. `UserWritablePatchBoundarySafetyTest` covers
    read refusal, transformation and publication failures with intercepted I/O.
- pmssUserPatchWritableStrings(string $path, array $replacements): void
  - Applies literal replacement rows in order through the same guarded writer.
    When patched text contains legacy text, complete patched spans are protected
    before replacing the gaps, including matches overlapping a protected span.
    No temporary marker is inserted into account content. Empty search strings
    do nothing; empty replacements delete matching text. Unchanged results do
    not publish. The catalog's reruns preserve account edits and avoid writes.

---

## Web Stack & System Prep

- Account-file replacement, certificate flags and streamed web-root installation
  share `pmssShellStdinStageCommand()` in `runtime/commandShell.php` for temporary
  creation, EXIT cleanup, exact stdin byte counts and caller-formatted octal modes.
  Callers retain path/owner checks and publication guards. `lighttpd/accountPath.php`
  loads that module and retains `pmssAccountPathShellCommand()` through the same include;
  command bytes, stdin delivery, account isolation and diagnostics stay unchanged.

- `pmssReplaceUserFilePreservingMetadata()` in `lighttpd/userFileReplace.php`
  preserves existing file mode/uid/gid. For a missing file outside managed homes,
  a root caller uses the parent directory's uid/gid with the requested fallback
  mode; unreadable parent metadata retains the previous ownership fallback.
  Managed-home creation continues through the account writer. Ownership changes
  use the staged open inode and must succeed before publication. Port markers
  retain their 0640 fallback; no world-readable mode is required for owner access.
  `UserFileOwnershipFallbackTest` covers this policy with intercepted operations
  on the testing machine.

- Required-service recovery in `scripts/lib/update/services/systemd/recovery.php`
  attempts update-lock release even when descriptor-environment inspection or
  restoration throws. Restoration still precedes release while the lock is held;
  absent and empty prior values remain distinct. Lone throwables propagate
  unchanged, and combined faults follow PHP's `finally` precedence. Service
  selection, start commands, early returns and skip diagnostics retain ADR 0257's
  behavior. `RequiredServicesLockCleanupSafetyTest` covers these lifetimes with
  memory streams and inert service/environment operations on the testing machine.

- `scripts/lib/update/systemPrep.php` remains the definition-only system preparation
  include. Temporary-mount policy, boot-tuning installation, locale/timezone
  convergence and root-shell defaults live in `systemPrep/tempMount.php`,
  `bootTuning.php`, `locale.php` and `shellDefaults.php` (ADR 0267).
  Boot templates share one ordered artifact list: preflight both, read both,
  publish both, then evaluate the systemd action gate. Locale defaults retain
  case-insensitive last-assignment precedence and literal quoted values.
  Existing public signatures, messages, command bytes and fail-soft behavior remain.

- Managed lighttpd proxies retain `scripts/lib/lighttpd/proxyFragments.php` as
  their include and publication boundary. `proxyRoutes.php` selects and frames
  routes, `proxyRule.php` renders conditionals, and `proxyPorts.php` adopts or
  allocates ports (ADR 0263). Public helpers, fragment bytes, catalog policy,
  legacy aliases, sibling-conflict refusal/yield behavior, 1024–65500 port
  bounds and 0640 writes retain their contracts. Redirects precede homogeneous
  proxy rules; unknown catalog names still return an empty fragment.

- pmssConfigureWebStack(): void
  - Disables/stops system lighttpd; limits lingering `lighttpd` and `php-cgi` cleanup to the effective UIDs of `root` and `www-data`, preserving tenant processes and the existing low-space stop guard. Missing service accounts skip their cleanup.
  - Enables nginx, regenerates all per-user nginx configs from the freshly staged templates without restarting nginx, and hardens `/home` perms.
  - A final nginx config refresh and validated reload runs later in `scripts/util/update-step2.php` after app installers finish.
  - Phase-2 decomposition also has source-layout characterization:
    `UpdateCompressionCharacterizationTest::testInlineHelperCompressionContractsStayLocal()`
    requires the lighttpd permission-adjustment and MediaArea bootstrap-cleanup
    blocks directly in `scripts/util/update-step2.php`. A behavior-equivalent
    move of those blocks still changes this tested contract. The mode-3 survey
    left them in place because that test is in the run's cooling period.
    Runtime LOC delta 0; concepts delta 0; no new behavior lock was added and
    the simplification objective remains unmet. This is a survey result, not
    evidence that other phase-2 decompositions are impossible.

- pmssApplyRuntimeTemplates(): void
  - Installs `rc.local`, systemd `system.conf`, `sshd_config`, and the
    `ssh.service` starvation-resistance drop-in from templates; converges
    `AuthorizedKeysFile` if the template leaves it commented; sets perms and
    ownership; reexecs/reloads systemd as needed and restarts sshd; runs
    rc.local.
  - SSH OOM isolation (#901, ADR 0023): the drop-in omits `OOMScoreAdjust` so
    OpenSSH can protect the listener at `-1000` and restore new sessions to `0`.
    Changed drop-in content triggers a restart only after successful SSH syntax
    validation. Every update also repairs inherited `-1000` on the updater and
    processes in user slices or with real UID >= 1000; root system services retain
    their scores. Other scores stay intact; dry runs skip the repair.
    Host acceptance requires checking the listener and a new SSH workload's
    `/proc/<pid>/oom_score_adj`, then verifying OOM recovery inside the account cap.

- pmssApplyJournaldLimits(?callable $logger=null): void
  - Renders `/etc/systemd/journald.conf.d/pmss-limits.conf` from template;
    sizes caps based on root filesystem; restarts systemd-journald.

- pmssApplyRemoteLogging(?callable $logger=null): void
  - Deploys `/etc/rsyslog.d/50-pmss-remote.conf` from template if
    `/etc/seedbox/config/logging.conf` exists and enables remote logging;
    uses imjournal for systemd compatibility; restarts rsyslog.
    Best-effort only (never fatal); disabled by default.

- pmssEnsureCgroupsConfigured(?callable $logger=null): void → on cgroup v1, ensures `/sys/fs/cgroup` is present in `/etc/fstab` through the managed fstab reader/writer (regular-file guard + backup) and only mounts after a successful new entry; attempts to raise root slice PID limit. On cgroup v2, leaves fstab untouched.

- pmssCgroupPolicyLoad(?string $configDir=null): array → loads the shipped `cgroup.policy.php` only; a non-array return yields `[]`. No host-local file is read (ADR 0233). Existing consumer validation still applies.

- pmssUserSliceMemswTarget(string $systemdValue): ?int → rejects NUL bytes before
  trimming, returning the existing null unavailable-target result. Valid positive
  decimal bounds retain the 18-digit limit and surrounding-whitespace handling;
  `infinity` remains -1. This guard also applies to direct callers independently
  of the shared systemd capture validation. `UserSliceMemswInputSafetyTest` covers
  raw values and applier refusal before usage reads or writes on the testing machine.

- pmssUserSliceMemswAnonPlusSwap(string $memoryStat): int → sums the cgroup v1
  anonymous, shared-memory and swap counters, saturating at `PHP_INT_MAX` before
  addition can overflow. Oversized usage retains ADR 0298's existing refusal to
  lower memsw below usage; representable sums, missing-field defaults, diagnostics
  and write ordering remain unchanged. `UserSliceMemswTest` covers the boundaries.
  NUL-containing observations use the same saturation value before row matching,
  so corrupt counters cannot disappear as missing fields and authorize lowering.
  A present counter's first row must contain one space and unsigned decimal
  digits only; missing values, signs, numeric suffixes and malformed whitespace
  saturate instead of being skipped in favor of zero or a later duplicate.
  Missing counters, unrelated fields and the first of valid duplicates retain
  their existing interpretation.
  Raising, infinity rollback and already-converged limits retain their existing
  plans. `UserSliceMemswUsageInputSafetyTest` covers parsing and isolated cron
  refusal, including dry runs, on the testing machine.
  The cron retains a failed `memory.stat` read as saturated usage instead of
  casting it to the parser's empty-string zero default. It therefore cannot
  authorize lowering memsw; raises, infinity rollback and convergence remain
  available. Successful reads, including empty strings, keep their existing
  interpretation. The same fixture checks live and dry-run write ordering and
  output with all host I/O intercepted; no sysfs writes run on the devbox.

- pmssUserSliceMemswWrite(string $file, string $value): bool → after a thrown
  reap, terminates and reaps the child only while its handle remains open, using
  the shared process cleanup helper. An already-reaped child is left alone.
  Normal command bytes, writes, stdin closure, results and timeout stay unchanged;
  combined cleanup faults retain PHP's `finally` precedence.
  `UserSliceMemswProcessCleanupSafetyTest` covers exceptions and errors with memory
  streams on the testing machine; no live sysfs writes run on the devbox.

- pmssUserSliceMemswPlan(int $target, int $memory, int $memsw, int $anonPlusSwap, int $swapHeadroom = 0): array →
  the memory limit goes to `$target` and the memsw limit to `$target` plus `$swapHeadroom` (ADR 0373); an
  unlimited target keeps both unlimited, a headroom of 0 (the default argument) is ADR 0298's equal limits
  with unchanged plans and note text, and a negative headroom counts as 0. The memsw limit is written first
  when the current memory limit fits under the new memsw limit and memory first otherwise, so the kernel's
  rule (memory limit never above memsw limit) holds after every write. A memsw limit below what the tenants
  hold as anonymous memory, shared memory and swap is still not written. A sum past the kernel's no-limit
  value is no limit. `UserSliceSwapHeadroomTest` replays every write order against that kernel rule.

- pmssUserSliceSwapPercentParse(?string $raw): array →
  `['percent' => int, 'note' => ?string]` from the text of `/etc/seedbox/config/userSliceSwapPercent`
  (per-host configuration, ADR 0373, ADR 0272). Absent or blank is 50; one unsigned whole number from 0 to
  100 is itself; above 100 is 100 with a note; anything else (signs, decimals, suffixes, NUL bytes,
  overflow) is 50 with a note that does not echo the text.

- pmssUserSliceSwapHeadroomBytes(int $swapTotalBytes, int $percent): int → the percentage of the swap total
  rounded down to whole MiB (page aligned, so the cron finds its own limit unchanged on rerun); never above
  the total, with the percentage clamped to 0-100 and no integer overflow at the largest total.

- pmssUserSliceSwapHeadroomRead(?string $percentPath = null, ?string $meminfoPath = null): array →
  `['bytes', 'percent', 'swapTotal', 'note']` from the percentage file (read bounded to 64 bytes, a regular
  file only; paths overridable with `PMSS_USER_SLICE_SWAP_PERCENT_PATH` and `PMSS_USER_SLICE_SWAP_MEMINFO_PATH`
  for tests) and `SwapTotal` in `/proc/meminfo`. A missing swap total is no swap and no headroom.
  `scripts/cron/cgroupUserSliceMemswApply.php` passes `bytes` to the plan and logs a headroom line before a write.

- pmssMemswHeadroomMiB(int $ramMiB, int $swapTotalMiB, $override, array $policy): ?int → the per-account swap
  headroom above the RAM limit in MiB, null for no bound (ADR 0394): `min(swap, clamp(floor, RAM / divider, ceiling))`
  by default, the account's own `swapMaxMiB` (a whole number, capped by the installed swap, 0 is RAM only) or null for
  `infinity`; an invalid override or a broken policy value (divider below 1, ceiling below floor) is the default, never
  unlimited and never a division by zero.
- pmssMemswNextBytes(int $targetBytes, int $prevBytes, int $usageBytes): int → the down-only ratchet of one account's
  memory+swap limit: `max(target, min(previous, usage rounded up to a page + 4 MiB))`. A value is never written below
  what the account holds and rises only when the target rises; an unlimited target is unlimited.
- pmssMemswPolicyResolve(array $policy) / pmssMemswHostPolicyRead(string $configDir, int $ownerUid = 0): array → the
  four swap policy keys of `cgroup.policy.php` and the per-server override files of the same names (small, regular,
  root-owned, one value each); an invalid or unsafe value is reported (`memsw.policy_invalid`) and the shipped value
  applies. `pmssMemswRunAccounts(array $opts, array $deps): int` runs one account pass (`dryRun`, `unlimit`, `user`)
  and emits one `memsw.run` summary; `scripts/cron/cgroupAccountMemswApply.php` is its only caller and never writes
  `user.slice`. `pmssMemswWriteBytes` writes through the timeout-bounded sysfs writer and confirms by reading back.

- pmssEnsureSystemdSlices(?callable $logger=null): void → writes user slice override template to `/etc/systemd/system/user-.slice.d/15-pmss.conf` (never vendor paths), resolves the `/home` backing device for optional `IODeviceLatencyTargetSec` rendering from `cgroup.policy.php` on cgroup v2 hosts, optionally installs user manager `LimitNOFILE` drop-in at `/etc/systemd/system/user@.service.d/20-pmss-limits.conf` from `cgroup.policy.php` (`limitNoFileSoft`/`limitNoFileHard`), installs per-user log namespace drop-in at `/etc/systemd/system/user@.service.d/30-pmss-log-namespace.conf` (`LogNamespace=user-%i`), then runs `daemon-reload`. A failed template read warns and leaves the existing slice drop-in untouched.

- pmssConfigureTempMountNoexec(?callable $logger=null): void → when `PMSS_HARDEN_TMP_NOEXEC` is enabled, ensures `/tmp` and `/dev/shm` fstab entries include `noexec,nosuid,nodev`, and remounts when mounted; warns on missing mounts, unreadable fstab, or unsafe override paths.
- pmssConfigureTempTmpfsMount(?callable $logger=null): void → when `PMSS_HARDEN_TMP_TMPFS` is enabled, ensures `/tmp` has a tmpfs entry in `/etc/fstab` with `noexec,nosuid,nodev,size=<size>`, updates options if already present, and mounts/remounts `/tmp` when needed. Size defaults to `2G` and can be overridden via `PMSS_TMPFS_TMP_SIZE`; unsafe override paths are rejected through the same fail-soft warning path.

- pmssResetCorePermissions(): void → `chmod -R 755 /etc/seedbox` and `chmod -R 750 /scripts`.

- pmssEnsureLocaleBaseline(): void → ensures `en_US.UTF-8` base locale (including `LC_TIME`), sets system timezone to `Europe/Helsinki`, and calls `Motd::motdGenerate()`.

- pmssMotdNetworkIp(string $host): string → MOTD address from the `src` field of `ip -o route get 1` when it is valid non-loopback IPv4; otherwise retains `gethostbyname($host)`. Reads network state only; does not modify `/etc/hosts` (ADR 0029).

- pmssConfigureTempDiskBackedMount(?callable $logger=null, ?int $distroVersion=null): void → on Debian 13+ masks `tmp.mount` so `/tmp` stays disk-backed by default; earlier releases are left unchanged and explicit PMSS tmpfs hardening remains opt-in.
- pmssNetconsoleConfigure(callable $logger, ?callable $runner=null): void → when `/etc/seedbox/config/netconsole` contains a valid kernel `netconsole=` spec and the target MAC is reachable, writes `/etc/modprobe.d/netconsole.conf`, enables module autoload, and reloads `netconsole`.
- pmssEnsureBootTuning(?callable $logger=null): void → installs `/usr/local/sbin/pmss-boot-tuning.sh` and `/etc/systemd/system/pmss-boot-tuning.service` from templates, replaces `%%PMSS_BOOT_TUNING_SCRIPT%%`, enables/starts the unit, records `/etc/seedbox/config/hardware.json` when the boot script runs, and skips systemd actions in test/dry-run or when systemd is unavailable.
- pmssEnsureBootDefaults(?callable $logger=null, ?string $fstabPath=null, ?string $grubPath=null, ?string $grubOption=null, ?array $extraGrubOptions=null, ?array $extraGrubSettings=null): void → enforces `/proc` `hidepid=2`, ensures required grub cmdline options, and optionally pins explicit grub settings such as serial-console directives.
  - When `bpf` is inactive and the running kernel's `/boot/config-*` declares
    `CONFIG_BPF_LSM=y` with a valid `CONFIG_LSM`, converges one `lsm=` option in
    `GRUB_CMDLINE_LINUX_DEFAULT`. Keeps explicit LSM selection priority, adds
    missing build defaults and `bpf`, and preserves other kernel options.
    Active `bpf`, unreadable/malformed observations or non-literal GRUB
    assignments leave LSM options unchanged. `PMSS_SECURITY_LSM_PATH` overrides
    the active-list observation for fixtures, as in the BPF loader.
    Managed persistence must succeed before `update-grub`; a reboot activates
    the change (ADR 0323). No loader validation or credential policy changes.
- pmssVerifyDistUpgradeBootReadiness(?string $mdstatPath=null, ?string $grubConfigPath=null, ?string $mdadmConfigPath=null, ?string $initramfsMdadmPath=null): void → non-fatal post-upgrade boot checks (RAID degradation markers, grub config presence/size, mdadm ARRAY entries, BOOT_DEGRADED flag) with warning logs for operator follow-up before reboot.
- pmssDistUpgradeRunLockedCommand(string $command, string $lockMessage, bool $inheritTty=false): ?int → waits for the dpkg locks (null when they never clear), then runs one dist-upgrade apt/dpkg step with its own deadline: `PMSS_DIST_UPGRADE_APT_TIMEOUT` (default 7200s, 0 = none) set as `PMSS_COMMAND_TIMEOUT` for that command only and restored afterwards, so a slow step is not killed mid-unpack at the 1200s default (ADR 0035 keeps one shared default; this is a caller-level deadline like `userTransfer.php`).

- pmssConfigureRootShellDefaults(?callable $logger=null, ?string $bashrc=null): void → ensures `/root/.bashrc` (or an explicit test target) contains `alias ls=...` and `PATH=$PATH:/scripts`; rejects symlink/non-regular targets, preserves existing metadata, and warns without reporting success when reading or atomic replacement fails.

- pmssStopDisableMaskSeedboxSystemServices(): void → stops/disables/masks system-wide daemons that must never run on seedbox hosts (e.g. lighttpd, deluged/deluge-web, transmission-daemon, redis-server, memcached, rpcbind/nfs-kernel-server, smbd, exim4, docker.service), then purges exim4 packages and stale exim spool files. Fail-soft; safe when units are missing.
- pmssEnsureSystemdServicesGuardBootUnit(): void → installs/enables `pmss-systemd-services-guard.service` so the systemd hardening guard runs early at boot (before basic.target).

- pmssInstallMediaInfo(string $lsbCodename, ?callable $logger=null): void → installs mediainfo with retry; logs version or warns on failure.

Bootstrap helpers from install-time env (Phase 2):
- pmssEnvFlagEnabled(string $name): bool → considers '', '0', 'false', 'no' as false.
- pmssApplyHostnameConfig(?callable $logger=null): void → honors `PMSS_SKIP_HOSTNAME`; applies `PMSS_HOSTNAME` via hostnamectl or hostname; writes `/etc/hostname`.
- pmssConfigureQuotaMount(?callable $logger=null): void → honors `PMSS_SKIP_QUOTA`; updates fstab quota options for `PMSS_QUOTA_MOUNT` (default `/home`) and remounts unless journaled quota is already active on the live mount. This lets first installs mount with quota options before `quotacheck` creates `aquota.*`.
  - When active journaled quota blocks the remount, compares the fstab journal `commit=` interval with `/proc/mounts` (`PMSS_PROC_MOUNTS_PATH` in tests). A missing or different live interval warns that the configured interval is pending until the next mount/boot; unavailable mount data warns that the live interval cannot be verified. Matching intervals produce no pending warning. This check never changes live mount or quota state.
- pmssEnsureQuotaOptions(string $mountPoint, array $requiredOptions=null, ?callable $logger=null): void → ensures quota options present on the `/etc/fstab` line; writes backup + updated file.
- quotaFix runs `quotacheck` only after a successful `quotaoff`, or, when `quotaoff` fails, only if `quotaon -p /home` exits 0 and reports every declared type off; that recovery recounts `/home` per type and adds `-cb` only for a quota file whose header quotacheck rejects (ADR 0159).
- quotaFix's final `/home` check compares declared user/group quota types in fstab with `quotaon -p /home`'s enabled-type count. A shortfall logs a specific warning without changing quotaFix's exit status; no declared quota types produce no query or warning.
- update-step2 runs `quotaFix.php` only when `pmssQuotaHomeRecalculationNeeded()` (evaluated before the quota-mount remount) is true: the completion stamp `<state dir>/quota-recalculation.complete` is missing, fewer `/home` quota types are on than fstab declares, `/home` declares none, or fstab cannot be read (ADR 0140). quotaFix removes the stamp before quotaoff and writes it only after a clean run with every declared type on. Run directly, quotaFix always runs the cycle.
- `pmssQuotaHomeRecalculationInvalidate()` records observed enforcement loss by removing that same stamp (ADR 0140, #1453). It requires an existing stamp, positive declared-type count, a successful bounded mountpoint probe, and a conclusive quota enabled-count shortfall. Unlike update eligibility, unreadable fstab, a missing `/home` entry or zero declared types cannot invalidate the stamp. Missing stamps avoid all probes. Unknown/failed probes preserve the stamp and log; failed unlink logs without claiming success. A changed stamp observed before unlink is preserved. Healthy-host update skips and quotaFix's completion rules remain unchanged.
- Observation is not a recount scheduler: correction waits for a later update. #970's separate retry outside the 1200-second update-step deadline is still needed for hosts where recounts repeatedly time out; it should consume the same missing stamp. Historical drift with quota already on, off intervals between samples or while cron/PMSS is stopped, unmounted-only observations and drift while quota stays on are not repaired. quotaFix still has no rebuilding-array gate, and triggered recounts retain the lost-limit race. See ADR 0140's #1453 amendment for boot, count and concurrency limits.
- A quotaFix run cut short after `quotaoff` (the update step's deadline sends SIGTERM, then SIGKILL after 5 s; or a fatal error) runs `pmssQuotaFixEnforcementRestore()` on its way out: stale `aquota*new` files are removed and `quotaon -av` re-enables quota with the previous, unrecounted usage. It writes no completion stamp, so the next update recalculates (ADR 0140). A SIGKILL that arrives first, or a host without pcntl for the signal path, leaves quota off until that update.
- The daily quota snapshot retains `repquota_failed` in its private data log. When the target fstab entry declares journaled quotas, the same failure also emits `###PMSS_QUOTA_ALERT` to the cron log and exits non-zero. Other snapshot warnings retain their previous exit status.

---

## Networking

`setupNetwork.php` keeps the load → uplink → monitoring → forwarding → firewall →
FireQOS sequence. `network/setup.php` resolves one uplink and builds the ordered
filter/NAT pair directly, without separate chain staging lists. The stable
`network/iptables.php` include loads rule parsing/validation from `rules.php` and
owner-match/helper discovery from `monitoring.php`; command execution, logging,
restore-file lifetime, and fallback remain in the facade (ADR 0179). Default
rule bytes, diagnostics, stdout, exit status, and validation are preserved.

- pmssEnsureNetworkTemplate(?callable $logger=null, ?callable $routeReader=null): void → writes default PHP array config to `/etc/seedbox/config/network` when missing (first safe non-tunnel default-route interface, falling back to eth0; speed=1000 and throttle defaults). Existing config is not rewritten. A template missing `##INTERFACE##` warns and is not installed.
- pmssApplyNetworkConfig(): void → runs `/scripts/util/setupNetwork.php` to render/apply FireQOS config.

- detectPrimaryInterface(): string → from config or `ip route` default iface (fallback `eth0`).
- getLinkSpeed(string $iface): int → from config or `ethtool <iface>` (fallback 1000 Mbps).

FireQOS helpers:
- networkLoadConfig()/networkLoadLocalnets(): array → load active net config and localnets, with defaults and env overrides (`PMSS_NETWORK_CONFIG`, `PMSS_LOCALNET_FILE`).
- networkBuildFireqosConfig(array $networkConfig, array $users, array $localnets): string → render FireQOS template with per-user classes and localnets matches; optional per-user cap via `/var/run/pmss/trafficLimits/<user>.enabled`.
- FireQOS UID output and the cap in the root `/var/run/pmss/trafficLimits/<user>.enabled` marker must fit a PHP integer before rendering. Invalid UIDs are skipped; an empty or invalid marker cap uses the configured fallback cap. An unrepresentable cap in the installed config returns an unknown rendered state so the existing convergence check can retry.
- networkApplyFireqos(string $config): bool → writes `/etc/seedbox/config/fireqos.conf` (`0640 root:root`, because it names every account; the permission sweep keeps that mode), restricts FireQOS's own state folder (`/usr/local/var/run/fireqos`) to `0750` and starts FireQOS; logs to `/var/log/pmss/fireqos.log`. On a failed start it moves the file to `fireqos.conf.failed` and returns false, so the hourly converge in `trafficLimits.php` retries; `setupNetwork.php` exits with the result.

iptables helpers:
- iptablesRun(string $rule): void → run single rule; logs error to `/var/log/pmss/iptables.log` on failure.
- iptablesParseMonitoring(string $raw): array → returns list of rule strings, stripping `/sbin/iptables` prefixes and ignoring flushes.
- iptablesApplyAtomically(array $filterCommands, array $natCommands): bool → builds an `iptables-restore` script and applies in one shot.
  - Its canonical `networkApplyIptablesAtomically()` helper requires a complete
    temporary-file write before invoking restore; failed or short writes return
    `false` through the existing write-error log path. Best-effort removal of the
    private temporary file runs in `finally`, including when writing, logging, or command execution
    throws. Exceptions propagate unchanged; successful rule bytes and command
    results retain their existing contract.
- iptablesApplyFallback(array $filterCommands, array $natCommands, array $replacements): void → applies rules one-by-one as a fallback.

---

## Resource Statistics

- `pmssBlockDeviceLeaves()` requires nonempty, NUL-free string observations
  before parsing partition matches, slave entries or canonical partition paths.
  Malformed observations mark topology incomplete without invoking conversion
  hooks or probing a derived device. Valid sibling leaves remain available;
  traversal order, deduplication, depth limits and caller fallback policy stay
  unchanged. `BlockDeviceLeavesObservationSafetyTest` intercepts filesystem
  boundaries; tests run on the testing machine, with changed-file PHP lint here.
  Partition matches must spell the requested root, one parent component, the
  requested partition name and `/partition` suffix exactly; slave entries must
  be direct children of the current node's `/slaves/` directory. Unrelated or
  malformed scopes mark topology incomplete before derived probes or visits,
  retaining valid siblings and literal root spelling.
  `BlockDeviceLeavesDiscoveryScopeSafetyTest` covers these acquisition boundaries.

- `pmssBlockDeviceLeaves()` retains its injected globber and unsuppressed default
  `'glob'` callable. The five suppressed callbacks in cgroup policy, read-IOPS
  storage classification, scheduler drift, iostat discovery and resource device
  keys also carry caller namespace scope. `DiskIostatTest` and
  `CgroupPolicyHomeBfqTest` inject failed slave scans through caller-local `glob()`
  shims; a later extraction must preserve those fault observations at the shared
  helper boundary. Replacing the callbacks with a global helper alone bypasses
  the shims. This records the consolidation prerequisite without changing probes.

- Monthly IOPS enforcement reads the resource writer's root-owned cache at
  `/var/run/pmss/resourceStats/<user>`, honoring `PMSS_RUNTIME_DIR` through
  `pmssRuntimeDir()`. Limit settings and enforcement markers retain their
  `/etc/seedbox/runtime` default. `IopsLimitUsagePathTest` covers both defaults,
  runtime overrides and the enforcement threshold without host reads or writes.
  `pmssReadUserMonthlyIopsUsage()` checks each counter and its `raw` container
  before reading the requested window (`month` by default; the enforcer reads
  `week` through `pmssIopsBudgetUsage()` and scales it to 30 days, ADR 0325); malformed containers contribute zero through the
  existing invalid-value fallback while an independent valid counter survives.
  Valid values, sentinel ceilings and rounding after addition stay unchanged.
  `IopsLimitInputSafetyTest` covers these serialized-cache boundaries.

- The host-pressure payload in `systemStats/hostPressure.php` rejects non-scalar
  PSI containers before string conversion. Arrays, objects and resources yield
  the existing `null` metric without warnings or object conversion hooks;
  valid scalars, independent latency projection and payload order are unchanged.
  `SystemStatsHostPressureInputSafetyTest` covers this boundary without probes.

- `pmssStorageHealthSnapshotRaid()` discovers arrays through mdstat, then runs a
  read-only, C-locale `mdadm --detail` probe per redundant array with the shared 30-second
  process-group deadline and per-array probe lock. `write_intent_bitmap` is
  `true` (present), `false` (absent), or `null` (not applicable to RAID0, probe
  failed or output incomplete). RAID0 has no redundancy to resync: it receives
  no detail probe or bitmap finding and retains its mdstat-derived status.
  Absence adds `no_write_intent_bitmap`; unknown adds `write_intent_bitmap_unknown`.
  Both warn with an explanatory `message` in JSONL and the operator table;
  existing degradation still fails. Bitmap warnings alone do not claim current
  performance loss or produce a customer degradation notice (ADR 0265).
  NUL-containing raw mdstat observations return the existing empty snapshot before
  parsing or probing. `pmssStorageHealthHomeArrayResolve()` rejects NUL bytes in
  any raw mount-table row before normalization or selecting `/home`, returning
  its existing `null` unavailable result. Valid whitespace, CRLF, array payloads,
  probe commands and bitmap findings retain their contracts.
  Home-array read, canonical-lookup and matcher throwables propagate as the
  original object and stop subsequent observations, including independently
  armed later faults. Rejected paths, tables, rows and canonical observations
  return `null` before those later boundaries.
  `StorageHealthHomeArrayMatcherSafetyTest` covers both throwable families and
  exact event prefixes with intercepted filesystem reads and lookups; runtime
  behavior is unchanged, and execution stays on the testing machine.
  RAID parsers require array captures with string fields before consuming bitmap,
  member, array-header or activity matches. Malformed captures retain unknown
  bitmap/member state or omit the affected header/activity; existing degradation
  remains intact. Missing members still prove degradation when counts are unusable.
  Valid payload order and duplicate activity flags remain unchanged.
  `StorageHealthRaidCaptureSafetyTest` covers these boundaries without host I/O;
  execution stays on the testing machine, with changed-file PHP syntax checks here.

- Live-statistics text counters in `scripts/lib/liveStats.php` must fit PHP integers
  before conversion. Oversized CPU ticks or their sum, memory KiB-to-byte
  conversions, and network byte counters return the existing `null` node result;
  oversized traffic-log counters return zero. Valid counters retain their field
  order, integer types, guest-tick exclusion, freshness and duplicate-line rules.
  `LiveStatsCounterSafetyTest` covers overflow and accepted boundaries without I/O.
- Live-statistics proc parsing requires complete numeric CPU and selected-interface
  rows and complete `kB` memory rows. Malformed tokens, trailing junk and counters
  split across lines return the existing `null` result. Valid space/tab separation,
  CRLF, final rows without newlines, older short CPU layouts and ignored numeric
  fields retain their results, including oversized uncounted fields (ADR 0126).
  `LiveStatsObservationInputSafetyTest` covers these boundaries without host I/O;
  execution belongs on the testing machine.
- Live-statistics node samples require native integer snapshot fields before
  arithmetic or copying memory values. Missing, malformed or negative cumulative
  counters, negative memory totals and unusable previous timestamps return `null`;
  unusable optional steal counters omit only `cs`. Valid payloads, signed memory
  usage, reset handling and interval limits retain their behavior (ADR 0126).
  `LiveStatsNodeSampleSafetyTest` covers saved-JSON types and integer boundaries
  without host I/O; execution belongs on the testing machine.
- Live-statistics tail and ring readers reject empty or NUL-containing paths
  before filesystem access, retaining their `null` and `[]` unavailable results.
  Tail reads require a nonnegative native integer file size before seeking;
  unusable metadata skips seeking and reading while still closing the stream.
  Valid offsets, the 1024-byte cap, partial-line handling and ring payloads stay
  unchanged. `LiveStatsReadBoundarySafetyTest` covers these boundaries with
  intercepted I/O and memory streams; execution belongs on the testing machine.
- `pmssStatsCollect()` checks that persisted `memory` metrics are arrays before
  reading `current`. Malformed containers, including serialized object placeholders,
  use the existing cgroup/null fallback; valid numeric conversions, payload fields
  and the returned raw resource data remain unchanged. `PmssStatsResourceSafetyTest`
  covers these boundaries on the testing machine.
- Host-statistics load and aggregate CPU parsers reject NUL bytes before
  whitespace normalization, retaining `na,na,na` and empty-counter fallbacks.
  Top-memory and diskstats parsers skip NUL-containing rows while preserving
  valid sibling rows. Ordinary whitespace, zero counters, ignored per-core rows,
  metric ordering and formatted output retain their existing behavior;
  `SystemStatsCollectTest` covers raw rejection and accepted inputs.
- `pmssReadSystemdProperties()` accepts properties only after a successful
  `systemctl show` exit. Failed execution or a nonzero exit discards any partial
  stdout and returns the requested keys with empty values. Successful queries
  retain requested-key filtering, last-value precedence and whitespace handling;
  integer-property readers retain their existing missing-value result.
- Systemd integer and CPU-quota projections reject array, object and resource
  property values before string conversion, returning their existing `null`
  unavailable result. Malformed optional counters cannot use a default, and a
  malformed direct quota cannot select its fallback. Scalar conversions,
  missing/null defaults and valid direct-quota precedence remain unchanged.
- Monitoring projections retain iostat column precedence and the last Certbot marker's excerpt bounds.
- `diskIostat/sample.php` shares final-report selection through
  `pmssDiskIostatLatestReport()`. Disk projection throws for a missing Device
  header or group row, preserves textual values, defaults missing columns to
  `'0'`, and keeps legacy column-name fallbacks. CPU projection requires all six
  named percentages in the final report; malformed or missing values leave all
  four CPU metrics null. A valid busy sum above 100 leaves only busy null.
  Sharing selection does not make these projection failure policies equivalent.
- `pmssDiskIostatReadContention()` rejects NUL bytes anywhere in its raw stat and
  mdstat records before selecting a blocked-task count or RAID activity result.
  The affected metric retains its unavailable `null` fallback independently of
  valid sibling observations. Valid counters, first-match selection, idle RAID
  results and field ordering remain unchanged; `DiskIostatContentionTest` covers
  these boundaries on the testing machine.
- Media-stack overall status derives from published app states: failed precedes stopped/degraded; off apps stay healthy.
- Cgroup-v1 billing and performance collectors share `resources/v1.php` acquisition
  (ADR 0161). Their projections retain field order, integer types, zero counters,
  and missing-source omission. Billing requests only its source fields, prefers
  hierarchical memory totals, and records IO bytes, ops, and source atomically.
  Telemetry retains local memory counters and available IO bytes even when ops
  are absent. Both choose ops from each direction's bytes accounting family; a valid zero
  hierarchical total takes precedence over a nonzero local value.
- Cgroup-v1 blkio rows require representable unsigned major/minor device IDs in
  both scoped and unscoped reads. Unrepresentable IDs use the existing row-omission
  path, preserving valid neighbours, BFQ/throttle selection and billing's atomic
  IO group. Leading zeroes and representable boundaries remain accepted.
- Cgroup-v1 IO bytes and operations use the matching family's `_recursive`
  counters at the account slice, including nested systemd services. Billing
  records `io_scope=recursive` with the complete IO group and reseeds all four
  IO deltas for one sample when source or scope changes (including an absent
  legacy scope). CPU deltas and existing runaway ceilings remain unchanged.
  Missing recursive counters retain omission behavior; parent-only counters
  cannot substitute for a recursive billing baseline (Refs #1022).
- When BFQ write bytes and ops are both zero, a complete recursive throttle pair
  with positive write bytes supplies writes while BFQ retains reads (Refs #1296,
  ADR 0317). `io_source=bfq-read-throttle-write` makes transitions reseed through
  the existing guard. Positive BFQ write bytes or ops retain BFQ precedence;
  unusable throttle counters leave the BFQ sample unchanged.
- Passive I/O ceiling samples, persisted ceiling reads, and derived read-IOPS oversell settings use the shared finite, non-negative numeric parser.
- Read-IOPS storage observations reject NUL bytes in the original device path
  before trimming or basename extraction, and reject `.` and `..` device names.
  NUL-containing sysfs roots return `false` for md detection and `null` for
  storage class before filesystem access. Valid name normalization, md detection,
  storage-class precedence and policy fallbacks retain their existing behavior.
- `pmssResourceLogManagedUserUids()` revalidates list output before UID lookup
  and omits nonpositive resolver results. `pmssResourceLogLookupManagedUid()`
  accepts only representable, positive decimal output from its `id -u` fallback.
- `pmssDiskIostatWriteSnapshotFiles()` validates all three output paths before
  writing and returns `false` on a failed or short write. Successful snapshot
  and history bytes retain their existing order and format.
- `pmssDiskIostatDeviceNameIsSafe()` rejects leading dashes so a device cannot
  become an iostat option despite shell quoting. `pmssDiskIostatBuildCommand()`
  retains its existing invalid-device exception before binary lookup or quoting;
  valid device arguments and command bytes are unchanged. Isolated cases in
  `DiskIostatDeviceArgumentSafetyTest` run on the testing machine without probes.
- Customer cgroup readers share ordered counter paths, unsigned/limit parsing,
  and memory fields in `etc/skel/www/scriptsIncCgroup.php`, loaded by
  `scriptsInc.php` (ADRs 0059 and 0099). Page-specific
  directory precedence and missing-data behavior stay unchanged; live pressure
  thresholds remain separate from the OOM recency signal.
- `etc/skel/bin/userShowLimits` shows process memory (`total_rss` on v1)
  against the enforced limit in the human `memory` row. Page cache (`total_cache`)
  and memory including cache are separate values without usage bars or percentages.
  Missing process counters stay unavailable rather than counting cache as process
  memory. JSON/JSONL retain the cache-inclusive `memory` metric and add
  `process memory` and `page cache` metrics; the latter has no limit or percentage.
- `pmssUserShowLimitsCollect()` isolates each section's helper loading and reads.
  A section throwable discards its partially collected metrics and publishes
  `available=false` with an empty metric list; later sections still run.
  The optional read-limit history has a narrower catch: its failure preserves
  the live disk-I/O metrics already collected. `pmssUserShowLimitsMain()` checks
  the effective UID before collecting or loading panel helpers (ADR 0098).
  Extracting command dependencies must preserve that order and deliver them
  before `bin/userShowLimits` through `user/skeletonHomeFiles.php`.
  The mode-3 review established no safe, substantial net-negative restructuring
  in the inspected paths and stopped under the uncertainty rule. Runtime LOC
  and concepts deltas: 0; no behavior lock added; simplification remains unmet.
- In `userShowLimits --json` and `--jsonl`, fresh `~/.readLimit` data adds
  `read-limit` metrics under `disk I/O` (ADR 0232). `read IOPS last applied` and
  `read limit updated` (Unix seconds) describe the snapshot. The live cgroup
  still supplies `read IOPS enforced`. With a valid sample, `read requests last
  interval` gives arrivals/s as `value`, previous delivered IOPS as `limit`
  and their ratio as `percent`, which may exceed 100. `read sample duration`
  gives elapsed seconds and `previous read limit held` is the saturation signal.
  Missing data or helpers leave existing metrics and human output intact.
- The five-minute metrics collector projects the sum of local cgroup-v1
  `oom_kill` counters in the account slice and all descendants, including SSH
  session and run scopes. The telemetry `mem_oom_kill` field retains its local
  slice meaning; only the private projection and panel use the account total.
  Symlinked directories/counters are skipped. The collector projects the
  `oom_kill` count into the owning account's private `.oomKillStatus` file (root:user
  0640). Its baseline and last-increase state are locked in root-owned
  `/var/run/pmss/oomStatus`; the collector never reads the home projection.
  Its first sample is an undated baseline; subsequent increases record the
  observation time, while any decrease clears it and seeds a new baseline.
  Scopes that exit between samples can lose unobserved kills. The welcome panel treats an
  observed increase as current for 24 hours when the sample is at most 15 minutes
  old. A higher live counter is immediately current; missing or stale projection
  data cannot turn a lifetime count into a permanent HIGH warning.
- `pmssCustomerNonnegativeFloat($value): ?float` is the customer-tree metric
  normalizer; it rejects non-numeric, non-finite, and negative values.

- pmssCustomerCgroupDirOwnsMemoryController($cgroupDir): bool
  - Accepts cgroup v1 directories only when `memory.stat` is readable; when
    `cgroup.controllers` exists, it must list the `memory` controller.
- pmssStatsCgroupDirDetect(string $uid, array $overrides=[]): string
  - Returns the first memory-controller-backed user slice, rejecting
    controllerless hybrid `unified` directories before falling through to the
    production cgroup v1 memory hierarchy. Tests may inject candidates through
    `cgroup_dir_candidates`.

- resourceStatistics::getData($user, $timePeriod=10080): string
  - Inputs: managed username and requested resource-log tail line count.
  - Account containers, objects and resources return `''` before conversion or
    path/command access. `pmssResourceBuildReport()` skips such list entries before
    reading stats, retaining valid neighbours. Scalar/null conversion, username
    policy, row keys and missing-account reporting are unchanged.
  - `pmssResourceBuildReport()` treats empty or NUL-containing statistics
    directories as unavailable before any file read. Valid accounts retain their
    ordered missing entries, including duplicates; rows and totals stay empty/zero.
    Valid directory bytes, account filtering and cached-row aggregation are unchanged.
  - Safety: validates username/resource path before shelling, clamps line count
    to `1..10080`, resolves `tail` through runtime command helpers, and returns
    `''` on invalid paths, missing commands, non-zero tail exit, or timeout.
  - Raw acquisition differs from `trafficStatistics::getData()` in
    `scripts/lib/traffic.php`: traffic validates its traffic user key, defaults to
    5050 lines, applies only a minimum of one after integer conversion, and trims
    shell stdout without checking the exit status. Resource acquisition in
    `scripts/lib/resources.php` also rejects non-scalar counts to one line and
    uses a five-second capture deadline. A shared reader must preserve both
    selector policies, count conversions, bounds and command-failure semantics.

- Statistics dispatch in `scripts/lib/stats/userStatsProcessor.php` retains two
  interfaces: the concrete traffic/resource processors aggregate inline, while
  `spawnWorkers()` remains directly callable for detached dispatch. Inline runs
  prepare, acquire the run-lock hook, discover and validate accounts, then process
  them with shared window boundaries. A named-account invocation validates and
  processes directly without the run-lock hook. Detached calls preserve escaped
  command bytes, startup-failure diagnostics and NUL refusal behavior. These paths
  are characterized by `statsDispatchCharacterizationTest.php` and
  `resourceStatsCliCharacterizationTest.php`; concrete inline use alone does not
  establish that the detached interface is unused.
  The base class also defaults inherited no-argument `runCli()` dispatch to
  detached workers, forwarding discovered accounts without inline validation.
  `testStatsProcessorCliKeepsUserAndSpawnContracts()` locks this distinction with
  a direct base-class subclass; retaining only direct `spawnWorkers()` calls
  would not preserve that inherited dispatch contract.
  The common `TrafficTestCase.php` harness also overrides `spawnWorkers()`.
  Retiring detached dispatch requires an explicit contract decision and migration
  plan; relocating it alone preserves the dispatch concepts and does not establish
  a net-negative architectural simplification.
  The 2026-12-28 mode-3 survey rechecked this boundary after inspecting the
  whole-tree runtime size inventory, torrent catalogs, diagnostic acquisition,
  resource/traffic aggregation, iostat, cgroup planning, tracker cleanup and MOTD.
  `ResourceStatsCliHarness` derives directly from the base processor and asserts
  that batch dispatch forwards an account rejected by its named-account validator;
  the concrete-processors' dispatch test instead requires validation before inline
  processing. Removing the mode switch would change an exercised outcome.
  No safe, substantial arc was established within 20 files/2,000 changed lines;
  the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0; no new
  behavior lock added; the simplification objective remains unmet. This record
  changes documentation only; cooling files and the protected harness are untouched.
  Verification is diff/whitespace review; test execution stays on the testing VM/CI.

- Resource aggregation uses the persisted payload throughout: `ResourceStatsAccumulator::results()`
  and `resourceStatistics::collectWindowResultsFromData()` return metric-keyed
  `raw` windows, current values, and `daily` rows. `resources/payload.php` projects
  both stored and freshly accumulated data for reports and snapshots; missing
  legacy operation counters default to zero, other malformed metrics return `null`.
  Window values must remain finite after numeric conversion: infinity, NaN,
  and overflowing numeric strings use that same `null` failure path. Finite
  values and legacy missing-operation defaults retain their existing conversion.
  Consumed metric and raw-window containers must be arrays when non-null; malformed
  containers use the same `null` result instead of becoming missing counters or
  causing object-offset errors. Invalid cached rows use the existing missing-user
  path without affecting other accepted rows. Optional memory and task readings
  retain their legacy float casts and zero defaults, including the existing JSON
  encoding failure for non-finite current readings.
  Daily bucket selection is intentionally different from traffic aggregation:
  `resources/accumulator.php` excludes every sample on its first observed day,
  while `traffic/processor.php` includes daily traffic at or after the month
  threshold. Resource memory/tasks are sample averages; RAM hours use elapsed
  time between accepted samples, with 300 seconds for the first sample and for
  nonpositive or greater-than-3600-second gaps. Traffic amounts are direct sums.
  Similar window loops do not establish an interchangeable aggregation policy;
  a shared accumulator must preserve these distinctions and sample order.
- Usage reporting keeps scalar conversion and formatting inside their consumers.
  Terminal stats retain their help exit status and text layouts, including raw
  percentages beside clamped bars. Traffic columns retain unitless default rates
  and the extended display's 1000 MiB/s scaling threshold.
- Stats context paths reject NUL, CR and LF bytes before whitespace trimming,
  using the existing per-field fallback. Valid absolute paths, ordinary spaces
  and tabs, directory normalization and override precedence retain their behavior.
  The ordered path table derives each existing `PMSS_STATS_*` name from its
  context key; the path resolver owns blank/missing fallback handling (ADR 0354).
  `stats/collect.php` retains its include surface while quota/percentage readers,
  optional cgroup counters and rTorrent RPC probes live in `stats/quota.php`,
  `stats/cgroup.php` and `stats/rtorrent.php`. Usage alerts load only quota readers.
  Probe order, nullable defaults, partial RPC results and payload key order remain
  unchanged. `StatsContextCharacterizationTest`, `StatsProbeCharacterizationTest`
  and `StatsRpcCharacterizationTest` lock these boundaries on testing machines.
- `pmssShowTrafficRawCounters()` rejects non-finite values after numeric
  conversion in every required window. Infinity, NaN, and overflowing numeric
  strings use the existing invalid-payload result; their cached rows are omitted
  without entering the missing-file list. Finite signed values, raw numeric
  types and field order, zero-month omission, report totals and output layouts
  retain their contracts. `ShowTrafficFormatTest` covers the parser boundary
  and mixed valid/malformed serialized caches.
- `scripts/lib/traffic/reportModel.php` retains duplicate accepted rows in
  traffic totals and limit-state counts. `totalUsers` counts distinct base
  accounts from the requested list; `usersWithStats` counts distinct external
  account keys. Localnet rows contribute to traffic totals but not external
  limit-state counts. Totals are accumulated in input order before report
  sorting, preserving floating-point addition order. Missing files are listed
  separately from malformed cached payloads, which are silently omitted.
- Terminal rTorrent stats accept finite, non-negative numeric counter responses.
  Malformed counters retain the existing unavailable-probe result rather than
  reporting a successful zero; valid numeric strings and zero retain their values.
  An RPC exception leaves the optional probe unavailable or partial, while disk
  and traffic stats remain available.
- pmssStatsStatusModelBuild(?string $uid, ?bool $dockerEnabledPolicy, ?callable $runner=null, array $overrides=[]): array
  - Builds the customer-panel VPN/app/Docker status model; WireGuard and
    OpenVPN use customer-readable interface presence (`wg0`, `tun0`) instead of
    privileged systemd queries. `network_interfaces_root` overrides the sysfs
    root for hermetic tests.

---

## Package State Helpers

`update-step2.php` relies on dpkg baseline selections as the sole package
authority. The former per-app package queue has been removed; package helpers are
read-only probes used by baseline sanitization and source-build guards.

- pmssPackageStatus(string $package): string → dpkg status string or `''`.
- pmssPackageAvailable(string $package): bool → checks cached `apt-cache pkgnames` set (fast path), falls back to `apt-cache policy` (cached).

Package captures must be arrays of native strings before string processing.
Field queries validate only the selected first line and return `''` when it is
missing or malformed; ignored later lines retain their legacy behavior. A
malformed row anywhere in a name inventory triggers the existing policy fallback;
a malformed policy capture returns and caches `false`. Successful execution,
NUL rejection, command bytes and valid-output cache semantics remain unchanged.
`PackageStateExecutionSafetyTest` intercepts execution and promotes warnings to
exceptions to cover malformed containers, rows and valid neighbouring lines.
Tests run on the testing VM/CI; devbox verification checks changed-file PHP syntax.

---

## Version Helper - `scripts/lib/version.php`

- getPmssVersion(string $versionFile='/etc/seedbox/config/version'): string -> trimmed file contents or `'unknown'`.

---

## OS-Release & Skeleton Utilities

- pmssSkeletonBase(): string → `PMSS_SKEL_DIR` or `/etc/skel`; defined in
  `scripts/lib/pathSafety.php` so standalone skeleton consumers inherit it with
  the shared path-resolution helpers.
- updateUserFile(string $file, string $user): void → copies a skeleton file into `PMSS_HOME_DIR` (default `/home`) under `/<user>/<file>` when missing or checksum differs; ensures parent directories exist and delegates publication to `copyToUserSpace()`. Successful creation and replacement retain their distinct `Added skeleton file` and `Updated skeleton file` logs.
- copyToUserSpace($sourceFile, $targetFile, $user, array $ops = []): bool → reads the source through the regular-file reader and attempts an account-owned atomic replacement with mode 0755. After an account write fails, `pmssUpdateUserRootStageFallback()` may deliver the bytes as `root:<primary group> 0755`; the final permissions pass returns ownership to the account. Returns true only for successful account or root-stage delivery, and false for refused or failed copies. The optional operations replace account writing, fallback eligibility/delivery and logging for hermetic tests; they do not bypass home containment, target-symlink or parent-directory checks.
- updateRutorrentConfig(string $username, int $scgiPort): void → renders ruTorrent templates with user paths and writes `conf/{config.php,access.ini}`.
- getOsReleaseData(): array → cached `parse_ini_file` of `PMSS_OS_RELEASE_PATH` or `/etc/os-release`.
- getDistroName(): string, getDistroVersion(): string, getDistroCodename(): string → wrappers around `getOsReleaseData()`.
- pmssResetOsReleaseCache(): void → clears cached os-release data for current path.

---

## Per-user Notification Recipient - `scripts/lib/user/notificationEmail.php`

- `UserConfigStore::readNotificationEmail()` reads `notificationEmail` from the root user store and returns a single syntactically valid email address or `null`. No provisioning CLI records the key and `~/.notifyEmail` is never read, so without a stored address usage alerts report `recipient_missing`.
- `UserConfigStore::readNotificationEmail()` accepts only a valid managed username and requires the artifact to be root-owned and non-writable by group/other. `PMSS_HOME_DIR` overrides `/home` for hermetic callers.
- `scripts/util/userPermissions.php` converges a root-owned artifact to `root:<user> 0640` and leaves a non-root one unadopted; `scripts/recreateUser.php` preserves it across account reconstruction.

### Account-home ownership scan (ADR 0359)

- `scripts/cron/homeOwnerScan.php` (daily) and `scripts/util/homeOwnerScan.php [--dry-run] [--home NAME]` walk each home's owner, group, mode and type; file contents are never read and nothing is repaired. Findings are `setuid` (a regular file with the setuid bit whose owner is neither the account nor in its `/etc/subuid` range, decided before the allowlist so a listed name does not excuse it), `root-owned` and `foreign-owned` (the same owner test, except a regular file at a path in `pmssHomeOwnerScanRootPaths()`), `home-owner`, `setgid` (foreign group), `filecap` (an executable the account owns with a file capability), `orphan-home` and `uid0-account`.
- `pmssHomeOwnerScanRootPaths()` derives the root-owned allowlist from `pmssUserPermissionsPolicy()` (owner phase), `pmssHomeMarkerRegistry()`, `pmssUserRootArtifactWriters()` and a short residual list; `HomeOwnerScanPolicyTest` fails when the owner walk skips a name it lacks or an unclassified root-owned writer appears.
- No home is started while host io PSI `full avg60` is 15 or above; the scan re-reads it every 5 minutes inside the 4 h run budget and defers the rest (`last_run.skipped_reason`). Every full run records `runtime_seconds`, `walk_seconds`, `waited_seconds`, `entries_per_second_estimate`, `psi_full_avg60_start`/`_end` and `psi_full_pct_over_run`.
- Results are root-only in `/var/lib/pmss/ownership-scan/` (directory 0700, files 0600). `summary.json` carries `generated_at`, `last_full_scan_epoch`/`last_full_scan_at`, `scanned_accounts`, `findings_count`, `findings_by_class`, `findings[{account, path_rel, owner_uid, kind, first_seen}]` (200 at most, 25 per account; most serious kind first, `setuid` then `filecap`, `setgid`, `uid0-account`, `home-owner`, `orphan-home`, `root-owned`, `foreign-owned`, newest first within a kind; a reader keeping a fixed list of kinds must know `setuid`), `status` (`ok`, `partial` or `unknown`), `reason`, `oldest_scan_age_seconds`, `homes_incomplete`, `homes_truncated`, `caps_probe`, `resolved_recent` and `last_run`, and is kept under 30000 bytes (the account-integrity reader skips a larger file); a missing file or a `last_full_scan_epoch` that is null or old means the host was not looked at, because the pre-repair record also refreshes `generated_at`. A path is printable ASCII of at most 160 bytes (`\xNN` for other bytes); below `data/` it is `data/~<hash>`, never the customer's file name. `state.json` holds per-home scan times and known findings; `events.jsonl` one row per new, changed or resolved finding.
- `scripts/util/userPermissions.php` calls `pmssHomeOwnerScanBeforeRepair()` before the owner repair: one owner pass of that account, 120 s at most, exempt from the pressure limit, never a reason to skip the repair.

---

## Per-user Usage Alerts - `scripts/cron/usageAlertsNotify.php`

- Alerts are off by default. The customer panel writes the customer-owned
  `~/.usageAlertsEnabled` marker as mode `0600`; root rejects symlinks, wrong
  ownership, and any other mode before treating the account as opted in.
- The hourly root cron reads the root copies of traffic usage and quota and the
  media-stack status artifact. It alerts at 80% traffic, 90% disk, and the
  watchdog's `failed` service state, using the stored `notificationEmail` recipient.
- Root-owned markers under `/var/lib/pmss/usageAlerts` suppress repeat mail while
  a condition remains active. A marker is written only after delivery succeeds
  and is removed when the condition clears or the customer opts out.
- Delivery reuses `pmssSupportMailSend()` and never logs the recipient address.
- Each cron line is `event=usage_alerts user=<user> result=<status>`. For an opted-in account it
  ends with `conditions=<keys>`: the active condition keys (`disk`, `service`, `traffic`),
  alphabetical, comma-separated, or empty when none is active. The conditions are read before the
  recipient check, so `result=recipient_missing` carries them too. Keys only, never thresholds,
  values or addresses. A `result=disabled` line has no `conditions=` field.

---

## rTorrent Configuration – `scripts/lib/rtorrentConfig.php`

- Configure switches to rTorrent 0.16.25/0.16.26 check regular, non-symlink
  `.rtorrent.rc.custom` files up to 256 KiB for bare `log.add_output` commands.
  `socket_critical` is refused for both releases and `storage_critical` for
  0.16.26, with HTTP 409, the physical line number and a `catch` hint before
  backup, stop or selection changes. Customer settings and version history
  remain untouched; the refusal is saved in the existing switch notice.
  Comments and wrapped commands pass. This is a best-effort check of known
  incompatibilities, not an rc interpreter; unavailable/oversized files and
  other startup failures retain the existing switch and rollback behavior.
- `scripts/util/rtorrentThrottleGet.php USERNAME` reads the live global upload
  and download limits from the account's rTorrent SCGI socket. It prints two
  `*_bytes_per_second` lines (zero means unlimited). Invalid usernames fail
  with usage on stderr; missing sockets and invalid SCGI responses print `n/a`
  on stderr and exit non-zero without partial stdout.
- The per-user `.rtorrentExecute.php` supervisor launches the PMSS-built
  `/usr/local/bin/rtorrent` directly when no published store build is selected,
  regardless of its inherited `PATH`. Store launches pass a conditional `-O`
  default for Debian's CA bundle only when `network.http.cacert` and
  `network.http.capath` are both empty. The #1188 investigation found it effective
  on stickz 7.2 but inert on 0.16.25/0.16.26; jesec detects the bundle itself.
  Normal updates separately attempt a create-only `/etc/ssl/cert.pem` link to
  `/etc/ssl/certs/ca-certificates.crt` before catalog loading. Both parent directories
  must be real and root-owned, the bundle regular and root-owned, and all three
  entries must lack group/other write bits. Existing destination entries, including
  dangling links, are preserved with a warning. Dry runs skip creation and test
  mode skips host bootstrap. This route reaches old account configs without
  regeneration; successful verified HTTPS announces remain the acceptance gate.
  Store compatibility families 0.16 and later also receive a separate `-O`
  setting `network.block.ipv6.set = yes` under the existing `-D` family gate
  (ADR 0114). Upstream applies it before rc imports; explicit rc settings retain
  precedence. System and 0.9.8 launch commands remain unchanged (Refs #1279).
  Between child runs, a deleted PHP executable or a changed launcher checksum
  makes it clear its run marker and release its executor lock before exiting.
  The existing watchdog (or panel restart) then starts a fresh launcher. Failed
  freshness reads preserve supervision; running rTorrent is never interrupted.
  This detection takes effect once the updated launcher has first been started;
  an already-running older launcher must first exit through existing recovery.
  Abnormal exits keep `rc=N` and add `signal=N` in the same `rTorrentLog` line:
  the terminating signal number, `0` for an ordinary nonzero exit, or `unknown`
  if launch/status observation failed. Signal deaths retain the conventional
  `128 + signal` rc, so `rc=137; signal=9` differs from `rc=137; signal=0`.
  Successful-exit text and the five-second restart pause are unchanged. The
  child inherits its terminal descriptors; no customer output is captured.
  After acquiring its lock the executor raises only its soft open-file limit to
  `min(hard, 65535)`, preserves higher/unlimited soft limits and the hard limit,
  and logs the outcome with both values (unknown if unavailable); existing accounts
  take the change after their client's next exit, with no forced restart.
- `etc/skel/.rtorrentThrottleInit.php`
  - Runs once in the background from the skeleton `.rtorrent.rc.custom` five seconds after rTorrent starts, so rTorrent remains free to serve the helper's SCGI request.
  - Derives the customer name from the executing UID, loads the customer's existing ruTorrent throttle plugin, and re-applies its cached named channel rates through `rThrottle::obtain()`.
  - Direct customer-defined `throttle.up`, `throttle.down`, `throttle_up`, or `throttle_down` entries in `.rtorrent.rc.custom` suppress the cached plugin restore so supported customer overrides remain authoritative.
  - Missing plugin files, invalid account names, and plugin failures exit non-zero without loading operator-only `/scripts` code or preventing rTorrent startup.
  - Ongoing user maintenance distributes the helper, seeds absent `.rtorrent.rc.custom` files and refreshes only known unmodified legacy defaults; customer-edited overrides remain untouched.

Class `rtorrentConfig`
- __construct(array $resourceConfig=[], ?string $template=null)
  - Resolves resource JSON (`/etc/seedbox/config/rtorrent.resources.json`) and templates through `rtorrent/configDefaults.php`. Nonempty injected resources win; missing top-level keys receive shallow defaults for ramBlock, peers and uploadSlots. Nested peers are not merged. A nonblank injected template wins; otherwise the nonblank `template.rtorrentrc` override precedes `template.rtorrent.rc`. Source bytes and exception messages are preserved (ADR 0247).

- createConfig(array $config): array
  - Inputs: requires `'ram'` MiB. Optional: `'scgiPort'`, `'dht'` ('no|yes|auto'), `'pex'` ('no|yes|auto'). Only scgi is reserved; `dhtPort` and `listenPort` are neither reserved nor rendered.
  - Behavior: Derives peers and upload slots based on `ramBlock` scaling; `pieces.memory.max` uses headroom formula `max(170, ram - clamp(0.25*ram, 250, 1000))`; substitutes placeholders in template; appends `catch = {"ipv4_filter.load=/etc/seedbox/config/localnet,preferred"}` if localnet exists (applied normally where the command exists; builds without it log a warning and start).
  - Output: `['configFile' => string, 'config' => array]` ready to write.
  - Errors: throws on missing `'ram'` or invalid input.

- writeConfig(string $user, string $config): bool
  - Writes `/home/<user>/.rtorrent.rc` (touches 0644 when missing); returns true only when the complete configuration payload is written.

- idempotentConfig(string $user, string $config): ?bool
  - Reads current file and compares; writes only when content differs; returns write result or null when identical.

- migrateLegacyEncodingLine(string $user): ?bool
  - During non-dry-run user maintenance, replaces only complete, exact `encoding.add = utf8` lines with the ADR 0141 template branch (legacy UTF-8 on 0.9.8, IPv4 bind on newer builds). Preserves all other bytes, newline style, ownership and mode through the existing guarded writer; absent/non-regular files and already converged configs are left alone. Returns the write result or null when no repair applies. Does not edit `.rtorrent.rc.custom`, restart rTorrent or clear its fallback marker.

- migrateLegacyLocalnetLine(string $user): ?bool
  - Repairs only the exact legacy localnet line at the end, preceded by LF and followed only by zero or more LF bytes. A standalone first line, CRLF suffix, trailing spaces and customer edits remain unchanged. Both migrations share one guarded read/compare/write path; pure replacements live in `rtorrent/configText.php`.

- readUserConfig(string $user): array|false → wrapper for readConfig on `/home/<user>/.rtorrent.rc`.
- readConfig(string $file): array|false → returns false for missing or empty files; otherwise delegates to `pmssRtorrentConfigParse()` for single-equals assignments, skipping comments and blanks. Duplicate keys keep their first position and last value; whitespace-only or comment-only files yield an empty array.
- _configPortPrivate(string $type, int $rangeStart=2000, int $rangeEnd=65000): int
  - Reserves a random port using files under `/var/lib/pmss/ports/<type>/<port>`; idempotent by presence.
  - Rejects relative, dot-segment, NUL-containing, symlinked, or non-directory reservation paths before creating directories; valid reservations retain the existing range and exception behavior.
  - Missing SCGI allocation holds the reconciler's shared lock. DHT/listen ports are not allocated (ADR 0081).

- `scripts/cron/rtorrentPortReservationsReconcile.php`
  - Runs hourly under a single shared reservation lock and removes only old marker files absent from the union of every live user's stored rTorrent ports and readable `.rtorrent.rc` references.
  - Keeps recent markers for a one-hour publication grace and skips the whole pass whenever a live user's ownership cannot be determined from the available sources.
  - Pure ownership decoding lives in `rtorrent/portSources.php`; existing facade functions retain guarded acquisition. Source results preserve `ports` then `uncertain`, integer-keyed true-valued SCGI sets and malformed-reference evidence. The locked reconciler unions stored and configured sets without changing refusal or grace rules.

- `pmssRtorrentNormalizeLegacyTemplate()` retains the ordered catalog, inline alias boundaries, newline selection and exact whitespace-dependent duplicate policy. Removed and rewritten assignments dispatch from the catalog directly; rewritten and already-modern lines share one duplicate gate. Unrelated duplicates remain intact.

---

## CLI Option Parser – `scripts/lib/cli/optionParser.php`

- pmssParseCliTokens(array $argv): array
  - Output: `['options' => array, 'arguments' => array]` supporting GNU long options and short flags with or without values.
- pmssCliOption(array $parsed, string $long, ?string $short=null, $default=null) and typed accessors (`pmssCliOptionPresent`, `pmssCliOptionString`, `pmssCliOptionInt`)
  - Behavior: return option presence/value by long or short alias when present, else default.

---

## WireGuard Provisioning – `scripts/lib/wireguard.php`

The facade delegates state parsing, endpoint discovery, peer assignment, and guide provisioning to `scripts/lib/wireguard/`. It creates the config dir, ensures keys, renders config and README, bootstraps one-device client profiles in `~/wireguard.txt` when users have no registered public key yet, repairs missing public-key registrations for existing PMSS-managed single-device profiles, seeds placeholder client configs for the remaining users, and enables `wg-quick@wg0` unless disabled.

Environment overrides: `PMSS_WG_CONFIG_DIR`, `PMSS_WG_HOME_BASE`, `PMSS_WG_USER_LIST`, `PMSS_WG_PRIVATE_KEY`, `PMSS_WG_PUBLIC_KEY`, `PMSS_WG_CLIENT_PRIVATE_KEY`, `PMSS_WG_CLIENT_PUBLIC_KEY`, `PMSS_WG_EXTERNAL_IP`, `PMSS_WG_INTERFACE_IP`, `PMSS_WG_DNS_IP`, `PMSS_WG_SKIP_SERVICE`.

Safety: per-user public-key reads revalidate the username and ignore missing,
non-regular, symlinked, unreadable, or invalid-key registry files.
Per-user guide address reconciliation derives the embedded private key's public
key and updates only the matching assigned peer; unmatched guides remain unchanged.
Service hostnames in guides require a root-owned billing ID entry.

Key-derivation consolidation retains the credential-transport prerequisite in
[`docs/refactoring.md`](refactoring.md). Server and client derivation currently
pass private key material through shell command text to `pmssCommandCapture()`;
the shared path is `wgKeyMaterialResolve()` in
[`wireguard.php`](../scripts/lib/wireguard.php), then
[`runtime/commands.php`](../scripts/lib/runtime/commands.php) constructs the
`bash -c` argument and [`runtime/commandProcess.php`](../scripts/lib/runtime/commandProcess.php)
passes it to `proc_open()`. The review therefore includes the shared capture
boundary, not only the two derivation helpers. Moving those helpers alone would
preserve that transport. Review transport and
characterize overrides, validation, diagnostics, modes and cleanup before
restructuring it. Source inspection does not establish deployed cross-account
visibility of process arguments.

Guide decomposition has the same prerequisite: both `wgBootstrapUserGuide()`
recovery and `wgSyncUserGuideAddresses()` call `wgDerivePublicKey()`. A behavior
lock must cover derivation failures before publication, not just rendered guide
bytes. Consult the existing guide-split survey in `docs/refactoring.md` before
selecting this file from the size inventory again.

Peer-state internals retain the existing `state.php` and `peers.php` includes
(ADR 0268). `peerConfig.php` owns block parsing and peer text rendering;
`peerAssignment.php` owns pin reservation and address allocation. Configured
owner/key readers share acquisition, validation, deduplication and sorting,
with each reader retaining its original regex, validator and sort flags.
The permissive block parser remains separate from these validated readers.
Characterization fixtures lock field precedence, missing/non-regular files,
result key order and exact peer text; existing assignment cases retain the
pin, collision, account-limit and failed-read contracts.

---

## Application Installers (Contracts)

`pmssAiToolsCodexAtomicWrite()` rejects empty or NUL-containing destination paths
before temporary allocation, returning `false`. Valid destination bytes, payloads,
mode/owner/group ordering, same-directory publication and cleanup remain unchanged.
`AiToolsAtomicWriteSafetyTest` intercepts filesystem operations to cover malformed
inputs, ordinary failures and original throwables without installing any tool.
Execution stays on testing machines; devbox verification checks changed PHP syntax.

Pinned artifact checksum and installed-version readers reject empty or
NUL-containing paths before filesystem calls, returning their existing empty
checksum or non-matching-version result. Valid paths retain checksum bytes,
marker whitespace trimming, and their existing symlink policies.
Checksum reads open regular files non-blocking and verify the opened device/inode
against the followed path snapshot before hashing. Failed metadata, substituted
inodes and incomplete reads return the empty checksum; acquired streams close
on refusals and exceptions. Regular hard links, symlinks and empty files retain
their SHA-256 results. `PinnedArtifactChecksumSafetyTest` covers these boundaries
with isolated faults; tests run only on the testing machine.

Tar member discovery shares `pmssPinnedRemoteArchiveMembersRead()`: failed, empty
or count-mismatched listings return `[]`. Callers retain command bytes, warning
suppression and their own path/type validation before extraction.

These scripts are primarily imperative; treat them as idempotent installers guarded by presence/version checks.

Single-caller installer checks stay at their decision sites: pinned-binary version
matching, source archive command validation, Agentboard archive pin verification,
and rTorrent post-build verification and marker cleanup. Their short-circuit order,
trust checks, commands, diagnostics and failure behavior are preserved.

Replacement timing is also a contract. `pmssPinnedRemoteBinaryPrepareInstall()`
removes a stale binary before download; Syncthing uses that path, and FileBot
uses it only for an installation absent from the package database. A different
dpkg-installed FileBot version is replaced by package installation without that
unlink. In contrast, rclone retains its existing binary until the verified zip
is consumed by its install command. Portable installs share
`pmssPinnedRemotePortableInstall()` and publish their version marker only after
the install command succeeds; tar and zip retain different target guards.
ADR 0180 already consolidates download lifetime and portable installation.
`remoteBinaryHelperTest` characterizes stale-binary removal, while
`PortableInstallerCharacterizationTest` locks portable command and marker order.

The 2026-12-15 mode-3 survey did not establish a safe, substantial net-negative
restructuring within 20 files/2,000 changed lines. The uncertainty stop applies:
runtime LOC delta 0; concepts delta 0; no new behavior lock. The simplification
objective remains unmet. This contract record is documentation-only; test
execution remains on the testing VM/CI, and protected and cooling-period files
are unchanged.

- btsync.php
  - Ensures BTSync 1.4/2.2 binaries in `/usr/bin/`; symlinks `/usr/bin/btsync`→2.2; installs/updates Resilio Sync to pinned version.

- servarr.php
  - Provides the shared ARR updater for Lidarr, Prowlarr, Radarr, Readarr, and Sonarr using one canonical app list in `arr.php`; update-step2 excludes this entrypoint from the default app autoloader so system updates do not block on account-scoped media-stack maintenance.
  - Contract (ADR 0034): install is not execution. `arr.php` downloads, extracts and activates releases and persists `install_path/version.txt`; it MUST NOT execute an installed binary, and unknown-version simply reinstalls. Symlinked version markers are ignored so a foreign-owned install tree cannot redirect root.

- arrRootExecutionBlock.php (`scripts/lib/update/`)
  - `pmssEnsureArrRootExecutionBlocked()` occupies `/root/.config/<App>` with a mode-0444 regular FILE, which makes the app's data directory un-creatable so a root launch aborts during logger init, before it binds. A leftover config DIRECTORY is moved to `<App>.pmss-disabled-<UTC>` and never deleted (an absent config is the first-run condition that regenerates `AuthenticationMethod=None` / `BindAddress=*`, so deleting it is security-negative). Refuses symlinked paths and never clobbers an existing backup. `/opt` is untouched: customers keep full use of the shared install. Root has no legitimate ARR instance, so this PREVENTS the launch rather than limiting its blast radius.

- arrRootGuard.php (`scripts/lib/`)
  - The stable facade loads `arrRootGuard/catalog.php` for executable classification
    and `arrRootGuard/proc.php` for read-only UID/socket observations. Standard
    locations and consumer installs share the same anchored path matcher. Scan
    order, finding field order, predicate bytes, audit messages and signal-group
    leadership are locked by the three `RootGuard*CharacterizationTest` fixtures.
  - `PMSS_ROOT_GUARD_APP_INSTALL_ROOTS` is the one catalog for known consumer executable roots (the ARR family, qBittorrent, Deluge, Transmission, Jellyfin, SABnzbd, rTorrent, and Syncthing); `PMSS_ROOT_GUARD_ARR_DEFAULT_PORTS` is the one ARR listener catalog. `pmssRootGuardAuditAndKill()` selects known executable paths by real uid 0 or, for ARR paths, a default listener proven through `/proc/<pid>/fd` plus `/proc/net/tcp{,6}` inode matching. It kills only catalogued applications and signals the process group when the pid leads it (ADR 0035). A uid-0 executable outside standard system paths is reported as alert-only; customer-home copies and look-alike paths are not selected. Selection is exe-path plus uid/default-port, never a cmdline match. Called from `scripts/cron/mediaStackInstancesCheck.php` (root, every 2 minutes); findings emit `###PMSS_ROOT_GUARD_ALERT` and make the cron exit non-zero, while a clean run is silent.

- deluge.php
  - Debian 10: installs dependencies via pip and builds Deluge 2.0.5 from source.
  - Newer: `apt-get install -y deluged deluge-web`, disables service.

- docker.php
  - Installs rootless Docker prerequisites; adds Docker APT repo/key; installs Docker packages and disables the system service/socket; enables unprivileged user namespace; installs the pinned, SHA-256-verified `slirp4netns` as `/usr/local/bin/slirp4netns` on Debian < 12 (an existing helper stays when download or verification fails).

- filebot.php
  - Ensures `/usr/bin/filebot` at pinned version; downloads and installs deb when missing.
  - Refuses unsafe stale binary paths and stops before package installation if removal fails.

- openvpn.php
  - Seeds EasyRSA into `/etc/openvpn/easy-rsa`, writes vars, builds server certs/DH, renews an expired or soon-expiring server leaf under the existing CA after a PKI backup, regenerates a missing, empty or undecodable `pki/dh.pem` under the existing CA after a PKI backup (checked on every run, including the already-configured fast path, so a file that OpenVPN cannot load never survives an update), renders server config from template, restarts service; writes client `.ovpn` and `ca.crt` to `/home`, packs `openvpn-config.tgz` into skeleton and updates user homes.
  - Client profiles and artifact names use the hostname as given when it contains a dot; bare hostnames gain `.pulsedmedia.com`. The system status artifact probe uses the same rule.

- rclone.php
  - Logic: Installs the pinned version only, replaces `/usr/bin/rclone` when the version differs, and installs from the official amd64 zip only after its SHA-256 matches the pin. A failed or refused download leaves the current binary in place. Skips on other architectures. Version bumps change the pin and its SHA-256 in a reviewed commit.
  - Env: `PMSS_RCLONE_FETCH_LATEST` is no longer read; a host that still sets it logs one line and gets the pin.

- wireguard.php
  - See WireGuard section above.

Other app installers (mono.php, syncthing.php, vnstat.php, iprange.php, pyload.php) follow the same pattern: install/refresh packages or binaries as needed and avoid breaking existing setups. Consult the scripts when extending.

The vnStat config refresh preserves the existing rendered settings and file metadata.
It rejects unreadable or redirected config paths and replaces the file atomically;
failed replacement leaves the previous config intact and skips the restart.

---

## Utilities (Script Contracts)

Automation often invokes these utilities; below are expected inputs and effects.

- scripts/util/storageBenchmark.php
  - Startup order is mode-specific (ADRs 0178 and 0189). `--show-last`
    returns before execution-option validation. Mounted-device mode branches
    before file runtime/size validation, validates device runtime and idle
    thresholds, prepares the JSON log, checks the target without requiring
    write access, then inspects the mounted device and records idle evidence.
    Only afterward does it probe fio; dd size is validated only for its
    unavailable-fio fallback. File mode validates runtime, optional member
    runtime, idle thresholds and applicable sizes before log/target preparation;
    it requires a writable target and fio before creating run identifiers or
    discovering the filesystem. Consolidating these sequences must preserve
    validation precedence and side-effect order, including the mounted-device
    fallback's unmeasured random-read record before dd execution.
  - File-backed cleanup and signal-handler registration in
    `scripts/lib/storageBenchmark/file.php` require native `true` mutation results.
    Failed or malformed removal results retain `false`; failed or malformed handler
    registration retains the existing exception before preallocation. Native boolean
    results, inode checks, missing-extension behavior and shutdown retries remain
    unchanged (ADR 0189). `StorageBenchmarkFileMutationEvidenceSafetyTest` intercepts
    filesystem and signal operations; execution belongs on the testing machine,
    with changed-file PHP syntax checks on the devbox.
  - Cleanup fault coverage crosses refreshed malformed device/inode fields with
    pending removal faults and a later valid-metadata recovery. Fio quoting faults
    are crossed with malformed removal results and pending execution/read faults,
    checking exact throwable precedence and one output-release attempt. These
    hermetic cases extend the existing suites without changing runtime behavior;
    execution stays on the testing machine/CI.
  - `StorageBenchmarkFileCleanupSafetyTest` also injects random-name and signal-setup
    faults: failures before reservation leave nothing to remove; failures after
    reservation clean up before propagation and retain the shutdown retry. Cleanup
    exceptions and errors keep PHP's existing finally precedence, including after
    a partially consumed job sequence. Clearing the injected fault allows the
    original shutdown callback to remove the reserved inode. All filesystem and
    signal operations against the host are intercepted; runtime behavior is unchanged.
  - `StorageBenchmarkFileBoundsSafetyTest` also covers returned capacity,
    reservation and preallocation failures. Zero usable capacity and a refused
    reservation stop before later work; nonzero or malformed preallocation statuses
    retain the failure diagnostic and clean up before any job starts. These cases
    intercept every operation and preserve runtime behavior (ADR 0189).
  - RAID activity observation in `scripts/lib/storageBenchmark.php` rejects NUL-containing
    `sync_action` values before trimming. Failed reads, unreadable files and malformed
    observations retain the unavailable `null` fallback when no other array is busy.
    Valid activity names, whitespace normalization, scan order and first-busy selection
    stay unchanged. `StorageBenchmarkMdSyncValueSafetyTest` intercepts filesystem probes;
    execution belongs on the testing machine, with changed-file PHP syntax checks locally.
  - Idle preflight returns its verdict only after publishing the complete JSONL record.
    A rejected append enters the existing fatal diagnostic path; writer exceptions and
    errors propagate unchanged. `StorageBenchmarkIdlePublicationSafetyTest` exercises
    both publication failures with the real append wrapper, alongside equal/above
    latency and utilization thresholds, missing telemetry and combined RAID activity
    evidence (ADR 0273). All probes and writes are intercepted; runtime behavior is
    unchanged. Execution stays on testing machines, with changed-file PHP lint locally.

  - Peer medians in `scripts/lib/storageBenchmark/report.php` validate every non-null
    sample with the shared finite-number parser before sorting. Malformed samples
    use the existing `0.0` unavailable baseline for that metric, suppressing its
    warnings without excluding valid comparisons for other metrics. Null omission,
    finite signed values, numeric strings, caller data, sort policy and ordinary
    rounding stay unchanged. `StorageBenchmarkPeerMedianInputSafetyTest` covers
    refusal before sorting, container ownership, valid arithmetic and warning text;
    execution stays on the testing VM/CI, with changed-file PHP syntax checks here.

- scripts/util/configureLighttpd.php [<user>]
- Behavior: Renders per-user lighttpd vhost/fastcgi config from templates. With a username, targets only that user; otherwise (no args) refreshes all.
  - The skeleton and per-account `php.ini` refresh default `expose_php` to `Off` (Refs #1434). The refresh replaces the first matching setting or appends it if absent. Later account overrides survive. Check the `X-Powered-By` header on PHP responses after php-cgi restarts.
  - A failed `php.ini` read still attempts metadata repair. The strict refresh reports an incomplete update so the next run retries this account. Default CLI exit codes are unchanged.
  - FastCGI adaptive spawning: `max-load-per-proc` follows the rendered `PHP_FCGI_CHILDREN` worker count (shipped default 6). Lighttpd spawns another backend only when every backend has more in-flight requests than that count; `min-procs`, resource-derived `max-procs`, and idle retirement remain unchanged. Before fleet rollout, canary repeated dashboard opens and compare process counts and lighttpd error logs (Refs #1197).
  - Logging: the managed template pipes access and daemon errors to their existing files in `~/.lighttpd/`. The logger appends as the account, so both files remain quota-bound and the hourly access-log trimmer remains active.
    The trimmer in `scripts/lib/lighttpd/accessLog.php` requires native integer
    file-type metadata before opening and native `true` lock, truncate and flush
    results before proceeding. Malformed observations retain `not_regular_file`,
    `lock_busy`, `truncate_failed` or `flush_failed`; acquired streams still close.
    Native results, size/age selection and result ordering stay unchanged (ADR 0337).
    `LighttpdAccessLogMutationSafetyTest` covers refusals and throwable cleanup
    with intercepted path probes and memory streams on the testing machine.
    `LighttpdAccessLogCleanupSafetyTest` covers native closure evidence across
    pending results, competing I/O and cleanup faults, and failed acquisition
    without closure. It checks surviving bytes and released memory streams;
    runtime behavior is unchanged. Execution stays on the testing machine/CI.
  - Process tracking: the managed config writes no PID file in the quota-bound home; the starter and watchdog detect account processes directly.
  - 503 pages: rendered lighttpd configs use the customer-tree `~/www/error-503.html` static page so app proxies that are enabled but still starting return a styled retry page instead of lighttpd's raw default. An app the account has switched on whose listener is not up keeps an idle route (a socket path nothing binds), which answers 503 the same way.
  - PMSS-managed proxy fragments: the qBittorrent, Deluge, rclone and legacy private Invidious (`/user-<user>/apps/invidious/`, only with a valid port in `/home/<user>/.invidiousPort`) routes follow the account's own listener. An app the account has switched off (its enable file; for Invidious, no pinned port) has no fragment, and a stale one is removed as the account. For an app that is on, the route points at a loopback port only while `/proc/net/tcp` shows the account's own uid listening on it (candidates in order: root's reservation for qBittorrent, the Deluge web configuration, the account's port files); until then it is an idle route. A running labelled Docker client keeps its own route. An unchanged fragment is not rewritten. The dead public Invidious rule is no longer generated (Refs #1133).
  - rclone web UI: when `rclone version` reports a plain release of 1.69.0 or later, which asks for the htpasswd login on unix sockets too, rclone listens on `~/.lighttpd/rclone/rc.sock` in a 0700 directory the account creates, and its managed route targets that socket while it is listening there. Older rclone and pre-releases keep the loopback port in `~/.rclonePort`. The cron start and the panel toggle choose the address with the same function; the toggle leaves a web UI that already answers on the socket alone.
  - Invidious browser access: neither `/public-<user>/invidious/` nor `/user-<user>/apps/invidious/` is a supported working browser URL. Invidious emits root-relative CSS, JS and navigation links; lighttpd's `map-urlpath` rewrites requests and redirects, not response bodies. The private route remains for compatibility, with its existing panel authentication.
    For access from your computer, use an SSH tunnel to the container's loopback port: read `~/.invidiousPort` on the server, substitute that value for `<port>` in `ssh -N -L 127.0.0.1:4100:127.0.0.1:<port> fixtur01@server.example.invalid` (replace the synthetic account and server), then open `http://127.0.0.1:4100/` while SSH remains connected. Keep the container's published port bound to loopback.
    Alternatively, use your own tunnel or domain with Invidious served at `/`, following [upstream reverse-proxy configuration](https://docs.invidious.io/installation/#post-install-configuration). Domain, HTTPS and external-port settings must match that access method. PMSS does not create an Invidious hostname, DNS record, certificate or public listener (ADR 0150).
  - Proxy-fragment collision handling: when another readable `custom.d/*.conf` fragment defines the same URL conditional, the PMSS-owned fragment yields and is removed if already present; unsafe or unreadable sibling fragments block managed replacement without modifying either side.
  - Panel session cookie: with panel session login on, the session gate runs a second time from the physical-path hook of the account's gate block and removes the `pmss_panel_session` pair from the Cookie header that goes on to the app; other cookies are kept in order. Route conditions on the Cookie header are evaluated between the two runs and still see the pair. The login and logout pages receive the cookie. Where lighttpd cannot write request headers (before 1.4.60) the request is left as it is and the error log says so once per process.
  - PMSS-managed lighttpd proxy fragments enable `proxy.header` upgrade forwarding so WebSocket-capable apps can complete HTTP upgrade handshakes through the per-user proxy.
  - The qBittorrent fragment retains the panel Basic-Auth gate but removes its `Authorization` request header before proxying. qBittorrent then uses its own WebUI login and session cookie; an existing native install may prompt once for that login instead of signing in through forwarded panel credentials (ADR 0111).
  - Catalog proxy rows may opt into `stripAuthorization` (default false). Copyparty uses it to keep panel credentials out of its independent login while retaining the panel gate, and repeats the removal inside its scheme-header overrides. Scryer and slskd set it together with `bearerAuthorization` (next bullet; ADR 0111, Refs #1089, #1241, #1259).
  - Catalog rows may also set `bearerAuthorization` (default false) when the app's own client authenticates with `Authorization: Bearer`. The route keeps the panel gate (no catalog route renders `auth.require = ()`) and follows the ADR 0087 amendment: a `Basic ` header is removed after authentication, a Bearer request without the `pmss_panel_session` cookie is refused with 403 before mod_auth, and a browser navigation without the cookie is sent with a 302 to `/user-<user>/panelSessionLogin.php`. With the session gate loaded but no live session, the exact `slskd`, `scryer` and `openclaw` segments first refuse `Bearer ` with 401 and a Bearer challenge, then redirect other GET/HEAD HTML requests even with cached Basic credentials; the return value is the escaped path without its query. Session-read errors retain Basic fallback; Basic API clients and other panel files keep their existing handling. The root toggle stage turns on the account's `panelSessionLogin` when it prepares such a row on a host where `mod_magnet` loads, rendering with `--strict --keep-identical`: a failed gate copy reports failure after config/php.ini work, rolls the setting back, and retries without republishing identical config. On a host without the module the customer endpoint refuses `start` for such an app (HTTP 409 with a message, nothing written). Scryer and slskd are the rows; the app's own login is a second gate behind the panel login (ADR 0111, Refs #1241, #1259).
  - Agent web login (ADR 0151): the `/user-<user>/` zone's `require` also names `pm-väinämöinen-<20 letters>` (`pmssAgentWebLoginName()`); `/webdav-<user>/` stays account-only. PMSS writes no htpasswd line for that name, so it admits no one until a support tool adds one.
  - Side-effects: Writes files under `/home/<user>/.lighttpd/` and lighttpd config directories.
  - Directory preparation seeds `.lighttpd/custom` at `0640` and reapplies that mode to existing regular files without rewriting their contents or modification time; symlinks and non-file targets remain rejected.

- scripts/cron/checkLighttpdInstances.php [<user>]
  - Backoff retry (ADR 0035 amendment, Refs #1286): `lighttpd/watchdogBackoffRetry.php` picks at most one account per run, from the
    markers present when the run starts, whose lighttpd backoff is open, whose `lighttpd-retry` marker is not, that is enabled and
    not parked and has no lighttpd process (oldest backoff marker first). After the other accounts it writes the `lighttpd-retry`
    marker and, only when that write succeeded, runs the start alone: no regeneration, error page, nginx action, syntax probe or
    verification. At most one retry per 900 s per account; a running daemon with an open backoff, and a parked or disabled account,
    stay skipped. Each retry, and each re-arm of the backoff by a start that fires its deadline again, is logged.
  - Hermes and Transmission route reconciliation check the shared account lighttpd backoff before work. Their lighttpd config regeneration uses the same 60-second watchdog deadline as missing-config and Docker-proxy refreshes; a timeout records the 15-minute backoff and stops that repair, including Hermes' subsequent nginx work (ADR 0035, Refs #1309).
  - All six watchdog config refreshes share `lighttpd/watchdogConfig.php`; callers retain their result handling, and only missing-include recovery requests strict results.
  - Socket-health boundary: the existing `lighttpd/watchdogSocketProbe.php`
    include retains every public helper and overrideable constant. Connection
    probes and post-restart listener verification share the same retry cadence;
    each keeps its existing result keys, ordering and success policy (ADR 0209).
    The socket restart decision preserves the first-failure stop, stale-index
    listener gate, diagnostics and failure-marker operations, including cleared
    state when php-cgi is missing. No service is restarted by the helper itself.
    Direct native connections also reject empty or NUL-containing paths before
    `fsockopen()`, returning `ok=false`, `errno=0`, and the retry facade's
    `socket path missing` or `socket path invalid` diagnostic without an
    `attempts` field. Valid path bytes, timeout, error fields and stream closure
    retain their contracts, covered by `LighttpdSocketRetryCharacterizationTest`.
  - Behavior: Keeps per-user `lighttpd` and `php-cgi` healthy, regenerates missing configs, and refreshes per-user 502 pages while the web stack is unhealthy. A non-blocking runtime lock makes overlapping invocations print the existing skip line. A busy single-account invocation exits 75; the no-argument cron invocation still exits 0. The updater records the single-account result as `SKIP` and continues marking the account refreshed. The 502 page file helpers reject invalid account names before writing or treating a missing file as a completed deletion.
  - Socket failure markers: validates both the runtime directory and marker path before recording or clearing consecutive failures. Symlinks and non-regular markers remain untouched; an unsafe path or incomplete counter write retains the existing `wait` action with count zero and cannot authorize a socket-failure restart.
  - Foreign port holders (#1106): when lighttpd is absent and the diagnosis is `php` or `restarting`, a failed kernel bind probe on its non-privileged reserved port permits logging `lighttpd watchdog: foreign_port_holder port=<P> uid=<N>` to the user log and watchdog output. The line names the holder; it performs detection only, with no port/config/restart-policy changes. Attribution covers IPv4 loopback and wildcard, then tcp6 wildcard and IPv4-mapped wildcard/loopback only when no matching IPv4 listener of any owner exists; `::1` and other addresses are excluded. Unavailable evidence retains the existing diagnosis, and the error page receives only the bare key.
  - Custom-fragment recovery: after a start leaves lighttpd absent, runs a bounded full-config syntax check as the account. Three consecutive checks naming the same unchanged account-owned `custom.d/*.conf` fragment set aside only that file as `.conf.disabled-<timestamp>-<pid>`, log the reason and restoration instructions, and retry the normal starter once. Live lighttpd, timeout/backoff, successful parses and unrelated errors reset the sequence. Symlinks, hardlinks, foreign-owned files, ambiguous diagnostics and failed counter writes cannot authorize a rename. The managed config and legacy `custom` file stay outside recovery (ADR 0222, Refs #1109).
  - Missing includes: after a failed, non-timeout syntax check, a missing `~/.lighttpd/custom` file or `custom.d` directory runs the existing per-user config generator with `--strict` and a 60-second watchdog deadline. Only successful preparation with both include paths present permits the existing single normal start retry. Existing customer content and all preparation/start guards remain intact; failed repairs are logged and fragment-failure evidence is cleared (ADR 0222 amendment, Refs #1276).
    Repair requires a native nonzero integer parse status and an explicit false
    timeout; missing or malformed fields cannot authorize the generator. Completion
    requires native integer zero and an explicit false timeout before checking both
    include paths. Valid results, strict arguments, logging and fragment fallback
    remain unchanged. `LighttpdMissingIncludeEvidenceSafetyTest` intercepts service
    and filesystem boundaries; execution stays on the testing machine, with only
    changed-file PHP syntax checks on the devbox.
  - Socket health: An `ECONNREFUSED` result for a configured `php.socket-N` path is treated as stale-index drift when strict `ss -xln` parsing finds at least the configured number of live listeners under the same account's `.lighttpd` directory. Missing, malformed, or incomplete listener evidence retains the consecutive-failure restart gate.
  - Restart verification: after issuing a restart, retries the bounded `ss -xln` listener-coverage read through the shared command runner. Missing listeners emit `restart_attempted_still_down`; a failed probe emits `restart_attempted_unverified`. Both outcomes are log-only and never trigger another restart.
  - Behavior: Restarts the per-user lighttpd/php-cgi stack when the rendered config, `~/.lighttpd/custom`, or `~/.lighttpd/custom.d/*.conf` fragments are newer than the running lighttpd process.
  - Managed proxy routes: each pass compares the rendered `pmss-<route>.conf` fragments with the targets the route decision gives now (see PMSS-managed proxy fragments) and, when a route differs, refreshes the account's config once through the shared 60-second runner; the restart check above then activates it. A difference one refresh did not resolve is tried again at most every 600 seconds, recorded in the root-owned watchdog state outside the home. The refresh runs `userConfigLighttpd.php --keep-identical`, which leaves `~/.lighttpd.conf` unpublished while it already holds the rendered bytes as root:root 0644, so a retry that changes nothing restarts nothing (ADR 0407). The account's lighttpd backoff is honoured before and after.
  - Nginx evidence: the global run incrementally reads the PMSS suffix on `/var/log/nginx/access.log`; three watchdog cycles ending in a 502 without an upstream response header trigger one restart. If three more failing cycles follow, it regenerates the managed lighttpd config before one final restart. Any upstream response header resets the ladder, including a 502 generated by an application behind healthy lighttpd. A single-user invocation leaves the shared log cursor untouched.
  - Nginx cursor safety: failed reads, failed partial-line rewinds, and failed position queries leave the prior state unchanged; complete lines before a partial final line still advance normally.
  - Quota diagnosis: when quota is exceeded, compares the charged-over-soft amount with deleted blocks held by account-owned processes on the home device; an uncertain `/proc` or `stat()` scan or an overflowing block sum keeps the conservative quota reason. The `quota_descriptors` page never exposes descriptor paths and states that further deletion will not release held blocks.
  - Per-user toggle: when user config `lighttpdEnabled` is false, kills any running `lighttpd`/`php-cgi` for that user, removes the watchdog error page, and skips restart. Default remains true.

- scripts/startRtorrent <user>
  - Behavior: Starts the account's rTorrent under screen and requires the same observed PID to survive the existing 30-second stability window after up to 30 seconds for startup.
  - Custom-config recovery: Counts observed startup/survival failures toward the existing four-failure quarantine limit. Launch-command errors or timeouts, screen ownership/directory errors, failed legacy session cleanup, and attempts where no rTorrent PID is observed leave `.rtorrent.rc.custom` and its counter untouched. Diagnostics retain the launch error or report that no rTorrent process appeared (Refs #1130).
  - Concurrency: a start that finds another startRtorrent for the same account holding its lock logs a skip and exits 0 (ADR 0086 follow-up); a lock that cannot be opened still exits 1. The launched screen, executor and rTorrent do not inherit the lock.
  - Observation limit: A process that exits between PID probes cannot establish a custom-config failure; this includes very fast config errors. A stable launch still clears the counter. Quarantine path, ownership and symlink guards are unchanged (ADR 0219).

- scripts/util/rtorrentSessionReset.php USERNAME
  - Root-invoked, single-account recovery for a session crash loop, including when the executor remains alive (Refs #1058). Loads trusted helpers, validates the account, then drops supplementary groups, GID and UID before calling `rtorrentProcessResetSessionDirectory()` (ADR 0121).
  - Preserves existing path/symlink guards and ownership restoration. Renames the old session to `session.broken-<timestamp>-<pid>` and creates an empty session; torrent data and quarantined state remain intact. Backup-path diagnostics go to stderr; success prints `Session reset complete` and exits 0, refusals/failures exit 1.
  - Does not stop or start processes: operators must arrange a quiescent recovery window and restart separately. No automatic-watchdog thresholds, environmental preflight gates, or markers change.

- scripts/cron/checkRtorrent.php
  - Behavior: Keeps per-user rTorrent/executor processes healthy and recovers missing `.rtorrent.rc` files from canonical templates when enough user config data exists.
  - Process facade: `rtorrent/process.php` loads inspection and lifecycle helpers. Snapshot headings and rows keep their callback order, and the SCGI decision retains the same queue and process-state gates.
  - Transition boundaries: the existing process/state/flow includes retain their public helpers. Missing-process recovery, escalation persistence/retry and live SCGI recovery live in focused modules (ADR 0212). Grace extension clears wedge evidence; wedge observation preserves it. A confirmed-wedge restart clears both SCGI markers after restart, while a process lost during grace retains its socket cleanup before restart and clears only the unresponsive marker afterward.
  - Session recovery reports success only after the recreated `~/session` directory has customer ownership and, when POSIX account lookup is available, the customer's primary group. Ownership failures are logged and leave the directory for a later repair attempt without writing the session-reset marker.
  - Automatic session reset additionally requires available free space in the home and existing session filesystem, readable account startup files, executable system rTorrent fallback and launcher tools, and successful temporary-file writes as the account. Unsafe paths, unavailable measurements, failed probes or a ten-second probe timeout defer the reset without changing the three-failure threshold or six-failure escalation. A timeout retains the account watchdog backoff. Quarantine diagnostics, including the backup path, also reach the account's PMSS log (ADR 0215, Refs #1223).
  - A start that a deadline ended (the `startRtorrent` limit, or a command inside it that opened the account's backoff window), or that ended while the host was CPU starved, flags its start marker `uncounted`: the next pass still logs `rTorrent still missing after start attempt; persistent failure N/6 (the start was not counted)` to the account log, but the failure counter does not advance and earlier failures keep their count; the cron output says `not counted toward the session reset: <reason>`. The reset also waits while the host is CPU starved: CPU pressure (some, avg60) of 40 percent, or steal of 25 percent (the diskIostat 120 second average when its snapshot is at most 10 minutes old, else a one second `/proc/stat` sample), read after the storage checks and before the account probe, one verdict per 30 seconds, logged as `session reset deferred: host CPU starved (<reading>)`. A load that cannot be measured defers the reset like any failed measurement above, while a kernel without pressure files is judged on steal alone; starts continue (a deadline opens the account's 15 minute window first) and the operator command `rtorrentSessionReset.php` is unchanged (ADR 0396, Refs #1223).
  - rTorrent opt-out (`.rtorrentDisable`): the account's process stays stopped and nothing is started, but the panel route needs `.rtorrent.rc` (the nginx generator skips an account without it and removes its routes). The marker branch therefore restores a missing `.rtorrent.rc` the same way and runs `createNginxConfig.php --user <user> --reload` when the account's `/etc/nginx/users/<user>` route is absent (a recovered rc with the route still present needs no nginx reload). At most one attempt per account every 15 minutes (`/run/pmss/checkRtorrent-optout-repair-<user>.ts`); a failed attempt is retried in the next window, and an unwritable marker means no attempt (Refs #1138).
  - Signal targets: the opt-out and parked-account cleanup, the anomaly restart and the start recovery signal rTorrent (`^rtorrent` comm) and the executor's own processes only: a PHP process (or the script-named comm) and a screen wrapper, each running `.rtorrentExecute.php` as a whole non-option argument (`rtorrentProcessExecutorPidsFromPsLines()`). A process that merely names the file in an argument (userTransfer's `rsync --exclude=/.rtorrentExecute.php` and its launch shells, grep, an editor, a `sh -c` line) is never signalled. The cron-started `sh -c` that waits before launching the executor is no target either; the executor's `.rtorrentExecute.lock` keeps a late start from doubling up.
  - Side-effects: Publishes `/root/changedConfigs` when a user's `.rtorrent.rc` is not owned by root; clears the stale report when no drift remains; write/remove failures are logged instead of hidden.

- scripts/util/createNginxConfig.php
  - Behavior: Regenerates nginx global and per-user config from templates; adds per-user subdomain vhosts under `/etc/nginx/conf.d/pmss-user-*.conf` when `/etc/hostname` is a valid FQDN.
  - Access-log timing: the host-default `pmss_public_noargs` records `pmss_request_time="$request_time"` before the unchanged watchdog suffix starting at `pmss_status`. This measures the whole request in seconds with millisecond resolution, including client upload and response transmission, even when an upstream closes without sending headers ([nginx log variables](https://nginx.org/en/docs/http/ngx_http_log_module.html#log_format)). Old and new log lines retain the same watchdog classification; timing does not affect recovery decisions (Refs #1288, #1451).
  - Host and public-name access log: `pmss_public_noargs` is the host default, including panel and error-page routes, and remains explicit on every account public-name server block (public, suspended, moved). It logs the original method, the raw path before `?`, and `"-"` for Referer; rejected requests use map defaults instead of raw bytes. Field positions, request timing and the watchdog suffix are unchanged. `pmss_combined` is removed; hand-added references must use `pmss_public_noargs`. Full-request logging needs an explicit format and `access_log`. Old connections and existing lines retain the old format until closure/rotation; nginx error logs and account lighttpd logs may still contain queries (ADR 0378, Refs #1368, #1451).
  - Activation: After `nginx -t` passes, default `--restart` and `--reload` commands use systemd exclusively when `/run/systemd/system` exists. Reload uses `reload-or-restart` to start inactive units. Success requires an active nginx unit and a successful positive MainPID lookup; failures return nonzero without an init-script fallback. Hosts without systemd retain init-script handling (ADR 0231).
  - Command overrides: Config-test, restart and reload commands reject NUL, CR and LF bytes before trimming and use their existing default commands. Missing or blank values also use the defaults; valid commands retain whitespace normalization, shell syntax and execution order.
  - Default self-signed TLS site: Inherits TLSv1.2 and TLSv1.3 from the global template and lists only its existing AEAD cipher suites. A complete Let's Encrypt set uses its separate include.
  - Global template copy, default-site write, directory preparation, and guarded obsolete account UI default removal failures emit stderr warnings; setup still reaches the existing nginx config test and restart decision. Directory modes and stale-default path guards are unchanged.
  - Global setup keeps its original include, helper names and ordered context keys (ADR 0284). TLS selection requires all four existing certificate files, retains original-case certificate paths and passes untrimmed template bytes to the default site; account-UI rendering receives the trimmed block plus one newline. The two legacy UI defaults converge in order through one loop, preserving their distinct binary/port prerequisites, host-marker guard and a single shared-page attempt even when that attempt fails. Retired-default cleanup follows both entries. `NginxSetupFlowCharacterizationTest` locks I/O order, bytes, warnings, refusal paths and throwable boundaries using in-memory host operations.
  - Reconciliation: Replaces current per-user routes atomically without deleting them first. A full run prunes genuine orphan routes only after every selected user completes without a write failure; single-user runs never prune other accounts. Orphan pruning accepts only validated generated filenames and reports incomplete scans through the existing warning path.
  - Write failures: Keeps the previous route where it is still a safe regular file, emits a prominent warning summary, and returns non-zero only when the affected user has no serviceable primary `/etc/nginx/users/<user>` route. Intentional prerequisite skips retain their historical full-run versus single-user cleanup behavior.
  - Account publication order: An active account's public route is written before
    checking for a missing primary template; that skip retains the public route,
    removes the primary route in a full run, and retains it in a single-user run.
    A missing suspended template instead removes both routes. Missing moved notice
    templates return `write_failed` without replacing the existing route.
    `NginxConfigWriteGuardTest` and `NginxMovedStateTest` assert these distinctions;
    a common early template gate or cleanup path must preserve them.
  - Scheme to the account's apps: `proxy_params`, `webdav_proxy_params` and the account UI locations connect from `127.0.0.2` (`proxy_bind`) and send `X-PMSS-Proxy-Hop: 127.0.0.1`; the account lighttpd takes the scheme from `X-Forwarded-Proto` for those connections only and keeps `127.0.0.1` as its client address, so `mod_proxy` forwards the visitor's scheme (ADR 0153).
  - Account document checks: `/public-<user>/` and `/~<user>/` responses carry `Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups allow-modals allow-downloads`.
    A Basic login naming another account gets the account realm's 401 over HTTPS on all six account locations (`/user-<user>/`, its three UI locations, `/webdav-<user>/` and `/deluge-<user>/`), for every method, before the cross-site and Origin refusals and without reaching the account server. Over plain HTTP it gets 403 where no redirect answers first. The two public paths keep 403 for another account's Basic login (Refs #1499).
    On those account locations, a browser document request (`Sec-Fetch-Dest` document, iframe, frame, object or embed) whose `Sec-Fetch-Site` is not `same-origin` gets a fixed reload page from nginx, and one without Basic credentials for the account or its agent login gets the account realm's 401 from nginx. The login handler answers methods other than GET and HEAD directly with 401 rather than sending them to the static error page (Refs #1509). Other browser requests marked `cross-site` or `same-site`, or naming another `Origin` (a browser extension's own `chrome-extension:`, `moz-extension:` or `safari-web-extension:` origin excepted), get 403. Browser navigations over HTTP to `/user-<user>/` and `/deluge-<user>/` are redirected to HTTPS. Other outside plain-HTTP requests to `/user-<user>/` get a method-preserving 308 to HTTPS, with loopback (`127.0.0.0/8` and `::1`) excepted; clients without Fetch Metadata on `/deluge-<user>/` remain proxied as before.
  - Public proxy contract: `/public-<user>/` forwards the original scheme via `X-Forwarded-Proto` and only restores generic lighttpd redirects back under `/public-<user>/`; per-app media-stack Location rewriting stays in the user's `~/.lighttpd/custom.d/media-stack.conf` fragment, while lighttpd `map-urlpath` also reverse-maps the `Set-Cookie` Path to the short `/<app>` form, so nginx `proxy_cookie_path` restores the external `/public-<user>/` prefix that only nginx knows.
  - Subdomains: `USERNAME.<host>` proxies to `/public-<user>/` and also serves the published mcx.fi service and cluster names. Both labels use the first 16 hex characters of SHA256 over `mcx.fi:<kind>:<canonicalId>`, where kind is `service` or `customer` and canonicalId is the digit-only billing ID without leading zeroes (`0` if all zeroes). Hostname and certificate decisions accept positive IDs within the PHP integer range from the root-owned provisioning store only (ADR 0152); account-home billing markers are not read. The old 64-hex private hash vhost never resolved and generated `pmss-user-<user>-hash.conf` files are removed during reconciliation.
  - Public-host listing labels: both HTTP and HTTPS replace the literal `Index of /public-<user>/` with `Index of /` in HTML responses, covering root and nested titles/headings without changing upstream paths or listing links. Upstream compression is suppressed for these public proxy locations; other content types and WebDAV keep their existing behavior (ADR 0348, Refs #1325).
  - The subdomain renderer retains only active and suspended public templates. Reconciliation still removes generated files from the retired private hash route.
  - Legacy `##delugeWebPort` templates use bounded, root-owned regular port files and accept only ports from 1024 through 65535; `.delugePort` retains its one-port offset.
  - 502 pages: private user proxies route upstream failures to `/error-502-<user>.html`, which falls back to the shared `/error-502.html`; the lighttpd watchdog refreshes those per-user files under `/var/www` while the stack is unhealthy.
  - WebDAV: the external URL format is `https://<server-fqdn>/webdav-<user>/`; the path is never bare `/webdav`.
  - WebDAV: `/webdav-<user>/` is protected by per-user htpasswd at `/home/<user>/.lighttpd/.htpasswd`.
  - WebDAV: `pmssEnsureWebdavLockDatabase()` prepares lighttpd 1.4.69's `properties` and `locks` tables (`ownerinfo` defaulting to an empty string so lighttpd 1.4.53 on Debian 10 can lock) in one SQLite transaction before the bounded start, using the account identity, stdin SQL and a 300-second deadline. Existing tables and rows are preserved; unsafe paths are refused and bootstrap failures are logged without throwing or replacing the database (ADR 0416, related ADR 0121, Refs #1481).
  - Proxied responses: the template streams them without spooling (`server.stream-response-body = 2`). An account that creates the regular file `/home/<user>/.lighttpd/stream-response-body.buffered` gets `server.stream-response-body = 1` for itself at the next render; buffered responses spool into that account's `~/.lighttpd/upload` and quota. The marker must be a regular file owned by the account inside its own `.lighttpd` directory; links are never followed and the content is never read (ADR 0338).
  - WebDAV: nginx WebDAV locations include `/etc/nginx/webdav_proxy_params`, which preserves forwarded auth/origin headers, disables request buffering, and uses 600s body/proxy timeouts for large uploads.
  - WebDAV: make `~/www` writable by creating `/home/<user>/.lighttpd/webdav.www-writable` (default is read-only except `~/www/public`). Read-only `~/www` refuses LOCK with 403 to prevent empty resource creation; LOCK remains available in `~/www/public`, other non-dot folders, and opted-in writable `~/www`.
  - WebDAV: only PROPFIND on `www/public` follows the managed target; parent listings still show the link. MOVE within `www/public` answers 409, unchanged. The interim `custom.d/pmss-webdav-public-relief.conf` is retired by name outside `custom.d`, preserving numbered backups (Refs #1239).
  - WebDAV: DELETE and MOVE of the account root (`/webdav-<user>` with or without its trailing slash) return 403, preventing recursive parent operations from removing dot entries such as `~/.lighttpd/.htpasswd`; root PROPFIND and operations on non-dot children retain their existing policies (Refs #1233).
  - WebDAV: dotfiles and dot directories are refused with 403 for every method (GET, PUT, PROPFIND, DELETE, COPY, MOVE and the rest), including as a COPY/MOVE `Destination`, and a read-only `~/www` also refuses COPY/MOVE into it (other than `~/www/public`). This includes the `._*` and `.DS_Store` files macOS Finder writes when copying to a WebDAV mount, and it ends editing dotfiles such as `~/.lighttpd/custom.d/` over WebDAV. Names of dot entries still appear in a `PROPFIND` listing of their parent directory. `url.access-deny` matches only the end of the path, so these rules are `$HTTP["url"]` and `$REQUEST_HEADER["Destination"]` conditions; the global `url.access-deny` list (`~`, `.inc`) does not apply inside WebDAV. `$REQUEST_HEADER` conditions need lighttpd 1.4.46 or newer; Debian 10, the oldest supported release, ships 1.4.53.
  - WebDAV regression coverage: `WebdavDotfileResponseTest` loads the managed WebDAV template block into a private loopback lighttpd fixture when lighttpd, its WebDAV/auth modules and curl are available. With the default read-only `~/www` policy rendered in, it checks authenticated method and Destination refusals for dot entries, encoded paths, DELETE and MOVE of the account root, LOCK in read-only `~/www` against LOCK in `~/www/public`, successful non-dot operations and preservation of denied targets (Refs #1108). Execute this fixture only on the testing machine; devbox verification is PHP syntax only.
    Live web fixtures share port reservation and bounded readiness polling in
    `scripts/lib/testing/WebServerTestCase.php`. Paired ports stay reserved together;
    callers retain probe budgets, timeouts, failure diagnostics and HTTP controls.
    Ordered executable selection and lighttpd/curl candidate paths also live there;
    callers keep their PATH fallbacks, module checks and missing-tool diagnostics.
  - Side-effects: Writes under `/etc/nginx/` and reloads/restarts nginx via callers.

- scripts/util/checkUserHtpasswd.php
  - Behavior: Synchronizes per-user htpasswd files with legacy global htpasswd; creates missing files.

- scripts/util/setupPermissions.php
  - Behavior: Normalizes perms on `/etc/skel` (non-destructive to content); ensures expected modes/ownership.
  - Config modes: `/etc/seedbox/config/users` stays `0750`, its top-level JSON records stay `0640`, and the general `0775`/`0664` sweep skips that subtree entirely.

- scripts/util/setupRootCron.php
  - Behavior: Installs/updates root cron entries from `/etc/seedbox/config/root.cron`.
  - Behavior: Maintains the PMSS-owned `cron.service` drop-in with `Restart=always` and an aggregate `TasksMax=8192` cap so cron-spawned user jobs cannot consume host-wide pid capacity.

- scripts/cron/systemdControlChannelCheck.php
  - Behavior: Every 15 minutes, root cron probes the manager Version property and logind session listing with 15-second deadlines. On failure it reexecutes systemd, restarts D-Bus then logind, and probes again, except for a probe deadline on a CPU-starved host (ADR 0104, #1485). Both limits stay below the 25-second bus timeout, beyond which a slow bus returns an ordinary error that still repairs.
  - Safety: Each recovery command has a 45-second deadline; recovery stops on command failure. Overlapping runs skip under a cron lock, and every recovery attempt is logged.
  - Probe evidence: Both captures must be native arrays with integer `rc=0`. Version output must be a NUL-free native string containing the existing nonempty `Version=` match; malformed containers or output use `systemctl_version` without probing sessions. Session output remains unused; a missing stdout field still permits success. Invalid session captures use `loginctl_sessions`. Lookup/conversion hooks cannot establish health. `SystemdControlChannelTest` covers these boundaries without host commands; execution stays on the testing machine.
  - Probe diagnostics: `pmssSystemdControlChannelFailure()` retains its return value and optionally returns `['capture' => <failing capture>, 'seconds' => <elapsed seconds>]` by reference, cleared to null on health. The failure log includes reason, integer `rc` (or `unknown`), `seconds` to three decimal places, and one stderr line bounded to 200 bytes with control characters replaced; malformed captures and stderr never invoke lookup/conversion hooks.
  - Deadline deferral: After recording detection, only native integer rc 124/137 consults the optional fifth callback of `pmssSystemdControlChannelCheck()`, defaulting to `pmssCheckRtorrentSessionResetHostStarvation()`. A nonempty verdict produces one failure line ending `repair deferred: <verdict>`, no recovery step or further probe, and exit 1. CPU pressure some avg60 >= 40 percent, steal >= 25 percent, and unmeasurable load defer, sharing ADR 0396's measurements and limits. Other return codes (including malformed captures), and healthy runs, never consult load. Each later cron run probes anew; a hang-only wedge may wait for days while starvation lasts, including CPU load caused by the wedge itself. There is no deferral cap or scheduled escalation; assess impact by PAM activation timeouts or login time rather than restart count.
  - Failure record (root-only operator workflow, #1402): `pmssSystemdControlChannelRecordPath()` returns `pmssRuntimeDir() . '/systemd-control-channel-failure.json'` (default `/var/run/pmss/systemd-control-channel-failure.json`). The cron entry passes real record I/O; library callers may omit the optional callable to avoid filesystem I/O. A missing runtime directory is created with mode `0700`; existing directory modes are preserved. The JSON file is atomically written with mode `0644`.
  - Fields: `consecutive_failures`, `first_failed_at`, `last_failed_at` are positive integers (timestamps in epoch seconds); `reason` is `systemctl_version` or `loginctl_sessions`. Detection increments the count and preserves the first timestamp, before reading a starvation verdict or writing the first failure log. Missing/invalid previous state starts at count 1. Both healthy and recovered runs clear the record; failed or deferred repair retains it. I/O failure warns without changing recovery or return codes.
  - Status: the system-only `systemd control channel` row follows CLI-symlink rows and precedes component rows. No file is OK (`no failure record`, not proof of health); an unreadable/invalid record is WARN; any valid record is ERR with count, reason, both timestamps and `systemdControlChannelCheck.log`. The reader uses context filesystem callbacks and never probes systemd. Text-report exit codes are unchanged.
  - Lifetime/limit: state persists between checks within a boot and clears on reboot with the runtime directory. A hang in the very first probe, before detection, leaves no record. Cron history remains in the log; this adds no poller, setting or escalation.

- scripts/util/ftpConfig.php
  - Behavior: Installs a PMSS-owned `proftpd.service` restart-only drop-in when the ProFTPD configuration directory exists and systemd is available. A changed drop-in triggers a systemd reload before the existing configuration test and service restart (ADR 0093).

- scripts/cron/updateQuotas.php
  - Behavior: Holds the existing non-blocking cron lock, exports its descriptor
    for child closure, observes `/home` enforcement while a completion stamp exists,
    then lists managed accounts and runs one ordered quota sweep.
    `quota/snapshotRefresh.php` owns per-account refresh and lifecycle reporting;
    `quotaSnapshot.php` retains publication helpers and loads `quota/snapshotText.php`
    (display rows/normalization) and `quota/snapshotReport.php` (bounded capture/sweep).
    All existing snapshot helper names remain available from the original include.
  - Enforcement observation queries `quotaon -p /home` first. Healthy or inconclusive
    counts stop after that one command; only a valid shortfall requires
    `mountpoint -q /home` before invalidation. Both are bounded by
    `PMSS_QUOTA_REPORT_TIMEOUT_SECONDS` (20 seconds plus runner kill grace), with
    inherited lock descriptors closed. Unmounted/unknown mount state,
    malformed results, stderr diagnostics, empty/NUL-containing quota output and
    non-count exit statuses preserve the stamp and log to `updateQuotas.log`.
    Launch failure is 255 rather than the ambiguous count 1. Only a conclusive
    declared-count shortfall removes the stamp and logs that the next update will
    recount. The observer never toggles enforcement or runs quotacheck; account
    refresh continues even when observation fails. There is no uptime heuristic,
    new lock, schedule, state file or setting (ADR 0140).
  - Contract: Requires the exact resolved home before reading the previous snapshot
    or probing quota. Valid output with rc 1 remains an over-quota success; a failed
    probe preserves a recognized snapshot and writes a fallback only for an
    unrecognized, non-symlink display target. Timeout stops the sweep without either
    publication. Successful probes write the root copy before the display copy;
    root-copy failure still permits display publication. Event fields, account-log
    messages, fallback bytes and exception propagation retain their previous behavior.
    See ADR 0254 and `QuotaSnapshotRefreshCharacterizationTest`.
  - Identical root-owned display snapshots with the expected account group and
    mode retain their inode and mtime. Refresh time is the mtime of an atomic
    root-owned, account-group-readable digest under `/run/pmss-quota-refresh/`
    (`root:root 0711`, outside the root-only `/run/pmss` tree), written for every
    account on every refresh; stats uses it only when its digest matches the
    displayed bytes, falling back to the display mtime after reboot or a
    runtime-write failure. Reports with `*` still publish each minute because
    welcome uses mtime for grace deadlines.
    Cron cadence, private root-copy publication and kernel enforcement are unchanged.
    Verify reduced `/home` write operations on a host after deployment (#1126).
  - The per-account refresher rechecks the existing managed-username validator
    before constructing paths or launching a probe (ADR 0005). Invalid names log
    one fixed refusal without echoing the input or opening account logs, then
    return true so the sweep continues; false remains reserved for timeouts.
    `QuotaRefreshUsernameSafetyTest` covers rejected names, unchanged valid-account
    traces and sweep continuation with intercepted I/O on the testing machine.
  - Shared quota capture rejects NUL-containing stdout before per-line trimming.
    Corrupt responses return no lines and rc 2 unless an existing failure code is
    greater than 1; expired calls retain their timeout code and flag. Valid text,
    including rc-1 over-quota output, keeps its existing formatting and status.
    `QuotaReportOutputSafetyTest` covers these boundaries with injected captures
    and clocks; execution stays on the testing machine.
  - Usage includes the primary UID and all subordinate UID allocations parsed by
    `pmssSubordinateIdRanges()`, for both cron and provisioning snapshots. Bounded
    numeric user `repquota` reports are cached per filesystem during the sweep;
    overlapping allocations count each UID once. Group records describe the same
    inodes and are never added again. Primary limits, grace and kernel markers stay
    unchanged. Failed aggregation follows the existing failed-probe policy;
    timeouts stop the sweep before publication. See ADR 0285.
  - The snapshot cron logs one report-only aggregate hard-limit diagnostic per
    account when any filesystem exceeds its primary UID's numeric block hard
    limit (#1270). Each affected filesystem reports exact aggregate KiB, hard-limit
    KiB and the deduplicated count of subordinate UIDs holding blocks or inodes.
    Zero/unlimited, missing and invalid primary limits produce no diagnostic;
    failed or timed-out aggregation emits no partial overage diagnostic. The
    existing `updateQuotas.log` receives the line; quota limits and enforcement
    remain unchanged, and provisioning keeps its existing logging behavior.

- scripts/cron/checkGui.php
  - Boundaries: The cron keeps account traversal and its original logger identity;
    `gui/watchdogPaths.php` owns normalization, path/ownership checks and sentinel
    recovery, while `gui/watchdogRepair.php` owns directory/file repair (ADR 0291).
    All public helpers remain available through the cron include. An unsuccessful
    reconciler or `data/` repair does not skip managed-file recovery; an unsuccessful
    `www/` repair does. A thrown repair stops traversal and propagates unchanged.
  - Behavior: Runs outside the panel request path and checks non-empty
    `www/index.php` and `www/rutorrent/index.html` sentinels. When either
    sentinel fails, it invokes the shared per-user web-root reconciler before
    retaining the existing core-file and directory repairs. Managed panel
    files with content differing from the skeleton are restored, even when
    the existing copy is larger; a missing skeleton leaves a non-empty copy intact.
    When the account cannot write, a missing, empty, unparseable or truncated core
    panel file is delivered through the root stage (ADR 0318); a complete file
    that parses is left alone on that path.
  - Safety: Revalidates user paths and skeleton sources, and replaces repaired
    files atomically so a failed write does not truncate the prior copy; the
    shared reconciler keeps its per-user lock and symlink/path-safety guards.

- scripts/util/setupNetwork.php
  - Behavior: Renders and applies FireQOS from `template.fireqos` using `networkLoadConfig()` and `networkLoadLocalnets()`; writes config under `/etc/seedbox/config` and applies rules.

- scripts/util/netconsoleConfigure.php
  - Behavior: Applies optional kernel netconsole logging from `/etc/seedbox/config/netconsole` after verifying the target MAC is reachable on the configured link.

- scripts/util/ftpConfig.php
  - Behavior: Applies FTP server configuration from templates and restarts service.
  - TLS module: with a certificate and installed mod_tls, backs up Debian's modules.conf and activates only a missing mod_tls load line, preserving LF or CRLF line endings. An already-active line is unchanged; failed reads, backups, or writes leave the module file untouched. The existing config test still gates restart.

- scripts/util/userPermissions.php <user>
  - Behavior: Fixes ownership/permissions under `/home/<user>` according to policy (chmod/chown); safe to re-run.
  - Home mode: converges to `1770`, retaining owner/group access and adding sticky protection required by OpenClaw's temp-ancestor guard (#1322; ADR 0344). The home owner retains rename/delete rights; other group members cannot replace entries they do not own. This mode applies only to the home itself.
  - Recursive walks use `-xdev -ignore_readdir_race`: they stop descent at filesystem boundaries and tolerate entries removed between enumeration and stat. Ordinary nested `~/data` directories still receive mode `0750`; the owner walk still prunes that tree. Each explicit mode target is a separate starting root, so a target that is itself mounted is not excluded by `-xdev`. `find` stats a mount point whatever its tests say, so when mounts sit below the home `userPermissions.php` runs its pass in a slave mount namespace with those mounts detached (`permissionsMounts.php`, ADR 0282, ADR 0417); if that namespace cannot be prepared the pass runs in place, is logged to the account log, and can fail on such a mount as before.
  - OpenClaw cache: the home directory walk prunes `~/.cache/openclaw`, and the next account-side command sets every `sqlite-*` directory below it that the account owns to `0700`, which OpenClaw requires of its SQLite staging directories (#1473; ADR 0408). A home without that directory is unchanged.
  - OpenClaw client credentials: the home directory walk prunes `~/.openclaw/client`, and a non-recursive account-side mode row restores an existing folder to `0700`, which OpenClaw requires before it runs any command (ADR 0424). Missing folders are not created; links are left alone.
  - rclone socket folder: the home directory walk prunes `~/.lighttpd/rclone`; a non-recursive account-side mode row restores an existing folder to `0700` when the permission pass completes, and the next rclone start also restores `0700` after `mkdir` (#1504; ADR 0420). Missing folders are not created by the pass; links are left alone, and the route still refuses `0750`.
  - Web executables: After stripping executable bits from web files, restores mode `0750` on the exact shell helpers launched directly by ruTorrent's create, erasedata and unpack plugins (#1011). Ordinary web data stays non-executable; symlink and hard-link guards remain in force.
  - Billing identity: `.billingServiceId`, legacy `.billingId`, and `.billingClientId`
    have `root:<user> 0640` as their managed state. `writeHomeMarker.php` creates
    registered billing markers as root (`.billingId`, `.billingServiceId`, and
    `.billingClientId`) and records service/client IDs in the root store; `recreateUser`
    restores billing files with identity UID 0, and management-host backfill
    writes them as root. `userTransfer` excludes these markers and retains the
    target's provisioned `.billingId`. Root-side readers use the provisioning store, not these files (ADR 0152).
    This permission pass
    normalizes ownership and mode only for a root-owned regular file; it logs and
    leaves non-root-owned, symlinked, or other non-regular entries unchanged.
  - Provisioned recipient: Converges a root-owned `.notifyEmail` to `root:<user> 0640`, preserving customer read access. A non-root `.notifyEmail` is logged and left unadopted, so a customer-written address never becomes the trusted recipient. The file is not read by any root job: the alert recipient comes only from the root user store (ADR 0213).
  - Root-produced measurements: `.quota` and the four `.trafficData*` files get the same gate. Their writers (`updateQuotas.php`, `trafficStats.php`, `trafficIngressStats.php`) publish fresh root-owned files, and usage alerts and the operator traffic report trust only a root owner. A non-root entry is left for the next writer run to replace. For a gated entry only the group is repaired, through the opened file after it is confirmed to be a single-link, root-owned regular file inside the home; the owner is never changed.

- scripts/util/userDataOwnershipRepair.php <user>
  - Explicit root-only repair for pre-existing payload ownership drift, including
    same-username migrations (#973). Routine `userPermissions.php` still prunes
    `~/data`; this utility walks only that subtree on the home's filesystem.
  - Requires a valid non-reserved account, its account-owned `/home/<user>` home,
    and a real, non-symlink `data` directory. Changes only entries outside the
    primary/subordinate UID set to the account's primary UID:GID (ADR 0071).
    Group-only drift, symlinks and multiply linked regular files are left alone.
    Uses the anchored permission walk and `-execdir chown -h` with a fixed PATH;
    it does not invoke chmod or restart services.
  - Shares the account's permission lock. `PMSS_DRY_RUN=1` logs the planned command
    through `runStep()` without acquiring the lock or changing ownership; preview
    with `PMSS_DRY_RUN=1 /scripts/util/userDataOwnershipRepair.php fixtur01`.
    Refusals return 1; execution returns the repair command's status. Re-running
    on a healthy tree makes no ownership changes.

- scripts/util/userQuotaApply.php <user> <quotaGiB>
  - Behavior: Sets one account's disk quota when it changes after provisioning (ADR 0342). Validates the account as `userConfig.php` does (normalized valid name, passwd entry, uid at least 1000, home `/home/<user>`), calls `userApplyDiskQuota()` for the block limits and the file limits at the host ratio, then persists `quota` and `quotaBurst = round(quota * 1.25)` through `UserConfigStore::persist()`, keeping every other stored key. `<quotaGiB>` is a positive whole number of at most seven digits. Starts no process and never touches rTorrent.
  - Exit codes: 0 applied and stored; 1 the kernel apply failed and nothing was stored; 2 bad arguments or no such account; 3 the kernel limits were applied but the store write failed (an account with no complete stored record cannot be written; rerun a full `userConfig.php`). Diagnostics go to stderr.
  - Code: `scripts/lib/user/quotaApplyCli.php`; test: `QuotaApplyCliTest`.

- scripts/util/userConfig.php <user> <ramMiB> <quotaGiB>
  - Behavior: Applies quota settings and rTorrent/ruTorrent configs; seeds dotfiles; safe to re-run.
  - rTorrent ports: a reconfigure keeps the stored `rtorrentPort` when its scgi reservation marker under `/var/lib/pmss/ports/scgi/<port>` still exists (`pmssRtorrentPortReservationReusable()`); only a missing, invalid or unreserved scgi port is reserved anew. Existing `rtorrentDhtPort` and `rtorrentListenPort` payload keys and markers are left untouched; the reconciler covers only scgi.
  - Named mode: `scripts/util/userConfig.php <user> [RESOURCE_OPTIONS]` reuses the stored RAM/quota baseline for configuration but does not apply the stored disk quota to the kernel; only the full positional form invokes `setquota`.
  - File limits: `userApplyDiskQuota()` returns `true` when `setquota` exited 0. Its soft file limit is `max(quotaGiB * ratio, 15000)` and the hard limit is `floor(soft * 1.25)`, from `pmssQuotaFilesLimit()` in `scripts/lib/user/quotaFilesPerGiB.php`, also used by `userResourcesList.php`. `ratio` is the positive integer in `/etc/seedbox/config/quotaFilesPerGiB` (root override `PMSS_CONFIG_DIR`); a missing, empty, malformed, zero, negative or oversize (above 1048576) file means 500 (ADR 0342).
  - Ratio re-apply: `pmssQuotaFilesReapplyRun()` (one `update-step2.php` step) compares the effective ratio with `/var/lib/pmss/quotaFilesPerGiBApplied` (root override `PMSS_STATE_DIR`; no record means 500). When they differ it reads each account's live block soft/hard limits and file count from one fresh `repquota -u -n /home` report and calls `userApplyDiskQuota()` with those block limits passed back unchanged (`blockSoftKiB`/`blockHardKiB`) and the file limits sized from the live block soft limit, so only the file limits change; the stored json `quota` is not read. An account whose live limits cannot be read is left untouched and counts as failed; an account with no live block soft limit is skipped and logged. It logs accounts above a lowered soft limit and records the ratio only when every apply succeeded and every account was readable. Equal ratios change nothing.
  - qBittorrent bootstrap: seeds `~/.config/qBittorrent/qBittorrent.conf` from `/etc/seedbox/config/template.qbittorrent.conf`, pinning shared-host defaults such as POSIX disk I/O, 128 MiB disk cache, 4 async I/O threads, and moderate connection/upload caps for new accounts; later update maintenance refreshes that PMSS-managed subset only when no same-UID `qbittorrent-nox` runs, including user services in another mount namespace. User-owned settings are preserved. A preceding WebUI auth reconciler SIGKILL also permits the write. A client found running on every update pass keeps its own values; the separate WebUI auth reconciler still runs first.
  - Optional flags: `--upload-throttle-kib=<KiB>` updates torrent upload throttle; `--welcome-message=<HTML>` sets/clears the per-user welcome banner override file at `~/.config/welcome-message.html` (empty value clears).
  - PHP worker floor: `--lighttpd-min-threads=<THREADS>` accepts a non-negative decimal integer and persists `lighttpdMinThreads` through the existing store merge before regenerating only that user's lighttpd config with `--strict`. Named mode reuses stored RAM/quota. Omission preserves the override; `0` restores CPU-derived sizing. The planner still caps the effective pool at 48 threads and rounds up to six-worker process groups. A refresh failure exits 1 with the setting saved; repeating the flag retries regeneration even when its value is unchanged. The existing watchdog activates changed configs. Example: `/scripts/util/userConfig.php fixtur01 --lighttpd-min-threads=18`.
  - Additional disk display: `--bonus-quota-gib=<GiB>` shares addUser's strict non-negative integer parser and atomic account-owned `0640` writer from `scripts/lib/user/bonusQuota.php`. A positive value replaces `~/.bonusQuota` after the root store succeeds, before service configuration; omission or zero leaves it unchanged. Invalid values exit 1 on stderr before account lookup; a display-write failure warns on stderr and configuration continues. The option also selects named mode when RAM/quota are omitted. The provisioning backend must send the recomputed additional figure on every relevant reconfigure; it is already included in `DISK_QUOTA_GiB` and never added to the enforced quota here. The panel's existing percent-first read precedence is unchanged.
  - IOPS downgrade semantics: explicit `IOReadIOPS` / `IOWriteIOPS` values of `0` are forwarded to `userConfigCgroup.php` as `/home:max`, which resolves `/home` to a safe block device and applies `IOReadIOPSMax=<device> infinity` / `IOWriteIOPSMax=<device> infinity`.
  - Help: `-h` / `--help` prints structured usage and exits successfully.
  - Welcome-only mode: `scripts/util/userConfig.php <user> --welcome-message=<HTML>` updates only the welcome banner override file and exits without running service/quota orchestration.
  - Docker floor: when `ramMiB < 245`, persists `dockerEnabled=false` for the user. Storage Box product payloads also default `dockerEnabled=false` unless explicitly overridden.
  - rTorrent restart guard: when `~/session/rtorrent.lock` exists, parses only a positive lock-file PID greater than 1 and sends `kill -9` only when `/proc/<pid>` still belongs to the target UID and has an `rtorrent*` command name.

- scripts/util/userConfigCgroup.php USERNAME [options]
  - Behavior: Plans and optionally applies systemd/cgroup slice properties for one existing user.
  - Internal handoff: input parsing, IO profiles and display share one plan;
    `cgroup/plan.php` finalizes it without changing CLI output or sizing APIs
    (ADR 0175). Actions and IO selectors are normalized by input parsing;
    `cgroup/ioPlan.php` owns ordered device, profile, latency, cost and fallback
    planning. Live properties are filtered before display, and all apply
    commands are constructed after root checking and before the first runs.
  - Existing-value precedence: `--defaults --respect-existing` filters only
    planned scalar properties, leaving IO property pairs and io.cost writes
    intact. CPUQuota uses the native `CPUQuotaPerSecUSec` timespan parser to
    recognize a set value; other scalar properties exclude empty, `infinity`
    and `[not set]` values. An empty plan without `--wipe` returns before root
    checking; a dry run also returns before root checking.
  - Apply errors: when `--apply` runs a planned `systemctl` or `io.cost`
    write and any step returns non-zero, the script attempts the remaining
    planned writes for visibility, then exits non-zero.
  - Safety: `--wipe` must be isolated from resource/IO/default modifiers, and
    explicit io.cost major:minor tokens must match the resolved target device.

- scripts/cron/cgroupPolicyRefresh.php
  - Existing user-policy applies also refresh a passive host estimate in
    `/var/run/pmss/io-ceiling.json`; the estimate never applies user limits.
  - `cgroup.policy.php`'s `ioCeiling` defaults: percentile 95, windowDays 7,
    minSamplesPerDay 144, minDays 3. Only completed UTC days qualify.
  - JSON includes settings, computed_at, excluded_current_day, aggregation_frame,
    qualifying days and published per-dimension maxima with a from_day map.
    Missing/thin history removes stale publication; consumers check freshness.
  - Reads the last 16 MiB of the active iostat history and `.1`; older compressed
    rotations are excluded. See ADR 0063 for the publication and retention contract.

- scripts/cron/cgroupBfqWeightApply.php
  - Runs no dynamic IOPS allocation; the IOPS cron owns it (ADR 0231).
  - `/var/log/pmss/dynamic-iops.jsonl` is root-only (0600); it records both quota
    exponents, legacy caps, pressure windows and separate capacity sources.
    New records have integer `schema_version=2`; absent means version 1.
    Iowait windows never affect the 12/4/1 full-I/O-PSI blend or fallbacks.
    Per-account `would_be` uses an independent all-account floor charge as if
    IOReadIOPS were unset; it is null on fallback and equals `proposed` with no
    explicit accounts. Existing proposals and all writer inputs are unchanged.
    See ADRs 0177 and 0229 for defaults, missing inputs and measurement scope.

- scripts/lib/resources/metrics.php
  - Optional UID-built hybrid `unified/user.slice/user-N.slice/{io,cpu,memory}.pressure`
    supply some/full avg300 and total fields (`<resource>_pressure_<row>_<field>`) through shared numeric PSI
    validation. Missing/malformed fields are omitted independently. Root
    injection for tests and billing's existing schema remain unchanged.

- scripts/lib/cgroup/policy.php
  - The existing include and public helper names remain stable. `bfqPolicy.php`
    owns BFQ sizing/bonus arithmetic and kernel decoding; `ioPolicy.php` owns
    scalar normalization and ordered IO-property rendering. Read-cap policy
    consumes that same normalizer, without owning the renderer's dependency.
    `readIopsStorage.php` owns host device discovery and storage observations.
  - Unreadable and failed scheduler reads share the same unknown-topology path.
    Derived read caps use one candidate and final floor/ceiling projection for
    measured and unavailable host capacity. Guard order, any-leaf BFQ selection,
    numeric/text distinctions, skipped-key ordering and public results remain
    unchanged. `CgroupPolicyCharacterizationTest` locks these policy results;
    existing topology fault fixtures follow the moved implementation. Tests run
    on testing machines; devbox checks changed-file PHP syntax only.

- scripts/lib/cgroup/dynamicIopsPolicy.php / dynamicIopsAllocation.php / dynamicIopsShadow.php
  - Host-pool steering lives in `dynamicIopsPool.php`; account allocation fills
    the existing ordered record. Proposed/counterfactual charging, water filling
    and proposal generation share projection-keyed flows (ADR 0280). Bounded
    demand is constructed with its row annotations, without an intermediate
    bounds map. Full-payload characterization retains numeric types, key order,
    explicit/tier limits, fallbacks and mixed numeric/string account keys.
  - `pmssDynamicIopsSettings()` resolves the shipped `auto` using the kernel
    and controller checks in ADR 0271. It accepts `enforce` and `off`.
    Omitted mode and the removed `shadow` map to `enforce`. Floor defaults to 15. Invalid knobs
    return null. Curb defaults are 50/80%
    iowait, maximum cut 0.25; start must be below full, both within 0..100,
    cut within 0..1. Quota exponent is only 1.0 (default) or 0.5.
  - Pressure adds `iowait_blend` from complete 5/15/60-minute windows, weighted
    12/4/1; missing iowait returns null without changing PSI or fallback.
  - Allocation adds `iowait_blend`, `curb_factor`, `pool_uncurbed` and uses the
    curbed `pool`. Proposals round to two significant figures, then up to the
    next multiple of ten. Floors, ceilings and floor charging remain shared.
  - `pmssDynamicIopsReadCaps(users, policy, result)` returns the selected
    `would_be` map bounded by valid lower `pmssIopsParseSpec` explicit caps.
    Invalid policy, missing rows or allocator fallback returns null, never
    legacy caps. The writer consumes the map without recomputing it.
  - `pmssBfqUserWeight()` shares the direct BFQ cron's exact explicit/RAM/bonus
    calculation with the enforce cohort. Enforce
    permits md-backed `/home`.
  - `pmssDynamicIopsShadowCycle(users, policy, &result, readOnly, cohortComplete, &observed, device, majMin)`
    accepts the writer's optional device snapshot. The full cycle
    passes the prior cap and sample to the writer for status publication only
    after a successful or unchanged read limit (ADR 0232). The root-only log records
    `read_caps` and `read_action=apply|keep-kernel`; apply describes available
    targets, not proof of kernel success. Incomplete configs also select fallback.
    Off returns without collection. Pressure samples are scaled by contention
    from scripts/lib/cgroup/dynamicIopsContention.php (held accounts' own stall
    excluded; host value when none is held); records carry `contention`.
  - Enforce fallback, exceptions, invalid settings and failed cycle logs keep
    kernel read values and warn in syslog; fallback records its reason and
    `read_action=keep-kernel`. Write-cap handling is unchanged. Successful changed
    dynamic reads audit with source `dynamic-iops`. `--dry-run`, enforce's
    `PMSS_DRY_RUN=1`, and census write neither caps nor JSONL rows.
  - `pmssDynamicIopsDemandCaps()` uses `pmssDynamicIopsProject()` with the
    current slot's logged, curbed pool for the same major/minor. A short
    observation requires a baseline at or after that full pass, at least 60
    seconds old. A missing or reset count or absent positive cap leaves that
    reader unchanged. Counter persistence precedes any short-pass write.
    Full and demand writes share the cron lock, account ceilings, budget check,
    writer and change audit. Only full passes advance steering and log
    allocations. See ADR 0256 and docs/cgroup.md for the state lifetimes.
  - Switching to off restores legacy calculation on the next full pass and
    clears dynamic caps without a replacement, subject to monthly holds.

- scripts/lib/cgroup/directApply.php / direct IOPS and BFQ cron writers
  - `pmssIopsParseSpec()` and `pmssIopsWriteThrottle()` retain their parser,
    target, positive-limit, idempotence and dry-run guards in this shared library.
  - IOPS setting matches any exact device/value line after casting the read to
    text; clearing instead parses the first matching device record and tests
    writability only when a write is needed. A missing file is a successful
    `no-slice` clear but an `unwritable` set. Bandwidth setting in
    `directBandwidth.php` rejects links and unavailable or NUL-containing reads,
    compares the parsed device value, and requires a complete write. It exposes
    no clear operation. Both positive-cap callers share result logging through
    `pmssCgroupThrottleResultLog()`; their acquisition and convergence policies
    must remain distinct when restructuring that lifecycle.
  - `pmssCgroupDirectAudit()` appends a private JSONL row with UTC `ts`, user,
    uid, control, old/new integers (old nullable) and source basename through
    `pmssRunSnapshotLogTask`. `PMSS_CGROUP_APPLY_LOG` overrides the default
    `/var/log/pmss/cgroup-apply.jsonl`; new files are 0600.
  - Called only on IOPS `written` and successful BFQ writes. No-op, failed
    write, dry-run and IOPS census paths never audit. Failure warns in syslog
    without changing counters, exit codes, cap values or path validators.
  - Dynamic IOPS and apply logs use daily/3650/50M compressed rotation with
    delaycompress and create 0600, per ADR 0044's September amendment.
  - Characterization interception: `CgroupApplyAuditCronTest::cycle()` evaluates
    the library suffix beginning at `function pmssIopsWriteThrottle` and the
    selected cron body inside `CgroupAuditCronFixture`. Its filesystem, writer
    and audit replacements are namespace-local. Extracting either source body
    into a normally included module requires adapting that interception first;
    moving unchanged statements alone does not preserve the fixture boundary.
    The 2026-12-07 decompose run retained these sources because the fixture was
    in its cooling period. No runtime refactor or new behavior lock was landed;
    runtime LOC delta 0 and concepts delta 0 leave that run's goal incomplete.

- scripts/lib/agentDiagnostics/catalog.php
  - Static `io_sharing` commands report mode, local-policy presence, log age,
    published read ceiling, system.conf size, accounting assignments and two
    aggregate cgroup.procs line counts (slice-only and inclusive descendants).
    Every probe has an unavailable fallback; no account input or names enter
    these commands or their outputs. No configuration is changed (ADR 0229).

- scripts/productConfig.php <product> --welcome-message=<HTML>
  - Behavior: Sets/clears product-level welcome banner templates in `/etc/seedbox/config/welcomeMessages.json`.

- scripts/util/portManager.php assign <user> [service]
  - Behavior: Assigns a unique port from the shared managed-service namespace and persists the reservation; fresh candidates must be bindable on both loopback and the IPv4 wildcard address.
  - Safety: rejects invalid usernames/service names before building reservation paths; `PMSS_PORT_MANAGER_DIR` may override the reservation directory for hermetic tests.
  - Lock failure: assignment and release return an error without changing reservations when the shared port lock cannot be acquired.
  - Assignment and release recheck the reservation path after acquiring the lock; a concurrent change is handled using the current assignment state.

- etc/skel/install-media-stack.sh
  - Logging helpers write diagnostics to stderr so command substitutions capture only data. The installer merges stderr into its console/log tee; a missing reservation reports the app and full-update remedy before the unguarded port assignment exits non-zero.
  - Login setup: Servarr log growth resets the 600-check inactivity budget; both waits share a 3600 s per-app first-start ceiling, with fatal markers checked first. Autobrr uses the shared 600-check startup budget. Jellyfin setup/login requests allow 90 s, retaining the pending-verification marker on failure.
  - Autobrr first-start recovery: read-only queries must prove there is no users table and no recorded migration before retrying an interrupted initialization. Query failures and recorded migrations still stop; the post-creation user count remains exactly one (ADR 0360).
  - Credentials: per-app writes check staging, output and atomic publication failures explicitly, even under `--secure-app`. Logins are saved before Servarr, Autobrr or Jellyfin applies them; SABnzbd credential-save failure stops before ini changes. A full run that skips Jellyfin retains its existing credential lines from a regular, non-symlink file.
  - Metadata fetches: stdout contains only a successful response body; failures discard partial bodies and report the app, client exit code and (for curl) HTTP status on stderr, retaining client diagnostics. A successful SABnzbd response without a `-src` asset has a distinct error.
  - Archive integrity: generic download endpoints resolve checksum IDs from final-response filenames or the last redirect captured during the same transfer, falling back to the original URL basename. Known SHA256 mismatches always abort. Missing pins are collected in one exit summary by default; `--strict-checksums` instead refuses archives without a pin or mandatory upstream SHA512 verification. See ADR 0277.
  - ASP.NET runtime: resolves the latest .NET 8 release's architecture-specific URL and SHA512 from Microsoft's release metadata, accepts only the matching official build URL, and requires SHA512 verification before extraction in addition to the existing checksum check. Metadata/download/hash failures abort; dry-run resolves metadata and checks reachability without downloading the archive.
  - File-count quota preflight uses the account's soft file limit and reserves about 20,000 free files before downloading; unavailable or unlimited quota data does not block installation. A later command failure reports quota exhaustion when the account has reached that limit, and the panel shows the specific failure from the install log.
  - Port allocation: consumes root-provisioned `~/.media-stack-port-APP` markers for SABnzbd, Radarr, Prowlarr, Sonarr, Autobrr, and Jellyfin. A legacy configured port is preserved only when no marker exists; a fresh install without a valid marker fails closed and requests a full PMSS update.
  - Shell aliases: full runs back up `~/.bashrc.custom` to a unique adjacent `.pmss-media-stack.*.bak` file and regenerate the marked media alias block; the Jellyfin block is replaced only when Jellyfin installation is enabled. The .NET/PATH block, skipped Jellyfin block and lines outside selected blocks are preserved; dry runs do not write or back up the file.
  - Jellyfin manual recovery: after installation, run `source ~/.bashrc.custom` then `jellyfin`. The generated alias exports `ASPNETCORE_URLS` with loopback and the same validated port selected for installation, including when `network.xml` is absent. Rerunning the installer also upgrades exact legacy PMSS aliases outside marked blocks; unmarked custom aliases are preserved. Avoid raw tmux/dotnet launches that omit this bind.
  - Jellyfin scratch: all managed DLL launches and the generated alias export `TMPDIR` pointing at `~/.config/jellyfin/data/tmp` and require `mkdir -p` to succeed before launching. Reruns also upgrade the exact previous loopback-bound alias. Existing sessions retain their environment until restarted; shared temporary files are left untouched.
  - qBittorrent scratch: every managed start uses `TMPDIR=~/.tmp`, creating the directory as the account with mode 0700 when absent. A linked, non-directory or unwritable path, or a failed environment assignment, refuses the start with a notice or watchdog diagnostic. Running clients adopt it at their next start; scratch writes count against the account quota and shared temporary files remain untouched (Refs #1339).
  - App control: `--start-app=APP` launches only one installed, absent tmux session; `--stop-app=APP` kills only a one-pane session whose launch command contains the installer's app directory. A same-named customer session is left untouched. The closed app list includes Jellyfin, Sonarr, Radarr, Prowlarr, SABnzbd, Autobrr, and Cloudplow. `--start-stopped` skips `~/.<app>Disable` markers.

- etc/skel/bin/install-openclaw
  - Automatic updates: `install --auto-update` records private `~/.openclaw/pmss-auto-update` after successful startup and adds a weekly, account-hashed `update --if-newer` job. Every cron refresh retains it while marked. `update --if-newer` waits up to 300 seconds for the action lock, and skips stopped accounts and equal, older or unreadable npm versions before stopping anything; plain `update` retains its existing behavior. Uninstall removes the marker and all tagged lines.
  - Port allocation: consumes the root-provisioned `~/.media-stack-port-openclaw` marker, writes `~/.openclaw/gateway.port`, and refuses install or start without a valid marker.
  - Browser access: the customer-owned `~/.lighttpd/custom.d/openclaw.conf` preserves `/user-<user>/openclaw` and websocket upgrades behind the account Basic realm plus gateway token auth. Basic credentials are stripped before proxying; Bearer requests without a panel session cookie receive a challenge-free 403. Cookie presence skips only this deny; the existing session/Basic gate still authenticates the request. Bearer-based Control UI config, avatars, media and screenshots require panel session login or an SSH tunnel. Under the action lock, active cron checks replace only a byte-identical old fragment, once; missing or customer-edited files stay untouched. Canonical origin uses the panel's hostname source; trustedProxies is loopback only. Failed panel verification removes the fragment and restarts the account web server again. Uninstall removes it with the same verification.
  - Dashboard handoff: `open-url` requires a live gateway, validates dashboard JSON and prints only a canonical HTTPS URL with the single-use bootstrap fragment and WSS gateway URL. No handoff logging or disk writes. The existing `apps.php?managed=openclaw&action=open` sends a no-store 302; mutations require the shared AJAX POST guard. The top-frame tab is `configure.php#apps` and appears only with a proxy fragment.
  - Quota preflight: before downloading, install checks for 60,000 available file slots below the account's soft file-count limit when quota output is usable; unavailable or unlimited quota output does not block installation.
  - Startup: install and manual start wait up to 120 seconds for the loopback listener; the cron check waits up to 5 seconds. A live process at the deadline is reported as still starting, and status shows listener state.
  - Lifecycle: install or successful manual start writes two watchdog jobs using `$HOME/bin/install-openclaw` in the account's own crontab, plus the optional update job above; check stops retrying after five consecutive failed starts until manual start. Private `~/.openclaw/pmss-stopped` makes stop persistent; install/start clear it. Actions and checks serialize through `~/.openclaw-action.lock`. Repeated installs preserve onboarding, tokens and provider choice.
  - Authentication: a private gateway environment file supplies a token, and the gateway binds loopback only.
  - Model default: only a fresh install with a private, account-owned `~/.virsilipasKey` and a nonempty key plus HTTPS endpoint onboards the `virsilipas/default` OpenAI-compatible provider. OpenClaw stores an environment secret reference, and the gateway reads the current key from that file at startup; an existing account configuration or missing/invalid key keeps skipped provider onboarding.
  - Late key: install without a valid key writes mode-0600 `~/.openclaw/pmss-provider-pending`. Check stats it once; while pending it adopts a valid key only when the primary model is unset, writes mode-0600 `pmss-virsilipas`, removes pending and restarts once. A user-selected primary removes pending without configuration changes.
  - Provisioning: `addUser.php --app-profile=openclaw` writes `.rtorrentDisable` as the account, skips rTorrent start and Pikkumies, and queues account-owned installation in the user's slice only with RAM >= 2048 MiB, >= 60000 free file-quota slots and absent `~/.openclaw`. Unavailable quota or failed gates log a skip. Default provisioning is unchanged.

- etc/skel/bin/install-pikkumies.sh
  - Scope: command run by the account owner, or queued by `addUser.php` as the new user (in the user's slice, with `PIKKUMIES_SKIP_HERMES=1`) when the account has at least 400 MiB RAM (ADR 0090), or the same way for an existing account by `scripts/lib/update/apps/pikkumiesPreinstall.php` on hosts with `/etc/seedbox/config/pikkumiesPreinstall.enabled` (an account is marked in `/var/lib/pmss/pikkumies-preinstall/` once its install succeeds and is not tried again); no root, port, service, or PMSS-managed cron.
  - Self-update: first fetches its newest copy from PMSS main into a temporary file and runs it with `--skip-update` when line 1 is the bash shebang and line 2 is `# PMSS: Pikkumies Installer`; otherwise the local copy runs. The fetched copy deletes its temporary file. `--no-self-update` keeps the local copy (ADR 0090).
  - Lifecycle: writes only `~/.mcxPikkumies` (git checkout with fast-forward updates), `~/pikkumies` (symlink), and `~/.virsilipasKey` when absent and not a link (Pulsed Media endpoint in `endpoint=`, empty `key=`). Through `pikkumies install`, it adds one daily `pikkumies update` crontab line tagged `# pikkumies-update` and one per-minute line tagged `# pikkumies-cron-tick` (PHP only unless a scheduled job is due) and preserves every other line, and puts `pikkumies` on `PATH`: a symlink in `~/.local/bin` or `~/bin` when either is on `PATH`, otherwise one marked block in `~/.bashrc` and `~/.profile`.
  - Local settings: PMSS does not edit files inside `~/.mcxPikkumies` because the Pikkumies updater stops on edited tracked files; use `~/.virsilipasKey` (platform key), `~/.pikkumiesKey` (a provider of the user's own, read first) or `~/pikkumies/local/`.

- scripts/util/systemTest.php
  - Behavior: Read-only probe of system readiness (binary versions, config presence);
    intended post-provision. When `/etc/openvpn/openvpn.conf` exists it also reports
    `OpenVPN service`: OK for `openvpn@openvpn` active (running), WARN for any other
    state, such as `activating (auto-restart)` with its restart count; no row when the
    unit is not installed, systemd gives no answer, or it is stopped and disabled.
  - Filesystem text evidence: `scripts/lib/systemStatus.php` requires NUL-free
    strings before matching source-list contents or formatting CLI symlink targets.
    Malformed source reads use the existing codename-mismatch warning in both
    reports; malformed link reads use the unreadable-target warning. Valid text,
    row order, single-read behavior and callback exception propagation are unchanged
    (ADR 0155). `SystemStatusFilesystemTextSafetyTest` covers these boundaries with
    injected callbacks; execution stays on the testing VM/CI.

- ~/bin/support <message> (etc/skel/bin/pmssSupport/supportCommand.php)
  - Behavior: Saves a read-only support snapshot under `/home/<user>/.support/requests/` and submits the same snapshot to the configured support inbox.
  - Inputs: Reads `/etc/seedbox/config/support.php`, `/etc/seedbox/config/version`, and the optional service and client IDs from the root-owned provisioning store `/etc/seedbox/config/users/<user>.json`, falling back to the account's own root-owned billing markers (0 when absent or unreadable).
  - Delivery boundary: All PHP dependencies are delivered in `~/bin/pmssSupport/`; none require `/scripts/`. Root usage alerts share the installed `/etc/skel/bin/pmssSupport/` config and mail code. The existing permission sweep makes `support.php` account-readable (0664, config directory 0775); no config permission change is required.
  - Flags and overrides: `-h`/`--help` prints usage and exits successfully; `PMSS_SUPPORT_CONFIG_PATH` overrides the support config file path before the `PMSS_CONFIG_DIR` default is consulted.
  - Delivery: Prefers a local `sendmail` binary when present, otherwise attempts direct MX SMTP delivery to the configured support inbox.

- scripts/util/performanceBaselineCollect.sh [--output <file>]
  - Behavior: Collects a lightweight JSON baseline (timestamp/kernel, selected sysctl keys, TCP retransmit counter, optional vmstat/iostat samples) for before/after tuning comparisons.

- scripts/util/update-step2.php
  - Behavior: Legacy consolidated phase-2 script (superseded by modular `lib/update/*`), retained for compatibility. Do not extend unless migrating behavior into modules.
  - Preflight: checks disk space on `/` and `/home` (fatal if <3 GiB), dpkg lock availability, APT cache writability, and basic network reachability; logs `preflight_ok` or `preflight_error` JSON events.
  - Respects `PMSS_UPDATE_LOCK_ENV`; when absent, acquires the global update lock (`PMSS_UPDATE_LOCK_FILE`) with the same bounded non-blocking busy-skip behaviour as `scripts/update.php`.
  - Step classes: post-package orchestration can be classified as `must_succeed`, `soft_fail`, or `skip_if_missing`; `must_succeed` failures after package phase completion emit `step_failed` (`severity=error`) and abort phase 2. Unknown class strings fail closed as error-severity failures instead of silently downgrading policy.
  - Logrotate convergence: calls `pmssLogrotatePoliciesInstall()` to install and verify PMSS-managed policies for `/etc/logrotate.d/pmss-update`, `/etc/logrotate.d/rsyslog`, `/etc/logrotate.d/wtmp`, `/etc/logrotate.d/btmp` and `/etc/logrotate.d/openvpn`; the rsyslog policy keeps OS logs daily with `maxsize 500M` and `auth.log` for 92 days, and the wtmp and btmp policies keep four monthly generations (login records are kept at least three months, ADR 0355; security logs are kept longer on purpose and `safeRootCleanup.php` removes them last, ADR 0357); the openvpn policy rotates `/var/log/openvpn/*.log` daily with `copytruncate`, `maxsize 100M` and 35 generations (ADR 0409).

## Customer Bonus Display – `etc/skel/www/scriptsIncBonus.php`

- `pmssCustomerBonusDisplayStateRead(string $bonusPercentPath='../.bonus', string $bonusQuotaPath='../.bonusQuota'): array`
  - Output: `['unit'=>'percent|gib', 'value'=>int, 'state'=>'applied'|'zero'|'absent']` for the customer-facing additional-resource banner. `state` is what `pmssCustomerBonusDisplayNoteBuild()` switches on.
  - Read order: an unsigned integer `.bonus` value is authoritative and represents a percentage; otherwise a positive `.bonusQuota` value represents GiB.
  - The GiB fallback is aggregate additional quota and may combine earned bonus with paid addon disk; this marker alone cannot split those components. The Info resource table can use the separate backend-provided `~/.planDisplay` split (ADR 0362).
  - A `.bonus` of `0` returns `['unit'=>'percent', 'value'=>0, 'state'=>'zero']` and stops — it does **not** fall back to `.bonusQuota`. When `.bonus` is missing, malformed or unsafe the helper tries `.bonusQuota`; if that is also absent it returns `['unit'=>'percent', 'value'=>0, 'state'=>'absent']`. The helper never derives a percentage from quota bytes.
- `pmssCustomerBonusDisplayTextBuild(array $state): string`
  - Formats loyalty percent states as `BONUS: N%` and aggregate `.bonusQuota` fallback states as `ADDITIONAL DISK SPACE: N GiB` so paid space is not presented as a gift.
- `pmssCustomerBonusDisplayNoteBuild(array $state): string`
  - Describes an applied GiB fallback as additional disk already included in the displayed quota; percentage states retain the loyalty-bonus wording.

## Customer Panel Frame Source – `etc/skel/www/index.php` and `welcome.php`

- Before tab initialization, the outer panel exposes qBittorrent's live framed
  namespace and `updateMainData` callback through guarded parent-window APIs.
  Frame discovery uses `qBittorrent.ClientData`, independent of tab-key casing,
  skips cross-origin siblings and returns no namespace when no matching frame exists.
  A guarded viewport `getCoordinates` supplies Mocha's drag/resize underlay.
  This preserves in-page navigation (ADR 0021) and the frame's stored preferences.
  Options Save can still reload the outer panel; real-browser acceptance must
  verify tab restoration, preferences, layout and dialog closure after delivery.
- The outer panel owns the browser title on both frame paths: `<short hostname> <vendor name> Dashboard`. It reads the system hostname without shelling, falls back to `php_uname('n')`, escapes the title as HTML, and defaults missing or invalid vendor names to `Pulsed Media`. Frame-source title elements are omitted so only the outer title remains.
- Remote `guiFrames` remains the default and primary on-load frame-definition source; bundled definitions remain its failover.
- Before remote loading, exclusive one-byte write probes in home and `www` must succeed and flush; each probe is removed. Failed probes (including hard quota exhaustion) select local frames without running the remote heal. Remote output is buffered and discarded; output, a non-array result, or a thrown error selects local frames and cancels any heal reload, retaining the file-manager tab (#891).
- Write-probe cleanup attempts removal even when closing the stream throws.
  Ordinary results, exclusive creation, one-byte writes and flush ordering stay
  unchanged; combined cleanup faults follow PHP's normal exception precedence.
  `IndexWriteProbeCleanupSafetyTest` covers isolated I/O faults with memory
  streams; execution stays on testing machines.
- The customer may select bundled definitions through the welcome-page control. The preference is represented only by the customer-owned `~/.guiFramesLocalOnly` marker; an absent marker restores remote-primary behavior.
- The write accepts the fixed `local` and `remote` values through a same-origin AJAX POST, refuses symlinked or conflicting marker paths, and remains reversible and idempotent.
- Local frame definitions suppress only the remote frame-definition request. They do not promise a fully network-free panel, and receive navigation changes through server PMSS updates rather than the remote on-load update path.
- `pmssCustomerContextualHelpLinkBuild()` renders the panel's `(?)` wiki link only for items registered with a published wiki page; an absent or unknown item renders no link.

## Customer File Manager URLs – `etc/skel/www/filemanager.php`

- A successful Settings save returns to the current folder listing without retaining `settings=1`.
- Settings persist in the account's `.config/filemanager-settings.json`, outside skeleton sync. Missing or invalid settings fall back to the script defaults; writes replace the JSON atomically without rewriting PHP source.
- Preview, Open, and DirectLink URLs retain the request script's directory (such as `/user-<username>/`) when tinyfilemanager has not selected a mapped multi-user root.
- The fallback runs after mapped-root selection so enabling tinyfilemanager's multi-user mode cannot double the request prefix.
- File and folder names, paths and link targets are encoded for the place they are printed in: `fm_enc()` for text and attributes, `fm_url_path()` or `urlencode()` for URLs, `fm_js()` for script strings, `fm_json()` for JSON replies. A name is shown and submitted unchanged.
- Actions on several entries (copy, move, delete, archive) take plain names of the open folder. A submitted value with a separator in it is not acted on and the action reports an error.
- A download answers one byte range with exactly the asked bytes (206), an unsatisfiable one with 416, and anything else with the whole file. Account copies are replaced by the skeleton sync; `pmssUserFilemanagerDownloadRows()` gives a regular copy that the sync left in place the same lines.
- The page requests no configuration from the upstream project. The two controls that showed its content (Check Latest Version on the help page, the help button of the advanced editor) are not part of the PMSS copy.

## Customer Server Status – `etc/skel/www/welcome.php` and `stats.php`

- Welcome is a status-first home (ADR 0147): a status strip (storage, traffic over the rolling 30 days, memory, server uptime) with the loyalty bonus chip in its header, alerts only when something needs the customer, app tiles from the shared app status reader, a Connect card, and one What's new list. Every figure comes from the existing readers (quota snapshot, traffic files, cgroup memory state); nothing is recomputed.
- Panel tab order (ADR 0148): Welcome first, Configure last; every other tab by priority, highest first, ties in today's order. `~/.customFrames` lines may carry a fifth field, a priority from -99 to 99; `key||||N` moves an existing tab. Defaults: Pikkumies 40; OpenClaw 50 when `~/.rtorrentDisable` exists. While `~/.rtorrentDisable` exists there is no ruTorrent tab.
- Welcome AI credits (ADR 0148): with a valid `~/.virsilipasKey`, a fifth status card filled from `welcome.php?credits=1` (credits, newest-grant bar, about how many default-model questions, credits used in 30 days: settled charges, the sum of the credit service's daily credits over 30 UTC days including today, left out when the service sends no daily list, never tokens; numbers only, never the key), cached 60 s in `~/.cache/pmss-welcome/credits.json`.
- Welcome Get help (ADR 0149): a folded form in the Help card. With a valid `~/.virsilipasKey`, `welcome.php?support=1` (POST + `X-Requested-With`) opens a ticket through `https://pulsedmedia.com/remote/ticket.php` with the key as Bearer, after removing common password and key forms; billing questions and accounts without a key get the client-area form link. Answers JSON `{ok, ticket, message}`, never the key. The Help links start with the billing service page when `.billingServiceId` exists. Where the Pikkumies ask bar shows and a key exists, Not working and Slow go first to `welcome.php?support=pikkumies` (POST + `X-Requested-With`; runs `pikkumies ask --nonce=` as the account; answers `{ok, pikkumies, message, sent}`), and `welcome.php?support=activity` (GET) answers `{state, line, at}` from `pikkumies eternal activity --json`; both run Pikkumies only where its windows run and only when the installed build has the verb's code file.
- Welcome News (ADR 0148, replaces ADR 0147's single list): two parts, the four newest announcements (dated) and the ten newest articles from the panel feed (title only); no wiki edits.
- The traffic card and the traffic alert use the same over-cap result. An over-cap account without an active throttle marker reports the cap as policy, not current speed; an active marker reports its effective Mbps value. The over-cap or throttled alert links to the service's traffic upgrade, or KB article 36 when the billing service ID is unavailable; the card offers Add traffic from 80% when the billing service ID is known. Unlimited plans show used traffic without a bar. Display readers expose `limitKnown`: only a successfully parsed base-limit file is known, including an explicit zero for unlimited. Missing, unreadable, empty or invalid limits keep the numeric zero fallback but show usage with `limit unavailable`, without a cap or unlimited label (#1304).
- The bonus chip reads `Loyalty bonus +N%` (`.bonus`), `Bonus disk +N GiB` (`.bonusQuota`), `Loyalty bonus 0%` only for a recorded zero, and `Loyalty bonus · how it works` when nothing is recorded. A positive billing service ID adds a `Manage plan` chip linking to `clientarea.php?action=productdetails&id=<serviceid>`; product add-on availability is not known on the node.
- What's new pins the two newest WHMCS announcements, then the newest blog posts and at most two wiki changes, six rows in one format. Remote content (announcements RSS, panel feed, remote heading) is cached per account in `~/.cache/pmss-welcome/` for 15 minutes and served stale when a fetch fails; `welcome.php?news=1` refreshes it after paint.
- When the update-only `statsHelpers.php` has not arrived, `stats.php` returns
  HTTP 200 with a short reload notice instead of failing during the guiv heal.
  The facade checks its complete set of local statistics modules before loading
  any of them; partial module delivery retains that same reload notice. Collection,
  service status, traffic, resource projection, resource HTML and Chart.js output
  have separate owners (ADR 0156). Existing helper names and rendered bytes remain
  stable; saved resource display values still precede raw numeric fallbacks.
- `statsHelpers.php`, `storageHealthNotice.php` and `webCgroupMemoryStatus.php`
  also support older delivered loaders with only `pmssWelcomeRequireLocalHelper()`.
  That path checks every sibling is a readable, non-symlink regular file before
  loading the group in order. Missing loader APIs expose no group API; a refusal
  from the newer batch API never retries through the legacy API.
  `PanelFacadeLoaderCompatibilityTest` covers both loader versions and incomplete
  groups. Consolidating the three legacy branches requires proof that the shared
  helper version arrives before every caller through both delivery paths
  (ADR 0022); the updater manifest alone does not establish that guarantee.
  API availability is part of compatibility: a complete legacy-loader delivery
  still leaves `pmssWelcomeRequireLocalHelpers()` undefined, as asserted by
  `testLegacyLoaderLoadsCompleteGroupsInOrder()`. Defining a facade-local batch
  replacement would change that observable contract (ADR 0322).
  The 2026-12-20 DRY recheck inventoried 5,644 tracked paths and compared
  3,918 PHP, shell, JavaScript, CSS and PHP-prefix/shebang sources, including bundled
  code and extensionless commands. Variable-normalized six-significant-line windows
  (180-byte minimum) found 834 groups spanning at least three files. The same
  comparison across 1,101 paths outside selected vendor/test/support trees found
  six overlapping groups, all in these three facades. These fingerprints do not
  exclude duplication below the thresholds. Facade and compatibility-test review
  reconfirmed the delivery prerequisite above; the architectural stop applies.
  No extraction was made: runtime LOC delta 0, concepts delta 0; consolidation
  remains unmet. Cooling-period and harness files stay unchanged; tests stay on CI.
- `statsLive.php` (loaded by `stats.php` through `pmssWelcomeRequireLocalHelper()`; the block is simply absent when the helper has not arrived) prints
  the "Node load vs. your share" block from two root-written artifacts: `/var/lib/pmss/public/node-live.json` (node sums) and
  `/var/lib/pmss/live/<own user>.json` (own samples, `root:<user> 0640`). Customers never receive another account's samples (ADR 0126).
  Each `node-live.json` sample carries `t`, `dt`, `cb` (busy CPU-seconds), `ct` (total CPU-seconds), `mu`/`mt` (memory used/total bytes, used = MemTotal - MemAvailable), `tx`/`rx` (primary-interface bytes) and, once two snapshots carry the counter, `cs` (steal CPU-seconds, already inside `cb`). Outside readers poll the file for node statistics, so keys are additive: renaming or removing one breaks a reader.
  The trend column is labelled "Last 24 h"; the legend explains that its thin lines show the node total and the customer's own usage for each row over that period (Refs #1252).
  Additive `tx_capacity`/`rx_capacity` fields hold Mbit/s capacities for the sampled interface (zero means unknown). Detection supplies both directions; a configured shaping rate for that interface limits egress only, and supplies egress capacity when detection is unavailable. No guessed speed is published. Network bars and trends use the latest sample's capacity, clip at 100%, and hide when it is unknown or absent; numeric rates remain visible (Refs #1141). Each average and trend cell with unknown capacity shows "Capacity not sampled yet". Directions are independent, and older capacity samples never replace an unknown latest capacity (Refs #1253).
- `pmssStatsChartOptions()` caps the shared Traffic, CPU, Storage I/O, and IOPS chart x-axis at six visible date ticks and gives legends explicit point markers, width, and spacing (Refs #878).
  Edge dates align inward, and the y-axis width is at least seven pixels per
  character in its longest tick label plus fourteen pixels of padding, retaining
  any wider measured width. Axes remain readable when canvas text measurements
  report zero without recovering the browser's hidden metrics (Refs #975).
- The Storage I/O text block emits explicit newlines between read, write, and
  operations values; PHP template close tags otherwise consume source newlines (Refs #879).
- The Storage I/O text uses saved display values when present and formats raw
  read/write bytes for month, week, day, and hour when display values are absent.
- `pmssWelcomeHomeServerMetricHtmlBuild()` renders host uptime as the server card after the memory card, labeled as shared-server data. The host-wide load average is not shown on Welcome (it is the server's run queue, not the account's load); the Info tab keeps its own load view.
- `/proc/uptime` is read directly from the customer tree without shelling and fails soft to `unavailable`.
- `info.php` renders the `/home` RAID notice first, then a full-width standing
  Server storage row. The row is absent when `/proc/pressure/io` is missing,
  unavailable when it cannot be read or parsed, and heavy when live five-minute
  full I/O PSI reaches 20% or fresh `/home` ioping exceeds 100 ms.
- `readLimitNotice.php` shows a neutral Disk read limit box with a heading, small
  disk reads per second and the recalculation cadence. High demand in the last
  interval references the previous limit if the new limit rose. Budget notices
  take priority. Missing, malformed or stale status hides the entire box.
  An invalid optional sample hides only history (ADR 0232, Refs #1251, #1447).
- `welcome.php` retains an alert-only notice, with RAID taking precedence over
  heavy host pressure. Root cron publishes the optional ioping measurement to
  `/var/lib/pmss/public/host-pressure.json` at mode 0644. Snapshots older than
  15 minutes, future-dated, malformed, oversized, or symlinked are ignored;
  customer PHP never loads operator `/scripts`.

## Customer Torrent-State Backup – `etc/skel/www/scriptsIncBackup.php` and `welcome.php`

- `welcome.php?backup=download`
  - Streams a gzip-compressed tar archive directly to the authenticated customer without retaining a server-side copy.
  - Includes only the fixed, customer-owned rTorrent, ruTorrent, Deluge, and qBittorrent configuration and session/resume paths returned by `pmssCustomerBackupRelativePaths()`; media and unrelated account paths are excluded.
  - Rejects unsafe or top-level symlinked paths, runs as the customer UID, and does not accept archive paths from request data.
  - The panel warns that the archive may contain private tracker URLs and separate application credentials.
- `scheduledConfigBackup`
  - Per-user config-store toggle, default off. When true, the daily root cron runs the same allowlist tar primitive as the manual backup under the customer UID.
  - Archives are written as `~/.pmss-backups/config-YYYYMMDD-HHMMSS.tar.gz` with a private `0700` directory and `0600` files.
  - Retention keeps the newest 7 scheduled archives and prunes older files only after a newly written archive is verified as an existing non-empty file inside the same home.

Archive creation and pre-restore snapshots share name selection and one
open/copy/close/reap/rename transaction in the existing delivered Backup part
(ADR 0200). Scheduled files retain exclusive `xb` creation, mode 0600, positive
byte and final-name checks, and post-publication verification. Snapshots retain
`wb`, their existing empty-output acceptance and failure strings. Tar metadata
reads and payload skips share one padded-block loop; only metadata is retained
in memory and subject to the existing 65536-byte cap. Member selection, link
rejection, extraction and retention policy remain at their original boundaries.
Archive output closes and any started pipe is reaped even when setup or copying
throws; a close exception still permits pipe reaping. Tar inspection closes its
gzip stream on every return and on header, metadata or payload exceptions.
Unpublished `.part` removal runs after output closure and pipe reaping, including
when setup, copying, cleanup or publication throws. A successful rename ends
part-file ownership; post-publication verification keeps its existing policy.
Lone throwables propagate unchanged; combined cleanup faults retain PHP's normal
`finally` precedence. `CustomerBackupPartCleanupSafetyTest` uses intercepted I/O
and memory streams on the testing machine.

Failed gzip header reads discard any partial member list and use the existing
restore member-list failure message before member selection or extraction.
Empty-string EOF and zero-block endings retain their existing results.
The read-only rTorrent process scan closes its directory on matches, exhaustion,
and enumeration/status-read exceptions; original exceptions still propagate.
Isolated backup transaction and restore probe tests cover these failure paths
and the unchanged successful results without reading live process state.

Restore selects from the tar header reader, retaining exact member spellings
alongside normalized paths for allowlist, type and destination checks. GNU long
names and PAX paths restore without PharData iteration or extraction, including
existing backups with paths over 100 or 255 bytes (Refs #972). Conflicting types,
links, traversal and existing symlink destinations remain excluded; backslashes
are excluded because GNU tar treats them as literal filename bytes.
GNU tar must accept a full archive listing before snapshot creation or writes,
preserving format/checksum rejection previously provided by PharData.
After the pre-restore snapshot, GNU tar reads only the selected NUL-delimited
names from stdin, with recursion and wildcard matching disabled, verbatim list
handling, no owner/permission preservation and an empty `TAR_OPTIONS`. Directory
selection cannot reintroduce skipped children. A short/failed list write or a
nonzero tar exit returns the existing failure result and snapshot path. The
customer UID, audit result shape, live-client refusal and disk precheck remain.

## Customer Whole-Account Service Restart – `etc/skel/www/scriptsIncAppsHtml.php` and `scriptsIncActionJs.php`

- `pmssActionScriptJs()` keeps its browser body in the existing healed action
  part; `CustomerActionScriptCharacterizationTest` locks those generated bytes.
  Extracting required siblings first needs their external heal allowlist and
  sync-list entries, followed by verified delivery before loader activation
  (ADRs 0022 and 0099). The local skeleton inventory cannot establish that gate.
- Welcome and Apps render one shared `Your apps` section and use its read-only status JSON to queue the customer-owned restart endpoints for rTorrent, enabled Deluge/qBittorrent/rclone/slskd/Copyparty frontends, stopped media-stack tmux apps, and Lighttpd.
- Requests run sequentially as the authenticated customer; qBittorrent retains its account-password synchronization challenge, media-stack recovery retains its same-origin AJAX POST gate, and failures do not prevent later services from receiving their request.
- The Lighttpd request is sent last so its graceful restart cannot interrupt earlier panel requests. Media-stack recovery uses the existing `--start-stopped` path and preserves live tmux sessions.

## Customer Apps Controls – `etc/skel/www/scriptsIncAppsStatus.php` and related parts

- Apps and Configure share wiki rows and consecutive-category LinuxServer groups
  through `appsRuntime.php` (ADR 0174). Their surrounding layouts and search modes
  remain page-specific. Missing new renderers use the existing updating response.
  Requiring `appsLsioCatalog.php` remains standalone and returns the same ordered
  `name`, `title`, `description`, `category`, `image`, and `guide` fields; its source
  stores the first four fields and derives both links from `name`.
- Catalog refactoring must preserve both the returned array and the generated
  source contract. `appsCatalogCharacterizationTest` locks serialized field order,
  exact generator reproduction of the delivered snapshot, and loading without
  panel dependencies. ADR 0174 already consolidates the page traversals and
  derived URLs; the snapshot's static record count is not evidence of additional
  execution paths that can be removed by moving or reformatting its data.
- Install and bulk-start controls call the shared media-stack actions directly. Loading, error, and recovery controls apply boolean UI state; absent controls and payloads retain their existing no-op behavior.
- Both `welcome.php?status=1` and `apps.php?status=1` emit the same live tmux, native-process, marker, and media-stack auth state; both are read-only. `?log=APP` reads only the selected media app's own log, capped at 16 KiB, twenty lines, and 300 characters per line with HTML escaping.
- Catalogued toggle-app rows render Open disabled even when the app process is running. The browser enables the link only after a successful GET to that app's panel route, with caching disabled and a five-second timeout. HTTP errors (including the pre-reload 404), network failures and timeouts keep it disabled and retry after two seconds while the button remains on the page. Initial rows, refreshed rows and completed actions share this check (Refs #1247).
- Welcome tiles retain their plain Open link when a newer healed page runs with an older host helper lacking `pmssCustomerAppOpenRoute()`. When the helper is available, route readiness behavior is unchanged (Refs #1258).
- A media app's tmux state is running only when its sole pane was launched from that app's installer directory. The root watchdog uses the same check; a same-named shell session is not an app.
- If the guiv-delivered Apps status part is absent, that Apps feed returns HTTP 503 JSON with `updating: true` and a reload message. The shared status poll shows the message in app rows and stops retrying; other transient failures still retry.
- While the stored media-stack launcher pid belongs to this account and its command line exactly matches the panel-launched installer, its `poll` status takes precedence over partial install markers: the Media Stack group shows one progress row and no app controls. A stale pid reused by another process does not keep the panel in Installing state. The shared status poll runs every five seconds until the installer exits, then renders app rows or the existing failure message and Install action. Media per-app controls require `appsRuntime.php` in the customer tree.
- The web install launcher closes its standard streams before returning the POST response; its PID file records the installer process used by status polling.
- All state-changing customer endpoints require POST with `X-Requested-With: XMLHttpRequest`. A GET action returns HTTP 405. qBittorrent retains the HTTP 428 password-sync challenge.
- Media app stop writes `~/.<app>Disable`; start removes it; restart preserves it. The observe-only watchdog publishes `off` with zero failures for marked apps, and bulk recovery skips them. Native frontend stops signal only account-owned processes in the panel's mount namespace whose executable resolves to the app's native binary allowlist; Deluge's Python entry points also require an exact interpreter and script match.
- Root-side Deluge Web configuration and port changes use the shared native stop predicate for system and account-selected entry points. A Deluge Web process outside those install paths is left running.
- slskd and Copyparty start only after account-UID PHP writes a mode-0600 config and separate random service login, followed by a secured marker. Their port-manager-assigned listeners bind to loopback and retain `/user-<name>/<app>/` through the lighttpd proxy. Root stores crash counts outside home: five consecutive starts missing at the next watchdog run yield `gave up`; restart clears that gate. The Apps row reads owner-only login and account-written `running`, `stopped`, `not secured`, or `gave up` state.
- qui bootstrap checks `create-user` output for the existing-account response before accepting its exit status, including exit 0. That response requires a successful `change-password` with the regenerated service secret on stdin before publishing the private Login file and secured marker. A failed password change preserves the previous Login file and leaves the app unsecured; an unchanged bootstrap never rotates credentials.
- qui account CLI capture attempts all remaining pipe closes and then terminates
  and reaps only its still-owned child after an I/O throwable. Already-reaped
  children remain untouched. Lone throwables propagate unchanged; later cleanup
  faults retain PHP's normal `finally` precedence. Command bytes, credential stdin,
  concatenated stdout/stderr and ordinary result pairs retain their contracts.
  `ToggleAppQuiCommandCleanupSafetyTest` uses memory streams and fake process
  operations; execution stays on testing machines.
- qui repair saves its generated password atomically at mode 0600 in `~/.pmss/apps/qui.login.pending` before config/CLI writes. Interrupted retries reuse that password; malformed, non-private or symlinked pending files refuse repair. Login and the secured marker still require successful account setup; pending state is retired only after marker publication (ADR 0101, Refs #1271).
- Rows with `credentialStore` (Scryer: `.local/share/scryer/scryer.db`) keep a valid saved Login on repair while that store is a regular file, because the app seeds its admin only when it creates the store; every drifted file, mode and marker is still rewritten (ADR 0101, Refs #1242).
- slskd optionally sources the account-owned mode-0600 `~/.config/slskd/slskd.env` at launch for `SLSKD_SLSK_USERNAME`, `SLSKD_SLSK_PASSWORD` and semicolon-separated absolute `SLSKD_SHARED_DIR` paths. Configure's Soulseek form requires the account password, writes atomically as the account at mode 0600 and preserves the previous file as `slskd.env.prev` (0600). It refuses symlinked settings directories, file or backup paths, validates bounded UTF-8 fields and existing absolute shared folders, and never displays, returns, logs or puts the Soulseek password on argv. Blank password retains the saved secret only for the panel's canonical format; custom content requires a new password and is backed up before replacement. A Soulseek password matching the PMSS account password is refused. Saving stops slskd and signals the watchdog only with a regular, non-symlink `.slskdEnable`; otherwise it leaves the app off. Root and bootstrap never read or rewrite the owner file. Missing, symlinked, foreign-owned, non-private or syntactically malformed files are skipped by the account launch shell. Restart from Apps in Configure after hand edits; managed YAML retains higher precedence and exact-byte validation (ADR 0101).

---

## User Management (CLI)

- `scripts/lib/users.php` keeps a snapshot distinct from the live repository.
  Construction loads `all()` and, when nonempty, prunes stale entries and reloads.
  `getUsers()` returns that snapshot; inherited `get()` and `all()` read storage.
  Inherited `set()`, `remove()` and `pruneStaleEntries()` do not refresh it.
  `addUser()` and `modifyUser()` refresh only after a successful write;
  `removeUser()` and `prune()` reload after their repository operation.
  `prune()` compares the cached count before pruning with the reloaded count,
  returning at least zero. Replacing the snapshot with live reads or refreshing
  it in inherited mutators changes observable behavior. Characterize these
  mixed API sequences before consolidating the repository layers.

- `scripts/util/userConfig.php` retains its CLI arguments, output channels and
  exit policy. `user/userConfigPrepare.php` parses and validates the existing
  account, handles welcome-only exits, merges named changes and persists before
  strict lighttpd refresh, GPU policy and throttle display writes.
  `userConfigLimits.php` then publishes bonus/traffic/IOPS settings fail-soft.
  `userConfigServices.php` owns GPU and cgroup/Docker actions behind the existing
  `userConfigRuntime.php` include. Torrent setup, quota application and the
  owned-process restart stay in the CLI, in their original order (ADR 0321).

- Boolean option parsers in `scripts/lib/user/userConfigParse.php` retain
  different input contracts despite sharing their text grammar. Docker accepts
  integer `1` and `0` through string normalization; GPU and public-request
  streaming reject non-string values except the absent `null` and bare `true`
  sentinels. Both stricter parsers also reject NUL bytes before normalization.
  All three return `null` for absence, reject bare `true` or empty text with
  `--<option> requires true or false`, and reject other invalid values with
  `Invalid --<option> value`. Their option-specific exception messages are part
  of the CLI contract. Replacing the GPU/public-request wrappers with the Docker
  parser directly would relax validation; a shared parser must preserve these
  type, byte and diagnostic policies.

- `scripts/lib/user/userConfigStore.php` retains the durable store API, per-user
  locking, required-field checks and display-cache orchestration. Pure payload
  and user-map normalization live in `userConfigPayload.php`; canonical/legacy
  reads and guarded JSON publication live in `userConfigPersistence.php`
  (ADR 0246). Billing defaults share one traversal, and feature toggles share
  one ordered default table. Legacy aliases, numeric coercion, sorted keys,
  canonical precedence, low-memory Docker policy, ownership and modes retain
  their existing contracts. Helpers are internal to the store's include.
  Locking limitation: `setValue()` reads and mutates the current record inside
  `update()`'s per-user lock, but `setSuspended()` and `setMovedUntil()` read
  before calling `persist()` or `set()`. Those whole-record writes preserve
  only `VALUE_KEYS` from the subsequently locked read; another writer's changes
  to other fields between the two reads can be overwritten. Moving these
  setters onto an atomic mutation path changes concurrent behavior and needs
  separate characterization of interleaving and display-cache publication.
  The architectural simplification audit stopped at this boundary without
  changing runtime code or claiming a LOC/concepts reduction.

- `scripts/lib/userLifecycle.php` remains the shared lifecycle load point.
  Its audit, web-root, and service modules retain the existing function API
  (ADR 0187). Audit callers share one context-and-write entrypoint, preserving
  extra-field precedence, JSON field order, text bytes, and root-only output.
  The `argv` field masks the credential words of the account scripts (ADR 0410).
  Web-stack verification logs the same observed state that determines its
  return code; dry runs retain their launcher result and skip process checks.

- Transfer completeness statistics reject failed `du`/`find` pipelines, including
  failures in their formatting stages, before emitting aggregate counters.
  Byte and file counters above `PHP_INT_MAX` use the existing unavailable-statistics
  path. Both aggregate and legacy byte parsers reject NUL bytes anywhere in raw
  probe output before trimming or matching, using the same `null` result.
  Valid aggregate bytes, legacy `du` parsing, mount-summary fallback and
  advisory thresholds remain unchanged.

- Shared traffic and IOPS integer setting parsing accepts non-negative values
  only when PHP can represent them as an integer. Oversized decimal strings and
  floating values take the existing parse-failure path before persistence.

- `scripts/util/writeHomeMarker.php <user> <marker> <value>` accepts unsigned
  decimal marker values, including zero and leading zeroes, only when they fit
  a PHP integer (`.bonus` at most 300).
  Invalid or oversized values retain exit code 4 and the existing stderr error
  before any write. It records the value in the root store
  (`/etc/seedbox/config/users/<user>.json`, key named in `homeMarkerRegistry.php`)
  under a per-user lock first; if that fails it logs a line and exits 7 without
  writing the home copy. The home file is a display copy (ADR 0213).

- `scripts/util/writePlanDisplay.php <user> disk=PLAN,EXTRA,TOTAL ram=PLAN,EXTRA traffic=PLAN,EXTRA cpuw=PLAN,EXTRA iow=PLAN,EXTRA threads=PLAN,EXTRA bonus=PCT,CAP [price=CENTS,CUR]`
  records the backend's complete resource split under `planDisplay` in the root
  user store before publishing `~/.planDisplay` as JSON with `root:<user> 0640`
  through `pmssWriteManagedFile()` and its root-stage publisher. Store failure
  exits 7 without publishing. `UserConfigStore::set()` preserves this key.
  Every required key appears exactly once; unknown/duplicate keys, wrong arity,
  signs, non-integers and overflow fail before writes. Sizes are GiB (disk and
  monthly traffic) or MiB (RAM), bounded at 100000000; weights at 10000; CPU
  quota percent at 100000 (0 uncapped); bonus percent/cap at 1000. Optional
  monthly price is cents up to 1000000000 and a three-uppercase-letter currency.
  Exit codes: 0 success, 1 usage, 2 bad user, 4 bad value, 5 unsafe home,
  6 non-root, 7 write failure. Diagnostics use stderr; stdout stays empty.
  The payload is `{"v":1,"disk":{"plan":1000,"extra":500,"total":1800},"ram":{"plan":1024,"extra":512},"traffic":{"plan":2000,"extra":500},"cpuw":{"plan":100,"extra":50},"iow":{"plan":100,"extra":50},"threads":{"plan":100,"extra":50},"bonus":{"pct":30,"cap":30}}`;
  optional `price` is `{"cents":1250,"currency":"EUR"}`. These are invented examples.
  Root code never reads the home copy (ADR 0213).
  The Info page's `statsAccountResources.php` preflights its customer-only state,
  model and bounded-reader helpers before defining the render entrypoint.
  `~/.planDisplay` must be a regular, nonlinked JSON file of at most 4096 bytes
  with schema version 1 and the same field bounds. Missing/invalid data leaves
  plan/extras unknown; the table uses quota soft limits and the legacy bonus
  percentage instead. Disk bonus is applied total minus plan minus extras;
  negative results hide the disk split. Other splits disappear when their sum
  disagrees with the applied config/traffic limit. Traffic is unlimited only
  for a known zero limit. Storage warns at 90%/100%, traffic at 80%/over 100%,
  and RAM at active throttling or process usage over its limit. CPU and BFQ
  bonus formulas mirror enforcement, showing maximum priority at 10000/1000.
  Capped CPU threads use quota percent divided by 100. Optional price divides
  the monthly amount by applied storage in decimal TB; positive billing IDs
  link to Buy extras. Partial helper delivery retains the original Additional
  resources block unchanged (ADR 0022). See ADR 0362 for the decision.

- scripts/addUser.php USERNAME PASSWORD RAM_MiB QUOTA_GiB [trafficLimitGB]
  - Library loading: Includes resolve from the script directory, independent of the caller's working directory.
  - Alternate form: `scripts/addUser.php --user=USERNAME --password=PASSWORD --ram-mib=RAM_MiB --disk-quota-gib=QUOTA_GiB [resource options]`
  - Behavior: Creates Unix user with `/etc/skel`, sets password or generates one,
    sets expiry far future, ensures bash shell, records to per-user config store (`/etc/seedbox/config/users/<user>.json`),
    assigns lighttpd port, applies config (`userConfig.php`), configures per-user
    lighttpd, regenerates nginx, starts rTorrent and lighttpd, refreshes network,
    queues permission fix; optional traffic limit persists to runtime traffic files (user config store always writes `trafficLimit=0`).
  - Resource passthrough: Supports optional `--traffic-limit-gb`, `--traffic-cap-mbit`, `--upload-throttle-kib`, `--cpu-weight`, `--io-weight`, `--io-read-bw`, `--io-write-bw`, `--io-read-iops`, `--io-write-iops`, and `--cpu-quota-percent` flags while preserving the legacy positional form.
  - Resource options share one specification and projection across creation and reconfiguration (ADR 0080). Creation keeps raw nonempty values; targeted updates use explicitly supplied values; full updates retain defaults. Named option precedence and help order stay fixed.
  - Bonus display state: optional `--bonus-quota-gib` accepts a non-negative integer; positive values are atomically written to `~/.bonusQuota` as `<user>:<user> 0640` during post-provisioning, while omission or zero leaves the artifact absent.
  - Help: `-h` / `--help` prints structured usage and exits successfully.
  - Parse failures: missing or invalid CLI arguments print usage/error text to stderr and exit non-zero.
  - Guardrails: Per-user lock file prevents concurrent addUser runs for the same username.
  - Guardrails: Before `useradd`, removes a regular cron spool for the username only when its owner UID has no account; claimed or unusual entries abort provisioning for inspection.
  - Guardrails: After `useradd` and before service starts, preserves a screen socket directory owned by the new UID. A directory owned by another UID is moved whole into a newly created private directory before GNU `rm --one-file-system` removes it (ADR 0121). Unsafe paths or failed removal abort provisioning; screen creates its fresh directory on launch.
  - Guardrails: After `useradd`, addUser converges the symlink-safe per-user `.lighttpd` directory before initial credential sync; an unsafe or uncreatable path fails provisioning and retains early rollback.
  - Guardrails: Rejects reserved system/service usernames to avoid future account collisions.
  - Recovery gate: When `/etc/passwd` already contains the username, addUser may self-heal only if the latest `###ADDUSER_JSON` summary for that user is a recent internal `FAIL` and both per-user `rtorrent` and `lighttpd` are inactive; the stale account is cleaned before retry. All other existing-user cases still abort.
  - Recovery gate: When the current run fails after `useradd` but before `userConfig.php` completes, addUser reuses the stale-account cleanup path on shutdown so `/etc/passwd`, `/home/<user>`, ports, lock files, and the per-user config store do not linger half-created.
  - Signal guard (ADR 0358): the failed-provision cleanup refuses, and logs why, when the name resolves to a passwd entry that is not a customer account (uid below 1000, a home other than `/home/<user>`, or a uid another passwd entry shares); a name with no entry signals nothing and is cleaned as before.
  - Fail-fast: Aborts on existing user, orphaned home directory, failed cleanup of stale failed-provision state, failed `useradd`, failed `changePw.php`, or failed `userConfig.php` to avoid unsafe overwrites.
  - Nginx readiness: Before reporting success, requires single-user config regeneration, `nginx -t`, and the checked shared nginx restart. Failure emits `nginx_restart_failed`, exits 1, and retains the configured account for repair; it does not roll back the account after user configuration has completed (ADR 0231).
  - Logs: `/var/log/pmss/addUser.log`, shared user logs (`/var/log/pmss/users.log`,
    `/var/log/pmss/users.jsonl`), and per-user logs under `/var/log/pmss/users/<user>.log`.
    Emits `###ADDUSER:SUCCESS|FAIL|ERROR` summary markers for grep plus
    `###ADDUSER_JSON:{...}` with explicit `success`/`exit_code` fields for automation.
  - Output: With non-TTY stdout, emits empty heartbeat lines during silent steps (useradd, skeleton copy, service setup), so a reader with a short silence timeout stays attached for the whole run (#1187). TTY output is unchanged.

- scripts/changePw.php [--jsonl] [--password-stdin] USERNAME [PASSWORD]
  - Behavior: Sets the Unix password (generated if omitted), writes the per-user htpasswd and any existing qBittorrent config with the account's privileges, and prints the password.
    Generated credentials are 9 to 14 characters (length drawn at random) drawn entirely from the CSPRNG (ADR 0245), with alphanumeric first and last characters.
    `--password-stdin` reads one line in place of the positional value; an empty line generates a random password and EOF without a line fails. The positional form remains available for existing callers.
    On Debian 11 and newer, shadow and htpasswd receive the same `$2y$` bcrypt hash. Debian 10 and unreadable or nonnumeric Debian versions retain the `passwd` and `htpasswd -B` path. Both shadow paths feed credentials through stdin.
    With `--jsonl`, suppresses human status lines and emits one JSON object with the new credential, sync return codes, and `qbittorrent_updated` (`true` when the existing qBittorrent config was updated, `false` when no qBittorrent config was present, `null` before that sync step is reached).
  - Unread stdout: When the caller's stdout reader is gone (addUser passes its own stdout), the credential update still completes and exits 0 on success instead of PHP CLI's exit 255 after a failed write (#1187).

- scripts/suspend.php USERNAME
  - Signal guard (ADR 0358): before its first `usermod`, signal or `userdel`, it asks `pmssUserLifecycleSignalRefusal()` whether the name is a customer account (passwd uid at or above 1000, passwd home `/home/<user>`, a uid no other passwd entry shares, and not one of PM's own service accounts); a refusal is logged as `signal_guard` and exits 1 with nothing changed.
  - Output: With non-TTY stdout, emits empty heartbeat lines during silent steps. TTY output is unchanged.

- scripts/unsuspend.php USERNAME
  - Behavior: Unlocks the account, restores and validates the active web root,
    refreshes nginx, starts lighttpd directly, and verifies that both the
    user-owned `lighttpd` and `php-cgi` processes remain running.
  - Web-login sync (ADR 0117): replaces a populated account htpasswd line only
    with a `$2b$` or `$2y$` shadow hash; otherwise keeps that line and logs `OK`.
    Missing/empty account lines still receive the shadow hash. Unsafe or unreadable
    files log the existing warning. Existing yescrypt entries need the account
    password set again through `changePw.php`; plain Unix-only `passwd` followed
    by unsuspend no longer replaces a populated web login with a non-portable hash.
  - Failure: Still attempts the existing rTorrent start, then exits non-zero when
    the web-stack launch or process verification fails.
  - Output: With non-TTY stdout, emits empty heartbeat lines during silent steps. TTY output is unchanged.

- scripts/terminateUser.php [--dry-run] [--confirm] USERNAME
  - Signal guard (ADR 0358): after the managed-list and passwd checks and before its first `usermod`, signal or `userdel`, it asks `pmssUserLifecycleSignalRefusal()` whether the name is a customer account (passwd uid at or above 1000, passwd home `/home/<user>`, a uid no other passwd entry shares, and not one of PM's own service accounts); a refusal is logged as `signal_guard` and exits 1 with nothing changed. A resume run has no passwd entry to resolve and keeps its proven-uid check. `listPasswdUsers()` skips uid below 1000, so a uid-0 alias or system account homed under `/home/` is not in the managed list.
  - Name-keyed runtime residue: `user/nameState.php` supplies the cron, screen, IOPS, usage-log, stats-cache and linger path inventory to the existing guarded retirement operations. Each group marks remove or archive. After its existing orphan-cron check, addUser reports occupied inventory paths and refuses reuse with `username_state_residue`; it does not automatically discard retained history or remove sockets (ADR 0341).
  - Helpers: `user/terminationCleanup.php` composes shell-step planning, direct filesystem cleanup, ordered rTorrent port discovery and completion verification from `user/termination/` (ADR 0191). Direct file and empty-directory removals share one audit lifecycle; stored port values retain precedence over legacy configuration.
  - Refactoring boundary: `TerminateUserFlowTrait` evaluates the entrypoint in a
    namespace whose host-facing operations record events. `LifecycleSignalGuardTest`
    also executes the entrypoint with intercepted collaborators. The reassigned-UID
    sealing test executes a block selected from the entrypoint, then runs its
    generated shell guards against temporary directories. Extraction must migrate
    these execution fixtures together so the moved code still reaches the
    intercepted operations and assertions; merely updating source locations is
    insufficient. The mode-3 devbox survey established no safe, substantial
    net-negative arc and stopped under the uncertainty rule. Runtime LOC delta: 0;
    concepts delta: 0; no new behavior lock; simplification remains unmet.
  - Resume (ADR 0206): An explicit termination request for a passwd-less name resumes in place only when at least one exact home/recreate-backup path remains. Every existing sibling must be a real directory at its exact path on the `/home` filesystem, with one identical owner UID >= 1000, proven unassigned through readable passwd data and working POSIX lookups. It skips the managed-list/home/passwd guards and the initial account phase only. Confirmation still precedes the bounded `kill_processes_resume` (`pkill -9 -U <uid>`); the proof is rechecked after confirmation. All cleanup from route retirement onward keeps its order, purge semantics and completion rules. The final kill remains name-based, since a UID can be reused during the purge. The lifecycle `start` event includes `resume` and `uid`.
  - Resume refusals: `symlink`, `unsafe_path` (invalid or redirected path), `not_directory`, `not_same_fs`, `owner_mismatch`, `uid_out_of_range`, `lookup_failed`, `uid_reassigned:<live name>`, and `terminate_running` exit 1 and log `resume_refused` with the reason. Process detection checks complete argv and excludes self; no lock file is used. Reassigned-UID refusal identifies the live account and UID as a privacy finding and first seals existing leftover top directories to root:root 0700 through a device/inode-pinned physical directory handle, logging `seal_reassigned_uid_leftover`. Failed seals are reported; dry runs only plan them. No paths are deleted on refusal. With no paths, `nothing_to_resume` retains the existing managed-list refusal text and exit 0. No background worker, rename-aside or automatic sweeper is added.
  - Behavior: Validates the managed user and exact `/home/<user>` path, disables systemd linger and removes tmux and screen sockets under the account UID without a PAM session before `userdel`, then synchronously purges `/home/<user>`, `/home/backup-<user>`, and `/home/backup-<user>.superseded`. Socket cleanup uses `runuser --pty` where supported; older util-linux uses `setsid runuser` with stdin closed. The selected path is logged. After the final process kill, it waits for the user manager to stop before resetting a failed state. The linger, socket, and manager steps are time-bounded and run only when the initial passwd lookup succeeds.
  - Scope: The backup purge targets only the two exact recreate-backup paths; it never sweeps `backup-*` prefixes.
  - Linger cleanup: After the final account deletion attempt and before completion verification, normal termination and a proven resume unlink only `/var/lib/systemd/linger/<user>` if the name is still absent from passwd. This retires a flag recreated by Docker maintenance before `userdel`. The existing audited unlink honors dry runs; failed removal still fails the unchanged linger completion check. A remaining or newly assigned account retains its flag. A linger flag alone does not authorize resume.
  - Output: With non-TTY stdout, emits empty heartbeat lines during silent steps, including preflight and synchronous purge. The existing completion line remains the last non-empty line. TTY output is unchanged.
  - Removal: Removes ordinary contents first, clears immutable attributes only from the remaining residue, and retries removal — so the recursive attribute walk never traverses a full account.
    Each pinned purge pass first lazily detaches mounts strictly below its root, deepest first, from `/proc/self/mountinfo`. Discovery or detach failure prevents that pass's recursive work. Removal uses `--one-file-system --preserve-root=all` (including glob operands), and immutable scanning uses `-xdev`. The shared helper also protects recreate's superseded-archive purge; dry runs do not execute it. See ADR 0320 for limitations and verification.
    Decoded mount targets containing `.` or `..` components, repeated separators or a non-root trailing slash refuse the complete snapshot before any detach. Canonical kernel targets, including dotted names and `/`, retain their selection and ordering.
    Mountinfo parent IDs must be unsigned decimal digits, device numbers must be unsigned decimal `major:minor` pairs, and mount roots must be absolute. A malformed fixed field refuses the complete snapshot before any detach or recursive action; valid kernel rows retain their command bytes.
  - Completion: After the final cleanup, exit 0 and print `## Done. User termination verified.` only when every purge step ran, the immutable clear and leftover removal of each path succeeded (the first removal fails by design on immutable files), the passwd entry and linger file are absent, and all three paths are absent. Otherwise exit 1 and print `## Incomplete: <first failed check or step label>`. The lifecycle end event records `OK` or `INCOMPLETE`.
  - Dry-run: Logs planned removal work without deleting those paths; its final line is `## Done. User termination flow completed (dry run).` and does not claim verification.
  - Safety: Direct cleanup helpers reject NUL-containing paths and skip malformed/out-of-range rTorrent port values before unlinking reservation files. The recursive purge step builder accepts only exact managed home or recreate-backup paths for valid usernames; invalid paths throw before a shell step is built.
  - Slice cleanup: After the final account deletion attempt, require both the name and captured positive UID to be absent, remove only that UID's guarded drop-in directories in `/etc/systemd/system/` and `/etc/systemd/system.control/`, and reload after removals. Refused/failed cleanup or reload exits 1 with `## Incomplete: remove_slice_dropins` unless an earlier completion check already failed; dry runs preserve the directories (ADR 0160).

- scripts/recreateUser.php USERNAME RAM_MiB QUOTA_GiB
  - Signal guard (ADR 0358): right after the passwd lookup, before the runtime lock, the backup moves and `pkill -u`, it asks `pmssUserLifecycleSignalRefusal()` whether the name is a customer account (passwd uid at or above 1000, passwd home `/home/<user>`, a uid no other passwd entry shares, and not one of PM's own service accounts); a refusal is logged as `signal_guard` and exits 1 with nothing changed.
  - Pikkumies: Clears the root-owned preinstall marker only after the skeleton rebuild succeeds; the next staged update can reinstall it.
  - Pre-flight: Before backup handling or process termination, exclusive private write probes must succeed in `/home`, the port runtime directory (or its parent before creation), and `/etc`; failure names the path and leaves the account untouched.
  - Behavior: Acquires a per-account runtime lock, then kills user processes;
    if `/home/<user>` exists, makes it private to root
    and moves it within `/home` to `backup-<user>`. Rebuilds from `/etc/skel` with the new
    home private to root. Renames `data`, `session`, and `.local/share/pmss` from the
    backup into vacant destinations (including skeleton directories holding only
    a regular `.gitkeep`, which is removed). Directory moves require the source
    and destination parent on the same device before placeholder removal and
    verify the moved inode after rename. Then restores root-owned billing/contact
    files (`.billingServiceId`, legacy `.billingId`,
    `.billingClientId`, and `.notifyEmail`) and the account-owned `.htpasswd`.
    Each source is read once through a non-blocking handle that must be the
    named single-link regular inode with the required owner; the copy is
    written to a private exclusive file beside the destination and renamed
    into place. Billing files retain `root:<user> 0640`; `.htpasswd` becomes
    `<user>:<user> 0640`. Billing sources outside the file-type or
    ownership contract stay in the backup and are reported; a `.htpasswd`
    outside it stops the rebuild.
    The bonus display copies `.bonus` and `.bonusTraffic` are rendered from the
    root store (`bonusPercent`, `bonusTrafficGiB`, ADR 0213) after the restore,
    through the managed-file writer (`root:<user> 0640`); the account-writable
    backup copy is never read. A missing, zero, non-integer, negative or
    over-maximum stored value writes no file, and a failed write is reported on
    stderr without stopping the rebuild (Refs #1132).
    The home is handed to the user only after restore, before service configuration,
    nginx regeneration, and permissions. Ownership is validated, then the home
    remains account-owned for the `changePw.php` password reset. The backup stays
    root-private during the rebuild;
    after the password step succeeds, its top-level directory is returned to
    `<user>:<user> 0700` so the account can reach files left in it. The shared
    per-user environment pass used by addUser and update-step2 runs after the
    password succeeds and any backup is handed back. A failed pass is logged
    and left for the next PMSS update (ADR 0089). The backup remains
    root-private on password failure. Per-user config overrides stay in the
    backup and their paths are printed for manual review. A missing home leaves
    any prior backup alone.

---

## Pikkumies Eternals and web UIs (contract v1.1)

Synchronous helpers in `etc/skel/bin/pmssHermesRelay.php` close their acquired
streams when listener rechecks, readiness I/O, token inspection or login request
assembly/response I/O throws. A successful connection transfers to its caller;
token unlinking follows successful inspection and closure. Lone throwables
propagate unchanged, and combined close faults retain PHP's `finally` precedence.
Request bytes, results, credential handling and existing access guards are preserved.

This is the shared contract for PMSS, mcxPikkumies, and
mcxPikkumiesAgentboard. ADR 0128 records Eternals and account web UIs;
ADR 0125 covers vanilla Hermes. Paths beginning with `~` are relative
to the account home. `L` means `Config::localDir()`.

- Vanilla Hermes: `install-hermes install --keep-running` records private
  `~/.hermes/pmss-keep-running` and adds reboot/five-minute `check` jobs plus
  a weekly account-hashed `update` job. Reinstall retains opt-in; unmarked
  accounts gain no jobs. Cron failures cannot report a ready install.
  `check` and `update` skip unmarked or stopped accounts; update also skips
  the current PMSS pin. A failed update or a changed customer tree keeps the
  `ready` state and starts the copy that is there. Marked `start` ensures the gateway;
  `stop` also terminates only the UID-checked gateway from its JSON PID file,
  rechecking identity before escalation. Uninstall removes the marker and jobs.
- Install root: `~/.mcxPikkumies/pikkumies`; `L = Config::localDir()` is
  `<root>/local`. There is no `~/.pikkumies` state root.
- Eternal records: `L/eternals/<id>` where `id` matches `^pm[1-9]$`.
  The locks are `L/eternals.lock` and `L/eternals/<id>.run`; the Off marker is
  `L/eternals.off`. The source hold is `L/eternals.hold` with JSON
  `{"until": <ts>}`;
  `hold --until <ts>` applies on both source and target during transfer.
  Successful transfer writes source `L/eternals.off`, keeps its hold, then
  releases and ensures the target. Failed transfer releases the source and
  extends the target hold so a partial copy stays cold.
- Release state: `/etc/seedbox/config/pikkumiesEternals.enabled` is rewritten
  by every PMSS update as root-owned mode 0644. Eternals and both Pikkumies
  screens are on by default for every account. This file is consumed by the
  account runtime and checked during user transfer; PMSS does not use it as
  an activation switch. Removing it by hand is unsupported. No
  `etc/seedbox/config/*.enabled` file is shipped in the overlay.
- Lifecycle: Pikkumies' own per-minute user cron tick keeps the Eternals running
  and resumes them after reboot unless the user quit them. The tmux session is
  `pikkumies`; its windows are `pm1` through `pm9`, named by `id`, with `pm1`
  as Primary. The pinned invocation argv is `pikkumies run --eternal <id>`;
  fleet monitoring matches this argv.
- `pikkumies eternal list --json` returns
  `[{"id":"pm1","state":"running|starting|waiting-for-setup|not-ready|quit"}]`.
  The only states are `running`, `starting`, `waiting-for-setup`, `not-ready`,
  and `quit`; there is no `failing` state. The reported capability flag is
  `eternal`: an existing `pikkumies eternal list --json` means capable.
- `pikkumies ask` reads text on stdin, limited to 4000 chars. Exit codes:
  `0` = sent; `1` = error; `2` = setup not finished; `3` = approval prompt open;
  `4` = rate-capped; `5` = Primary starting; `6` = Primary busy.
  The UI retries exits 5 and 6 every 5 s. `ask` pastes only when Primary is idle.
  Terms pending is NOT an exit-75 refusal: Primary starts and shows the terms prompt.
  Do not emit the string
  `Primary not running`; show state via the list, badges, and launcher pages.
- Simplified UI (UI A): only `pikkumies ui start` starts the process. PMSS
  installs the root-owned binary `/opt/pikkumies-agentboard/agentboard`.
  It uses the Unix socket `L/ui/ui.sock` in `L/ui/` (0700), single-use tokens
  in `L/ui/tokens/` (0700, files 0600, lifetime 60 s), and TMPDIR
  `L/tmp/` (0700). The `pikkumies` tmux server, Eternals, `ask`, `ui start`,
  and UI processes use `TMUX_TMPDIR=L/tmux` (0700) and `TMPDIR=L/tmp`
  (0700), never `/tmp/tmux-<uid>`. Each UI process keeps its own data dir,
  log file, and tmux pid file under `L/ui/<ui>/`. Environment names are
  `AGENTBOARD_MODE=pikkumies`,
  `AGENTBOARD_SOCKET`, `AGENTBOARD_TOKEN_DIR`, `AGENTBOARD_LAUNCHER_URL`,
  `AGENTBOARD_ALLOWED_ORIGIN`, `AGENTBOARD_FRAME_ANCESTORS`,
  `TMUX_SESSION=pikkumies`, and `TERMINAL_MODE=pty`.
- Welcome-page prompt bar: hands a question to Primary. It POSTs
  `{"text": string <= 4000 chars, "nonce": 16-64 of [A-Za-z0-9_-]}` as JSON to
  `pikkumiesOpen.php?view=ask` (same-origin only), which runs
  `pikkumies ask --nonce=<nonce>` as the account with the text on stdin and
  answers `{"accepted": bool, "code": 0-6}` with the `ask` exit code. Exit codes
  5 and 6 are retried three times, 5 s apart, with the same nonce. Nothing is
  queued in browser storage. The UI frames and panel use
  `pikkumies:switch`, `pikkumies:ready`, `pikkumies:reconnect`,
  `pikkumies:rows:1`, `pikkumies:rows:2`, `pikkumies:rows:3`,
  `pikkumies:rows:4`, `pikkumies:rows:5`, and `pikkumies:rows:6`
  postMessage names, always with
  an exact target origin. UI pages accept no inbound postMessage.
  The panel accepts messages only from the panel origin and the active tab
  or bar iframe window. The bar is the panel page `pikkumiesBar.html`; its
  unsent draft is kept in sessionStorage key `pikkumies:draft`.
- `?session=` accepts only `^pm[1-9]$`. Per-UI `ui=` selector values are
  `simplified` (UI A, agentboard fork in pikkumies mode), `hermes` (UI B,
  Pikkumies' Hermes dashboard, "Power user"), `vanilla-hermes-web`, and
  `vanilla-agentboard` (retained selector for vanilla Hermes), and
  `agentboard-pikkumies` (a retained selector that opens UI A only while Pikkumies is
  installed and On).
- UI A is served at `/user-<u>/pikkumies/`, UI B at
  `/user-<u>/pikkumies-hermes/`, and vanilla Hermes at `/user-<u>/hermes/`,
  on the panel address. ADR 0128 records their account routing. The former
  844/845/846 servers are removed, including their default-server files and
  the PMSS-created `/var/www/pikkumies` pages. These screens need no per-account
  public name or certificate. Public-folder names keep their existing purpose.
- UI A receives a bare `https://<host>` allowed origin and frame ancestor.
  Its launcher URL is `https://<host>/user-<u>/pikkumiesOpen.php`; the redirect
  is `https://<host>/user-<u>/pikkumies/?session=pm1#token=<token>`.
  `L/ui/launch-config.json` (0600) records the origin, frame ancestor, launcher
  URL and readlink of the published Agentboard binary. A live socket with a
  missing or different record causes the account UI to stop before restarting;
  the launcher waits up to three seconds for the old socket to stop accepting.
- UI B runs `pikkumies run dashboard` as the account on its reserved loopback
  listener, with `HERMES_DASHBOARD_PUBLIC_URL` set to exactly
  `https://<host>/user-<u>/pikkumies-hermes/`. Its private 0600 credentials hold
  an independent service password and session secret. Both Hermes dashboards
  start with `env -i`, a fixed panel URL, and no credential in the command line.
  UI B signs in through `/user-<u>/hermesLogin.php?ui=pikkumies#token=<token>`.
  Its tokens stay in `L/ui/hermes/login-tokens`; the exchange reaches
  `/user-<u>/pikkumies-hermes/__pmss-session` and cookies use that dashboard's
  path. The default handoff still uses `/user-<u>/hermes/` and its own tokens.
  Logout and account password changes rotate the dashboard sessions and stop
  UI A as the account. The existing per-minute account check remains in place.
- Vanilla Agentboard's retained token path is `~/.config/pmss/ui/tokens/` (0700,
  files 0600, single-use, 60 s, at most eight live tokens). Vanilla Hermes
  uses `~/.hermes/login-tokens`. The launcher accepts `?view=status` for a
  same-origin GET, or an exact same-origin Referer when Fetch Site is absent.
  Status only reads state; it does not start a UI or mint a token.
- Account UI preferences live in `~/.config/pmss/ui/`; absent means Simplified
  for Pikkumies and Hermes web UI for vanilla Hermes. The Pikkumies interface
  choice is `~/.config/pmss/ui/pikkumies-interface`, with `simplified` and
  `power-user` as its only values. The same-origin launcher status view returns
  JSON with `visible`, `ready`, `setup`, and `origin`, without starting the UI or
  minting a token.
- The Agentboard binary is `/opt/pikkumies-agentboard/<version>/agentboard`,
  reached through `/opt/pikkumies-agentboard/agentboard`. It uses the
  `bun-linux-x64-baseline` target. The installer is inactive with an empty
  version or sha256 pin.

The launcher and panel state require the account install and its On state;
no billing identity or certificate lookup participates. Existing account Off,
transfer-hold, memory and one-time setup behavior remains. Simplified Pikkumies
status is ready only with a live account socket and Primary (`pm1`) in state
`running`; a missing Primary, failed list command or unusable list response is
not ready. `waiting-for-setup` retains the setup indication. Hermes readiness
uses the existing loopback sign-in check. The
status JSON `origin` field is the full panel route including its trailing slash;
message handlers derive the bare browser origin from that URL. The vanilla
selectors require the account's completed vanilla install.

---

## Amendment 2026-10-28: account-creation app profiles

This supersedes the OpenClaw provisioning bullet's Pikkumies exclusion above
(see [ADR 0197](adr/0197-account-creation-app-profiles-as-data.md)).

- `addUser.php --app-profile=PROFILE` accepts exactly the keys returned by
  `scripts/lib/user/appProfiles.php`. Names must match `^[a-z0-9-]{1,40}$`;
  unknown or malformed names fail CLI parsing before account creation. The
  omitted option selects `default`, preserving seedbox defaults.
- `default`: rTorrent on, Pikkumies preinstall on, rootless Docker on.
  `openclaw`: rTorrent off, Pikkumies and OpenClaw preinstall on, Docker on.
  `storagebox`: rTorrent and Docker off (#270), Pikkumies on, rclone and Copyparty
  enable markers on. Other apps retain their existing defaults; no torrent
  client is enabled by the storagebox profile.
- `appSwitch.php` supplies config-store defaults to the existing user-config
  apply path before configuration. Explicit `--docker-enabled` wins; the
  existing RAM floor remains enforced. The generic profile walk then runs
  after configuration and before service starts, logging each app's outcome.
- rTorrent off writes `disabled\n` to `.rtorrentDisable` as the account and
  omits its start step. Pikkumies retains its 400 MiB floor. OpenClaw retains
  its 2048 MiB, 60000 free files, absent state and installer gates and existing
  account/slice-contained launch. A failed disable marker still aborts creation;
  preinstall gates and enable-marker failures log their outcomes.
- qBittorrent, Deluge, rclone and each catalogued `enable` app use empty
  mode-0600 enable markers through `pmssReplaceAccountFile()`; a false switch
  makes no marker change at creation. Catalog reads use only
  `pmssToggleAppCatalogRead()`. No profile value becomes a path or command.
- Unknown app IDs in definitions are programming errors covered by tests;
  runtime logs and skips them without failing creation. Profiles do not
  configure products or alter moves, recreates, credentials, bind addresses,
  panel routes, public names, DNS records or certificates.

## Torrent Client Store Artifact Dispatch

`scripts/lib/torrentClients/catalog.php` accepts `system`, `static` and `venv`
artifact kinds. Transmission requires `static` with `rpcUnixSocket=true`;
non-system Deluge requires `venv` with pinned local wheels. Other non-system
entries use the HTTPS URL-list and SHA-256 contract, including non-Deluge
`venv` entries. The generic archive installer is therefore a reachable catalog
path, not an unused predecessor of the Deluge wheel installer.

`scripts/lib/torrentClients/storeInstall.php` dispatches Deluge virtualenvs to
the wheel installer and other virtualenvs to the pinned archive installer.
The archive path requires an absent version directory, validates members before
extraction, checks the staged daemon and sets modes before publishing by rename.
Its `finally` block attempts staging cleanup unless installation succeeded.
Static entries instead try their URLs in order and verify the installed hash.

`scripts/lib/torrentClients/store.php` skips system and disabled entries, retains
existing versions and creates a version directory before installation only for
non-`venv` entries. Merging these installation paths must preserve directory
ownership, artifact validation, publication and cleanup ordering; dropping the
generic archive branch would remove currently accepted catalog behavior.

## Notes for Agentic Coding

The 2026-12-20 DRY survey inventoried 5,640 tracked paths and compared 2,556
PHP, shell, JavaScript, CSS and extensionless sources outside selected bundled
trees. A separate variable-normalized scan of 1,047 runtime PHP files found
25 repeated 40-token windows spanning at least three files. Leading matches
include process UID checks and customer helper preflights; matching fragments
do not establish interchangeable process-selection policies or override the
customer/operator separation in ADR 0016. Fixture review found 315 development
files naming `FunctionObservationTestCase.php` and 199 naming `outputFixture.php`,
already beyond the lane's 100-selected-test limit before indirect consumers.
No safe, substantial consolidation was established; the uncertainty stop applies.
Runtime LOC delta: 0; concepts delta: 0; consolidation remains unmet. This record
changes documentation only; cooling-period and protected harness files remain
untouched. No PHP/shell files or symbols changed; tests stay on the testing VM/CI.

The 2026-12-17 mode-3 survey reviewed the tracked source-size inventory and
operator-side allocator, statistics, storage-health, network, RAID-check and
installer modules beyond the recent-file candidates. Existing shared traversals
leave distinct policies: SMART accepts diagnostic output from nonzero probes,
whereas NVMe requires exit zero; service-port assignment reports after unlocking,
whereas CLI release reports under its lock. Consolidating these branches must
preserve those differences, including observation order.

The 904-line `development/lib/codex-common.sh` is also a decomposition candidate,
but its own `codex_scan_frozen_paths()` protects `development/`.
[ADR 0056](adr/0056-development-runner-preserves-protected-work.md) explicitly
retains that prohibition for autonomous work. No safe, substantial runtime arc
was established within 20 files/2,000 changed lines; the uncertainty stop applies.
Runtime LOC delta: 0; concepts delta: 0; no behavior lock added. The net-negative
objective remains unmet. This record changes documentation only; cooling-period
files and the protected harness remain untouched. Tests stay on the testing VM/CI.

The 2026-12-18 recheck also inspected rTorrent configuration, live/host statistics,
resource/traffic report rendering and Python/pinned-artifact installers. Link-speed
observers retain distinct contracts: MOTD accepts signed sysfs text and preserves
ethtool's unit label, while `network/linkSpeed.php` parses bounded unsigned integer
Mbps and suppresses host fallback when a sysfs fixture is supplied. The broader
survey again reached ADR 0056's frozen pipeline boundary before implementation.
The architectural stop leaves runtime LOC delta 0, concepts delta 0 and no new
behavior lock; the requested simplification remains unmet.

The 2026-12-20 follow-up rechecked older FireQOS, storage-report, MOTD,
rTorrent configuration and statistics internals against the tracked PHP size
inventory. FireQOS already separates acquisition, rendering, application and
reconciliation; storage tables already share section traversal. rTorrent keeps
subclass allocation hooks around locked SCGI reservation and shares migration
read/compare/write ownership. Statistics retain the detached interface described
in [the update workflow](update.md), alongside inline cron processing. Moving
these responsibilities alone would not remove execution concepts. No safe,
substantial net-negative arc was established within 20 files/2,000 changed lines;
the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0; no new
behavior lock; simplification remains unmet. Only this record changed. Diff and
whitespace review applies; tests remain on the testing VM/CI.

Cleanup fixtures compare complete expected batches built from caller-owned case tables;
strict equality covers row count, order, fault identity, leaks and operation traces.
File-acquisition, pipe read/retry and live-stat ring fixtures use the same batches;
expected rows come from parent cases rather than labels echoed by child results.
Fifteen benchmark, quota, cgroup, process-discovery, watchdog and log-reader suites
reuse `CaseRowsTestCase::pmssRunCaseRowsFixture()` for case serialization and JSON
execution. Their setup, embedded scenarios, assertions and test names stay intact;
the existing helper retains child top-level scope and strict result decoding.
Runtime LOC delta: 0; test LOC delta: -15; behavior concepts delta: 0;
duplicated execution wrappers: -15. Execution stays on the testing VM/CI.
Median sorting, peer samples, quota process discovery, account-integrity cleanup,
directory paths and fio capture fixtures share that runner for fourteen more
case tables across six suites. Case catalogs move out of embedded child loops;
scenario bodies still execute at child top level. The cleanup fixture captures
its phase before setting the global case marker used by its shims. Expected
batches, assertions, test names and fault traversal order remain caller-owned.
Runtime LOC and behavior concepts deltas: 0; duplicated loop envelopes: -14.
Quota-refresh, lock-descriptor, command-cwd and temporary-path suites also use
`pmssRunObservationCasesFixture()` for six manually serialized catalogs. Callers
retain traversal order, keyed faults, cleanup and report projection; execution
stays at child top level through the existing strict JSON runner.
Read-completion, quota-path, cgroup-root and RAID-text fixtures embed parent-owned
case catalogs with `var_export()`. Ioping capture fields use the shared mutation
iterator; expected results, traces and fault-identity checks remain caller-owned.
Eight more block-device, ownership-scan, timeout, restart, memsw, watchdog,
backup-part and support-snapshot fixtures use `pmssTestingCaseRowsSource()` for
their list-case envelopes. Tuple unpacking stays at child top level before fault
iteration; keyed catalogs, setup, cleanup and expected rows remain caller-owned.
Rollback, throttle, socket-health, service-recovery, root-guard, fork-counter and
memsw suites use that same assembler for eight more envelopes. Keyed catalogs
are paired with their keys before serialization and unpacked at child top level;
scenario bodies and expected reports stay local. The assembler keeps its existing
interface and plain JSON policy. Runtime LOC delta: 0; test LOC delta: -8;
behavior concepts delta: 0; duplicated envelope sites: -8.
Reflected characterization fixtures share `pmssTestingFunctionExport()` and
ordered `pmssTestingFunctionExports()` batches in
`scripts/lib/testing/filesystem.php`, loaded by `TestCase.php`; fixtures need no
second include. Selection, substitutions and strict mode stay with callers.

Disk-I/O, stream/snapshot, Docker maintenance, termination, watchdog, cgroup-refresh
and port-allocation fixtures assemble their namespace, setup and ordered libraries
through `LibraryFixtureTestCase::pmssLibraryFixture()`. Setup runs before every
library; sibling modules follow their facade in the caller's existing order.
Scenario tables, warning policy, shims and assertions stay with each suite.
Required-file fixtures use `TestCase::pmssRunRepoInlinePhpRequire()` or its JSON variant, retaining include-once policy, load order, environment and stderr routing.

Command-pipe EOF, read, selection, lifetime, observation and clock suites share
`pipesDrainCapture()` from `RuntimeCommandPipeTestCase` for stdout capture around
the namespaced drainer. Optional message, throwable and event wrappers remain
inside that capture; arguments, assertions and borrowed-stream cleanup stay local.

Thirteen more benchmark, quota, statistics, NVMe, nginx, moved-account and pipe-alias
assemblies use `InputObservationTestCase::pmssObservationLibraryFixture()`. Shared
imports precede caller setup; library/module order, warning policy and assertions stay local.

Child top-level loop variables already share their same-named `$GLOBALS` entries;
this does not apply inside callbacks or fixture functions. Scheduler-drift,
bandwidth-read and systemd-state text-container callbacks must publish observations
for their shims. Private-temp `runCase()` and `mutationObserve()` must likewise
publish their arguments across function scopes. Preserve these writes when
applying the [fixture compression guidance](refactoring.md).

Top-level failure lists also use `FunctionObservationTestCase::pmssObservationRowsSource()`:
only the accumulator uses the shared `$rows` name. Scenario inputs, failure details,
assertions and shim publication from callbacks or functions remain caller-owned.
`TextContainerEvidenceTestTrait::pmssAssertObservationEvidence()` shares empty-list assertions;
`pmssRunObservationRowsFixture()` also runs boolean reports with caller-owned initializers.
Keyed process-failure fixtures share `testing/processFailureFixture.php` for
case/phase traversal and `pmssTestingPhaseFaults()`'s ordered primary/pending maps.
Phase selection, assertions, cleanup and repair/probe nesting stay caller-owned.
Case exports reuse `CaseRowsTestCase::pmssObservationCasesSource()` before row initialization.
Rollback, quota recovery, account-transfer, Docker configuration and service-dispatch
fixtures also use this assembler for list and keyed reports. Child setup remains
before row initialization, including declarations, case catalogs and dry-run setup;
the assembler preserves child top-level scope and the existing plain JSON encoding.
Thirteen envelopes across ten suites reconstruct their original sources after
expansion and accumulator-name restoration. Runtime LOC delta: 0; test LOC delta:
-14; behavior concepts delta: 0. Test execution stays on the testing VM/CI.

Callback-local row collections use `TextContainerTestCase::pmssRunTextContainerRowsFixture()`
for array initialization and return. Scenarios retain explicit captures, fault
messages, shim publication and cleanup; composite return values keep their own
envelopes. The shared helper initializes rows before the scenario's setup.
`pmssTextContainerRowsCaptureSource()` accepts a PHP text expression evaluated
in the child, allowing captures to be assigned or combined before serialization.
Both forms share `pmssTextContainerCaptureSource()` for callback assembly;
literal-text callers still export their bytes through `pmssTextContainerSource()`.

- Input-probe and GUI fixtures share `ProcessFixture\observe()` for event/result
  recording; tuple events pass their operation name as the scalar fault key.
  qBittorrent read and cleanup fixtures use the same observer, with explicit true
  results where required and the existing case fault map for throwable identity.
  Benchmark capture, access-log mutation, log-umask and host-stat shims return
  pure values through that observer; acquisition and native mutation stay after
  fault dispatch. Benchmark workload fixtures share the message-capture projection.
  Operation shims, arguments, state changes, cleanup order and assertions stay local.
  Root-cleanup, catalogue, live-stat, aggregate-memory, host-stat and media-port
  fixtures share `operationObserve()` for per-invocation trace reset and pairing.
  Verified-file acquisition, quota report and benchmark metadata/capture fixtures
  use the same observer; acquisitions still record before opening memory streams,
  and dedicated matcher/cleanup faults retain their existing timing.
  Journal selection, completion-marker, memsw preflight and dpkg input fixtures
  also share it. Completion-marker read/write faults use the existing keyed fault
  map; command output arguments and pre-close observations remain caller-owned.
  Restore, readiness, throttle, reconfiguration and watchdog fixtures compose it
  with their existing stdout or throwable capture; resource observations and
  ordered traces remain in each scenario.
  Account-log metadata, benchmark reservation, FireQOS applied-cap, finite-history
  and home-RAID activity fixtures share `InputObservationTestCase::pmssObservationFixture()`
  for imports, local setup, warning promotion and namespaced library loading.
  Their dependency prefixes, shims, inputs and assertions remain caller-owned;
  warning promotion still precedes loading the intercepted library.
  Quota refresh, held-block discovery, dd capture-shape, ioping-target,
  completion-marker and bandwidth-write fixtures use `pmssObservationLibraryFixture()`
  for the same assembly with caller-owned warning policy. Imports, dependency
  order, shims, scenarios and assertions stay unchanged.
  Heartbeat status/cleanup, port-reservation cleanup, memsw process cleanup and
  stderr-capture fixtures also use it, retaining explicit import lists and sibling
  module order. Heartbeat status checks promote warnings only after library loading.
  Support identity/diagnostics, permission convergence, nginx setup/log reading,
  access-log trimming, configuration limits, provisioning-log reads, storage-health
  captures and benchmark command-input fixtures use the same assembly. Explicit
  imports, additional library loads and warning timing remain caller-owned.
  Lifecycle, account-command, repository, installer and CLI-prefix fixtures use
  `LibraryFixtureTestCase::pmssLibraryFixture()` when no observation imports are
  needed. Caller setup and initial state still precede the ordered library loads.
  Audit, rewrite, route, network, archive, discovery and name-state fixtures pass
  ordered repository-path lists to the same assembler. Sibling modules follow
  the first library; later libraries retain their canonical paths and load order.
- Stream-close fixtures share `pmssTestingMemoryStreamClose()` for event recording,
  native release, throwable identity and boolean results. Its default tuple event
  and successful result stay compatible; callers retain scalar/index events,
  handle-identity observations, false-close cases and cleanup precedence assertions.
- Text-input fixtures share conversion-counting objects and named malformed
  containers through `scripts/lib/testing/inputFixture.php`. Callers retain their
  case selection, null/scalar checks, expected refusals and live-stream cleanup;
  throwing objects retain the supplied throwable family and message. Successful
  log conversions use the same object factory.
  Child callback/JSON envelopes share `TextContainerTestCase::pmssRunTextContainerFixture()`.
  Its optional capture list contains PHP variable spellings such as `'$fields'`,
  preserving caller-selected by-value or by-reference `use` bindings; omitted
  captures retain the existing callback. Setup, scenarios and assertions stay local.
  Predicate fixtures share ownership, conversion-count and stream-position assertions through the evidence trait.
  Value-only catalogs merge named containers directly, preserving input order
  without a separate reindexing pass or single-use catalog binding.
  `pmssTestingFieldMutations()` yields `[field, record]` in field/value order,
  replacing one key without converting values; callers retain matrices and assertions.
- Exception type and message-fragment checks use `TestCase::assertThrows()` or
  `assertThrowsRuntime()`, including account CLI, moved-state, torrent config and
  installer refusals. Keep exact-message, throwable-identity and mixed
  success/failure observations explicit; the shared helpers do not express them.
- Mount, quota, port, logging and installer fixtures reuse `pmssWriteFile()` and
  `pmssWriteFiles()` for checked publication and parent creation. Preserve explicit
  directory modes; keep deliberately empty directories and injected runtime writes
  at their callers.
  Standalone catalog payloads use `pmssWriteTempFile()` without a directory-only
  fixture root; related-file fixtures retain their directory and filename layout.
- Single-root fixtures declare `pmssTempDirFixtureArguments()` for inherited setup;
  custom `setUp()` methods call `parent::setUp()` before using that directory.
- Quota ratio, apply and reapply fixtures inherit `testing/QuotaTestCase.php` for
  config/state setup and literal ratio-file replacement. Suite-specific temporary
  prefixes, directory modes, tracked environment restoration and null-versus-empty
  inputs retain their behavior; scenarios and assertions stay in each test class.
- Test environment scopes use `TestCase::pmssWithEnv()` and
  `pmssWithPathPrefixedEnv()` for override/restoration lifetimes. Use
  `pmssWithTrackedEnv()` when the callback changes additional keys. These helpers
  restore absent, empty and populated prior values even when callbacks throw;
  fixture-specific cache and resource cleanup remains with the caller.
- Fixed-result test operations use `TestCase::pmssMakeCallbacks()`; its optional
  event array records the operation key on each call. Captured values are fixed
  when the map is built, including `false`, `null`, and empty arrays. Keep
  argument-dependent, stateful, throwing, and differently named event callbacks
  explicit. Merge overrides on the left so their callbacks retain precedence.
- Quota command, sysfs, ARP, device-probe and package-runner fixtures use that
  factory for immutable observations, including single injected operations.
  Locale writes, PID readiness, plugin/rollback commands, account lookups and
  post-install device counts also use it, retaining stateful callbacks explicitly.
  String log captures use `pmssMakeArrayLogger()`; callbacks that inspect
  arguments, count invocations, change state or throw remain explicit.

The 2026-12-20 DRY survey inventoried 5,649 tracked paths and compared 2,569
source files outside selected bundled trees, including older code and
extensionless commands. Exact six-significant-line windows recurring in three
files selected the file-mode skip guard; function-shape comparisons also found
fixture shims that already delegate to shared helpers and shell quoting across
separate delivery/protected trees. These fingerprints do not prove equivalence
or exclude other duplication. Nine case-loop fixtures were inspected next:
FireQOS acquisition, benchmark-target, nginx-cursor and nginx-reader-close
fixtures restore warning handlers after their loops, before JSON emission;
other candidates retain setup or additional scenarios outside the case loop.
The existing case-row assembler does not own those surrounding steps. No safe,
substantial net-negative consolidation was established, so the uncertainty stop
applies. Runtime LOC delta: 0; concepts delta: 0; no behavior lock added; the
DRY objective remains unmet. Only this record changed. Diff/whitespace review
applies; test execution stays on the testing VM/CI. Cooling-period and protected
harness files remain unchanged.

The 2026-12-22 DRY recheck inventoried 5,681 tracked paths, selecting 3,873
sources by extension, PHP prefix or shebang. Variable-normalized body comparison,
including embedded PHP fixtures, examined 22,167 bodies. Its three-file match
of at least 85 bytes was argv quoting across customer-local, operator and protected
common-harness code. Literal-normalized 45-token windows across 1,048 runtime
PHP sources also selected process enumeration and the panel facade fallbacks.
These fingerprints do not establish interchangeable behavior or exclude other
duplication. Native qBittorrent and Transmission selection require the current
mount namespace and approved executables; the qBittorrent account-write guard
also counts other namespaces mounting its config and excludes version probes.
Facade review and `PanelFacadeLoaderCompatibilityTest` retain ADR 0322's
independent-delivery prerequisite and absent-batch-API contract. The architectural
stop applies before extraction: runtime LOC delta 0; concepts delta 0; no behavior
lock added; consolidation remains unmet. Only this record changed; diff/whitespace
review applies, and tests stay on the testing VM/CI. Cooling-period and protected
harness files remain unchanged.

The 2027-01-01 mode-4 recheck inventoried 5,842 tracked paths and 4,001 source
candidates by extension, PHP prefix or shebang. Six-significant-line windows
(180-byte minimum, variable normalization) outside selected bundled trees found
six overlapping three-file groups: panel preflights and expected proxy-rule text
in tests. Shorter literal-normalized windows and function-region comparisons
also selected fixture assembly and separate delivery/protected copies. These
fingerprints neither prove equivalence nor exclude other duplication.
The five access-log safety suites already share `testing/lighttpdAccessLogFixture.php`;
their remaining overrides retain distinct fault-before-mutation, close-before-fault
and metadata/byte-observation policies. The panel preflights remain local under
ADR 0322. Broad fixture-owner changes exceed the lane's 100-selected-test limit:
direct mentions of `FunctionObservationTestCase`, `CaseRowsTestCase` and
`LibraryFixtureTestCase` occur in 186, 145 and 160 development files respectively.
No safe, substantial consolidation was established; the uncertainty stop applies.
Cumulative runtime LOC delta: 0; concepts delta: 0; the DRY objective remains unmet.
Only this record changes; diff/whitespace review applies, and tests stay on the
testing VM/CI. Cooling-period files and protected harness paths remain unchanged.

The next 2027-01-01 mode-3 review ranked tracked operator PHP and customer PHP
sizes beyond the recent-file candidates, then inspected statistics, pinned
installers, cgroup planning, configuration rendering, skeleton delivery and
media-stack observation. Statistics already share CLI dispatch and checked-text
loading ([ADR 0188](adr/0188-statistics-dispatch-boundary.md)); both concrete
processors run inline under their locks ([ADR 0049](adr/0049-in-script-lock-is-canonical-for-cron-concurrency.md)).
Their remaining aggregation and persistence policies differ: traffic saves its
raw/daily payload even when every parsed line fails, whereas resources report
no valid samples and skip persistence. Skeleton delivery also preserves ordered
account-write and eligibility-gated root-stage attempts
([ADR 0207](adr/0207-accounts-that-cannot-take-a-managed-file-update-receive-it-through-the-root-stage.md)).
These observations did not establish a safe, substantial net-negative arc within
20 files/2,000 changed lines. The safety-uncertainty stop applies: cumulative
runtime LOC delta 0; concepts delta 0; no behavior lock added; the simplification
objective remains unmet. Only this review record changes. Diff/whitespace review
applies; test execution stays on the testing VM/CI. Cooling-period files and the
protected harness remain unchanged.

- Prefer high-level helpers (`runStep`, `pmssRefreshRepositories`, `pmssApplyDpkgSelections`, `pmssUpdateUserEnvironment`) to keep logs/profile consistent.
- Honor environment overrides in tests (`PMSS_*` flags) to avoid mutating the real system.
- Treat vendor/third-party code as read-only unless a narrower rule explicitly allows the change. First-party `etc/skel/www` files are editable normally.
- Keep destructive actions guarded and idempotent; reuse existing conventions.
