# Update Workflow

PMSS updates in two deliberate phases. `scripts/update.php` handles snapshot
selection and staging while `scripts/util/update-step2.php` performs the
heavyweight configuration work after the full repository is in place.

The standalone bootstrap shares archive download/extraction and atomic directory
publication internally (ADR 0158). Its ordered scripts/etc/var dispatcher
validates each tree before dry-run reporting or publication. The etc phase
swaps in the staged skeleton, merges the installed seedbox config and overlays
the remaining config entries; permission repair follows all three trees.
Characterization tests lock the command sequence, exit boundaries and dry-run
output.

## Phase 1 – `scripts/update.php`

Responsibilities:
- Parse the requested source (`git/<branch>`, `release[:tag]`, or a custom repo)
  and optional flags.
- Fetch the snapshot (shallow git clone or release tarball).
- Compare the installed version marker with the fetched snapshot before staging:
  proven backwards moves are refused for unpinned specs (`release`,
  `git/<branch>`) and allowed for pinned specs (`release:<tag>`,
  `git/<branch>:YYYY-MM-DD`).
- Stage the snapshot by replacing `/scripts` and refreshing `/etc` and `/var`
  trees. `/scripts` and `/etc/skel` are replaced, not merged, so stale files do
  not survive: each is copied to a staging directory and renamed into place, so
  an interrupted or failed update leaves the previous tree intact (a failed
  final rename restores it). An empty snapshot skeleton never replaces the
  installed one.
- Record the selected version under `/etc/seedbox/config/version` and
  `version.meta`.
  `version` means the snapshot was staged; `version.completed` equal to it means
  update-step2 finished for that snapshot. A run whose package step still failed
  after recovery runs every later step, then writes neither `version.completed` nor
  `/var/run/pmss/updated`, logs the final `update-step2` phase event as `error`
  (`package_phase_not_converged`) and exits 1 (ADR 0383). A package step that succeeded
  only with one failing third-party source left out (ADR 0386) counts as finished and is
  stamped (ADR 0388).
- Re-run itself once if the fetched snapshot updated `update.php`.
- Invoke phase 2 unless explicitly skipped.
- Keep `/etc/cron.d/pmss` active through phase-1 staging; disable it only for
  the immediate phase-2 handoff and restore it from a shutdown/signal guard.
  The handoff writes `/run/pmss-root-cron-disabled` before removing the cron file.
  Both `rc.local` and cron's `ExecStartPre` respect that marker, keeping root cron
  off through account maintenance, the idle storage benchmark and BFQ restoration
  until phase 2 explicitly restores it. `/run` is cleared at boot, allowing
  recovery after an interrupted update (Refs #1185).
- Self-heal `cron.service` when systemd reports it as masked, because PMSS
  watchdogs, quotas, and traffic jobs depend on root cron.
- If phase 2 exits non-zero after staging, make a best-effort
  `setupPermissions.php` pass before surfacing the failure so
  `/etc/seedbox` remains traversable.

Once the root cron template is deployed, it refreshes MOTD at boot and hourly
using `/scripts/util/motdGenerate.php`, logging to `/var/log/pmss/motdGenerate.log`.
Successful hourly refreshes keep the banner aligned with the staged version even
if phase 2 did not finish; they do not mark that version as completed.

The per-minute systemd service guard also recovers enabled nginx, ssh, cron and
proftpd units that are inactive or failed (ADR 0257). It holds the global update
lock throughout recovery, skipping if that lock is busy or unavailable, so a
deliberate web-stack stop during an update stays stopped. Disabled or masked
units remain untouched. Recovery requires systemd's `running` or `degraded`
state, avoiding starts from the early-boot hardening unit and during shutdown.
Actions and failures appear in `/var/log/pmss/systemdServicesGuard.log`; nginx
starts retain the configuration test and managed-master verification. Cron's
own restart policy is still needed when the scheduler itself is unavailable.

Traffic and resource statistics cron jobs aggregate inline under their run locks
(ADR 0049). This concrete execution policy does not retire the shared statistics
base class's detached interface: inherited batch `runCli()` still defaults to
spawning workers, and `spawnWorkers()` remains directly callable (ADR 0188).
Unlike inline batches, inherited detached batches forward discovered accounts
without filtering them through the inline validator. The existing
`resourceStatsCliCharacterizationTest.php` locks that distinction. Removing this
dispatch mode needs the explicit contract decision and migration plan described
in [the statistics contracts](contracts.md#resource-statistics); moving it to a
different module alone does not reduce the execution concepts.

Immediately before phase-2 handoff, the bootstrap requires 3 GiB free on `/`
and `/home`. It always checks `/` using space available to ordinary users.
When running as root, it also reads `/home` free blocks including the filesystem
reserve, which root can use for maintenance; a failed read falls back to the
ordinary-user measurement. The preflight logs both measurements and warns when
only the root reserve lets `/home` pass.
Phase 2 repeats the same 3 GiB preflight before package work, using the same
root-usable `/home` decision and conservative fallback. Its disk readings and
reserve warning are logged independently after handoff.
The phase-2 web-stack cleanup stops/disables the system lighttpd service and
limits lingering lighttpd/php-cgi probes and signals to the effective UIDs of
`root` and Debian's `www-data` service account. Tenant processes stay running;
their configuration and health remain with per-account maintenance. A missing
system account skips its cleanup rather than broadening the process match.
The existing guard still defers the system stop when a running account has
under 64 MiB available. The lighttpd watchdog likewise defers an automatic
restart of a running instance and logs a per-account warning. Disabled and
suspended account stops still run. Normal-space restart behavior is unchanged;
a stopped service may still receive a start attempt.

rTorrent prelaunch logs a warning when its bounded session-directory creation
command returns a nonzero status without timing out. The existing start attempt
continues; timeouts still stop prelaunch. `RtorrentSessionCreateResultSafetyTest`
covers command arguments, diagnostics and continuation with intercepted operations.
Execution belongs on the testing machine; devbox verification checks PHP syntax only.

Common flags:

```
/scripts/update.php [<spec>] [--repo=<url>] [--branch=<name>] \
    [--dry-run] [--dist-upgrade=<max>] [--scripts-only]
```

- `--dry-run` – exercise the staging logic without copying or running phase 2.
- `--dist-upgrade=<max>` – perform a Debian dist-upgrade (one major step per run) but never beyond the specified maximum; then continue with phase 2 to rebuild compiled components. If `apt-get full-upgrade` still fails after its recovery retry, or the host does not report the target release afterwards, the run stops with a non-zero exit and phase 2 does not run. Each apt/dpkg step of the upgrade gets a 7200 s deadline (`PMSS_DIST_UPGRADE_APT_TIMEOUT`, 0 for none) instead of the 1200 s command default.
- `--scripts-only` – deploy the new `/scripts` and `/etc/skel` content but skip
  `update-step2.php`; useful for emergency repairs. This mode MUST NOT invoke
  `apt`/`apt-get` or make any other package manager changes; it only stages
  repository files.
- `--repo`/`--branch` – override the default repository when building a `git/*`
  spec on the fly.
- A `git/` spec whose rest starts with `/` names a local repository path (a clone
  or a git bundle): `git//srv/pmss.bundle` uses branch `main`, and
  `git//srv/pmss.bundle:beta` uses `beta`.

### Phase 1 Quick Reference

| Flag / Mode | Behaviour | Verification Steps |
| --- | --- | --- |
| *(default run)* | Stages the selected snapshot and launches phase 2 when the hand-off is not skipped. | Confirm `/var/log/pmss-update.jsonl` contains `update_step2_start` and `update_step2_end`; inspect `/etc/seedbox/config/version` for the expected spec. |
| `--dry-run` | Parses arguments and logs planned staging actions without touching the filesystem or invoking phase 2. | Check the JSON log for `update_step2_skipped` with reason `dry_run`, then run `git status --short` to ensure no tracked files changed; review `/var/log/pmss-update.log` to confirm intended operations. |
| `--scripts-only` | Updates `/scripts` and `/etc/skel` from the snapshot, records the version, and skips `update-step2.php`. Never runs `apt`/`apt-get` or alters package state. Also refreshes skeleton permissions and FTP config when helpers are available. | Verify `/var/log/pmss-update.jsonl` shows `update_step2_skipped` with reason `scripts_only`; optionally run `/scripts/util/systemTest.php` to confirm services remain healthy. |
| `--dist-upgrade=<max>` | Runs the dist-upgrade helper (from `scripts/lib/update/distUpgrade.php`) to perform a one-step Debian release upgrade, capped at the requested maximum, then continues with phase 2. | Check the JSON log for `dist_upgrade_start`/`dist_upgrade_end` and `update_step2_start`/`update_step2_end` entries; review `apt` output in `/var/log/pmss-update.log`. |
| `--repo` / `--branch` | Overrides the repository or branch when resolving a `git/*` spec before staging. | Confirm the resolved spec under `/etc/seedbox/config/version.meta`; optionally run `/scripts/update.php --dry-run` with the same flags to validate fetch and staging. |

Version specs normalise user input so `main`, `git main`, and `git/main` produce
identical results. If no spec is supplied the previously recorded one is reused,
falling back to `git/main`.

Source-request decoding stays inside the standalone bootstrap: one option table
classifies flag and value spellings, and Git/release parsing fills one source
record. Version-label serialization shares the pin suffix; ordering decisions
and marker content dates each have one result path. Legacy spellings, precedence,
URL splitting and literal-zero behavior are locked by
`UpdateSourceRequestCharacterizationTest` (ADR 0181).

Dated git pins resolve against commit history, not the clone's local reflog.
They fetch the missing history and detach at the commit selected at or before
the cutoff; an incomplete history or a date preceding every commit fails before
staging. Date-only pins mean midnight in the host timezone; minute pins use
`:00` seconds. Pinned runs require more transfer and temporary disk space than
ordinary shallow updates. A stored dated spec follows the same rules on reruns.

Every run emits structured events to `/var/log/pmss-update.jsonl`, making it easy
to audit which spec was applied, whether the run was dry, and if phase 2 was
invoked.

Runtime lock descriptor discovery requires native integer device/inode fields
from both the held stream and each descriptor snapshot before exporting child
closures (ADR 0049). Unusable handle metadata clears the exported list without
scanning; unusable descriptor metadata skips that entry and continues. Valid
identities retain sorted, unique descriptors and the existing shell prefix;
the caller keeps its stream. `RuntimeLockFdMetadataSafetyTest` intercepts the
observations with a memory stream. It runs on testing machines; devbox checks
only changed-file PHP syntax.

Before staging, `update.php` logs the installed-version → fetched-version
transition. When both sides expose an orderable date and an unpinned target would
move backwards, the run exits with a clear refusal. If either side is
unparseable, the guard logs `indeterminate` and proceeds so a malformed or
legacy version marker cannot brick the update path. To perform an intentional
rollback, pin the target explicitly, e.g. `release:2026-01-21` or
`git/main:2026-01-21`.

## Phase 2 – `scripts/util/update-step2.php`

The entrypoint loads dependencies, registers recovery and acquires the lock,
then includes `update/step2Preflight.php`, `step2System.php`, `step2Services.php`,
`step2Apps.php`, `step2Users.php` and `step2Finalize.php` in order. `step2Lock.php`
provides its lock definitions. Account-path permission operations retain their
entrypoint ownership for the existing policy inventory. These are include
parts of one execution flow: they share the entrypoint scope, including the
distribution record and the cron-restored reference captured by shutdown recovery.
They are not standalone commands.

Completion checks share `pmssUpdateStep2HandleSoftResult()` while retaining the
ownership check's strict boolean success and the benchmark's integer-cast status.
Permission phase events still surround the command before failure reporting.
`UpdateStep2PhaseBehaviorTest` executes the phases with intercepted host effects,
checking exact failure payloads, continuation, sorted installer selection and
cron recovery gates. Existing quota, BFQ, permission, service-order and web-refresh
tests execute the same flow or its isolated operations. Tests run on the testing
machine; devbox verification checks syntax on changed PHP files only.

Quota mount configuration adds journaled-quota options and `commit=60` only to
fstab entries whose filesystem type is `ext4`. Other types are left untouched
by those two policies and produce a warning that PMSS per-user quota is not
enforced on the host. The boot-recovery `nofail` policy still applies to every
filesystem type. This does not add native quota support for other filesystems
or remove incompatible options written by earlier updates.

Quota recovery after a failed `quotaoff` rejects a declared type's contradictory
on/off rows in the combined `quotaon -p /home` observation (ADR 0159). An off row
and zero exit status cannot override an on row for that same type and mount.
Valid observations, per-type command bytes and the successful-quotaoff path stay
unchanged. `QuotaRecoveryContradictoryStateTest` isolates command and file probes;
execution belongs on the testing machine, with changed-file PHP lint on the devbox.

Scheduled RAID-check planning treats NUL-containing mdstat observations as
unreadable before parsing or per-array sysfs reads. This retains the existing
`mdstat_unreadable` warning and `checkarray --all` fallback policy (ADR 0028),
including when corrupt text contains plausible array rows. Valid selection,
sysfs precedence and empty-host handling remain unchanged.
`MdadmCheckarrayObservationSafetyTest` covers these boundaries with private
fixtures; execution stays on testing machines, with changed-file PHP lint here.

Short quota-header reads authorize fresh-file recovery only when `fstat()` on
the opened stream confirms a non-negative file size below eight bytes (ADR 0159).
Failed, malformed or larger size observations retain the non-fresh recount path;
the original stream still closes on refusals and thrown metadata failures.
Full headers and genuinely truncated files retain their existing decisions.
`QuotaHeaderShortReadSafetyTest` intercepts file and quota operations, covering
both quota types, every short length, metadata failures and cleanup precedence.
Execution stays on testing machines; devbox verification checks changed PHP syntax.

Deleted-file quota discovery rejects NUL-containing proc roots before filesystem
probes and parses PID directory names with the shared exact unsigned-integer
decoder. Overflowing names cannot alias a representable process through a cast.
Unusable roots retain the unknown `null` result; invalid PID names remain skipped.
Valid PID bounds, leading-zero normalization, ownership filters and block totals
retain their behavior. `UserProcHeldDiscoverySafetyTest` intercepts every process
observation; execution stays on testing machines, with changed-file PHP lint here.

The shared `blockDeviceLeaves.php` topology walker rejects empty or NUL-containing
sysfs roots before filesystem probes or visitor callbacks. These inputs retain
the existing empty, incomplete-topology result, so callers keep their own fallback
policy. Valid roots, traversal order and leaf selection remain unchanged.
`BlockDeviceLeavesInputSafetyTest` checks these boundaries with intercepted probes
on the testing machine; devbox verification checks changed-file PHP syntax only.

Systemd preparation repairs legacy per-UID drop-in precedence, including orphaned
UIDs, with backups and one reload after the repair batch. See
[ADR 0160](adr/0160-per-uid-slice-dropin-precedence-and-cleanup.md) and
[cgroup policy](cgroup.md) for file names, safety checks and termination cleanup.

The cgroup v1 memory+swap applier (ADR 0298) validates both live sysfs limits as
complete, representable unsigned decimal readings before planning writes. NUL
bytes, numeric suffixes and overflow retain the unreadable-limit error exit with
zero as the unavailable value. Valid readings, surrounding whitespace, kernel
unlimited values and write ordering remain unchanged. `UserSliceMemswInputSafetyTest`
covers parsing and boundary wiring on the testing machine; devbox checks use
changed-file PHP syntax validation only.

The target parser independently rejects NUL-containing `MemoryMax` values before
trimming, retaining its null fallback and the applier's unreadable-limit exit
before usage reads or writes. This supplements the shared systemd reader's raw
capture guard; valid decimal bounds, whitespace and `infinity` remain unchanged.
The same input-safety fixture covers direct parsing and isolated applier refusal.

NUL-containing `memory.stat` usage observations saturate at `PHP_INT_MAX`, reusing
the existing refusal to lower memsw below observed usage. Valid usage and
missing-field defaults retain their current interpretation; raising and infinity
rollback remain available (ADR 0298). `UserSliceMemswUsageInputSafetyTest` isolates
all host I/O while checking the cron's live and dry-run refusal paths.

The bounded sysfs writer requires an open stdin stream after launch. Missing,
closed or non-stream stdin retains the false result after terminating and reaping
the owned child, without attempting stream I/O. Only a native `true` close result
can certify success. Valid command bytes, payload, timeout and cleanup order stay
unchanged. `UserSliceMemswPipeEvidenceSafetyTest` intercepts process operations
with memory streams; execution belongs on the testing machine, with changed-file
PHP syntax checks on the devbox.

Bounded command-pipe draining rejects non-finite start times before observing
either pipe and requires finite native floating-point clock readings before
deadline arithmetic. Invalid observations use the existing stream-failure result,
retaining captured bytes, optional diagnostics, mirroring and caller-owned streams.
Finite clocks retain the strict deadline comparison, including backward readings;
unbounded capture leaves the clock unused. `RuntimeCommandPipeClockSafetyTest`
covers these cases and throwable identity with memory streams on the testing
machine; devbox verification checks changed-file PHP syntax only.

Shared slice setup keeps host sizing, I/O directives, related drop-ins and live
limit refresh in separate modules behind `systemdSlicesEnsure.php` (ADR 0192).
The manager's descriptor and log-namespace files share one ordered publication
loop through the existing managed writer. Template failures, root protection,
legacy TasksMax repair, diagnostic bytes and reload order retain their contracts.

Phase 2 executes with the full repository mounted locally, so it may load shared
helpers from `scripts/lib/update/…`. The orchestrator is intentionally thin and
mostly wires together specialised modules, while keeping a few one-caller steps
inline:

```
scripts/lib/update/distro.php          # OS detection and legacy self-heal
scripts/lib/update/environment.php     # dpkg/apt environment guards
scripts/lib/update/filesystem.php      # warning-only filesystem preflights
scripts/lib/update/repositories.php    # sources.list templates and apt refresh
scripts/lib/update/systemPrep.php      # cgroups, slices, base locale and perms
scripts/lib/update/systemPrep/sysctl*   # host profile, settings, baseline write
scripts/lib/update/services/*          # runtime templates, legacy daemons,
                                       # mediainfo installer, security tweaks
scripts/lib/update/userMaintenance.php # per-user refresh and skeleton/cron sync
scripts/lib/update/networking.php      # network template seeding & rollout
scripts/lib/update/runtime/*           # shared runStep/logging/profile helpers
```

The sysctl pipeline retains its existing includes and public helpers (ADR 0264).
`sysctlProfile.php` owns hardware observations, `sysctlSettings.php` owns policy,
and `sysctlText.php` owns assignment parsing, overrides, rendering and change
reports. `sysctlTuning.php` retains ordered managed publication and reload gates;
`sysctlSummary.php` publishes the hardware summary. Reports and summaries share
ordered string settings: reports keep duplicate occurrences, while summaries
keep the final value and sort keys. NIC detection retains the first valid default
route even when that route's speed is unreadable. Policy values remain governed
by the existing port-reservation, IPv4-only and memory-floor ADRs.

The lighttpd/nginx lifecycle helper retains its definition in the entrypoint and
keeps phase 2 as its only caller; its pending-refresh flag precedes every action.

The access-log trimmer requires a native nonnegative opened-inode size and an
explicit single-link count before truncating. Missing or malformed size/link
metadata retains the existing `path_changed`/`multiple_links` skips. Age expiry
requires a positive native size and, when the first line has no usable timestamp,
a native mtime; unknown mtime cannot become epoch evidence. Valid size precedence,
timestamp parsing and retention policy stay unchanged (ADR 0337).
`LighttpdAccessLogMetadataSafetyTest` covers refusals and compatibility with
intercepted operations and memory streams. Tests run on the testing machine;
devbox verification checks changed-file PHP syntax only.

Stream completion coverage arms final metadata exceptions and errors behind
refused or throwing closure, retaining exact fault identity and event prefixes.
`StreamCloseEvidenceSafetyTest` checks fresh-call recovery for reservations,
bounded log tails and access-log trimming, plus faults after successful closure.
`LighttpdAccessLogCleanupSafetyTest` checks recovery after every existing refusal
and competing cleanup fault, retaining byte and stream-release assertions.
Runtime LOC and behavior concepts deltas: 0. Devbox checks changed-file PHP
syntax; test execution stays on the testing VM/CI.

Standard managed-file installers share `pmssInstallManagedPathFile()` in
`managedPath.php`, including message overrides and separate changed/converged
results. Callers retain their own activation and reload decisions.

Fixed updater policy stays with its consumer: Chromium selects its Debian package
list in the installer, the post-install benchmark checks skip conditions and builds
its command in the trigger, and locale preparation handles the single shared
LANG/LC_TIME baseline directly. Command bytes, log messages and skip order are preserved.

SMART snapshots reject missing, null or non-scalar inventory paths and non-null
non-scalar metadata before readability checks, command lookup or probe acquisition.
Malformed fields use their entry defaults in the existing `device_unreadable`
warning, avoiding conversion hooks even while reporting failure. Valid scalar
conversions and optional-null defaults retain their probe arguments and payloads
(ADR 0173). `StorageHealthSmartInventorySafetyTest` covers refusals and compatibility
through intercepted operations on the testing machine; devbox checks PHP syntax only.

Storage benchmark RAID activity discovery requires an array of paths and skips
empty, non-text or NUL-containing entries before filesystem probes. Only native
readability success permits a read. Scan failures retain the unavailable result;
valid scan order, first-busy selection and idle decisions stay unchanged (ADR 0273).
StorageBenchmarkMdSyncDiscoverySafetyTest intercepts discovery and reads on the
testing machine; devbox checks changed-file PHP syntax only.
`StorageBenchmarkMdSyncFaultSafetyTest` additionally characterizes exception and
error identity at each discovery/read boundary and through the idle preflight.
An acquisition throwable stops later probes and prevents publication of a partial
idle record; completed idle and busy observations retain the existing record schema.

Storage benchmark modes already share fio/dd execution in
`scripts/lib/storageBenchmark/jobs.php`. Their parameter schemas, read-only flags
and result presentation remain mode-specific; file reservation and inode-checked
cleanup stay with the file-backed controller. Consult [ADR 0178](adr/0178-storage-benchmark-job-execution-boundary.md)
and [ADR 0189](adr/0189-storage-benchmark-probe-boundaries.md) before consolidating
these boundaries further.

`StorageBenchmarkFileCleanupSafetyTest` exercises shutdown retries after failed
or throwing immediate removal, including inode replacement or disappearance
between attempts and repeated callback invocation. The mutation-evidence suite
also checks cache-clear, metadata-read and unlink fault identity, then retries
against fresh matching, replaced, missing or malformed metadata. Both suites
intercept host operations and preserve runtime behavior (ADR 0189). Runtime LOC
delta: 0; runtime concepts delta: 0. Devbox checks changed-file PHP syntax;
execution remains on the testing VM/CI.

`StorageBenchmarkSignalRegistrationSafetyTest` combines false or throwing signal
registration and async-setup faults with immediate and shutdown-cleanup faults.
It checks the synthesized registration diagnostic, exact cleanup throwable
precedence, and a later successful invocation of the same shutdown callback.
Signals and filesystem operations are intercepted. Runtime LOC and concepts
deltas are zero; devbox verification checks changed-file PHP syntax, with test
execution left to the testing VM/CI.

`StorageBenchmarkJobLifetimeSafetyTest` covers deferred fio execution and consumer
failure boundaries: unstarted or empty sequences acquire nothing, repeated result
inspection does not advance jobs, and early exit or consumer throwables leave later
jobs unstarted. It also checks suspended-generator fault identity and publication
before consumption for successful and failed results. Execution and JSONL writes
are intercepted; runtime behavior is unchanged. Tests run on the testing VM/CI,
with changed-file PHP syntax checks on the devbox.

Dd measurement decoding rejects NUL bytes in either captured stream, including
stdout when stderr supplies a valid summary. Corrupt output retains the existing
unavailable measurement and `dd parse failed` publication with the command's
exit status. Valid summaries, stderr precedence and command bytes stay unchanged.
`StorageBenchmarkDdCaptureSafetyTest` covers both streams with intercepted
commands; execution stays on the testing machine, with changed-file PHP syntax
checks on the devbox.

The dd summary decoder also requires an array containing both textual numeric
captures before decoding either measurement. Missing or malformed captures keep
the unavailable result without offset hooks or partial numeric parsing. Native
summary captures retain their values and publication shape (ADR 0189).
`StorageBenchmarkDdCaptureShapeSafetyTest` injects capture faults with memory
streams; execution stays on the testing machine, with changed-file PHP lint here.

Shared dd execution requires a native integer within the requested sampling
bounds before passing an offset to the reader. Malformed samples raise
`Invalid dd read offset` before reading, publication or display. Legal endpoints,
the four-MiB no-sampling margin and sampling throwable identity stay unchanged.
`StorageBenchmarkDdOffsetSafetyTest` intercepts sampling, reads and publication;
execution stays on the testing machine, with changed-file PHP lint on the devbox.

The shared fio executor also enforces the CLI's positive size and duration bounds
before quoting, allocating output or launching a job. A nonpositive size or
effective integer duration returns the existing `fio failed` result. Positive
scalar conversions, optional-null duration fallback and positive job overrides
retain their command bytes, metrics and cleanup. `StorageBenchmarkFioBoundsSafetyTest`
covers these cases with intercepted operations on the testing machine; devbox
verification remains changed-file PHP syntax checks only.

Mounted-device discovery rejects targets beginning with `-` before launching
`df`, using the existing unavailable-device result. Shell quoting alone cannot
prevent these targets from becoming options. Ordinary relative and absolute
paths retain their command bytes; an explicit mount device still leaves the
target unused. `StorageBenchmarkHomeDeviceInputSafetyTest` covers refusals and
compatibility through intercepted probes on the testing machine.

Mounted-device inspection requires native `true` from the readable-block probe
and a native boolean from md-directory detection. Malformed results retain the
existing device or md-status failure without authorizing further inspection.
The RAID0/linear missing-counter fallback requires native `false` from the
counter existence probe. Native boolean results, present counters, observation
order and result fields remain unchanged (ADR 0189).
`StorageBenchmarkHomeDeviceEvidenceSafetyTest` covers refusals and compatibility
without host probes; tests run on the testing machine, with changed-file PHP
syntax checks on the devbox.

`StorageBenchmarkHomeDeviceFaultSafetyTest` additionally injects exceptions and
errors at discovery, path validation, device/size probes and every sysfs read,
including the missing-counter existence check. Inspection preserves the original
throwable and stops later probes; explicit devices skip discovery. Completed
plain-disk and md inspections retain their metadata and missing-counter policy.
Runtime code is unchanged; execution remains on the testing machine/CI.

Fio execution requires the job's `name`, `rw`, `iodepth`, `numjobs` and `direct`
keys before allocating output or constructing a command. Missing keys return
the existing `fio failed` result without probes or undefined-key warnings.
Present values retain their validation and scalar conversions, including null;
optional fields retain their defaults and omission rules.
`StorageBenchmarkRequiredOptionsSafetyTest` covers missing-key combinations and
complete-job compatibility with intercepted operations on the testing machine.

Storage benchmark peer medians retain their existing sum-then-divide rounding
when representable. If adding two finite middle samples overflows, the report
halves each sample before adding, keeping the median finite and avoiding false
slow-device warnings. Missing samples, peer order, warning thresholds and ordinary
output stay unchanged. `StorageBenchmarkJobsCharacterizationTest` covers extreme
and ordinary medians and exact warning text; execution stays on the testing machine,
with changed-file PHP syntax checks on the devbox.

Peer medians also require native `true` from sorting before selecting middle
samples. Failed or malformed sorting evidence uses the existing `0.0`
unavailable baseline, suppressing comparisons for that metric. Native sorting,
rounding and warning text stay unchanged; sorting throwables propagate unchanged.
`StorageBenchmarkPeerMedianSortSafetyTest` covers these boundaries without host
probes; execution stays on the testing VM/CI, with changed-file PHP lint here.

Saved benchmark reports require native `true` file evidence before reading JSONL.
Malformed availability observations retain the existing missing-log diagnostic
and status without conversion hooks or report reads. Native booleans, path bytes,
read order and report output stay unchanged. `StorageBenchmarkReportAvailabilitySafetyTest`
covers these boundaries and original observation throwables with intercepted I/O;
tests run on the testing machine, with changed-file PHP syntax checks on the devbox.

The saved `--show-last` report currently omits file-backed metrics when their
JSONL rows carry a printable, nonzero `device`; live file summaries still print
them. An empty saved file table therefore does not prove that no file measurements
were recorded. The result-classification prerequisite in [Code Quality Audits](TODO.md#code-quality-audits)
tracks this existing stdout contract, locked by
`StorageBenchmarkShowLastTest::testShowLastCharacterizesFileRowsWithMountDeviceMetadata()`.
Resolve that behavior separately before unifying live and saved presentation.
Numeric decoding also has distinct contracts: `fioRun()` rejects the complete
measurement for invalid unsigned bandwidth, negative/nonfinite IOPS or invalid
present latency percentiles. Saved-report `storageBenchmarkMetricFloat()` instead
defaults unavailable/nonfinite fields to zero and accepts finite signed values
and trimmed numeric strings (`StorageBenchmarkShowLastTest`). Sharing field names
does not make these decoders interchangeable; retain both policies in any split.

Base system preparation retains `systemPrep.php` as its include (ADR 0267).
Temporary-mount policy, boot-tuning installation, locale/timezone convergence
and root-shell defaults have separate modules. Boot templates share ordered
preflight, reads and publication; the systemd gate follows both writes. Locale
observations retain their original matching rules without separate match flags.
Public helpers, command/log bytes and the phase-2 call order stay unchanged.

Boot defaults also prepare BPF-LSM activation when the running kernel has
`CONFIG_BPF_LSM=y` but its readable active LSM list lacks `bpf`. The GRUB
`lsm=` option uses that release's `/boot/config-*` `CONFIG_LSM` names plus
`bpf`, preserving explicit LSM selections and their priority. Existing managed
write and `update-grub` safeguards apply; activation requires the next boot.
Missing or malformed observations leave the LSM boot options unchanged. See
[ADR 0323](adr/0323-bpf-lsm-boot-defaults.md) for validation and rollback.

At the end of the boot-settings steps, a read-only check warns when a `grub-pc` or `grub-pc-bin`
package upgrade recorded in the current or previous dpkg log is newer than the
running boot. That reboot is the first to load the new GRUB modules with whatever
MBR `core.img` the package's own `grub-install` left, and it can hang at the GRUB
banner if that install failed. The step never runs `grub-install` or writes the MBR;
it only logs a `[WARN]` line, and a failure of the step is soft. The dpkg stamps are local time and are read in
the host's zone (`/etc/timezone`, else the `/etc/localtime` link), not PHP's UTC default. See
[ADR 0340](adr/0340-grub-boot-safety-detects-and-warns-it-does-not-write-the-mbr.md).
The log read is capped at 16 MiB plus one overflow-detection byte even if the file
grows after its size check. Invalid log paths and NUL-containing log observations
use the existing unusable-log count and partial-result warning; invalid boot-stat
paths or NUL-containing boot observations use the existing unreadable-boot skip.
`BootGrubInputSafetyTest` intercepts these reads and checks the limit, refusals and
valid-input results on the testing machine; devbox verification is PHP syntax only.

Immediately before boot defaults, Debian 12 hosts receive the SHA-256-pinned
7.3.11 kernel package through the verified remote-deb installer (soft-fail,
[ADR 0324](adr/0324-pinned-kernel-delivery.md)). Existing pinned versions,
kernel safety holds, non-WireGuard DKMS registrations and insufficient space
skip delivery with one reason. The step refuses installation without the #1303
BPF-LSM planner. It prepares first-boot `lsm=` from the installed kernel's
config through the same managed-write gate, then checks image/initrd/menu
artifacts. `GRUB_DEFAULT` pins are logged and retained. It never reboots and
installs only; activation is a separate operator operation. A stopped trial's
manual rollback first writes `/etc/seedbox/config/kernel-pin-hold` so a later
update cannot reinstall it.

Just before that install, a soft-fail step purges the kernel images the host no
longer needs ([ADR 0397](adr/0397-update-purges-superseded-kernel-images-through-apt.md)),
so `/boot` keeps the 250 MiB the install asks for. It keeps the running kernel,
the pinned release and one fallback (the newest stock Debian image besides
those) and purges the rest with `apt-get purge`, after an `apt-get -s purge`
that names exactly those packages and nothing else. Every image above the running
kernel stays, so the image the next boot runs never changes. It skips, with one
reason, on a host that is not Debian 12, has a kernel safety hold, has `GRUB_DEFAULT`
other than `0`, cannot read `grub.cfg`, or runs a kernel that is not an installed
Debian or Zabbly image.
The test seams are the pin's own `PMSS_KERNEL_PIN_BOOT_PATH` and
`PMSS_KERNEL_PIN_GRUB_PATH`.

Hermetic fixtures can override `PMSS_OS_RELEASE_PATH` and
`PMSS_KERNEL_PIN_BOOT_PATH`, `PMSS_KERNEL_PIN_ROOT_PATH`,
`PMSS_KERNEL_PIN_HOLD_PATH`, `PMSS_KERNEL_PIN_DKMS_PATH` and
`PMSS_KERNEL_PIN_GRUB_PATH`; package and free-space probes are intercepted in
child fixtures. These path overrides are test seams, not cgroup policy knobs.

Environment hints captured by `install.sh` are passed via `PMSS_HOSTNAME`,
`PMSS_SKIP_HOSTNAME`, `PMSS_QUOTA_MOUNT`, and `PMSS_SKIP_QUOTA`; phase 2 honors
those flags when reapplying legacy hostname/quota defaults. Optional hardening
can be enabled with `PMSS_HARDEN_TMP_NOEXEC=1` to add `noexec,nosuid,nodev` to
`/tmp` and `/dev/shm` mounts (opt-in; may impact workflows that execute from
`/tmp`). To provision a dedicated tmpfs-backed `/tmp`, set
`PMSS_HARDEN_TMP_TMPFS=1`; the default size is `2G` and can be overridden via
`PMSS_TMPFS_TMP_SIZE` (e.g. `512M`). Enabling tmpfs overlays any existing `/tmp`
contents, so plan for services that may have open handles. If the live mount
table cannot be read, the fstab update may proceed, but the live `/tmp` mount
is skipped rather than assuming `/tmp` is unmounted.

### Package Phase Ordering

The reinstall-required package scanner rejects NUL-containing dpkg status rows
before trimming, so corrupt edge bytes cannot become a package reinstall request.
Only a successful query can authorize reinstalls: `exec()` must return a string
and the exit status must be zero. Partial stdout from a failed execution retains
the empty-scan result and pending configuration still proceeds.
Intact neighbouring rows from successful queries retain their order and package
validation; reinstallation still precedes configuration. `DpkgRecoveryInputSafetyTest`
intercepts package commands to cover these boundaries on the testing machine;
devbox checks use changed-file PHP syntax validation only.

Phase 2 keeps repository selection and its deferred diagnostic in the distro
record built by `pmssUpdateStep2DistroContextBuild()`. After the existing
MediaArea prelude, `scripts/lib/update/packagePhase.php` owns package convergence
through the completion signal, including baseline recovery, service policy,
compatibility holds and Docker version comparison (ADR 0292). Status and version
queries share one read-only dpkg field-query implementation in `packageState.php`.
The entrypoint retains early recovery, shutdown guards and subsequent phases.

Read-only package fields, name inventories and policy queries require both a
string execution result and zero exit status before accepting captured rows.
Failed field queries return the existing empty string; failed inventories use
the existing policy fallback, whose failed executions return and cache `false`.
Valid query bytes, first-line selection, name normalization and cache behavior
remain unchanged. `PackageStateExecutionSafetyTest` intercepts all package
commands; execution stays on the testing machine, with changed-file PHP lint here.

APT cache cleanup likewise requires a string native execution result. Custom
runner exit codes retain integer and signed decimal-string support, but the
entire string must match: a trailing newline cannot become a successful zero
after integer conversion. Invalid evidence uses the existing warning and `false`
result. Valid command bytes, status handling and fail-soft exceptions remain
unchanged. `AptCleanResultSafetyTest` intercepts execution for these cases;
tests run on the testing machine, with changed-file PHP syntax checks here.

Package recovery and package installation are hard invariants: after lock
acquisition and fatal preflight checks, update-step2 must repair interrupted
dpkg configuration before any warning-only probes or other orchestrator steps
run. The sequence is:

1. `pmssCompletePendingDpkg()` – finish any interrupted `dpkg --configure` runs
   before `/home` inode-density checks or other PHP/apt-adjacent work. The
   direct `dpkg --configure -a` call uses `--force-confdef --force-confold`
   because dpkg conffile prompts do not honor `DEBIAN_FRONTEND`.
2. Warning-only probes and distro detection run against the recovered package
   state.
3. `pmssConfigureAptNonInteractive()` – force unattended apt behaviour; runtime
   command wrappers also export `DEBIAN_FRONTEND=noninteractive`,
   `APT_LISTCHANGES_FRONTEND=none`, `UCF_FORCE_CONFDEF=1`,
   `UCF_FORCE_CONFOLD=1`, and `NEEDRESTART_MODE=a` for apt/dpkg recovery
   commands.
4. `pmssApplyDpkgSelections()` – apply the codename-specific baseline snapshot.
5. `pmssApplyDpkgSelections()` recovery + post-phase fix-broken/autoremove checks.

If the selection-baseline install fails or times out, both its immediate retry
and step2's baseline reapplication first wait up to 60 seconds for package locks,
then call `pmssCompletePendingDpkg()` before fix-broken. Recovery waits again
after configuration, and repeats configuration if fix-broken itself fails,
before retrying the baseline. A lock that remains busy logs an error and skips
that recovery/retry; the baseline result stays failed. Lock files are never
removed and their owners are never killed by recovery. The existing fuser-based
waiter is shared with dist-upgrade, whose default wait remains 1800 seconds;
missing fuser retains its warning-only fallback. ADR 0035's process-group kill
remains unchanged. The baseline install, its identical retry and its retry without
the failed source each get a caller deadline of at least 7200 seconds, as does
the pinned remote package install's `dpkg -i`. A higher `PMSS_COMMAND_TIMEOUT`
is preserved; `PMSS_COMMAND_TIMEOUT=0` now gives these four calls a 7200-second
bound. Each call restores the previous override, including unset or empty values,
before recovery or any later step. Recovery, purge and service commands keep the
shared deadline (1200 seconds by default); dist-upgrade keeps its separate policy.
The generated apt configuration's `DPkg::Use-Pty "0"` keeps dpkg in apt's process
group so the deadline can reach it (ADR 0421, #1484).

When that identical retry also fails and its stderr carries an apt `E:` line for
a `mediaarea.net` URL, the install runs once more with a private copy of
`sources.list` that leaves the MediaArea lines out (ADR 0386, #1429). Debian
upgrades then land and MediaArea packages stay at their installed versions. The run
counts as converged (ADR 0388): the stamps are written, the exit status is 0, the
closing `package_phase` row is `warn` with `reason: excluded_source` and the host in
`excluded_source`, and update-step2 ends with a `[WARN]` line naming the host.

Legacy MediaArea cleanup queries dpkg once per cleanup pass. Package removal,
purge, and hold run only when dpkg reports a state other than `not-installed`;
repository and cache cleanup still run when the package is absent.
The cleanup leaves the MediaArea line in `/etc/apt/sources.list` to the apt
templates, which own that file, and removes older
`/etc/apt/sources.list.pmss-backup-<YmdHis>` copies left by earlier runs, keeping
the newest (#1216). The buster template carries no MediaArea line: that
upstream repository answers 404.

After the package phase, update-step2 compares the installed versions of
`containerd.io`, `docker-ce`, and `docker-ce-rootless-extras` with a snapshot
taken before package recovery. When any of those daemon packages changed, it
sets `PMSS_DOCKER_PACKAGES_CHANGED=1`; per-user maintenance then uses
`userDocker.php restart` (including users that would otherwise resume-skip) so
rootless daemons do not keep executing pre-upgrade binaries against new shims.

Do not move the dpkg recovery below probes, and do not move apt configuration or
baseline application later in the flow. The dpkg baseline is now the sole source
of package state in this phase; when in doubt, update the baseline snapshot
instead of injecting ad-hoc installs elsewhere in the run.

### Step Error Classification

Shell invocation construction in `runtime/commandEnvironment.php` requires native
no-match evidence before adding `exec` or exporting an inherited `PATH` override.
An unavailable compound-command or assignment check retains the original command;
an unavailable PATH check skips the override. Successful matching retains command
bytes, assignment placement, package environment exports and lock-descriptor closure.
`RuntimeCommandInvocationMatcherSafetyTest` intercepts matching and environment reads
without launching commands. Tests run on the testing machine; devbox checks changed-file
PHP syntax only.

Terminal detection in `runtime/system.php` rechecks its borrowed stream after
API availability checks and after the selected TTY probe. A retired handle uses
the caller's existing unavailable fallback; it cannot reach a native probe or
certify terminal state with a stale boolean. Live streams retain native boolean
results, probe precedence and caller ownership. `RuntimeTtyProbeEvidenceSafetyTest`
covers these boundaries with memory streams; execution stays on the testing
machine, with changed-file PHP syntax checks on the devbox.

Command-pipe setup in `runtime/commandProcess.php` requires native `true` from
stdin closure and each nonblocking-mode request before capture takes ownership.
Malformed observations use the existing pipe-failure result and ordered pipe
closure, child termination and reaping; a stream with unconfirmed nonblocking
mode never reaches output draining. Native boolean results, setup order,
caller-selected failure status and successful captures retain their behavior.
`RuntimeCommandSetupEvidenceSafetyTest` intercepts these operations with memory
streams; tests run on the testing machine, with changed-file PHP syntax checks
on the devbox. No live command or dry-run execution is performed here.

`RuntimeCommandPipeRefusalSafetyTest` pairs refused EOF, readiness, selection,
read and clock observations with pending exceptions/errors at later boundaries.
It checks exact first-fault identity, event prefixes, retained binary bytes,
tail limits, diagnostics, mirroring and caller ownership, then repeats capture
on the same memory streams without faults. Valid controls reach the pending
faults. Runtime behavior is unchanged; runtime LOC and concepts deltas are 0.
Devbox verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

Timeout cleanup in `runtime/commandTimeout.php` rechecks process-handle lifetime
after status and group-signal callbacks and before polling or child fallback.
Retired handles skip later native process calls and use the existing unavailable
group or `SIGTERM` result. Live-child signal order, escalation and throwable
identity remain unchanged (ADR 0035). `RuntimeCommandTimeoutLifetimeSafetyTest`
uses memory streams and intercepted signals/clocks; execution stays on the
testing machine, with changed-file PHP syntax checks on the devbox.

Private temporary-directory acquisition in `runtime/filesystemTemp.php` requires
native `true` results from candidate removal, directory creation and permission
setting before proceeding. Only confirmed creation authorizes empty-directory
cleanup; malformed results retain the existing null result and guarded file
cleanup. Native boolean results, private modes, scope checks and throwable
cleanup remain unchanged. `PrivateTempMutationEvidenceSafetyTest` intercepts
these operations without filesystem mutations; tests run on the testing machine,
with changed-file PHP syntax checks on the devbox.

Temporary-file allocation also requires a nonempty NUL-free string before the
first candidate probe or cleanup. An empty allocation result returns the existing
`null` failure for both file and directory callers. Valid allocation paths retain
their literal bytes, scope checks and ownership transfer.
`PrivateTempCanonicalInputSafetyTest` covers allocation and canonical-path
boundaries without filesystem mutations; tests run on the testing machine.

The Debian 12 PECL-ssh2 compatibility repairs retain the
`opensslSsh2Compat.php` loader. Its modules separate package queries, libssl
convergence, OpenSSH repair policy and service observation/validation. Heal and
downgrade share one private-workspace download/install/cleanup transaction;
their package sets, failure severity and service recovery order stay distinct.
Pre-refactor command/log/exception trace snapshots lock both policies and their
failure boundaries. See [ADR 0166](adr/0166-openssl-openssh-repair-transaction-boundary.md).

Post-package orchestration uses explicit step classes:

1. `must_succeed` — after package phase completion, logs `step_failed`
   (`severity=error`) and aborts update-step2.
2. `soft_fail` — logs `step_failed` (`severity=warn`) and continues.
3. `skip_if_missing` — reserved for optional dependencies that may be absent;
   log and continue when missing.

Current `must_succeed` annotations cover runtime template deployment (including
the sshd AuthorizedKeysFile convergence), and web stack configuration.

Pinned-artifact helpers retain fail-soft returns and exit status, but collect
download and SHA-256 verification failures (including invalid pins, unsafe URLs
and unavailable temporary files). At process shutdown they emit one prominent
`[ERROR] UPDATE INCOMPLETE: pinned artifact failures:` line naming every failed
artifact and its reason, after the ordinary step summary. This covers binary,
Debian-package and source-archive callers even when an installer returns early
(Refs #988). Successful downloads and normal dry runs add no failure summary.

`UpdateAppInstallerContractsTest` keeps a central expected version/archive-to-SHA256
map for every app entrypoint using `pmssRunPinnedRemoteArchiveStep()`. Its hermetic
source checks reject missing installer coverage, changed versions and changed or
additional literal hashes. Update the map with reviewed installer pin changes.
This detects repository pin mismatches; silent upstream changes to an unchanged
release require a separate network probe and are outside this suite (Refs #867).

`pmssRefreshRepositories()` ensures external repo prerequisites (currently the
Docker deb822+keyring and Sonarr scoped keyring) exist before it runs `apt update`.
ProFTPD remains a notorious dpkg failure mode when hostnames or TLS assets are
missing, so `pmssCompletePendingDpkg()` keeps the unit unmasked and retries
`dpkg --configure` to stop the package manager from wedging mid-run.

### External Repository Trust Inventory (Phase A)

This inventory documents all non-Debian repositories that PMSS currently manages.
It captures where each source is defined, where its signing key is stored, and
whether trust is scoped or global.

| Repository | Source template/path | Key install path | `signed-by` usage | Trust scope | Notes |
| --- | --- | --- | --- | --- | --- |
| Docker | `/etc/apt/sources.list.d/docker.sources` (written by `pmssEnsureDockerRepository()` in `scripts/lib/update/repositories.php`) | `/etc/apt/keyrings/docker.gpg` (override root: `PMSS_APT_KEYRING_DIR`) | Yes (`Signed-By` field in deb822 source) | Scoped to Docker source entry | Matches ADR 0008 guidance for key scoping without migrating base Debian templates. |
| MediaArea | `etc/seedbox/config/template.sources.bullseye`, `etc/seedbox/config/template.sources.bookworm`, `etc/seedbox/config/template.sources.trixie` | `/etc/apt/trusted.gpg.d/mediaarea.asc` (override: `PMSS_APT_MEDIAAREA_KEY_PATH`) | No | Global (`trusted.gpg.d`) | Repository handling is intentionally frozen; audit only in this phase. |
| Sonarr (legacy key support) | No active PMSS-managed source template; legacy host entries may still exist outside templates | `/etc/apt/keyrings/sonarr.gpg` (overrides: `PMSS_APT_KEYRING_DIR`, `PMSS_APT_SONARR_KEY_PATH`) | `pmssEnsureSonarrKey()` rewrites legacy Sonarr/NzbDrone `deb` lines with `signed-by=` | Scoped after rewrite; legacy global key removed when migration succeeds | App install still uses GitHub release tarballs; this path only keeps mixed/legacy hosts compatible during apt refresh. |

Base Debian repos remain in `sources.list` templates per ADR 0008, so this
table only tracks external/non-Debian sources.

### App Installer Matrix

| Module | Installs / Tasks | External Sources & Expectations |
| --- | --- | --- |
| `aiToolsInstall.php` | Installs system-wide Gemini CLI, Claude Code, and pinned Codex CLI for all users. | Downloads pinned Node.js/Codex artifacts over HTTPS and installs npm packages into `/opt/pmss/ai-tools`. |
| `btsync.php` | Maintains BTSync 1.4/2.2 binaries and Resilio `rslsync` under `/usr/bin`. | Downloads binaries from `http://pulsedmedia.com/remote/pkg/`; needs write access to `/usr/bin`. |
| `chromium.php` | Installs Debian's `chromium` browser runtime for account-level agents on Debian 12/13 (plus `slirp4netns` on 13), never `chromium-sandbox`; skips with one log line below 3 GiB free on `/`, `/usr` or `/var`, or when an administrator removed or held a package (ADR 0123). | Uses Debian APT with recommends off; not part of the dpkg selection baselines. |
| `deluge.php` | Installs or upgrades Deluge; Debian 10 path builds from source, newer releases lean on apt packages. | Debian 10 run pulls PyPI wheels and `https://ftp.osuosl.org/pub/deluge/source/2.0/deluge-2.0.5.tar.xz`; requires `pip`. |
| `docker.php` | Sets up rootless Docker (docker-ce, buildx, compose) and enables user namespaces. | Adds Docker APT repo (`https://download.docker.com/linux/debian`), fetches Docker GPG key, and on Debian 10/11 installs the pinned, SHA-256-verified `slirp4netns` release as `/usr/local/bin/slirp4netns`; removes regular `pmss-slirp4netns-XXXXXX` copies left by earlier installs once the pinned helper is in place (on Debian 12+ unconditionally). |
| `filebot.php` | Ensures FileBot 4.9.4 is installed via dpkg. | Fetches `FileBot_4.9.4_amd64.deb` from `http://pulsedmedia.com/remote/pkg/`. |
| `firehol.php` | Compiles FireHOL firewall suite when missing. | Fetches the pinned `firehol-3.1.8.tar.gz` release from GitHub over HTTPS, verifies SHA256, and builds under `/root/compile`. |
| `iprange.php` | After the package stage, keeps an existing `/usr/bin/iprange` or `/usr/local/bin/iprange`; builds from source only when both are absent. | Requires `PMSS_PACKAGES_READY` flag and toolchain packages; fetches the pinned `iprange-1.0.4.tar.xz` release from GitHub over HTTPS with SHA256 verification. |
| `mono.php` | Installs Mono runtime and clears legacy Sonarr apt entries on old hosts. | Relies on Debian APT; no external mirrors. |
| `pikkumiesAgentboard.php` | On every host, installs the pinned Agentboard binary and `dist/client` frontend under a root-owned version directory and switches `/opt/pikkumies-agentboard/agentboard` after validation. The account launcher sets `AGENTBOARD_STATIC_DIR` to that version's frontend. | Fetches `v0.36.0-pikkumies.6` from the MagnaCapax fork release over HTTPS and verifies the pinned archive SHA256. |
| `configureOpenvpn.php` | Seeds EasyRSA, server/client configs, and writes client bundles to `/etc/skel/www`. | Uses the `easy-rsa` package from the dpkg baseline; skips provisioning if EasyRSA is unavailable. Expects templates `template.openvpn.*`. |
| `pyload.php` | Creates `/opt/pyload` venv and installs `pyload-ng`. | Installs deps via apt then uses pip (PyPI) inside the venv; honours `PMSS_DISTRO_VERSION`. |
| `python.php` | Provisions FlexGet + gdrivefs virtualenv and CLI symlink. | Executes pip installs (PyPI) for FlexGet stack; assumes Python 3/venv available. |
| `servarr.php` | Retained as the shared ARR updater entrypoint, but excluded from the default update-step2 app autoloader. | Per-account media-stack installs are handled from the skeleton/user tooling. A separate update-step2 step refreshes only existing shared `/opt/<App>` trees with non-root-owned entries; absent and root-owned trees need no release lookup. `arr.php` installs but NEVER executes an ARR binary: version detection reads `version.txt`/`VERSION` only, because these applications ignore an unrecognised `--version` and boot as a root daemon instead (ADR 0034). |
| `rclone.php` | Installs the pinned rclone binary and man page (amd64 only). | Downloads the pinned zip from `https://downloads.rclone.org/` and refuses it unless its SHA-256 matches the pin; version bumps change the pin in a reviewed commit. |
| `rtorrent.php` | Rebuilds rTorrent/libtorrent (plus xmlrpc-c), refreshes templates, restarts daemons. | Fetches pinned tarballs from `https://pulsedmedia.com/remote/pkg/` with SHA256 verification, checks out xmlrpc-c via SourceForge SVN; needs build toolchain. |
| `syncthing.php` | Ensures syncthing binary matches the pinned amd64 release. | Fetches the pinned upstream tarball from GitHub over HTTPS, verifies SHA256, and installs `syncthing` into `/usr/bin`. |
| `vnstat.php` | Installs/configures vnStat for the detected uplink. | Uses Debian APT; depends on `scripts/lib/networkInfo.php` for interface info. |
| `watchdog.php` | Installs the managed watchdog configuration, the network check and the stuck-write check (ADR 0301), then enables the service when a device exists and restarts it only when an installed file changed. | Uses local templates and systemd; no external downloads. |
| `wireguard.php` | Generates WireGuard keys/configs, publishes README, distributes to user homes. | Requires `wg` binaries (from package phase), templates `template.wireguard.*`, and queries `https://pulsedmedia.com/remote/myip.php` for endpoint detection. |

Other Python-driven installers (e.g. Deluge’s Debian 10 bootstrap) still rely on the system interpreter; track them for future virtualenv migrations so pip activity stays isolated per app.

Pinned installers share artifact acquisition without sharing one replacement policy:

| Installer | Existing-install decision | Replacement boundary |
| --- | --- | --- |
| `rclone.php` | A recognized version mismatch or an absent binary triggers installation; an unrecognized version on an existing binary does not. | A mismatched binary remains until the verified zip reaches the install command. |
| `ttyd.php`, `syncthing.php` | `pmssPinnedRemoteBinaryPrepareInstall()` keeps a matching existing binary; an absent binary or unmatched guarded version probe requests installation. | Safe stale-binary removal precedes artifact acquisition; a failed download can leave the binary absent. |
| `filebot.php` | An installed pinned dpkg version skips work; another installed version goes directly to dpkg replacement. Only the legacy/uninstalled package state uses the guarded binary probe. | Package upgrades keep their existing binary until dpkg runs; the legacy path retains stale-binary removal. |
| `qui.php`, `scryer.php`, `slskd.php` | `pmssPinnedRemoteVersionMatches()` requires a regular binary and a complete, verified marker read matching the requested version. | Portable installation checks its destination paths after artifact acquisition and writes the marker only after a successful install step. |
| `copyparty.php` | The installed binary's checksum decides whether installation is needed; its version marker is not an admission check. | Recheck the installed checksum before preparing the marker directory and publishing the version, including when installation was skipped. |

These decisions belong to the callers and must survive any installer-controller
consolidation.
Within the portable controller, tar checks the binary and temporary destination
as well as the root and marker; zip retains its root and marker checks. Both
formats already share architecture/version gating, verified acquisition and
marker publication through `pmssPinnedRemotePortableInstall()`
([ADR 0180](adr/0180-pinned-artifact-installation-boundaries.md)). Replacing these
entrypoints with a registry alone would not remove another lifecycle controller.

The 2026-12-18 recheck also inspected older diagnostic catalogs, resource
accumulation, terminal statistics and service-port transactions. These already
separate acquisition, projection and execution responsibilities; the port
preference path also retains the second locked recheck documented in
[the allocator guide](portManager.md). Repeated customer/operator filesystem
helpers cross the deployment boundary in [ADR 0016](adr/0016-customer-php-tree-separation-from-operator-scripts.md),
so textual duplication alone does not justify sharing their include paths.

The 2026-12-20 follow-up ranked tracked runtime PHP sizes beyond the supplied
recent-file candidates and inspected diagnostic, storage-report, sysctl,
statistics and command helpers. Diagnostic scalar wrapping is already shared:
file reads preserve whitespace, while text commands trim stdout and apply a
fallback; line, integer and JSON formats return before wrapping. Iostat already
shares last-report selection while retaining separate disk and CPU projection
policies. Sysctl change reporting and hardware-summary publication already use
the same ordered setting generator; reporting retains duplicate keys while
materialization keeps the last value. Moving these branches into new files alone
would not remove their execution concepts.

The 2027-01-01 mode-3 survey ranked runtime PHP across operator libraries,
cron/util entrypoints and customer-panel sources, then inspected cgroup allocation,
resource/traffic statistics, AI and ARR installers, and WireGuard guides. AI
artifact checks/publication and ARR release activation already share their flows.
Billing and telemetry retain different completeness rules; traffic and resource
daily buckets retain different inclusion rules. WireGuard guide decomposition
still needs the derivation-failure behavior lock described in
[the provisioning contract](contracts.md#wireguard-provisioning--scriptslibwireguardphp).
A further pass inspected older diagnostic collection, dynamic IOPS allocation,
terminal statistics, durable account configuration and resource CLI metadata.
`dynamicIopsAllocation.php` already builds one cohort for both quota variants;
proposed and counterfactual pools retain separate floor charges for explicit caps.
`userConfigResourceSpecs.php` already supplies parsing, persisted-field selection
and cgroup flags. `agentDiagnostics/collect.php` already shares recursive
acquisition while preserving raw file bytes and format-specific command results.
Relocating these paths alone would retain their concepts.

A further mode-4 scan compared 2,708 PHP, shell and JavaScript files outside named
bundled directories, then reviewed runtime token matches and fixture assembly.
The existing `CaseRowsTestCase` and `TextContainerEvidenceTestTrait` are directly
named by 144 and 131 development test files, respectively, exceeding the lane's
100-selected-test limit for shared-helper changes. Caller-only review established
no substantial safe extraction; fingerprint matches alone do not prove equivalent
behavior (see [the fixture review](security/testing.md#fixture-fingerprint-review)).

These reviews established no safe, substantial net-negative arc under their run
limits; the safety-uncertainty stop applies and the simplification objective remains
unmet. Cumulative runtime LOC delta: 0; concepts delta: 0; no behavior lock added.
Only documentation changed; protected and cooling-period files stay unchanged.
Documentation diff/whitespace review applies; tests stay on the testing VM/CI.

The Python installer also repairs `/usr/local/bin/pip` and `pip3` launchers whose
absolute Python shebang points to a missing interpreter (#815). Only regular,
non-symlink launchers qualify, and the corresponding `/usr/bin` command must pass
`--version` before the local launcher moves to `<launcher>.pmss-disabled`, allowing
PATH lookup to reach the distro command. Existing backups are never overwritten;
working local interpreters and unrecognized launchers stay untouched. Both the
version probe and backup use `runStep()` and honor `PMSS_DRY_RUN`. Reopen an
existing shell or clear its command hash after an update repairs its launcher.

Every update publishes `/etc/seedbox/config/pikkumiesEternals.enabled` next to
Agentboard installation using the managed-file writer (root:root, 0644), with
one update-log result. It is release state for the account runtime, not a host
switch; removing it by hand is unsupported (ADRs 0128, 0272). Dry runs report
the planned write. The Agentboard archive is checked against its pinned sha256.

Pikkumies and its Hermes dashboard use `/user-<u>/pikkumies/` and
`/user-<u>/pikkumies-hermes/` on the existing panel address for every account.
They require no per-account public name or certificate. Normal nginx setup
removes the former 844/845/846 default-server files and the root-owned PMSS page
directory when it contains only the known page inventory; other contents are
left for operator review. Account vhosts are regenerated without these servers.
Existing account Off and setup states remain. Opening a UI replaces an older
launch configuration before reusing its socket. Vanilla Hermes retains its
existing `/user-<u>/hermes/` route.

Torrent-client venv, Transmission web, and Agentboard archive inspection rejects
empty or NUL-containing filenames before shell quoting or tar execution, using
the existing false/empty-list failure results. Valid filename bytes, listing
commands, and member validation remain unchanged. `ArchiveListingPathSafetyTest`
covers these boundaries with recording dependencies on the testing machine.

Operator and customer qBittorrent version probes own their private profile,
process and stdout pipe throughout launch and setup, including thrown failures.
A failed nonblocking request or process-status read returns the existing `null`
result through cleanup; no read runs on a pipe left blocking. Group signals
require an observed positive PID. Normal captures, output limits and exit-code
precedence remain covered by `QbittorrentBuildCleanupSafetyTest` and the deadline
fixtures, which execute only on the testing machine.

The shared rTorrent template explicitly sets `network.http.cacert.set` to
`/etc/ssl/certs/ca-certificates.crt`, the Debian CA bundle, so static store builds
do not depend on their compiled-in CA path. Certificate and hostname verification
remain enabled by default. This applies when account configs are generated by
`scripts/util/userConfig.php`. Store-build launches also supply a conditional
`-O` default. The #1188 investigation measured that option setting the bundle on
stickz 7.2, but leaving `network.http.cacert` empty on 0.16.25 and 0.16.26;
jesec 0.9.8-r16 detects the bundle itself. Keep the option for stickz rather than
treating it as coverage for every build. The system launch command is unchanged.

Before catalog loading, the normal store hook now attempts a create-only
`/etc/ssl/cert.pem` symlink to `/etc/ssl/certs/ca-certificates.crt`, making the
compiled-in path usable by existing accounts without rc regeneration. It uses
`lstat` to require real, root-owned `/etc/ssl` and `/etc/ssl/certs` directories
and a regular root-owned bundle, none group- or other-writable. Any occupied
destination (including dangling links), unsafe/missing entry or creation failure
produces one warning and is left untouched. `PMSS_DRY_RUN=1` reports intent only;
`PMSS_TEST_MODE` suppresses host bootstrap. Setup failures do not prevent store
convergence, and catalog failures do not prevent CA setup. The link exposes the
host's existing trust bundle to other clients using that default path too;
certificate and hostname verification remain enabled. Live acceptance requires
a verified HTTPS tracker announce per store build, including an old account rc;
an empty `network.http.cacert` value can be valid on this path. Whether running
store processes recover immediately or need a restart remains unmeasured
(Refs #1188; matrix in `tests/TODO.md`).

Store launches in compatibility family 0.16 or later also pass a separate
`-O 'network.block.ipv6.set = yes'`, following the IPv4-only policy (ADR 0114,
Refs #1279). The existing `-D` family gate keeps this unsupported command away
from 0.9.8 builds. Upstream processes these options before rc imports, so an
explicit custom rc setting still takes precedence. Normal skeleton delivery
updates the resolver for existing accounts; it takes effect after the executor
restarts, without rewriting rc files or restarting running clients.

Normal per-user maintenance also repairs exact legacy `encoding.add = utf8`
lines in existing `.rtorrent.rc` files to the ADR 0141 template branch, retaining
0.9.8 encoding support and setting an IPv4 bind for newer builds (Refs #1204).
This bounded convergence repair follows ADR 0036 exception 2: other account
settings, custom overrides and file metadata survive. Dry runs skip the repair;
it neither restarts rTorrent nor resets an existing fast-exit fallback marker.
It does not regenerate the file or add the CA setting described above.

The ruTorrent rpc door and httprpc raw branch share the owner-authenticated
external-client gate in ADR 0334. On rTorrent 0.16 and later, eligible Basic
clients can call fixed getters and load methods; load values are parsed and
re-quoted before trusted forwarding. Browser-marked requests, unknown methods,
parse doubts and older builds retain the original untrusted body. Skeleton
delivery installs all four customer-side modules; exact compatibility entries
patch both existing-account doors through the checked managed writer. Missing
helpers retain the legacy send, so partial delivery does not break either door.

The shared virtualenv CLI installer validates the original install-step bytes
before running any commands. Control characters in descriptions or package
arguments use the existing unsafe-step warning and skip path, including when
leading or trailing bytes would disappear during trimming. Ordinary surrounding
spaces still normalize to the same descriptions and pip arguments.
If a package install fails, it logs a warning and stops before publishing a
possibly stale CLI link. Successful install steps retain their usual order.
If the virtualenv tooling upgrade fails, it likewise stops before package
installation and CLI publication; a later update can retry the upgrade.
Failed virtualenv creation also stops setup before probing a partial environment.
Failed CLI link publication emits a warning; a later update can retry the link.

### Execution Outline

1. Acquire the phase-2 lock, run fatal preflight checks, finish pending dpkg
   configs, then run warning-only probes including `/home` inode density
   detection for media-stack workloads.
2. Detect distro name/version/codename and ensure `update.php` is up to date.
3. Enforce non-interactive apt settings for subsequent apt work.
4. Immediately refresh APT repositories and apply the codename-selected dpkg baseline
   _before_ any other orchestration (this ordering is mandatory for all regressions).
5. Prepare the host (cgroups, systemd slices, base permissions, MOTD, locales) and
   reapply installer defaults (journald caps, the rsyslog kernel-input rate limit,
   hardware-aware late-order sysctl tuning, Debian 13+
   `/tmp` disk-backed baseline, root shell config, `/home`
   permissions, hostname/quota overrides exported by `install.sh`).
6. Apply repository templates, refresh apt indexes, migrate legacy files.
7. Run system-level application installers under `scripts/lib/update/apps/*.php`,
   excluding helper modules and account-scoped media-stack maintenance.
   The torrent-client store hook runs on every normal update, preparing installed
   builds, account version links and the public projection (ADR 0163).
   The installed rTorrent store default also gets an account default link when
   neither a selection nor a prior-switch `lastRun` record exists, its custom rc
   is absent or matches the readable current skeleton, and all three ruTorrent
   compatibility markers occur in regular non-symlink account files (ADR 0146).
   Account maintenance also delivers erasedata's fixed trusted delete action
   and patches its browser routing for rTorrent 0.16+, retaining the original
   0.9.x path and server force-deletion policy (ADR 0363).
   Tenant checks run as the account. rTorrent defaults to 0.16.25, and jesec
   0.9.8-r16 is offered again; qBittorrent and Deluge keep system defaults,
   while Transmission stays opt-in.
   After three consecutive store runs under 20 seconds, the rTorrent executor
   uses the system build until its resolved selection changes.
   The catalog curates fourteen SHA-256-pinned userdocs x86_64 qBittorrent
   static builds, covering 4.3.9 through 5.2.4 with both libtorrent families
   (ADR 0124). Installed builds appear in the Configure picker through the
   public projection; absent binaries are omitted. Each host downloads about
   1 GB of builds on its next update, with more than 3 GiB plus the existing
   store size required free on `/home` before each new installation.
   Deluge catalog venv rows use pinned wheels from the
   root-owned store mirror and publish both daemon scripts (ADR 0110). The
   shipped catalog offers 2.0.5, 2.1.1 and 2.2.0 on compatible Bookworm hosts
   (ADR 0129); the system launch remains the default.
   The Deluge installer's temporary `.deluge-cli` link is removed in `finally`,
   including when installation or link inspection throws. Cleanup still touches
   only links; pre-existing entries are refused before installation. A failed
   unlink still prevents publication, and an active installer exception or error
   propagates unless cleanup itself throws. `TorrentClientsP6VenvTest` covers
   these faults on the testing machine; devbox verification is syntax-only.
8. Configure the web stack, regenerate per-user nginx configs from staged
   templates, disable legacy daemons, and install supporting packages
   (e.g., mediainfo, Let’s Encrypt helpers).
   An empty managed-user list still refreshes the global nginx default site
   and runs the config test. This also replaces a stale self-signed default-site
   configuration when all four required Let's Encrypt files exist and are
   readable, without waiting for the first account (Refs #942).
   The final refresh uses `--reload` after a passing
   test, starting nginx if it is stopped; an explicit `--restart` remains
   available for callers that need a full restart. The certificate setup step
   also reloads nginx after rebuilding and validating its configuration.
   On systemd hosts, activation and shutdown recovery use systemd exclusively
   and verify an active unit with a positive MainPID (ADR 0234). A failed action
   never falls back to an init-script start or reload. An existing unmanaged
   master or port conflict is reported for operator repair; recovery does not
   terminate processes automatically. Hosts without systemd retain init handling.
9. Update every user environment via `pmssUpdateAllUsers()`, which first removes
   root-owned linger flags for valid names absent from passwd, then owns
   linger/rootless-Docker wiring and the optional post-refresh checks
   (user crontabs are user-owned and not rewritten).
   While the loop runs, an account whose lighttpd is still down after its turn (and
   should run: not parked, not disabled) is checked again by its own lighttpd
   instance check once per 900 s, the checker's start backoff, before the next
   account starts (root cron is off for the whole phase and the queue can run for
   hours; the rc.local sweep guard of 2026-12-25 and root cron stay as they are).
   After the loop, run one all-account lighttpd and qBittorrent watchdog sweep
   before the remaining phase-2 work, retrying transient start failures while
   root cron is still disabled. Both sweeps use `runStep()` (dry-run aware and
   fail-soft) and retain the watchdogs' locks, suspension/enable checks and
   backoff policies; they also cover accounts skipped by same-version resume.
   A failed `userPermissions.php` repair reports the failed-command count and
   first command to stderr and returns 1. The updater warns and continues;
   only its timeout (rc 124) stops the user refresh. The timeout is sized from the
   account's inode count (5 ms per entry on top of the 900 s base, at most 24 h, ADR 0405);
   an account whose refresh stops still gets its lighttpd instance check, because root
   cron is off until the queue ends.
   Account-identity repairs start in `/` through `pmssAccountPathRun()` so an
   unreadable caller directory cannot make GNU `find` fail while restoring its
   initial working directory (#1153). Traffic immutable flags are toggled only
   for files present at the start of the repair; optional traffic files are not
   created by this pass. A file that disappears before flags are restored still
   produces a diagnostic.
   Then `pmssQuotaFilesReapplyRun()` re-applies the file quota ratio to every
   account's file limits when `/etc/seedbox/config/quotaFilesPerGiB` differs from
   the ratio last applied under `/var/lib/pmss` (ADR 0342); block limits are read
   live and written back unchanged, an unreadable account is left alone and
   retried next update, and an unchanged ratio does nothing.
   After completion markers are written, `pmssIoPriorityAccountDemoteUpdateStep()` makes one
   bounded pass over `/proc` (at most 20000 tasks and 120 seconds) that puts account tasks still
   holding the realtime I/O class into best-effort level 4. A finished pass is recorded under
   `/var/lib/pmss/ioPriorityAccountDemote` and not repeated; a pass that stopped at a limit resumes
   after its last finished process at the next update. It logs and continues on any failure (ADR 0352).
10. Reapply network templates, apply security hardening, summarise profiling, and
   log completion markers. Tenant-empty fresh installs also run the existing
   storage benchmark once with `--require-idle --devices` before root cron is
   restored, recording a durable success marker so later empty-host updates do
   not repeat the benchmark. Per-user traffic monitoring rules rely on the
   iptables owner match; when unavailable `setupNetwork.php` skips those rules
   and logs to `/var/log/pmss/iptables.log`.

Network observations keep their existing entry points (ADR 0252).
`networkInfo.php` retains configured interface/speed selection and the `$link`
and `$linkSpeed` globals. `network/linkSpeed.php` owns the ordered physical
sysfs/ethtool probe; `network/uplink.php`, loaded by `network/setup.php`, owns
setup's tunnel fallback and speed-drift warnings. Interface names use the shared
normalizer directly. Explicit sysfs overrides still suppress ethtool fallback;
configured shaping speeds and the legacy unknown-speed defaults retain precedence.

Same-version resume markers under `/var/lib/pmss/user-refresh` are checked
through the shared path-safety predicate before reads or writes, including the
marker leaf. Symlinks and non-regular markers cannot authorize a resume skip;
completion writes leave them untouched and use the existing unsafe-marker
warning. Missing state directories and ordinary marker files retain the usual
create, update, and signature-matching behavior. Failed or short completion
writes emit the existing write warning instead of silently reporting success.

Existing ruTorrent configs receive the #1454 getplugins compression repair in the
root per-account environment pass after its normal handlers. This is an additive
repair, not a call to the two-file config generator: customised values and
`access.ini` survive. The writer preserves metadata and stages root-owned files
outside the account tree, so reserved blocks can deliver the fix when non-root
space is exhausted. Account-owned files still require account allocation; no
ownership-changing fallback is introduced. Fully exhausted blocks/inodes or an
unsupported layout can still prevent delivery, which logs a warning and prevents
that account's completion marker. The normal version-based resume gate and
suspension handling remain unchanged. See ADRs 0036 and 0213.

Local compression measurement for #1454 (2026-12-25, PHP 8.4.27): concatenate the
44 bundled `plugins/*/init.js` files enabled by `conf/plugins.ini`, in glob order,
each wrapped in an IIFE with a placeholder `rPlugin` header. This representative
311,146-byte corpus compresses to 65,178 bytes with `gzencode(..., -1)` (79.05%
smaller); a loopback PHP HTTP response loading the repaired config sends 65,184
gzip body bytes, with lossless decompression and no Content-Length. That leaves
only 352 bytes below 65,536, before HTTP/framing overhead. Level 2 produces 79,355
bytes; the template's `PHP_GZIP_LEVEL` is separate from zlib output compression.
This corpus omits account-dependent plugin PHP output and is not the reported
337,279-byte production response. Compression delivery is proven locally;
fitting every live response in lighttpd's queue is not. Production acceptance
still needs a captured full response, negotiated gzip, and a controlled
quota/full-filesystem check. No production requests or changes were made.

### User dotfile hooks (`.bashrc.custom` / `.bashrc.user`)

The managed `.bashrc` applies `umask 077` and silently normalizes `PATH` before
its non-interactive return, including for remote SSH commands. System paths
lead, followed by inherited entries, then existing `~/.bin`, `~/bin` and
`~/.local/bin` directories. The remaining setup and custom hooks stay interactive-only.

The interactive `passwordChange [PASSWORD|LENGTH]` helper prompts silently for
the current Unix password for non-root accounts. It retains the existing password
rules and rejects values over bcrypt's 72-byte limit before changing anything.
`htpasswd` must be available before the reset starts; web credentials use bcrypt
and stdin rather than command arguments (ADRs 0117 and 0137). Success requires
both Unix and web updates. A web-update failure reports the partial reset and
returns nonzero; contact support to synchronize the credentials. The helper
does not synchronize separate application passwords.

Step 9's per-user refresh force-syncs a fixed set of skeleton files into each home
(`pmssUserApplySkeletonFiles()` in `scripts/lib/update/users/filesystem.php`), `.bashrc`
among them. `updateUserFile()` (`scripts/lib/update.php`) SHA1-compares the tenant copy
against the skeleton and overwrites it when they differ; a symlinked target is skipped. A
tenant's hand-edit to `~/.bashrc` therefore does not persist — it is restored on the next run.

The panel delivery set places `toggleAppCatalog.php` before all twelve ADR 0099
`scriptsInc` parts, followed by the loader and then `welcome.php`. The GUI watchdog
also restores the catalog before those parts, so a missing catalog can recover
without waiting for a full per-user update (#1076). These ordered writes do not
make the remote guiv heal atomic; affected-host verification remains necessary.
The updater and watchdog obtain the twelve part names from the operator-side
`scripts/lib/update/users/panelFiles.php` inventory (ADR 0244). The watchdog keeps
its existing index/loader-before-parts order; updater delivery keeps parts before
the loader. Customer PHP continues loading only its delivered local helpers.

Further splits of those parts, including `scriptsIncActionJs.php`, require the
ADR 0099 delivery sequence again: publish inert flat PHP siblings through the
billing-side allowlist and sync list, verify their delivery, then introduce the
dependency. Updating this repository's loader and inventory alone cannot prove
that prerequisite. ADR 0022 governs the remote delivery boundary; ADR 0322 records
the architectural refactor stop at this boundary.

The same manifest delivers ruTorrent erasedata's `listGuard.php` and `shared.php`
before `update.php`, so existing accounts receive the shared-file deletion fix
through the account writer and ADR 0207 root-stage fallback. These remain managed
application files under ADR 0041; customer state and plugin configuration are
outside these entries. The delivery characterization pins the three files in that
order. The list reader (`listGuard.php`) verifies a queued list first; the matcher
then decides which verified lines may be removed, and does not establish the
provenance of a queued legacy list.

Erasedata snapshots all loaded downloads, including stopped or closed ones, then
compares file sizes before requesting matching paths in batches of 256. It keeps
names another download reaches through the same inode; a separate hard-link name
can still be removed safely. Incomplete RPC replies, stale size inventories or
ambiguous filenames retain the list and stop the pass; a list that fails the
reader's checks is refused and retired as before, and a file that cannot be
unlinked is counted on the list's outcome line without keeping the list. rTorrent
is asked only when a verified list needs the answer. A list whose hash is loaded
again is withdrawn and its data kept. Lists have no expiry that
authorizes deletion. Forced deletion falls back to listed files when sharing or
a loaded directory below the base is detected; recursive deletion never follows
symlinks. The account scheduler writes one outcome per list to
`~/.rutorrent.errors.log`, with reserved memory for fatal-error reporting. A list
that stays queued is retried every 15 seconds but reported only when its state
first appears or changes; a `<hash>.list.noted` marker beside it holds the last
reported state and is removed with the list.

`ErasedataMatcherTest` uses private file/link fixtures and stubbed RPC replies.
Run it only on a testing machine. Before delivery, verify ordinary and forced
removal with shared and disjoint data, a stopped closed twin, hard-linked and
symlinked twins, quote/backslash/ampersand names, three queued removals, RPC loss
mid-pass, a forged base, and a restart with a large session. After an update,
check that the three plugin files reached an already-provisioned account.

After the shared per-user environment pass, provisioning, recreation and updates
read back `www/mediaStack.php` and `www/userMediaStackPanel.php`. Both must be safe
regular files, match the current skeleton byte-for-byte and parse as PHP. Reads
are bounded to 256 KiB per file; account PHP is never executed by this check.
A mismatch logs the affected basename and returns
`media-stack-panel-delivery-failed`, withholding the update completion marker so
the next update retries delivery (#953). Recreation retains its existing
non-fatal environment-failure behavior. The check detects delivery drift; it
does not make the remote guiv heal atomic or establish why a copy became stale.
It verifies only those two files, not their dependency closure. Before splitting
either facade, establish delivery through every supported path and extend the
readback check to its required siblings; the scriptsInc helper inventory does
not include arbitrary panel dependencies. See the existing
[delivery prerequisite](TODO.md) and [ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md).

Two `[ -f ]`-guarded hooks sourced at the END of `etc/skel/.bashrc` are NOT in the force-sync
set and survive updates: `~/.bashrc.custom` (installer-managed — `install-media-stack.sh` writes
its PATH/alias blocks here) and `~/.bashrc.user` (tenant-owned; permissions reserved by
`scripts/util/userPermissions.php`). Neither exists by default. Both load after
`pmss_normalize_path`, and only in interactive shells (skel `.bashrc` returns early on
`[ -z "$PS1" ]`), so a `PATH` line in either runs after the deliberate system-paths-first
ordering (Refs #153) and does not reach cron / non-interactive contexts.

Editing `etc/skel/.bashrc` is fleet-wide: a syntax error breaks every tenant login. Gate any
change with `bash -n etc/skel/.bashrc`. Customer-facing version: the wiki page "Shell
customization on PMSS".

The media-stack watchdog rejects empty or NUL-containing homes and home roots
before filesystem probes. Status destinations require native directory and
non-link evidence; install detection requires a native file result for Jellyfin
or the existing bounded alias-block read. Valid paths retain their bytes, marker
precedence and publication behavior (ADR 0302). `MediaStackWatchdogHomeSafetyTest`
intercepts these boundaries; tests run on the testing machine, with changed-file
PHP syntax checks on the devbox.

Every shell command flows through `runStep()`, and non-shell module calls are
wrapped by `pmssRunProfiledStep()`/`pmssRunProfiledCallable()` from
`scripts/lib/update/runtime/profile.php` (plus classified wrapper helpers where
strict handling is required) so profile JSON captures each orchestration
step with stable labels. `PMSS_DRY_RUN=1` still logs planned work while command
execution is skipped.

The session and network binary hardening step removes other-read from existing
legacy wtmp, utmp, lastlog, and faillog files and the netstat, who, and w
binaries. It also covers Debian 13's `wtmp.db`, rotated `wtmp_*.db`, and
`lastlog2.db`. Missing paths are skipped; permission failures are logged as a
soft-failed update step. Symlinks and non-file targets are rejected before
chmod, so a redirected path cannot change another file's permissions.

## Usage Examples

Upgrade to the latest release:
```
/scripts/update.php release
```

Deploy the `wireguard` branch but skip phase 2 (useful for hotfixing scripts):
```
/scripts/update.php git/wireguard --scripts-only
```

Dry-run a release update to inspect logging only:
```
/scripts/update.php release --dry-run
```

## Operational Tips

- Always run `php -l scripts/update.php` and
  `php scripts/lib/tests/development/Runner.php` after touching update logic.
- Treat inode exhaustion on `/home` as a valid migration trigger for
  `/scripts/util/userTransfer.php`, alongside hardware failure and capacity
  rebalancing. The phase-2 inode-density warning is diagnostic only; reformat or
  evacuation decisions remain operator-planned maintenance.
- Aim for comprehensive testing: add new unit/integration coverage when you modify services, and run smoke tests (`/scripts/update.php --dry-run`) before shipping.
- Check `/var/log/pmss-update.jsonl` for a structured summary of the last run;
  a missing `update_step2_end` event typically means phase 2 was skipped.
- When developing helpers under `scripts/lib/update`, mirror the existing
  pattern: one focused responsibility per file, concise docblocks, and reuse of
  the runtime helpers for logging.

### qBittorrent shared add dialog (Refs #1357)

The per-user nginx template clears the upstream query only for the exact
`/user-<account>/qbittorrent/addtorrent.html` path inside the existing private
location. The dialog reads its source list and search engines from the browser's
address, which this internal change preserves. Lighttpd rejects encoded control
characters before URL rules run; its parser switch is server-wide. This narrow
transport exception to ADR 0009 avoids changing that parser or adding a location,
app-port proxy or authentication rule. Normal updates regenerate existing account
configs and activate them through the final validated nginx reload.

The stock 8 KB request-line limit still bounds a shared dialog; larger batches
need separate dialogs or direct POST. Front access-log queries and referrers are
unchanged. Before rollout, on testing machines:

- Run `nginx -t` for the rendered configuration on each supported Debian release.
- Use a stub upstream retaining the real `proxy_params` include, loopback bind and
  hop header. Confirm the newline query reaches it as a bare dialog path.
- On an account without a parser override, compare unauthenticated single-source
  and newline-source requests (both should challenge with 401); removing the
  condition must reproduce lighttpd's 400. Confirm encoded controls on other
  panel/public queries and in paths remain refused. After panel login, count two
  files, two magnet links and two search results in shared adds, both in the panel
  tab and at the direct path. Keep the app's separate login boundary.

### Interactive capture (development)

To capture the full interactive run while keeping output visible, use `script`:

```
script -q -c "/scripts/update.php release" /tmp/pmss-update.typescript
```

For remote runs, force a TTY:

```
ssh -t root@HOST "script -q -c '/scripts/update.php release' /tmp/pmss-update.typescript"
```

Phase 1 logs to `/var/log/pmss/update.log` and emits JSON to `/var/log/pmss-update.jsonl`. Phase 2 logs to `/var/log/pmss-update.log` and uses `PMSS_JSON_LOG` (set by `update.php`) for JSON events. When running `update-step2.php` standalone, set `PMSS_JSON_LOG=/var/log/pmss-update.jsonl` to keep JSON output consistent.

### Release Strategy
- Rolling updates by default: the fleet intentionally runs a mix of versions across hosts; updates roll forward progressively and can be paused.
- Coexistence across distros: Debian 10 and 11 hosts are operated side‑by‑side; update logic must remain compatible with both baselines.
- Debian 13 (trixie) is experimental; do not assume full support until the dpkg baseline is captured and validated.
- Script rollbacks: scripts and configs can be reverted independently of package state; keep pre‑change backups and version metadata for quick rollback. Rollbacks must name a pinned target explicitly; unpinned `release` and `git/<branch>` requests refuse only proven backwards movement, while indeterminate ordering logs and proceeds.

Keeping the bootstrap minimal and the second phase modular allows PMSS to update
safely even on partially broken systems while keeping the complex logic in files
that are easy to test and reason about.
