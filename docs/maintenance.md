# Maintenance Guide

This short checklist makes it easy to rehearse and diagnose an update.

Seven latency, link-speed, quota, pipe, benchmark, delivery and systemd suites
reuse `pmssTestingJsonReportSource()` for nine report builders. Compound payloads,
JSON flags, scenarios, cleanup and test names remain intact; three empty
initializers move ahead of independent assignments. Static expansion preserves
fixture tokens and comments after that normalization. Runtime LOC delta: 0;
test PHP delta: -11; duplicated report builders: -9; behavior concepts delta: 0.
Changed-file PHP syntax passes; execution stays on the testing VM/CI.

The 2026-12-29 mode-3 review ranked tracked runtime PHP and customer-command
sizes across the tree, then inspected older provisioning, network, quota,
transfer, torrent-catalog and statistics modules beyond the supplied candidates.
The cgroup CLI already shares a plan across parsing, IO planning and finalization;
its manager inherits the public resource-sizing API. Resource accumulation
already shares bucket addition and sum/average projection; traffic retains a
different daily policy. The LinuxServer catalog already derives both links from
each name, and its generator contract remains documented in
[the customer apps contracts](contracts.md#customer-apps-controls--etcskelwwwscriptsincappsstatusphp-and-related-parts).
The follow-up recheck confirmed that both concrete statistics processors select
inline work, but the base processor's detached mode remains an exercised contract:
`resourceStatsCliCharacterizationTest.php::testStatsProcessorCliKeepsUserAndSpawnContracts()`
requires forwarding discovered accounts without inline validation. The protected
common traffic harness also overrides `spawnWorkers()`. See
[ADR 0188](adr/0188-statistics-dispatch-boundary.md); concrete inline use does not
justify removing the inherited mode or its NUL-refusal checks.
A further runtime size and token-window review inspected cgroup acquisition,
status probes, port allocation, installers and config backups. Repeated windows
also matched seven qBittorrent customer/operator helper pairs. These matches
do not establish interchangeable APIs: build discovery exports
`pmssQbittorrentFrontendBuildNumber()` in the customer tree and
`pmssQbittorrentBuildNumber()` in the operator tree, with customer-local
`fileReadVerified.php` versus operator `runtime/filesystem.php` dependencies.
No safe consolidation of those loading paths was established under
[the customer/operator boundary](adr/0016-customer-php-tree-separation-from-operator-scripts.md).
The 2026-12-30 follow-up compared eight-line PHP windows across operator and
customer trees, then five-line windows within operator PHP, normalizing variable
names and whitespace. Review also covered quota, cleanup, CLI and command capture.
`runtime/commandProcess.php` already routes inherited-terminal and piped capture
through `pmssCommandProcessCapture()`: the modes retain different process-group,
polling and deadline policies inside that shared lifecycle. Root cleanup already
shares rotated/atop unlink accounting, while scratch removal and last-resort
security-log removal retain their distinct guards and operations.
No safe, substantial net-negative arc was established in these inspected paths;
the safety-uncertainty stop applies. Cumulative runtime LOC delta: 0; concepts
delta: 0; no behavior lock added; the simplification objective remains unmet.
Only this review record changed. Verification is diff/whitespace review; test
execution remains on the testing VM/CI. Cooling and protected harness files
remain untouched.

A whole-tree inventory of 5,809 tracked paths selected 2,664 first-party source
candidates. Nine suites now reuse `EntrypointFixtureTestCase` at ten source-preparation
sites for PHP-prefix removal, dependency filtering and directory substitution.
Caller filters, shims and assertions stay local; static expansion preserves the
generated executable tokens and all 84 test method IDs. Runtime LOC delta: 0;
test PHP delta: -10; duplicated preparation sites: -10; behavior concepts delta: 0.
Devbox checks changed-file PHP syntax; test execution stays on the testing VM/CI.

The 2026-12-29 mode-4 survey inventoried 5,810 tracked paths and compared
six/eight-significant-line windows across 2,695 PHP, shell, JavaScript and shebang
source files outside selected bundled trees, plus normalized PHP function bodies
including embedded fixture declarations. Matches selected facade fallback loaders,
argument quoting and fixture builders. Facade loaders retain the compatibility
branch documented in [ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md);
the quoting copies span customer support, operator code and the protected harness.
The input-fixture helper has 138 directly naming test files and the observation
assembler has 301, exceeding the lane's 100-test limit for shared-helper changes.
Reviewed row builders also retain compound reports, JSON flags or qualified JSON
calls that the existing row assembler cannot emit unchanged. These comparisons
neither prove equivalence nor exclude other duplication. No safe, substantial
consolidation was established; the uncertainty stop applies. Cumulative runtime
LOC delta: 0; concepts delta: 0; consolidation remains unmet. Only this record
changed; diff/whitespace review applies, with tests left to the testing VM/CI.

`RuntimeLockCleanupSafetyTest` exercises acquisition and release with failed or
malformed close results, exceptions and errors before or after stream retirement,
and simultaneous operation/cleanup faults. It checks busy state, transfer ownership
and exact throwable identity using intercepted memory streams. Runtime behavior
is unchanged; devbox checks PHP syntax, with execution left to the testing VM/CI.

The 2026-12-22 mode-3 recheck ranked tracked operator PHP sizes beyond the
recent-file candidates and inspected network, MOTD, diagnostics, filesystem,
web configuration, benchmark and statistics modules. Resource and traffic
acquisition retain the distinct count, deadline and command-failure contracts
documented in [the statistics contracts](contracts.md#resource-statistics);
their aggregation and resource record codec already have shared boundaries
(ADRs 0078 and 0248). No safe, substantial net-negative arc was established,
so the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0;
no behavior lock added; the simplification objective remains unmet. Only this
record changed. Verification is diff/whitespace review; test execution remains
on the testing VM/CI. Cooling-period and protected harness files are untouched.

Eight filesystem, benchmark, network and topology suites reuse `pmssTestingCaseRowsSource()`
for eleven serialized case loops. Tuple bindings, scenario order, shims, cleanup and
assertions stay local; test execution stays on the testing VM/CI.

The whole-tree DRY inventory compared 2,575 source paths outside selected bundled
trees. Eleven suites now share `TextContainerTestCase` row collection for thirteen
callback reports. Its optional result expression retains stream-position, lookup
and conversion checks inside the callback, before container observations and
cleanup; existing callers still report rows by default. Scenario tokens and test
method names are preserved after local accumulator normalization and moving the
empty initializer ahead of independent setup. Runtime LOC delta: 0; test/support
LOC delta: -27; behavior concepts delta: 0; duplicated row collectors: -13.
Changed-file PHP syntax is checked here; test execution stays on the testing VM/CI.

The shared unsigned-decimal parser and raw environment-digit reader require
native `true` from digit validation before casting. Malformed validator evidence
retains the unavailable `null` result without conversion hooks or stream use.
Native digit grammar, optional parser whitespace normalization, exact parser
overflow rejection and legacy environment saturation remain unchanged (ADR 0220).
`RuntimeDecimalValidationEvidenceSafetyTest` covers refusals, compatibility and
validator throwable identity without host reads. Tests run on the testing machine;
devbox verification checks changed-file PHP syntax only.

Systemd property decoding in `scripts/lib/runtime/systemdProperties.php` requires
array captures and textual fields before length checks, numeric casts or unit
lookup. A malformed trailing integer or duration component retains the existing
unavailable `null` result; a duration never publishes its earlier partial sum.
Native matching, the 15-digit trailing-integer bound, time units, rounding and
CPU-quota projection stay unchanged. `SystemdPropertyDecodedCaptureSafetyTest` injects
captures and faults without host queries; execution stays on the testing machine,
with changed-file PHP syntax checks on the devbox.

The mode-3 quota survey retained the customer readers' separate contracts.
`index.php::pmssLocalFrameQuotaSizeToBytes()` removes every `*`, permits whitespace
before a unit and returns integer bytes; its quota payload requires a parseable
hard limit. `statsAccountResourcesState.php::pmssAccountResourcesQuotaParse()`
accepts only a trailing `*`, rejects nonfinite or integer-range-overflowing sizes,
returns floats and does not parse the hard-limit token. Sharing one acceptance
policy would change existing behavior or relax validation. The older quota
maintenance and snapshot modules were also reviewed, alongside statistics,
provisioning and service helpers; no safe, substantial net-negative arc was
established. The uncertainty stop applies: runtime LOC delta 0, concepts delta 0,
no new behavior lock; the simplification objective remains unmet. Runtime and
tests are unchanged; test execution stays on the testing VM/CI.

The ioping probe requires string evidence from lock-name replacement before
resolving a lock path or launching capture. Non-text observations retain the
unavailable result without conversion or stream consumption. Native replacement
text, including empty and zero names, keeps the existing lock fallback and command
bytes. `IopingTargetInputSafetyTest` covers these boundaries and replacement faults
without host probes; execution stays on the testing machine, with changed-file
PHP syntax checks on the devbox.

The shared size decoder in `scripts/lib/runtime/values.php` requires an array
with string magnitude and unit captures before numeric conversion or unit lookup.
Malformed capture shapes retain the unavailable `null` result without offset or
conversion hooks. Native captures, including the empty unit, retain size options,
zero values, overflow rejection and MiB projection (ADR 0220).
`RuntimeSizeCaptureSafetyTest` intercepts matching without host probes; execute
it on the testing machine, with changed-file PHP syntax checks on the devbox.

Ioping sample and systemd duration extraction require a native positive integer
match count before consuming captures. Malformed counts and zero matches retain
the empty sample list or unavailable duration/quota, even when captures remain
populated. Valid units, ordering, zero values, bare durations and quota projection
stay unchanged within [ADR 0220's observation boundaries](adr/0220-runtime-value-and-command-observation-boundaries.md).
`RuntimeMetricExtractionEvidenceSafetyTest` covers counts, non-conversion,
extraction bypasses and throwable identity without host probes. Execute it on the
testing machine; devbox verification is changed-file PHP syntax only.

Network rule maintenance retains `scripts/lib/network/iptables.php` as the
application facade (ADR 0179). `network/monitoringRules.php` owns accounting and
loopback-owner rule generation; `network/rules.php` owns command parsing and
substitution. `network/restoreRules.php` owns one validation/serialization path
for both full-table and OUTPUT-only transactions, plus private-file restore and
cleanup. The OUTPUT-only call still flushes an empty OUTPUT rule list under
`--noflush`; an empty full-table call still performs no restore. Filter-before-NAT
order, diagnostics, complete-write checks and sequential fallback stay unchanged.
`NetworkRestoreTransactionCharacterizationTest` locks payloads, rejection order,
duplicate rules, associative keys and restore failure results through intercepted
operations; existing write/cleanup and monitoring policy fixtures remain in use.
Execute these tests on a testing machine; devbox verification is changed-file PHP
syntax checks only. No live firewall rehearsal runs on the devbox.

Single-rule iptables execution and monitoring parsing reject NUL bytes before
whitespace normalization can erase them. Corrupt monitoring lines are skipped
individually; valid neighboring rules retain their order. Valid prefixes,
comments, flush filtering, command bytes and failure logging stay unchanged.
`NetworkIptablesRawInputSafetyTest` covers both boundaries with intercepted
execution and logging; it runs only on the testing machine.

FireQOS UID output and stored throttle caps use the shared decimal parser's raw
byte check before whitespace normalization (ADR 0366). NUL-containing UID output
skips the account; a corrupt cap retains the configured fallback. Valid decimal
values, whitespace, command bytes, verified root-marker reads and account order
stay unchanged. `NetworkFireqosAcquisitionInputSafetyTest` intercepts account and
marker probes; execution stays on the testing machine, with changed-file PHP
syntax checks on the devbox.

Storage-health history refuses nonfinite filesystem free-byte values before
they can replace a usable record. The shared finite-number parser also rejects
numeric strings whose float conversion overflows. Finite numbers, boolean
arithmetic, null defaults and unconsumed metrics keep their existing handling.
`StorageHealthHistoryFiniteBytesSafetyTest` covers retained history, later recovery,
and raw JSON exponent overflow; execute it only on the testing machine.

Storage-health history also refuses decoded NUL-containing strings in identity,
report metadata, consumed flags and displayed metric text. Escaped JSON NULs
cannot replace usable history or publish a corrupt new key; later intact rows
remain eligible. Scalar conversions, null defaults, encounter order and opaque
extension data keep their existing handling. `StorageHealthHistoryNulSafetyTest`
covers these cases without host probes; execution stays on the testing machine,
with changed-file PHP syntax checks on the devbox.

## 1. Run The Tests
```
php scripts/lib/tests/development/Runner.php
```
Runs the development suite (self-contained, no system changes). Ensure it
passes before packaging or deploying changes.

## Common Operational Scripts

The repository is deployed under `/scripts` on production hosts. These helpers
are frequently used during day-to-day operations:

- `scripts/listUsers.php` - list managed tenant usernames (one per line).
- `scripts/showTraffic.php` - show per-user traffic summary (`--json` available).
  The legacy traffic includes load `traffic/collection.php` for OUTPUT acquisition
  and decoding, and `traffic/model.php` for pure report projections. Rate divisors
  and terminal column order share one period definition. Collection command order,
  warnings, numeric refusals, sort ties and summary bytes are characterized by
  `TrafficCollectionCharacterizationTest` and `TrafficReportProjectionCharacterizationTest`.
  Run these on the testing machine; devbox verification is changed-file PHP syntax only.
  See [ADR 0365](adr/0365-traffic-acquisition-and-report-projections.md) for the module boundaries.
  The shared monthly reader in `traffic/storage.php` rejects non-finite numeric
  values, including serialized infinity/NaN and numeric strings that overflow
  floats. These use the existing invalid-payload fallback before statistics,
  alerts or traffic-limit consumers use the total. Finite values retain their
  conversions, including zero, negatives, fractions and exponent notation.
  `TrafficRawMonthFiniteSafetyTest` covers the numeric boundary, root-owned
  payload refusal and serialized display fallback without host probes. Run it
  on the testing machine; devbox verification checks changed-file PHP syntax only.
- `scripts/util/userTrafficLimit.php` - set per-user traffic limit (expects validated units).
- `scripts/userTorrents.php` - count torrents per user (`--by-client` for breakdown).
  Each client directory must resolve inside that user's home; links owned by
  another user and symlinked torrent entries are skipped. Each listed entry is
  resolved again before counting and must still be inside the user's home.
- `scripts/addUser.php` - provision a new user account (creates services/config).
- `scripts/suspend.php` / `scripts/unsuspend.php` - toggle user suspension state.
- `scripts/terminateUser.php` - terminate a user account (`--confirm` required for non-interactive runs); the home, matching `backup-<user>` recreate backup, and its `.superseded` archive are purged synchronously. Exit 0 with `## Done. User termination verified.` means the account and all three paths are gone; exit 1 with `## Incomplete: ...` identifies the first failed check or purge step.
  When stdout is redirected, the script emits empty lines during silent steps so remote readers remain connected; the completion line remains the last non-empty line. Interactive runs retain their existing output.
  Account socket cleanup runs under the account UID with a clean environment, isolated pseudo-terminal, and closed stdin. A preinstall marker is retained if the passwd entry remains after the final deletion attempt.

The mode-3 lifecycle survey retained the termination sequence: retire routes,
refresh nginx, release ports, then purge the home and recreate backups
synchronously. Releasing a port before retiring its route can expose a newly
assigned service through the old route; starting the unbounded purge earlier
can strand the bounded cleanup when the caller times out. These constraints
are explicit in `scripts/terminateUser.php`, and
`TerminateUserContractTest::testTerminateUserPurgesHomeAndBackupsSynchronously()`
pins the cleanup order in that entrypoint. No substantial, behavior-preserving
consolidation was established within the run budget; the uncertainty stop
applied. Runtime LOC delta 0; concepts delta 0; no new behavior lock was added,
so the simplification objective remains unmet. Runtime and tests are unchanged;
execution remains on the testing machine/CI.

rTorrent process-row decoders reject NUL-containing observations before trimming
and non-string list entries before conversion. Rejected executor rows supply no
PIDs, and rejected state rows supply no restart-safety evidence. Valid rows keep
their whitespace handling, executor classification, duplicate PID ordering and
last-valid-state precedence (ADR 0251). `RtorrentProcessRowInputSafetyTest`
covers these boundaries without process probes or signals; execution belongs on
the testing machine.

Scheduled mdadm checks reject NUL bytes in raw sysfs degraded counters before
trimming; an unusable counter retains the mdstat fallback and unknown-array
deferral (ADR 0028). NUL-containing minimum-interval settings and last-start
timestamps retain the existing unset-value result (ADR 0091). Valid whitespace,
numeric values, source precedence, command bytes and quarterly scheduling stay
unchanged. `MdadmCheckarrayCounterInputSafetyTest` covers these boundaries using
private fixtures; execution stays on testing machines.

Live-statistics log tails require successful stream closure before returning a
line. A failed close uses the existing unavailable `null` result; close throwables
retain PHP's `finally` precedence over size, seek or read faults. Successful reads
retain their offsets, 1024-byte cap, whitespace and incomplete-line handling
(ADR 0126). `LiveStatsTailCompletionSafetyTest` intercepts every host probe and
uses memory streams. Tests run on the testing machine; devbox checks PHP syntax.

The runtime blocking stream writer requires each reported write count to fit
the remaining buffer before advancing its offset. Oversized counts use the
existing `false` result; full writes, partial retries, empty payloads and caller
stream ownership retain their behavior (ADR 0167).
`RuntimeStreamWriteCountSafetyTest` injects progress results with memory streams;
execution stays on testing machines, with changed-file PHP syntax checks here.
Its container cases check conversion hooks and borrowed-input consumption at
each offset of a binary payload. `RuntimeStreamWriteLifetimeSafetyTest` also
checks exceptions and errors after bytes are written to a still-live stream,
including partial retries and the final write. Both independently delivered
writers preserve exact throwable identity, committed bytes and caller ownership.

Storage benchmark `fioRun()` releases its private JSON output file in `finally`,
including when command construction, execution, or output reading throws. The
original throwable propagates; normal metrics and failure results are unchanged.
`StorageBenchSecurityTest` injects these failures without executing storage probes.
`StorageBenchmarkFioCleanupResultSafetyTest` also covers allocation refusal and
both throwable families at all six quoting boundaries, including optional block
sizes and the output path. Allocation failures perform no cleanup; quoting faults
release the acquired output exactly once before propagation. Cleanup throwables
retain PHP's finally precedence. These intercepted cases run on the testing VM/CI.

Benchmark reservation and removal tests also arm competing filesystem faults.
`StorageBenchmarkFileIdentitySafetyTest` checks that empty or NUL-bearing paths
reach no I/O and malformed inode fields reach neither comparison nor unlink,
even when those callbacks would throw. `StorageBenchmarkFileMutationEvidenceSafetyTest`
checks that the first cleanup fault retains its identity with later faults armed;
a retry reads fresh metadata and leaves a faulting unlink unreachable for replaced,
missing or malformed inodes. Runtime LOC and concepts deltas are zero. Devbox
verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

The file-backed benchmark controller also rejects empty, leading-dash and
CR/LF/NUL-containing targets before free-space probing, reservation or
preallocation, using the CLI's existing unsafe-target diagnostic. Valid target
bytes, numeric-bound failure precedence and the allocation/cleanup sequence stay
unchanged. `StorageBenchmarkFileBoundsSafetyTest` intercepts the controller's
operations; tests run on the testing machine, with changed-file PHP syntax checks
on the devbox.

The read-only dd benchmark requires text in both captured streams before selecting
or parsing its summary. Malformed capture values return the existing unavailable
measurement with the original exit status, without scalar or object conversion.
Missing and null streams retain their empty defaults; valid text retains stderr
precedence, command bytes and result fields. `StorageBenchmarkDdCaptureSafetyTest`
intercepts execution and publication data; tests run on the testing machine,
with changed-file PHP syntax checks on the devbox.

Benchmark command-field and dd readers require array capture containers before
accessing stream fields. Malformed containers retain the unavailable field or
measurement result, preserving dd's command status without invoking object offset
hooks. Valid arrays, missing/null stream defaults and publication shapes remain
unchanged (ADR 0189). `StorageBenchmarkCaptureContainerSafetyTest` covers both
boundaries and their size/publication consumers with intercepted operations;
execution belongs on testing machines, with changed-file PHP syntax checks here.

Saved benchmark metric columns use the existing zero fallback for non-finite
values, including numeric JSON tokens and strings that overflow PHP floats.
Finite values retain their formatting and conversions. `StorageBenchmarkShowLastTest`
covers file-backed and device report rows; reading a saved report runs no probes.

Storage benchmark report selection and peer medians stay with their renderers;
the shared dd runner owns its read offset. Post-install output mirroring and
success-marker publication stay in the trigger. These single-caller steps have
no separate adapters; report bytes, offset bounds, log limits and marker policy
retain their existing behavior.

Benchmark execution modes share log/target preparation, run identity creation
and the idle gate in `storageBenchmark/cli.php`. Mounted-device mode still
ignores file options, requires no target write access, and delays fio lookup
and fallback dd-size validation until after idle evidence. File mode still
validates applicable sizes and requires fio before run creation and discovery.
`StorageBenchmarkStartupCharacterizationTest` locks complete boundary traces,
early failures, report bypass, read-only jobs and fallback publication order.
These tests run on the testing machine; the devbox checks changed PHP syntax.
The mounted-device job runner lives with its catalogs and shared executors in
`storageBenchmark/jobs.php`, loaded through the existing benchmark facade.
The legacy mounted-device entrypoint retains its signature and delegates to
the shared execution flow (ADR 0189).

The shared fio executor validates runner result containers, boolean status,
successful metric containers and optional failure text before publication or
yielding. Malformed results raise `RuntimeException('Invalid fio job result')`
before the next job, retaining earlier persisted results. Valid payloads,
extension fields, missing/null failure-text defaults and runner throwable
identity stay unchanged (ADR 0178). `StorageBenchmarkJobResultSafetyTest`
intercepts runners and JSONL publication without executing benchmarks or writing
logs. Tests run on the testing machine; devbox checks changed-file PHP syntax.

The same suite injects publication exceptions and errors for successful and failed
fio results, both initially and after a completed job. It checks original fault
identity, retained earlier yields and refusal to yield the unpublished result or
start another job. Runtime behavior is unchanged.

Successful fio results also require each present bandwidth, IOPS and p95 latency
field to contain a finite nonnegative number or numeric string before publication.
Invalid measurements use the same result exception before publication, yielding
or the next job. Empty and partial metric arrays, original value types, raw data,
extension fields and failure results retain their behavior. The same safety suite
covers every measurement field, including refusal after an earlier completed job.

The shared dd executor requires an array result, a native integer exit status
and explicit `mbps`/`secs` fields containing null or finite nonnegative native
numbers. Malformed results raise `RuntimeException('Invalid dd job result')`
before JSONL publication or terminal formatting. Valid result types, extension
fields, null measurements, record bytes and publication-before-display order
stay unchanged (ADR 0178). `StorageBenchmarkDdJobResultSafetyTest` intercepts
runners and publication, checking malformed evidence, caller-owned streams and
throwable identity. Tests run on the testing machine; devbox checks changed-file
PHP syntax only.

The 2026-12-13 mode-3 survey rechecked whole-tree PHP size rankings, then
inspected CLI helpers, updater services, resource statistics, tracker cleanup,
MOTD, benchmark execution and diagnostic collection beyond recent commits.
Benchmark file/member/mounted-device callers already share
`storageBenchmarkFioJobsRun()`; both device modes share
`storageBenchmarkDdTestRun()` (ADR 0178). Diagnostics already traverse nested
specifications through `pmssAgentDiagnosticsSpecCollect()`. Moving their remaining
mode-specific presentation alone did not establish fewer execution concepts.
The largest first-party PHP library in that ranking, `wireguard/guides.php`,
retains the documented [credential-transport prerequisite](refactoring.md).
Selection stopped without a safe, substantial net-negative arc: runtime LOC
delta 0; concepts delta 0; no new behavior lock. The simplification objective
remains unmet. Runtime, tests, cooling-period files and the protected harness
are unchanged; documentation diff/whitespace review applies, with test execution
left to the testing VM/CI.

Shared account-statistics helpers return `null` for non-finite percentage inputs,
percentage overflow, and overflowing rTorrent ratios. Finite calculations retain
their values, including uncapped percentages; ratio overflow leaves accepted RPC
counters and torrent-view collection available. `PmssStatsCollectTest` covers
these arithmetic boundaries and JSON encoding of the resulting metrics.

Storage benchmark preflight fields and block-device sizes reject NUL bytes in
raw command output before whitespace normalization. Invalid fields retain the
existing stderr message and exit code; invalid device sizes return `null` so
the device is skipped. Ordinary whitespace, valid values, and existing failure
results are unchanged. `StorageBenchSecurityTest` covers both boundaries with
injected output, without running storage commands.

## 2. Dry-Run The Updater
```
/scripts/update.php --dry-run --scriptonly --verbose
```
This executes the logging pipeline without mutating the system. The summary is
still printed, and the profiler records each step with `status=SKIP`.

## 3. Capture Structured Logs

Storage-health parsing requires native matcher success before consuming NVMe
temperature or mdstat array captures. Bitmap absence requires a native no-match;
matcher failure leaves the observation unknown (ADRs 0173 and 0265). Valid
measurements, units, array payloads and findings retain their existing behavior.
`StorageHealthMatcherEvidenceSafetyTest` covers failed/partial matching, native
results and throwable identity without host probes. Execution belongs on the
testing machine; the devbox checks changed-file PHP syntax only.

The 2026-12-20 safety survey stopped before adding filesystem counter-relationship
guards in `scripts/lib/storageHealth/space.php`.
`StorageHealthSpaceArithmeticSafetyTest::testRepresentableBoundariesRetainIntegerByteCounts()`
explicitly preserves representable counters that produce 200% block and inode
free space. Rejecting those counters would change the established parser contract;
that requires a separate behavior decision, outside a no-behavior-change safety run.
Runtime LOC delta: 0; concepts delta: 0. No runtime or test changes were made;
verification is documentation whitespace review, with test execution left to CI.

MOTD storage warnings ignore health-log records whose device labels, RAID fields
or flags, or NVMe metrics contain malformed nested containers. Other accepted
records remain available, including later lines. Valid warning text, encounter
order, NVMe deduplication and latest-per-device SMART selection are preserved;
`MotdHealthWarningsTest` covers these boundaries without storage probes.

Operator-side ANSI wrapping shares `pmssCliAnsiStyle()` in `scripts/lib/cli/helpText.php`
(also loaded by the runtime facade). Callers retain TTY policy, codes and spacing,
including colored updater log fields. Empty text is wrapped when enabled; help
text retains its empty-string exception.

```
/scripts/update.php --jsonlog --profile-output=/var/log/pmss-update.profile.json
```
- `/var/log/pmss-update.jsonl` receives one JSON object per step.
- The profile output file stores the full runtime breakdown.
- Combine with `--dry-run` for a rehearsal log you can share with teammates.

## 4. Review Log Rotation
`/etc/logrotate.d/pmss-update` is installed automatically and rotates PMSS
update logs plus high-volume `/var/log/pmss/` runtime logs such as
`users.log`, `users.jsonl`, `trafficStats.log`, and `check*.log`. Verify the
file exists and tweak the template under `etc/seedbox/config/template.logrotate.pmss`
if retention needs to change. System stats snapshots append to
`/var/log/pmss/system-stats.log` and are rotated by the same policy.

Snapshot line writers finish short writes while the stream makes progress and
stop immediately on a failed or zero-byte write. Logging remains best-effort:
a failure can leave a partial line, and the caller still owns the open stream.
Successful line bytes, warning formatting, and callback return codes are unchanged.
`RuntimeStreamSafetyTest` exercises these cases with injected write results.

System stats reject CPU tick, disk busy-time, and process RSS counters larger
than PHP's integer range instead of silently saturating them. They use the
existing malformed-input fallbacks: discard the CPU sample or skip the affected
disk/process row. Valid counters, including zero-padded values, retain the
existing log format.

`/etc/logrotate.d/rsyslog` is also converged from
`etc/seedbox/config/template.logrotate.rsyslog`. PMSS keeps the standard Debian
rsyslog log list but rotates it daily with `maxsize 500M` so OS log storms
cannot grow until the next weekly rotation window.

Login records are kept for at least three months (ADR 0355). `auth.log` has its
own stanza in that template (`daily`, `rotate 92`); the other OS logs (syslog,
kern.log, cron.log and the rest) keep `rotate 35`, 30 days plus five days of slack
(ADR 0390). journald is a short buffer, not a long store: its file-count limit
holds about a day on a busy host. `/etc/logrotate.d/wtmp` and `/etc/logrotate.d/btmp` are Debian's
files, replaced from `etc/seedbox/config/template.logrotate.wtmp` and
`template.logrotate.btmp` (`monthly`, `rotate 4`, gzip after the newest
rotation). The newest rotation stays plain text for `last -f` and `lastb -f`;
older ones need `gunzip`.

These are security logs, kept longer than the other OS logs on purpose (kern.log
joined them in ADR 0390), and
`scripts/util/safeRootCleanup.php --apply` removes them last, only while root use
stays at or above `max(--min-pct, 90)` after everything else, oldest first, with
one stderr warning each (ADR 0357).
If the free-space read fails or cannot be represented safely, that last tier
stops and preserves the remaining security logs; an unknown reading is not zero free bytes.

`/etc/logrotate.d/openvpn` is installed from `etc/seedbox/config/template.logrotate.openvpn`
(Debian ships none) and rotates `/var/log/openvpn/*.log`, the server log that
`template.openvpn.server.config` appends to: `daily`, `rotate 35`, `maxsize 100M`,
`copytruncate` so the running daemon and its VPN sessions are left alone (ADR 0409).
`OpenvpnLogRotationTest` runs the shipped template through logrotate.

The initial and audit disk-space reads share that native-value guard. An unavailable
initial reading uses the existing zero-percent unknown-capacity fallback instead
of treating a failed free-space read as a full filesystem. The same fallback applies
to an unavailable final reading. Valid readings, CLI thresholds, explicit overrides
and output formats remain unchanged. `RootCleanupCliSpaceSafetyTest` exercises these
boundaries without host I/O; execution stays on the testing VM/CI.

Security-log removal also requires an integer modification time at the removal
boundary. A failed read skips that log and continues with the remaining candidates,
without manufacturing an epoch timestamp for its audit record. Log byte accounting
requires native unlink success, and scratch accounting requires native absence
after the command. Valid removals, warning bytes and path guards remain unchanged.
`RootCleanupRemovalEvidenceSafetyTest` exercises these boundaries with intercepted
operations; tests run on the testing VM/CI, with changed-file PHP syntax checks here.

All candidate-based cleanup classes require an array map of nonempty, NUL-free
string paths to nonnegative integer byte counts. Missing or malformed class maps
are empty; invalid entries are skipped before path probes, security-log age sorting
or removal. Valid neighbours keep their discovery order (or oldest-first security
order), including zero-byte candidates. Existing path, pressure and removal-result
gates still apply. `RootCleanupCandidateInputSafetyTest` covers these boundaries
without host I/O; execution stays on the testing VM/CI.

Rotated and atop log discovery requires an integer modification time and a
nonnegative integer size before admitting a deletion candidate. Failed metadata
reads skip that log; a rotated log disappearing during metadata lookup does not
abort the remaining scan. Valid age boundaries, path guards and candidate order
stay unchanged. `RootCleanupLogMetadataSafetyTest` covers these boundaries with
intercepted filesystem operations; execution belongs on the testing machine.

Root-cleanup deletion predicates reject empty or NUL-containing selectors before
filesystem probes. Resolved paths must be intact native strings, and per-file
cleanup requires native regular-file success before applying the existing
whitelist. The pure whitelist also rejects NUL bytes. Valid path decisions and
the separate scratch prefix policy remain unchanged (ADR 0224).
`RootCleanupPathPolicySafetyTest` intercepts resolution and classification to
cover these guards; tests run on the testing VM/CI, with changed-file PHP lint here.

Rotated-log iterator acquisition failures also return no candidates, and file
classification or pathname lookup failures skip the affected entry. The existing
non-following iterator flags and successful scan order remain unchanged.
Iterator pathnames must be nonempty, NUL-free strings before string operations,
metadata reads or deletion gates; malformed entries do not hide valid neighbours
or invoke object conversion hooks.
`RootCleanupDiscoverySafetyTest` covers these failure boundaries and successful
discovery without reading host logs; execution stays on the testing machine.

The same filesystem-exception guard spans iterator traversal. A traversal failure
ends the rotated-log scan and returns only candidates already validated; a failure
before the first entry returns none. Per-entry failures still skip that entry,
and unrelated exceptions and programming errors still propagate. Iterator flags,
successful scan order and removal gates remain unchanged.
`RootCleanupTraversalSafetyTest` covers initial, intermediate and final traversal
faults with an in-memory iterator; execution stays on the testing VM/CI.

Both log collectors refuse negative retention or age arithmetic that overflows
the integer range before filesystem discovery. They return no candidates when
an exact cutoff is unavailable. Representable cutoffs retain the inclusive age
comparison, including pre-epoch timestamps; CLI defaults and minimums stay
unchanged. `RootCleanupAgeInputSafetyTest` covers refusals and integer boundaries
with intercepted filesystem operations on the testing machine.

Cleanup byte measurements reject empty, NUL-containing or option-shaped paths
before probing; explicit relative paths such as `./-fixture` remain usable.
Failed, negative or non-integer file sizes and malformed or overflowing `du`
counts use the existing zero fallback. Valid measurements and command bytes stay
unchanged. `RootCleanupPathBytesSafetyTest` intercepts these read boundaries;
execution stays on the testing machine. The characterization fixture loads the
cleanup facade so reflected helpers retain their shared numeric-parser dependency.
Journal namespace selection also rejects NUL-containing raw machine IDs before
trimming, using the existing whole-journal fallback for an unknown ID. Valid
lowercase hexadecimal IDs and ordinary whitespace retain their selection policy.
`RootCleanupJournalInputSafetyTest` intercepts the machine-ID read without host I/O;
execution stays on the testing machine.

Atop-log and dist-upgrade scratch discovery require an array of glob results and
skip non-string entries before filesystem probes or typed path guards. Atop
selectors also reject empty and NUL-containing strings; resolved paths must be
intact strings before prefix matching. Failed discovery retains the empty scan,
and valid entries retain order, duplicate handling, age checks and removal policy
(ADR 0224). `RootCleanupGlobEvidenceSafetyTest` exercises these collectors with
intercepted filesystem calls; execution stays on the testing VM/CI.

## 5. Confirm Version Metadata
After a real run, `/etc/seedbox/config/version` contains the canonical spec plus
the fetched content timestamp when one is known, e.g.
```
git/main:2025-01-01@2025-01-02 03:04
```
Dateless fetches keep the marker dateless so update ordering remains
indeterminate rather than trusting an install-time surrogate.
`version.meta` records the resolved branch, commit, and log destinations in a
human-readable JSON structure for audits.

## Customer command cleanup consolidation boundary

The whole-codebase DRY scan found nested pipe-close cleanup in
`etc/skel/bin/dockerLsioSeedHttp.php`, `etc/skel/bin/pmssAccountAgent.php`,
`etc/skel/bin/pmssHermesRuntime.php` and `etc/skel/www/toggleAppRuntime.php`.
The first two own two pipes; the latter two own three. Their nested `finally`
blocks attempt later closes after earlier faults and retain normal last-fault
precedence. Docker capture, the account agent and the qui command terminate
then reap an unreaped child; Hermes only reaps its launcher.

`etc/skel/bin/pmssSupport/localProcess.php` is not a drop-in shared dependency:
its pipe closer retries live streams and retains the first throwable, and a
guiv-delivered panel file cannot require that `bin/` library under
[ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
The updater manifest in `scripts/lib/update/users/filesystem.php` lists these
files, but does not establish guiv dependency closure or helper-version ordering.
The audit stops at that delivery prerequisite; matching cleanup syntax does not
authorize changing fault precedence, retry counts or child-termination policy.

The 2026-12-05 recheck inventoried 3,589 tracked language-suffix or interpreter-
shebang source paths. After bundled-directory exclusions, nine-line comparisons
covered 2,239 files, normalized PHP-function comparisons covered 2,151 files,
and 35-token runtime PHP comparisons covered 1,001 files. Scope vendor exclusions
to actual directories: excluding every path containing `rutorrent` also hides
first-party `scripts/lib/rutorrent/config.php` and matching test names.

These heuristic matches do not establish interchangeable behavior. The repeated
legacy group-loader branches in `statsHelpers.php`, `storageHealthNotice.php`
and `webCgroupMemoryStatus.php` still need helper-version delivery ordering;
`PanelFacadeLoaderCompatibilityTest` explicitly preserves the absent batch API
with an older loader. The three-way argv-quoting match includes the frozen
`scripts/lib/tests/common/TestCase.php` and customer-local support code, so it
cannot supply an eligible consolidation arc either. No runtime extraction was
made; runtime LOC and concepts deltas remained zero.

The 2026-12-22 mode-4 recheck inventoried 5,678 tracked paths and 3,948 sources
by language suffix, PHP prefix or shebang. Variable-normalized three-line windows
(90-character minimum) across 1,117 non-bundled, non-test sources found 13
three-file groups. Eight-line windows (210-character minimum) across 2,581
non-bundled PHP, shell, JavaScript and CSS sources found five overlapping groups,
all in the three facade loaders above. Functions in 891 embedded fixture fragments
also matched small observation adapters. These thresholds neither establish
equivalence nor exclude other duplication. Source review reconfirmed ADR 0322's
delivery prerequisite and the compatibility test's absent batch API. Fixture
builders already share assembly; JSON options and cleanup retain local contracts.
No safe, substantial consolidation was established; the architectural stop applies.
Runtime LOC delta: 0; concepts delta: 0; consolidation remains unmet. Only this
record changed; whitespace review applies; tests stay on the testing VM/CI.
Cooling-period and protected harness files remain untouched.

The 2026-12-20 mode-4 recheck inventoried 5,642 tracked paths and compared
2,564 source paths, excluding bundled directories rather than matching vendor
names anywhere in a path. Four-line comparisons normalized variable names and
function declarations; their 20 three-file-or-more matches were predominantly
imports. Embedded-function comparisons again found cleanup wrappers already
delegating to `pmssTestingMemoryStreamClose()`. Source review of the three
facades and `PanelFacadeLoaderCompatibilityTest` confirmed the older-loader
contract above; extraction still needs ADR 0022's delivery prerequisite.
No substantial safe net-negative arc was established, so the architectural /
uncertainty stop applies and consolidation remains unmet. Cumulative runtime LOC
delta: 0; concepts delta: 0. Only this record changed; diff/whitespace review
applies, PHP/shell syntax and deleted-symbol checks are inapplicable, and tests
remain on the testing VM/CI. Cooling-period and protected harness files are untouched.

An additional seven-line pass covered 3,614 tracked source files, including
extensionless PHP, shebang commands and C. Inspect generated fixture PHP too:
outer-file tokenization treats its function bodies as strings. Embedded-function
comparison matched `fclose()` wrappers in `CustomerAppProcessCleanupSafetyTest`,
`CustomerContextDiscoverySafetyTest` and `CustomerPanelLogTailCleanupSafetyTest`,
but all three already delegate release to `pmssTestingMemoryStreamClose()`.
Their remaining predicates select scenario-specific faults; matching wrappers
alone do not establish another missing shared implementation.

Five observation fixtures now reuse existing source assembly helpers: RAID
discovery uses `InputObservationTestCase`, metric and stream-close fixtures use
the namespace loader's ordered modules, and lock-path fixtures use ordered
function exports with their prefix substitution. Keep shims, input matrices,
warning boundaries around observations and assertions local. Runtime code and
the protected harness are unchanged; tests run on the testing VM/CI.

The mode-4 survey at `e91342b6a` inventoried 5,499 tracked paths and identified
3,702 sources by PHP/shell/JavaScript extension or PHP/shebang prefix. Line,
embedded-fixture and runtime-function comparisons selected further candidates;
these heuristics neither prove equivalence nor rule out other duplication.
Literal-normalized bodies matched package hold lookup in
`update/opensslSsh2Compat/packages.php`, unit-column lookup in
`update/runtime/processes.php` and memory-unit corroboration in
`user/userCgroupSliceDropinRepair.php` (all under `scripts/lib/`). Their regexes
retain different record boundaries, case handling, assignment syntax and suffix
requirements. Sharing their literal policy would change behavior; a generic
regex wrapper alone would not establish substantial simplification. Lighttpd UI
matches also retain different header placement and statement order; neighboring
managed proxies already share route/rule rendering under ADR 0263. No safe,
substantial extraction was established, so the uncertainty stop applies.
Consolidation remains unmet: cumulative runtime LOC delta 0; concepts delta 0.
Only this audit record changed; no PHP/shell syntax or deleted-symbol checks
apply. Diff/whitespace review applies; tests remain on the testing VM/CI.

The 2026-12-13 mode-4 survey inventoried 5,510 tracked paths and selected 3,714
PHP/shell/JavaScript or PHP/shebang-prefix sources. Candidate comparisons covered
2,730 runtime PHP bodies and 1,408 embedded fixture bodies. The candidate filters
excluded paths containing bundled names as well as protected harness paths;
these heuristics do not prove exhaustive coverage or behavioral equivalence.
The near-duplicate qBittorrent PBKDF2 bodies span the operator library,
customer endpoint and customer installer. The endpoint explicitly retains legacy
password helpers until nightly delivery completes. Sharing those implementations
would first require preserving both the customer/operator separation and
[ADR 0022's delivery ordering](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
Transmission's socket probes also span that separation; the Pikkumies probe adds
a filesystem preflight and uses a different timeout. Embedded cleanup matches
already delegate to `pmssTestingMemoryStreamClose()`. No safe, substantial
extraction was established before the architectural stop: consolidation remains
unmet, cumulative runtime LOC delta 0 and concepts delta 0. Only this record
changed; diff/whitespace review applies, no PHP/shell syntax or deleted-symbol
checks apply, and test execution remains on the testing VM/CI.

Resource and traffic daily aggregation retain different policies despite their
similar rolling-window loops. `ResourceStatsAccumulator::addSample()` in
`scripts/lib/resources/accumulator.php` excludes the first encountered day from
daily totals; `TrafficStatsProcessor::processUser()` in
`scripts/lib/traffic/processor.php` includes that day when its samples meet the
month threshold. Existing behavior locks are
`resourceStatsAccumulatorTest.php::testDailyResultsSkipFirstDaySamples()` and
`trafficStatsProcessorTest.php::testDailyTotalsMatchMonthlyWindowAcrossTrafficModes()`
under `scripts/lib/tests/development/`. The resource fixture also locks five
serialized payloads. See [ADR 0057](adr/0057-resource-aggregation-uses-persisted-payload.md)
for the first-day contract and [ADR 0188](adr/0188-statistics-dispatch-boundary.md)
for the shared dispatcher and retained detached API. The mode-3 survey established
no safe, substantial net-negative restructuring, so the uncertainty stop applies.
Runtime LOC delta 0; concepts delta 0; no new behavior lock was added. The
simplification objective remains unmet. This record changes no runtime or tests;
verification is diff review, with test execution left to the testing VM/CI.

The subsequent mode-3 diagnostic survey inspected older owners beyond the
recent-file list. `agentDiagnostics/collect.php` already uses one recursive
dispatcher, retaining raw file bytes, command-text fallbacks and separate
lines/JSON failure projections. In `pmssAgentDiagnosticsSpecCollect()`, `wrap`
applies to files and command text, while `lines`, `json` and `int` return before
wrapping. Nonzero command status empties a lines result, produces a JSON error
record, but does not discard captured text or integer output. JSON decoding uses
the original stdout; invalid-JSON error records use trimmed stdout. A common formatter
must preserve these distinctions rather than apply one success or wrapping rule.
Under `scripts/lib/`, `diskIostat/observe.php`
exposes nullable measurements while `systemStats/observe.php` formats log fields;
their PSI metric parser is already shared. `motd/health.php` retains historical
RAID/NVMe warnings but latest-per-device SMART records. Port assignment and
preference replacement in `portManager/selection.php` retain separate lock
windows and keep an existing reservation when a preference is unavailable.
These distinctions need characterization before further consolidation. No safe,
substantial net-negative arc was established within 20 files/2,000 changed lines;
the uncertainty stop applies. Cumulative runtime LOC delta 0; concepts delta 0;
no new behavior lock was added, so the simplification objective remains unmet.
Only this documentation record changed. Diff/whitespace review applies; no
changed PHP/shell files or deleted symbols require checks. Tests remain on the
testing VM/CI; cooling-period files and the protected harness remain untouched.

The 2026-12-19 mode-3 recheck inspected older runtime, installer, statistics,
diagnostic and cgroup modules beyond the supplied recent-file list. The cgroup
CLI already carries one plan through input parsing, IO planning and finalization;
numeric profiles and policy defaults already share ordered field maps.
`dynamicIopsAllocation.php` calculates both proposed and counterfactual quotas
through the same projection loop, while keeping their distinct floor charges.
An exact six-significant-line scan of tracked operator PHP found bootstrap
disk-space/lock duplication and a recursive-iterator fragment, rather than a
substantial common lifecycle. The bootstrap must remain standalone (see
[the update workflow](update.md)). No safe net-negative arc was established
within 20 files/2,000 changed lines; the safety-uncertainty stop applies.
Runtime LOC delta 0; concepts delta 0; no behavior lock added; the simplification
objective remains unmet. Only this record changed. Verification is diff/whitespace
review; no PHP/shell files or symbols changed. Tests remain on the testing VM/CI;
cooling-period files and the protected harness remain untouched.

## 6. Preserve dpkg Baseline
Before altering anything under `scripts/lib/update/dpkg`, review the full capture
workflow documented in [`docs/dpkg-baseline.md`](./dpkg-baseline.md). The
snapshots are lifted from production systems and must remain untouched unless a
new baseline is captured and validated. Use the commands in that guide to record
human-readable (`systemTest.php`) and JSON (`systemTest.php --json` or
`componentStatus.php --json`) health reports after provisioning.

Default filesystem readers in `scripts/lib/systemStatus/probes.php` reject empty
and NUL-containing paths before I/O, and require string observations before
returning source or symlink text. Unusable observations retain the empty-string
failure result without conversion hooks or stream consumption. Valid bytes,
native read warnings, dependency overrides and thrown faults retain their existing
behavior (ADR 0155). `SystemStatusDefaultReaderSafetyTest` intercepts both reads
without host probes; execution stays on the testing VM/CI, with changed-file PHP
syntax checks on the devbox.

The 2026-12-20 mode-3 survey revisited older cgroup, storage-report and customer
limits owners alongside the supplied candidates. `cgroup/dynamicIopsAllocation.php`
already shares proposed/counterfactual projection, and `storageHealth/reportTable.php`
already shares section traversal. `etc/skel/bin/userShowLimits` isolates collection
failures per section. The Apps catalog's standalone/generated-source contract and
the healed panel parts' delivery gate remain explicit in [the panel contracts](contracts.md#customer-apps-controls--etcskelwwwscriptsincappsstatusphp-and-related-parts).
No safe, substantial arc was established within 20 files/2,000 changed lines;
the uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no behavior
lock added; the simplification objective remains unmet. Only this record changed.
Verification is diff/whitespace review; PHP/shell checks and deleted-symbol searches
are inapplicable. Tests remain on the testing VM/CI; cooling and harness files
are untouched.

A further whole-tree runtime inventory and source survey covered tracker cleanup,
status probes, config backups, traffic reports, benchmark modes, logging and cgroup
CLI planning. `storageBenchmark/jobs.php` already shares fio execution/publication
and dd dispatch. Cgroup planning retains an ordered core-property map and a list
of repeatable IO assignments: parsing groups repeated IO flags by property, display
keeps separate headings, and application appends IO pairs after core properties.
Unifying those representations needs proof that duplicates, ordering and public
output survive; no safe, substantial net-negative arc was established here.
The uncertainty stop applies: runtime LOC delta 0; concepts delta 0; no behavior
lock added; simplification remains unmet. This continuation changes documentation
only. Verify its diff/whitespace; test execution stays on the testing VM/CI.

The 2026-12-21 mode-4 inventory selected 3,855 source paths from 5,660 tracked
paths, including extensionless commands and bundled sources. Outside selected
bundled and protected harness trees, seven-significant-line comparisons across
2,506 paths found five overlapping groups, all in the three panel facades.
Variable/literal-normalized PHP bodies across 2,451 files also selected fixture
factories; their embedded shims and load order differ. Remaining row envelopes
already have an assembler in `scripts/lib/testing/FunctionObservationTestCase.php`, but the
review did not establish a safe, substantial net-negative migration. The
uncertainty stop applies: consolidation remains unmet, runtime LOC delta 0 and
concepts delta 0. Only this record changed; cooling-period and protected harness
files remain untouched. Verify the documentation diff/whitespace; test execution
stays on the testing VM/CI.

The 2026-12-28 mode-3 maintenance review compared runtime file sizes across the
tree and inspected older RAID, iostat, rTorrent, storage-report, MOTD, network
and media-stack owners beyond the supplied recent-file candidates. Iostat already
shares its latest-report selector; storage reports already share section traversal.
SMART can parse output after a nonzero exit and adds a finding for exit 124,
whereas NVMe requires exit zero and returns no entry on failure
(`storageHealth/deviceProbe.php`). Media-stack boot recovery publishes its decision
before launching; observation retains its separate failure counters and transition
logging (`mediaStackWatchdog.php`). These differences must survive any consolidation.
No safe, substantial net-negative arc was established within 20 files/2,000 changed
lines; the safety-uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0;
no behavior lock added; the simplification objective remains unmet. Only this audit
record changed. Verification is diff/whitespace review; execution stays on the
testing VM/CI. Cooling-period and protected harness files remain untouched.

A follow-up mode-3 review ranked tracked runtime PHP sizes and inspected older
transfer, statistics, WireGuard, cleanup and web-configuration owners alongside
the supplied candidates. In `wireguard/guides.php`, a failed public-key write
removes or restores a newly written guide, while recovery from an existing
managed guide leaves that guide intact. Those paths cannot share rollback
unconditionally. `stats/userStatsProcessor.php` retains both its callable
detached-worker interface and the inline loop used by traffic/resources; moving
dispatch alone removes neither mode. Transfer rsync passes already share
selection and command construction in `userTransfer/rsyncScripts.php`.
No safe, substantial net-negative restructuring was established within
20 files/2,000 changed lines, so the uncertainty stop applies. Cumulative runtime
LOC delta: 0; concepts delta: 0; no behavior lock added; the simplification goal
remains unmet. This record changes documentation only; diff/whitespace review
applies, with test execution left to the testing VM/CI.

A further 2026-12-28 mode-3 review compared library sizes across the tree and
inspected CLI parsing, SCGI, path safety, account settings and resource counters
beyond the recent-file candidates. Integer-setting readers already share
`pmssIntegerSettingFileParse()`; `pmssIntegerSettingFileReadOrNull()` separately
preserves absent-file defaults versus unreadable-state nulls. GiB commands
already share `pmssUserGiBSettingCli()`. In `resources/v1Blkio.php`, BFQ/throttle
selection prefers nonzero BFQ data but retains a stable BFQ label when both
sources are zero; collapsing that fallback would change source-switch behavior.
SCGI already separates XML-RPC codecs, transport and listen-queue observations.
No safe, substantial net-negative restructuring was established within
20 files/2,000 changed lines, so the uncertainty stop applies. Cumulative runtime
LOC delta: 0; concepts delta: 0; no behavior lock added; simplification remains
unmet. Only this record changes; cooling-period and protected harness files stay
untouched. Verification is diff/whitespace review; tests stay on the testing VM/CI.
