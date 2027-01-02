# Testing Orchestration

`RuntimePathProbeEvidenceSafetyTest`, `LogWritePathEvidenceSafetyTest` and
`LogDirectoryEvidenceSafetyTest` follow rejected path/probe evidence and injected
exceptions/errors with successful fresh calls. They retain exact first-fault
identity and event prefixes while checking fresh probe order and cleared
directory-error output. Filesystem operations remain intercepted; runtime code,
behavior, LOC and concepts are unchanged (ADRs 0167 and 0266). Devbox verification
checks changed-file PHP syntax; execution stays on the testing VM/CI.

`RuntimeCommandTimeoutCleanupSafetyTest` arms pending reap, clock and logging
exceptions/errors beyond failed finalization boundaries. It checks exact primary
fault identity, event prefixes and child ownership before fixture-only cleanup,
then follows each failure with a successful fresh-child finalization. Both timeout
signals and existing close-result cases retain their exit/log payload contracts.
Runtime LOC and concepts deltas: 0; runtime behavior is unchanged. Devbox checks
changed-file PHP syntax; test execution stays on the testing VM/CI.

Six root-cleanup suites return fixture source and reuse the observation runner; scenarios and assertions stay local.
Devbox checks changed-file PHP syntax; test execution stays on the testing VM/CI.

`RuntimeSnapshotCompletionSafetyTest` crosses refused mode/lock results with
pending collection/flush exceptions and errors, plus successful, failed and
throwing cleanup. `RuntimeSnapshotResultSafetyTest` checks the same cleanup
boundaries after nonzero or malformed callback results, including callback-owned
closure with a pending flush fault. Each failing call is followed by a successful
one; assertions retain exact throwable identity, event order, bytes, stream
cleanup and umask restoration. All paths and process state are intercepted and
only private memory streams reach native I/O. Runtime LOC and concepts deltas
are zero; runtime behavior is unchanged. Devbox checks changed-file PHP syntax;
test execution stays on the testing VM/CI.

The 2027-01-01 mode-4 resurvey inventoried 5,842 tracked paths and compared
2,713 PHP, shell, JavaScript, Perl and customer-command candidates outside named
bundled directories. Variable-normalized five-line windows found 16 three-file
match sets; four-line windows also normalizing literals found 48. These are
candidates, not evidence of equivalent behavior. Existing case-row, function,
text-evidence and library fixture helpers are directly named by 144, 186, 131 and
160 development test files respectively, exceeding the lane's 100-selected-test
limit for shared-helper changes. Caller-only consolidation must preserve each
parent's fixture methods. `RestartUserLogPathMatcherSafetyTest` also needs native
`\json_encode` for reports: the shared report builder's unqualified call would
reach its two-argument serialization shim. Panel preflights retain the delivery
contract in [ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md).
No safe, substantial extraction was established; the uncertainty stop applies.
Cumulative runtime LOC delta: 0; concepts delta: 0; the DRY goal remains unmet.
Only this record changed; diff/whitespace review applies, with test execution
left to the testing VM/CI. Protected and cooling-period files stay unchanged.

A further mode-4 sweep compared seven-significant-line windows across 3,987
extension-selected PHP, shell and JavaScript files from 5,842 tracked paths.
It found 413 repeated groups; excluding named bundled/protected trees and
grouping by caller set left two three-file sets. Shorter runtime windows,
same-file matches and PHP function-body fingerprints broadened candidate review.
The reviewed matcher-identity tests already delegate to shared assertions;
case-row and function assemblers occur in 153 and 178 development files,
respectively, exceeding the lane's 100-selected-test limit for owner changes.
No safe, substantial extraction was established, so the uncertainty stop applies:
runtime LOC delta 0; concepts delta 0; the DRY objective remains unmet.
Only this record changes; diff/whitespace review applies, and tests stay on CI.

Eight parser, logging, diagnostic and probe suites share the existing
`ProcessFixture\operationFaultRows()` / `operationFaultArgumentRows()` helpers
for sixty faulted invocations. Exception/error order, arguments, strict identity
checks, warning policy and test names remain intact. Eight local fault matrices
are removed; runtime LOC and behavior concepts deltas are zero, test PHP delta
is -20. Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Suites using `TextContainerEvidenceTestTrait` execute isolated reports through
`pmssRunObservationRowsFixture($setup, $scenario, $arguments, $initial)`; the
last two arguments default to `$rows` and `$rows = [];`. Other fixture bases
can assemble reports with `testing/booleanFixture.php`'s `pmssTestingJsonReportSource()`.
Boolean checks pass `'[$valid]'` and `'$valid = true;'`; direct reports pass
an empty scenario and initializer so no accumulator is introduced.
Initializers, scenarios and report expressions run in child top-level scope,
preserving shim globals and caller-selected JSON flags. Keep preceding setup
outside the envelope and expected outcomes in the calling suite.
Keep resource observations and cleanup in the scenario, before the final report.
Move an initializer ahead of setup only when that setup neither observes nor
modifies the accumulator.

Multiline direct reports pass the expression, including JSON flags, as the third
argument and the scenario's existing initializer as the fourth argument.

Directory, device and resource-tail suites reuse the observation runner at eight
sites; two panel-write suites reuse the case-row runner. Scenario bytes, expected
reports, cleanup and test names stay local; four redundant imports are removed.

Five CLI, TTY, benchmark and nginx-reader suites bind top-level scenario variables
directly to shim globals, removing nine duplicate publications. Callback-local
publications remain explicit. Devbox checks PHP syntax; tests stay on the testing VM/CI.
Variables assigned at child top level already share storage with their `$GLOBALS`
entries; cleanup scenarios need no copy back after case traversal or destructuring.
Keep explicit publication inside functions and callbacks, which have local scope.
Callback loops can bind `$GLOBALS` entries directly when no separate local value
is needed. Retain a saved input when recovery overwrites the shim global before
the next inner-loop iteration.

Five descriptor, stream-write, systemd and device-probe suites also bind cases
directly to shim globals, removing nine staging assignments in top-level and
text-container callback scenarios. Inputs, assertions, cleanup and test names
stay intact. Runtime LOC/concepts deltas: 0; test PHP delta: -9. Devbox checks
changed-file PHP syntax; execution stays on the testing VM/CI.

Five boot, locale and account I/O suites share the stderr/exit/JSON envelope in
`testing/InlinePhpJsonTestTrait.php`. Loader, quota and memory fixtures reuse
`pmssRunInlinePhpRequireJson()`; raw-output warning checks remain local.
Fixture inputs, expected outcomes and test names remain unchanged. Devbox checks
changed-file PHP syntax; test execution stays on the testing VM/CI.

The 2026-12-28 architectural simplification review inspected older MOTD,
system/account statistics, resource counters, dynamic IOPS allocation, pinned
installers, rTorrent configuration and WireGuard guides beyond the supplied
recent-file candidates. Statistics already share bucket accumulation and CLI
dispatch; pinned installers already share artifact lifetime and archive handling.
No safe, substantial net-negative restructuring was established within the run's
20-file/2,000-line budget and cooling restrictions. The uncertainty stop applies:
cumulative runtime LOC delta: 0; concepts delta: 0; no behavior lock added;
simplification remains unmet. This documentation-only commit needs no PHP/Bash
syntax checks or deleted-symbol grep; test execution stays on the testing VM/CI.

A follow-up ranked operator-library and entrypoint sizes beyond the recent-file
candidates and inspected status probes, diagnostics, path safety, quota snapshots,
traffic/resource reporting, MOTD, cgroup planning and transfer codecs.
`pmssStatusProbeViews()` already shares binary/path report projection;
`pmssStorageHealthPrintTable()` already shares section rendering.
Quota aggregation replaces usage while retaining primary limits and grace state;
the statistics base still exposes detached dispatch despite inline concrete
processors. Removing those distinctions would change behavior, while moving
their implementations alone establishes no concept reduction. No safe,
substantial net-negative arc was established within 20 files/2,000 changed lines;
the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0; no new
behavior lock; the objective remains unmet. Runtime, tests, cooling files and
the protected harness are unchanged. Verification is diff/whitespace review;
executable tests remain on the testing VM/CI.

`RuntimeStreamWriteEvidenceSafetyTest` combines committed memory-stream bytes
with malformed progress at each write offset and live or retired destinations.
Both delivered writers must refuse without retries, flushes or closure, preserving
exact bytes and borrowed container inputs. Runtime LOC delta: 0; runtime concepts
delta: 0. Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.
It also arms pending exceptions and errors at later writes, flushes and closes.
`RuntimeStreamWriteLifetimeSafetyTest` applies the same pending faults to live
write failures and stream retirement. Both suites require the original refusal
or throwable identity, exact committed bytes and caller ownership before fixture
cleanup; no later I/O may replace the earlier outcome. Runtime behavior is unchanged.

`RtorrentScgiCleanupSafetyTest` exercises socket closure after transport returns
and I/O faults, including cleanup fault precedence and failures before socket
acquisition. Every socket and clock boundary is intercepted; live memory streams
are counted before fixture cleanup. Runtime LOC delta: 0; runtime concepts delta:
0. Devbox verification checks changed-file PHP syntax; execution stays on the
testing VM/CI.

Twenty stream-cleanup suites share `testing/streamFixture.php` for twenty-one
namespace-local close shims. Caller-owned setup, fault/result expressions and
event shapes retain their child scope; scenarios and test names remain intact.
Runtime LOC delta: 0; test/support PHP delta: -15; duplicated declarations: -20;
behavior concepts delta: 0. Devbox checks changed-file PHP syntax; execution
stays on the testing VM/CI.

Six storage-health and iostat suites consume observations and expected projections
at their assertions, removing eleven single-use bindings. Runtime LOC delta: 0;
test LOC delta: -7; staging concepts delta: -11. Child sources and test IDs remain;
changed-file PHP syntax passes; execution stays on the testing VM/CI.

Six cgroup CLI profile and IO suites pass results directly to assertions, removing
28 single-use bindings. Static inlining review preserves all other PHP tokens,
including test names, inputs and assertions. Runtime LOC delta: 0; test LOC delta:
-16; staging concepts delta: -28; behavior concepts delta: 0. Devbox checks
changed-file PHP syntax; execution remains on the testing VM/CI.

The next whole-tree DRY survey inventoried 5,664 tracked paths and compared
2,583 first-party source files, including PHP-bearing and shebang commands.
Exact-block and variable-normalized comparisons led to compound row reports in
benchmark, lock, snapshot and storage-health fixtures. Their shared
`FunctionObservationTestCase::pmssObservationRowsSource()` emits only `$rows`;
extending it to support those reports would select 307 directly naming test
files, exceeding the lane's 100-test limit before indirect consumers. Reports
inside cleanup boundaries also cannot move to the end of a scenario unchanged.
No safe, substantial consolidation was established, so the uncertainty stop
applies. Runtime LOC delta: 0; concepts delta: 0; consolidation remains unmet.
Only this survey record changed; test execution stays on the testing VM/CI.

Five cleanup, nginx-reader, storage-parser and systemd suites consume fixture
results directly, removing fifteen single-use result bindings. Static inlining
reproduces the edited PHP tokens; child sources, assertions, test names and
comments remain intact. Runtime LOC delta: 0; test PHP delta: -26; staging
concepts delta: -15; behavior concepts delta: 0. Changed-file PHP syntax passes;
execution stays on the testing VM/CI. Shared helpers, cooling-period files and
the protected harness remain unchanged.

Nine activation, shaping, statistics, diagnostics and traffic suites pass fixture
results directly to assertions or loops, removing ten single-use result bindings.
Static comparison preserves all twelve fixture-call token sequences and test
method names; the token delta contains only removed assignments and references.
Runtime LOC delta: 0; test PHP delta: -13; staging concepts delta: -10; behavior
concepts delta: 0. Changed-file PHP syntax passes; execution stays on the testing VM/CI.

Seven cleanup, iostat, meminfo, systemd and timeout suites reuse the existing
`ProcessFixture\operationFaultRows()` / `operationFaultArgumentRows()` helpers
for 42 faulted invocations. Local shims, inputs, assertions and test names stay
unchanged; timeout cases now group by probe before throwable family. Runtime LOC
delta: 0; test PHP delta: -13; duplicated fault-matrix implementations: -7;
behavior concepts delta: 0. Devbox checks changed-file PHP syntax; execution stays
on the testing VM/CI. Shared helpers, cooling files and the protected harness are unchanged.

`PrivateTempRemovalBoundarySafetyTest` exercises the real temporary-removal
validator with intercepted filesystem probes and executors. Exceptions and errors
at each validation probe, refusal logging and default-executor discovery must
propagate unchanged without executing removal. Accepted canonical paths retain
literal shell quoting through both executors, including quotes, shell syntax and
trailing whitespace. Runtime LOC delta: 0; behavior concepts delta: 0. Devbox
verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

The whole-tree DRY pass inventoried 5,660 tracked paths and compared 2,582
first-party sources, including extensionless shebang/PHP commands. Ten resource,
logging, journal, cleanup and support suites reuse `pmssTestingCaseRowsSource()`
for 23 more case loops. Catalogs remain local; child bindings follow the helper's
top-level `$case` contract. Static reconstruction preserves catalog and scenario
tokens under binding normalization, plus the remaining source apart from imports.
Runtime LOC delta: 0; test PHP delta: -31; duplicated loop assemblers: -23;
behavior concepts delta: 0. Devbox checks changed-file PHP syntax; test execution
stays on the testing VM/CI. Shared helpers, cooling files and the protected
harness remain unchanged.

Fourteen entrypoint builders across twelve suites share
`EntrypointFixtureTestCase`: `pmssEntrypointEvalSource()` retains child-side
reads at the evaluation point, both original reads, namespace selection and
`__DIR__` relocation. Parent-side builders use `pmssEntrypointFileSource()`;
dependency filtering and `__FILE__` replacements remain caller-owned.
Scenarios, shims and assertions stay local. Runtime LOC delta: 0; test/support
PHP delta: -13; assembly concepts delta: -13; behavior concepts delta: 0.
Devbox checks changed-file PHP syntax; tests run on the testing VM/CI.

The next whole-tree DRY scan inventoried 5,650 tracked paths and compared 2,568
first-party sources, including extensionless PHP/shebang commands. Twelve suites
reuse `pmssTestingCaseRowsSource()` for sixteen more case-loop envelopes. Case
bindings stay at child top level; scenarios, shims, cleanup and assertions stay
local. Static reconstruction recovers the original envelopes and remaining source
apart from imports. Runtime LOC delta: 0; test PHP delta: -19; duplicated assembly
sites: -16; behavior concepts delta: 0. Devbox checks changed-file PHP syntax;
execution remains on the testing VM/CI. Shared helpers and protected files are unchanged.

Seven panel-release, APT, logrotate, quota, Docker and discovery suites share
`LibraryFixtureTestCase::pmssLibraryFixture()` for eleven namespace/setup/library
builders. Scenarios, assertions, shims and load order stay local; native dependency
includes keep their global definitions. Devbox checks PHP syntax; tests run on CI.

The 2026-12-22 whole-tree DRY inventory examined 5,673 tracked paths, tokenized
2,802 PHP-bearing files and compared six- and ten-significant-line windows across
3,867 source paths, including extensionless commands and bundled sources. With
whitespace normalized and minimum lengths of 180/280 bytes respectively, the only
three-file first-party window group was six lines of test imports. Function-body
matches of at least 30 tokens, normalizing variables and literals, selected tests
and bundled code; these thresholds do not exclude other duplication. Reviewed
fixtures already share assemblers or retain distinct load order and JSON projection.
Reviewed local warning handlers throw `RuntimeException`; the shared
`ProcessFixture\warningsThrow()` throws `ErrorException`. Changing
`FunctionObservationTestCase.php`, `LibraryFixtureTestCase.php` or `outputFixture.php`
would select at least 307, 158 or 249 directly naming test files respectively,
exceeding the lane's 100-test limit. No safe, substantial consolidation was
established; the uncertainty stop applies and consolidation remains unmet. Runtime
LOC delta: 0; concepts delta: 0. Only this record changed; cooling files and the
protected harness remain untouched. Diff/whitespace review applies; tests stay on CI.

`LogReaderLifetimeSafetyTest` checks that an empty-string JSON Lines read stops
before decoding, retrying or claiming EOF, and still closes the reader. Its
bounded read queues cover empty input, prior valid/invalid records and LF/CRLF
blank lines; collecting wrappers retain only records delivered before the stalled
read. Nonempty lines and normal EOF retain their existing handling. The guard
matches the nginx watchdog reader's existing nonempty-read requirement. Devbox
verification is changed-file PHP syntax only; execution stays on the testing VM/CI.

Five command, cgroup, NVMe and systemd suites share
`TextContainerTestCase::pmssTextContainerRowsSource()` for seven callback-local
row collectors. The instance API uses the same source assembler; captures,
warning timing, fault messages and assertions stay local. Runtime LOC delta: 0;
test/support PHP delta: -8; behavior concepts delta: 0; copied envelopes: -7.
Devbox checks syntax/source preservation; execution stays on the testing VM/CI.

Five watchdog, mail, Docker and compatibility suites reuse the row-source assembler
for thirteen more envelopes. Setup order, child scope, shims and assertions stay
local; source-only expansion reconstructs the original files exactly. Runtime LOC
delta: 0; test PHP delta: -13; behavior concepts delta: 0; duplicated envelopes: -13.
Changed-file PHP syntax checks pass; execution stays on the testing VM/CI.

Twenty-six reflected-function observation suites share
`FunctionObservationTestCase::pmssObservationRowsSource()` for forty-two row
initialization and JSON output envelopes. The assembler returns child source;
scenario variables retain top-level scope for namespace shims, and scenario
statements, assertions and warning policies stay local. Custom result projections
and post-output cleanup keep their existing envelopes. Production runtime LOC
delta: 0; test PHP delta: -78; behavior concepts delta: 0; envelope implementations:
42 → 1. Devbox checks changed-file PHP syntax and source preservation only;
execution stays on the testing VM/CI.

Fifteen process, stream, log and benchmark observation suites reuse the same
assembler for thirty-seven more row envelopes. Child accumulators adopt its
`$rows` binding; scenario order, shims, cleanup and assertions stay local.
Static reconstruction recovers the original suites, including their former
accumulator names. Production runtime LOC delta: 0; test PHP delta: -62;
behavior concepts delta: 0; duplicated envelopes: -37. The shared helper,
protected harness and cooling-period files are unchanged. Devbox checks
changed-file PHP syntax; execution stays on the testing VM/CI.

Fifteen input-observation suites share `pmssTestingCaseRowsSource()` from
`scripts/lib/testing/outputFixture.php` for twenty-one exported case-table loops
and JSON envelopes. Bindings remain in child top-level scope so observation shims
retain their globals; scenarios, assertions and resource lifetimes stay local.
Production runtime LOC delta: 0; test LOC delta: -44; behavior concepts delta: 0.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Fifteen account-tail, block-device, quota, cgroup, media-stack, port-scan,
iostat, version-marker, file-open and watchdog suites now share
`CaseRowsTestCase::pmssRunCaseRowsFixture()` for seventeen execution wrappers.
Setup, case catalogs, child scenarios, assertions and test names remain local.
The shared helper is unchanged; reverse expansion reconstructs the original
suite sources. Runtime LOC delta: 0; test PHP delta: -29; behavior concepts
delta: 0; duplicated execution wrappers: -17. Changed-file PHP syntax checks
run on the devbox; test execution stays on the testing VM/CI.

Log/creation umask, IOPS-tail metadata, catalog-publication and service-lock
suites share that runner at five more sites, removing six redundant includes.
Case tables, embedded scenarios, assertions and test names remain local.
Runtime LOC and behavior concepts deltas: 0; test PHP delta: -10;
duplicated execution wrappers: -5. Devbox checks changed-file PHP syntax;
execution stays on the testing VM/CI.

Five benchmark, home-array and IOPS-tail suites reuse the case-row runners at eight
more execution sites. Cases, assertions, test names and fault traversal stay local;
the fio object case is still constructed in the child. Runtime LOC and behavior
concepts deltas: 0; test PHP delta: -8; local execution assemblies: -8. Devbox checks
changed-file PHP syntax; execution stays on the testing VM/CI.

Eight more reader, directory, process-scan, cleanup and benchmark suites share
the case-row assembler for ten exported case loops. Top-level destructuring keeps
shim globals intact; catalogs, assertions, nested fault loops and resource cleanup
stay local. Runtime LOC delta: 0; test PHP delta: -10; behavior concepts delta: 0;
duplicated envelopes: -10. Devbox checks PHP syntax; tests stay on the testing VM/CI.

Eighteen more envelopes across fifteen observation suites use the same assembler.
Local accumulator names follow its existing contract; scenario destructuring
still runs in top-level scope for shim globals. Static reconstruction preserves
scenario operations, catalogs and assertions. Changed-file PHP syntax checks run
here; execution stays on the testing VM/CI. Production runtime and behavior
concepts are unchanged; test PHP shrinks by 54 lines and eighteen copied assembly
sites are removed.

Benchmark capture, fio capture/options, dd diagnostics and report availability
fixtures also share this assembler for nine fixed case-loop envelopes. Child-local
objects and streams keep their existing construction and cleanup; availability
and status bindings stay at top level for shims. Expected results and fault checks
stay local. Runtime LOC and behavior concepts are unchanged; test PHP delta: -18.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Four fio suites share `StorageBenchmarkFioTestCase::FIO_COMMAND`; expected values, quoting, suffixes
and event assertions stay local. Runtime LOC delta: 0; duplicated command templates: -3.

PMSS splits tests into two tiers:
- Development: `php scripts/lib/tests/development/Runner.php` — hermetic, fast, no network/system mutation.
- Production: `php scripts/lib/tests/production/Runner.php` — read-only probes on live hosts after provisioning.

File-open umask, IOPS-tail metadata, pinned version-marker, Docker seed-capture
and backup restore-probe fixtures reuse `InputObservationTestCase` library assembly.
Imports, shims, module order, warning policy, scenarios and assertions stay local.
Runtime LOC delta: 0; test LOC delta: -8; duplicate assembly sites: -5; behavior
concepts delta: 0. Devbox checks PHP syntax; execution stays on the testing VM/CI.

`RuntimeEnvironmentObservationSafetyTest` intercepts `getenv()` for the trimmed
and raw-digit readers in `scripts/lib/runtime/environment.php`. Non-text results
use the existing caller default or `null` before conversion, trimming or digit
classification. Native string handling keeps zero, leading zeroes, whitespace
rules and integer-cast saturation; unset values keep their fallbacks. Fixtures
also cover unused conversion hooks, borrowed stream ownership and throwable
identity. Execute them only on a testing machine; devbox checks changed-file PHP syntax.

`RuntimeMeminfoCaptureSafetyTest` intercepts reads and matching in
`scripts/lib/runtime/filesystemHost.php`. Malformed capture containers or non-text
field/counter captures are skipped before decoding or key insertion, retaining
valid siblings, duplicate precedence and the missing-total zero fallback. Native
captures keep units, leading zeroes, integer bounds and ordering; observation
throwables retain their identity. Run it on the testing machine; devbox checks
changed-file PHP syntax only.

`RuntimeCommandTimeoutEnvironmentSafetyTest` intercepts environment reads and
writes in `scripts/lib/runtime/commandEnvironment.php`. A saved override must be
string text or native `false` before temporary installation or callback dispatch;
malformed observations raise `RuntimeException` without conversion or mutation.
The fixture also covers exact unset/empty/string restoration, write refusals,
callback results and throwable identity. Execute it only on a testing machine;
devbox verification is changed-file PHP syntax only (ADR 0273).

`RuntimeTextSplitSafetyTest` intercepts `preg_split()` in
`scripts/lib/runtime/config.php`. Failed or non-array line-split observations
return no rows instead of violating the array return type; text-line and text-row
generators therefore yield nothing. Valid split arrays retain keys and bytes,
LF/CRLF handling and bounded remainders. Conversion hooks remain unused and
splitter throwables propagate unchanged. Execute these fixtures only on a testing
machine; devbox checks changed-file PHP syntax (ADR 0220).

`SystemStatsHostPressureInputSafetyTest` checks NUL insertion at every byte boundary
of a slash-delimited PSI record in `scripts/lib/systemStats/hostPressure.php`.
Corruption anywhere retains the unavailable PSI metric while independent latency
still projects. Valid scalar conversions, nullable sibling fields and payload order
stay covered. Execute these fixtures only on a testing machine; devbox checks
changed-file PHP syntax (ADR 0162).

`MediaStackBootPlanCharacterizationTest` intercepts timestamp parsing in
`scripts/lib/mediaStackBootPlan.php`. NUL-containing snapshot timestamps retain
the unusable-date result before date parsing, parked-account probes or stagger
selection. Text dates keep their exact bytes and pre-boot comparison; current-boot
pending and completed records retain precedence over timestamps (ADR 0302).
Execute these fixtures only on a testing machine; devbox checks changed-file PHP syntax.

System-status suites share complete host-callback contexts and fixed-result
argument tracing through `testing/SystemStatusTestCase.php`. Context overrides,
event labels, malformed values and assertions remain caller-owned; unexpected
host observations still throw. Runtime behavior and existing test names are unchanged.

`SystemStatusBinaryEvidenceSafetyTest` exercises binary lookup in
`scripts/lib/systemStatus/probes.php` through injected callbacks. Raw names and
lookup captures reject NUL bytes before trimming; captures must be strings and
an optional executable probe must return native `true`. Malformed evidence uses
the existing empty-path result without conversion hooks or stream consumption.
Valid paths retain trimming, command bytes, probe order, optional-probe behavior
and callback fault identity. Execute these fixtures only on a testing machine;
devbox checks changed-file PHP syntax.

The daemon-startup survey compared `scripts/startRtorrent` and
`scripts/startLighttpd`. Their start-lock and recovery contracts differ:
rTorrent skips a busy lock immediately and counts only observed crashes toward
custom-config quarantine, while lighttpd retries a busy lock and holds it across
directory preparation, socket cleanup and launch. `RtorrentLaunchFailureTest`
intercepts the rTorrent entrypoint after stripping dependency includes; an
extraction must update that loader to exercise the moved code.
`LighttpdSocketCleanupTest` also pins directory/socket guards and their order in
the lighttpd entrypoint. A file split alone would not demonstrate fewer concepts.
No complete, safe net-negative arc was established, so the uncertainty stop
applied: runtime LOC delta 0, concepts delta 0, no new behavior lock, and the
simplification objective unmet. Runtime, tests and the protected harness remain
unchanged. This documentation-only record requires diff/whitespace review;
execution remains on the testing VM/CI.

`RuntimeForkDiagnosticsEntrySafetyTest` intercepts directory reads in
`scripts/lib/runtime/commandDiagnostics.php`. Non-text and NUL-corrupted entries
discard partial process counts, close the directory once and retain `procs=n/a`
without another read, object conversion or stream consumption. Native EOF, empty
scans, digit names and ignored text retain their counts and diagnostic order.
Execute these fixtures only on a testing machine; devbox checks changed-file PHP syntax.

The fork-diagnostics scan also requires a live stream from `opendir()` before
reading or closing it. Malformed results, closed handles and unrelated resource
types retain `procs=n/a` without consuming queued entries or closing foreign
resources. The scan fixtures use memory streams to preserve acquisition and
cleanup coverage without reading the host's process table.

`RuntimeSizeInputSafetyTest` covers both MiB conversion paths in
`scripts/lib/runtime/values.php`. Non-finite or out-of-range rounded results use
the existing `null` fallback before integer casting. Exact decimal fixtures check
the inclusive integer minimum, exclusive upper bound, finite overflow, and large
byte counts whose MiB result still fits. Legacy grammar, sentinels, signed numeric
fallback and ordinary rounding remain covered. Execute these fixtures only on a
testing machine; devbox checks changed-file PHP syntax.

`RuntimeDirectoryEnsureSafetyTest` intercepts `is_dir()` and `mkdir()` for
`pmssDirEnsureExists()` in `scripts/lib/runtime/filesystem.php`. Only native
false permits creation or the post-failure race check; only native true proves
existence or creation. Malformed observations return false. Native results retain
short-circuit ordering, recursive creation, caller-selected modes and literal paths;
existing directories receive no permission changes. Faults propagate unchanged.
Execute these fixtures only on a testing machine; devbox checks changed-file PHP syntax.

`RegularFileSnapshotIdentitySafetyTest` exercises the runtime regular-file opener
in `scripts/lib/runtime/filesystemStream.php` and its customer-local support copy
in `etc/skel/bin/pmssSupport/localFilesystem.php`. Observed and supplied snapshots
must contain native integer mode, device and inode fields before opening. Missing
or malformed identity fields cannot certify acquisition by comparing equal to
equally malformed handle metadata. Memory-only fixtures preserve native integer
extremes, output metadata, open arguments and caller ownership (ADR 0167).
Execute these fixtures only on a testing machine; devbox checks changed-file PHP syntax.

`UpdateStep2ErrorHandlingPolicyWiringTest` covers shared runtime constant defaults,
including repeated definitions and false, zero, empty-string, null and array overrides.
Defaults stay at each caller's load point; the standalone bootstrap remains self-contained.

`LighttpdNginxCursorInputSafetyTest` checks saved nginx watchdog device, inode,
offset and present recovery-counter fields before integer coercion. Complete
cursors with non-integer fields return no actions, close the log and leave saved
state untouched without seeking
or reading. Native cursors retain offset clamping, rotation and truncation handling;
missing/null cursors retain first-run baselining. Native recovery counters retain
clamping and restart/reconfigure decisions; missing/null counters retain zero
defaults. Malformed counters cannot manufacture prior failure evidence, even
from numeric-prefix strings, objects or streams. Memory-stream fixtures intercept
state reads and publication; execute only on testing machines, with changed-file
PHP syntax checks on the devbox.

`IopingCaptureSafetyTest` intercepts command lookup and capture to verify native
integer exit statuses and string-only measurement fields. Malformed statuses
cannot certify success or a timeout; non-text stdout cannot supply samples.
Native timeout statuses retain the censored 60000 ms sample even when stdout is
unusable (ADR 0274). Successful stream precedence, ignored fields, command bytes
and latency wrappers retain their contracts without object conversion or resource
consumption. Execute these fixtures only on a testing machine; devbox verification
checks changed-file PHP syntax.

`UserProcHeldBlocksTest` verifies that negative block counts on selected descriptors
retain the unknown result before inode deduplication, within one process or across
processes. Valid duplicate counters remain excluded from the sum, including zero
and maximum-integer counters. Execute these fixtures only on a testing machine.

Storage benchmark read-only boundaries reject negative dd counts/offsets and empty
implicit mount targets before command launch, using their existing failure results.
`StorageBenchmarkDdRangeSafetyTest` intercepts execution to cover negative extremes,
stale command output, zero counts and valid command bytes.
`StorageBenchmarkHomeDeviceInputSafetyTest` verifies empty discovery refusal while
retaining explicit-device handling of unused targets. These fixtures execute only
on testing machines; devbox verification uses changed-file PHP syntax checks.

`StorageBenchmarkFioCaptureSafetyTest` intercepts the fio output-file reader and
requires string data before trimming or JSON decoding. Non-text captures retain
the existing `fio failed` result after temporary-output cleanup. Valid JSON bytes,
empty-read failures, invalid-JSON results, strict exit statuses and ordered metrics
remain covered without launching fio or touching storage devices. Execute these
fixtures only on a testing machine; devbox verification checks changed-file PHP syntax.

`StorageBenchmarkFioCleanupResultSafetyTest` combines malformed removal returns with
execution/read throwables and crosses both original and cleanup throwable families.
It checks exact fault identity and one cleanup attempt, including an execution fault
with a pending read fault. The capture suite also arms normalization/decoding faults
behind non-text reads to verify neither parser runs. Runtime behavior is unchanged.

`StorageBenchmarkMdSyncValueSafetyTest` and `StorageBenchmarkMdStatusSafetyTest`
intercept sysfs reads and require text before activity, rotation or md-status
parsing. Non-text observations retain the existing null/error results without
object conversion or resource consumption. Fixtures preserve scan order, the
first busy array, valid text normalization and the raid0/linear missing-counter
fallback. Execute these fixtures only on a testing machine; devbox verification
checks changed-file PHP syntax.

## Direct blkio writer characterization boundary

The 2026-12-08 decomposition survey compared `cgroup/directApply.php` with
`cgroup/directBandwidth.php`. Similar throttle lifecycles retain different
contracts: IOPS setting matches any exact device/value line, while bandwidth
compares the first parsed device record. Bandwidth rejects failed reads,
symlink targets and incomplete writes and checks the environment dry-run flag;
the IOPS lifecycle retains its existing read coercion, explicit dry-run argument
and false-only write-failure check. Clearing is exposed only for IOPS.
[ADR 0345](adr/0345-opt-in-direct-account-bandwidth-caps.md) also preserves their
separate target allowlists. `CgroupBandwidthTest` covers bandwidth refusals and
write decisions; it does not establish a comparative behavior lock for all these
differences. A shared implementation was not established as a safe reduction.

The uncertainty stop ended the survey without runtime or test edits: runtime
LOC delta 0, concepts delta 0, no new behavior lock. The net-negative objective
remains unmet. Verification was documentation diff/whitespace review; test
execution remains on the testing machine/CI.

## Local Testing Scripts
Utility scripts under `scripts/testing/` orchestrate common checks:
- `test-php.sh` — PHP syntax lint, customer-tree checks, panel render harness, and development suite.
- `test-bash.sh` — bash syntax check and optional lint/format when tools are present.
- `test-all.sh` — runs both of the above.
- `customer-context-fatal-scan.php` — token-aware customer PHP check that reports `OPERATOR_TREE_FUNCTION_LEAK` when `etc/skel/www/*.php` calls a bare function unavailable from the customer tree or PHP built-ins.
- `customer-panel-render-harness.php` — CLI render check for the customer panel pages (`welcome.php`, `info.php`, `stats.php`) under a synthetic customer home.
- `doctrine-lint.sh` — ADR doctrine guardrails (H1, Category, no indexes). Always on in `test-all.sh`.
- `camelcase-lint.sh` — filename lint for selected first-party PHP directories (lower camelCase filenames). Opt-in via `PMSS_LINT_CAMEL=1`.
- `docblock-lint.sh` — requires docblocks for classes and public methods in first-party PHP. Opt-in via `PMSS_LINT_DOCBLOCK=1`.
- `phpstan.sh` — static analysis wrapper (uses `phpstan.neon.dist`, targeting PHP 7.3 even on newer runners). Opt-in via `PMSS_LINT_PHPSTAN=1`.
- `classname-lint.sh` — checks class name matches file basename (tests and first-party libs). Opt-in via `PMSS_LINT_CLASS=1`.
- `sharp-edges-lint.sh` — flags raw `rm -rf`/`mv`/`chmod -R`/`chown -R`/`chgrp -R` outside wrappers. Runs by default in advisory mode, but **always fails** when it detects catastrophic patterns such as `rm -rf /`, `rm -rf /home`, `rm -rf /home/$var`, or `rm -rf $var` without quoting.
- `net-edges-lint.sh` — flags raw `curl`/`wget`/`nc`/`telnet` usage outside `runStep()`; runs by default in advisory mode.
- `check-tools.sh` — prints availability of optional tools (phpstan, shellcheck, shfmt, rg) for predictable local runs.

These utilities augment existing runners. They do not replace the canonical test entry points.

### PHPStan triage (2026-12-25)

The 1,510-finding CI report contained 1,293 missing-function reports, 73 missing constants,
87 variable reports and 57 other contract/fixture reports. Discovery now scans real operator
and customer helpers; panel root globs follow splits without executing entrypoints or scanning
bundled web vendors recursively. Focused analysis retains the same symbol map as a full run.
No baseline, ignored errors, fake declarations or reduced analysis level was added.
`PHPSTAN_DISABLE_PARALLEL=1` now sets one worker in configuration; the former
`--no-parallel` option does not exist in pinned PHPStan 1.10.66 and prevented the update advisory from running.
The wrapper budgets 3 GiB per worker, at most two workers: PHP's 128 MiB default aborts
before reporting. A caller can override `--memory-limit`; serial mode limits the pool to one.

The confirmed runtime defect was Deluge cap release passing an undefined record path
(CWE-457): reuse the account path helper; check the exact removal path and unlink failure
in the fixture (ADR 0288). RAID parser review also found skipped RAID10 headers,
missed native member-summary lines and activity leaking across unparsed array headers;
regressions now cover their association (ADR 0265). Correct contracts for WireGuard,
counter persistence, ownership scans and test helpers; remove unused closure captures.
Retained reports: runtime-defined/subclass constants; caller-scope includes; evaluated
fixtures; correlated guards/finally or callback state; same-name customer/operator APIs
with different signatures; deliberate void-result and stub-contract assertions.
Keep these visible until their analysis model improves; no dummy values or deleted tests.

Qualification: PHP 7.3 lints and focused tests; runtime regressions fail against old code.
The full PHP 8.2 local run exercised 8,542 tests: all 50 failures reproduced on clean main,
with 83 skips; the two new wrapper tests pass separately. CI covers the provisioned runner.
Namespace-enabled CI (ff2a0a15) exposed 18 failures, mostly SNMP/ODBC extension startup
writes/output in MiniMachine; its media fixture also depends on the runner's installed tools.
Main's separate 5bdcfcdb rollback restores namespace skips, not proof those cases pass.
Requalify them with an isolated PHP configuration and the unchanged dry-run assertions.


`RuntimeCommandPipesSafetyTest` injects close exceptions and errors with memory
streams. Pipe cleanup attempts every remaining live stream before rethrowing the
first failure unchanged; invalid and already-closed entries remain no-ops.
The fixture also covers duplicate handles, multiple close failures and ignored
false close returns. Execute it only on a testing machine.

Host-probe fixtures share `TestCase::pmssWriteFiles()` for ordered sysfs,
cgroup, boot and network file trees. Use `pmssWriteRelativeFile()` when a fixture
also needs the written path, such as before setting its mtime. Keep deliberately
empty directories, absent files and mode transitions explicit at the caller.

Symlink fixtures that skip on unavailable link support use
`TestCase::pmssCreateSymlinkOrSkip()` for availability, creation and skip
diagnostics. rTorrent, nginx, quota and updater-marker tests retain their link
targets and refusal assertions, including dangling links. Keep assertion-based
or optional symlink probes explicit when they have a different failure policy.

History, scheduler, Recreate and erasedata delivery fixtures share
`FileModeTestCase::pmssAssertFileMutationGuards()` for the ordered missing-file,
symlink and custom-file checks. Callers supply the target and outside paths,
expected contents and maintenance callback; the helper checks each state before
preparing the next. Test method names and production behavior remain unchanged.
Run these fixtures only on the testing machine; devbox verification is PHP syntax.

Inline PHP fixtures share `TestCase::pmssBuildInlinePhpCommand()` across captured,
timed and asynchronous launches. Use `pmssExecInlinePhp()` for exit status and
line output, or `pmssExecInlinePhpWithTempStderr()` for a tracked stderr file.
Both reuse the shell runners; callers retain environment, redirection, timeout,
process descriptors and assertions. These fixtures run only on testing machines.

Use `pmssRunRepoInlinePhpRequire()` / `pmssRunRepoInlinePhpRequireJson()`
for a repository library loaded before an inline scenario. For a copied fixture,
use `pmssRunInlinePhpRequireJson()`. Keep the original `requireOnce`, environment
and stderr arguments; namespace-local setup still belongs to the library fixture.

Disk-iostat argument/sample, benchmark-target, live-statistics read and cgroup-v1
root fixtures pass single-use child-source compositions directly to the JSON
runner. Embedded PHP, module/export order, input matrices and assertions stay
unchanged; devbox verification checks syntax without executing these fixtures.
Archive, FileBot, inode-rewrite, integer-setting, completion-marker and paired
stat/write fixtures use the same composition path. Completion-marker source
assembly belongs to its fixture factory, keeping the library load in one place.
Media-watchdog, CLI-resolution, timeout-executable, stream-close, storage-space,
FireQOS, quota-refresh, cgroup-policy, update-logging, private-removal-status,
dpkg-staging and route-convergence fixtures also compose single-use
programs at consumption. Buffers remain where a loop reuses or extends them;
source bytes, module order, case matrices, environments and assertions stay
unchanged. Execute on testing machines; devbox checks changed-file PHP syntax.
Support diagnostics, transfer GPU policy and rTorrent opt-out, staged-directory
cleanup and restart-lock fixtures use this path too, retaining their scenario
matrices, exact child-source bytes and cleanup assertions.
Agent diagnostics, iprange, systemd slices, managed-path backups, quota recovery,
reservation preflight, Docker watchdog/seed-capture, regular-file acquisition,
service-lock cleanup, download and panel-failover fixtures also compose once at consumption.
Stream/snapshot completion, log-tail growth, rTorrent marker/report writes,
access-log I/O and updater load-topology fixtures compose single-use fragments
at their execution site, retaining prefixes reused across scenarios.
Updater discovery, Docker setup, CLI preparation, watchdog launch and heartbeat
fixtures also compose single-use stages at consumption; reused programs retain
their buffers, and generated source and execution options stay unchanged.

Array-shaped JSON outputs use `TestCase::pmssDecodeJsonArray()`; JSON fixture
files use `pmssReadJsonArrayFile()`. Keep exit-status checks, scenario assertions
and custom decode diagnostics at callers; nullable or scalar JSON stays explicit.

Root-cleanup discovery, traversal, metadata, byte-count and free-space suites
compare fixture results directly in strict assertions. Expected-record setup
precedes child execution; child programs and scenario matrices remain unchanged.

Fixed locale, account-I/O, partition-discovery, access-log, inode-density,
temporary-probe and RAID observation traces live in class constants, as do the
torrent-store catalog row and primary quota report. Scenario-specific copies
retain their substitutions, event order and exact comparisons independently of
runtime implementations.

The boot-tuning, locale-baseline and three account-I/O characterization fixtures
repeat a child execution sequence: capture stderr separately, assert exit status
zero with stderr as the diagnostic, then decode stdout as an array. A combined
method would belong beside these primitives in `tests/common/TestCase.php`.
`pmssRunInlinePhpJson()` does not preserve that explicit status assertion or
separate diagnostic. During runs that freeze the common harness, skip this
extraction rather than replacing those observations or adding another harness
owner. The 2026-12-11 recheck at `6c21a07a0` confirmed all five callers still
retain this sequence and that `pmssRunInlinePhpJson()` only runs and decodes.
The whole-tree inventory selected 3,684 source files among 5,479 tracked paths
by extension, PHP prefix or shebang. Excluding selected bundled directories and
the protected harness left 2,362 candidates, including 2,305 PHP-bearing files.
Four-significant-line variable-normalized windows (130-byte minimum, comments
and imports excluded) found 13 overlapping groups spanning at least three files:
facade fallbacks, iterator setup, child-result decoding and fixture adapters.
Complete PHP bodies of at least 25 tokens, with variables and literals normalized,
matched three Deluge tests asserting refusal for different missing inputs.
These fingerprints neither establish shared policies nor exclude other duplication.
Reading the three panel facades and `PanelFacadeLoaderCompatibilityTest`
reconfirmed [ADR 0322's delivery prerequisite](adr/0322-panel-facade-legacy-loader-compatibility.md).
The architectural stop applies: no extraction, runtime LOC delta 0 and concepts
delta 0; consolidation remains unmet. No PHP/shell files or symbols changed,
so syntax checks and deleted-symbol searches do not apply. Tests stay on CI/the VM.

The 2026-12-06 whole-tree DRY audit inventoried 5,319 tracked regular files and
3,557 source files selected by extension, PHP prefix or shebang, including bundled
code. Normalized function and block comparisons identified similar rotated-log
traversals, but their observation contracts differ:

| Reader under `scripts/lib/cgroup/` | Retained observation contract |
| --- | --- |
| `dynamicIopsShadow.php` | Read the last 65,536 bytes; discard the leading cut line and final partial line. Require single-link regular path metadata; decode serialized iostat records or JSON benchmark records at the caller. |
| `ioCeilingHistory.php` | Stream the last 16 MiB in chunks of at most 8,192 bytes; discard incomplete records and the first cut day. Regular hard-linked files remain accepted. |
| `iopsCensus.php` | Read a whole file of at most 16 MiB; reject oversized files, single-link violations and length changes. Decode only newline-completed JSON records. |

These readers already share verified inode acquisition through
`pmssRegularFileOpenVerified()`. `DynamicIopsShadowTest`, `IoCeilingTest`,
`IoCeilingHistorySafetyTest` and `CgroupIoPlacementTest` retain their distinct
partial-record, rotation, budget and acquisition assertions. A common rotation
loop alone does not establish interchangeable readers; further extraction needs
an explicit design preserving these policies and their failure/probe order.
The audit stopped at that boundary without runtime or harness changes; cumulative
runtime LOC and concepts deltas are both zero. Fixtures remain unexecuted on the
devbox and belong on the testing machine and CI.

Static duplication candidates need source review after fingerprinting. A follow-up
at `535f8101d` inspected 5,362 tracked regular files, including 4,239 UTF-8 files
without NUL bytes; extension, PHP-marker and shebang selection found 3,576 source
paths. Complete-body comparisons across 2,513 PHP-bearing files found five
three-file groups of at least 30 normalized tokens, all bundled ruTorrent code.
A near-match pass using sets of ten-token windows grouped
`pmssQbittorrentFrontendLegacyKeys()`, `pmssQbittorrentLegacyKeys()` and
`pmssSeedboxSystemServiceSpecs()` at similarity 1.00 after literal normalization.
The first two are migration maps; the third is an unrelated service catalog.
Literal normalization erases their domains, while set comparison discards entry
multiplicity. Matching shapes do not establish three copies of shared logic.
Text windows also matched dpkg baselines and imports, which describe independent
inputs and dependencies. The facade delivery prerequisite in ADR 0322 and the
frozen common-harness boundary above remain unresolved; no extraction was made.
Cumulative runtime LOC and concepts deltas remain zero.

The DRY recheck at `5b6fe77f7` inventoried 5,386 tracked paths and 3,598 source
paths by source extension, PHP prefix or shebang. Variable-normalized function
bodies across 2,221 non-bundled `.php` files found one three-file group of at
least 25 tokens: argv quoting in `runtime/commandShell.php`, customer-local
`etc/skel/bin/pmssSupport/localProcess.php` and the protected
`tests/common/TestCase.php`. ADR 0260 deliberately keeps support dependencies
inside the account tree; the third copy cannot be edited in a frozen-harness run.
Broader body-shape comparisons across 1,023 runtime PHP-bearing paths found no
three-copy group of at least 40 tokens, including within a single file.
These thresholds do not exclude other duplication. Source review of the three
panel facades and `PanelFacadeLoaderCompatibilityTest` also confirmed ADR 0322's
delivery prerequisite and absent-batch-API contract. The architectural stop applies:
no extraction, runtime LOC delta 0 and concepts delta 0. No PHP or shell files
changed; test execution stays on the testing machine and CI.

The 2026-12-08 recheck at `3f39118a0` inventoried 5,389 tracked paths and
selected 3,601 source paths by extension, PHP prefix or interpreter shebang,
including bundled sources and extensionless commands. Six-significant-line
windows across 1,073 non-test, non-bundled paths (140-byte minimum, variable
normalization) found seven overlapping three-file groups, all in the panel
loader fallbacks. Runtime function-body comparisons examined 4,005 declarations;
variable, identifier and literal normalization found no three-file group of at
least 35 tokens. These thresholds do not exclude other duplication. Reading the
facades and `PanelFacadeLoaderCompatibilityTest` reconfirmed
[ADR 0322's delivery prerequisite](adr/0322-panel-facade-legacy-loader-compatibility.md)
and the legacy loader's absent-batch-API contract. The architectural stop applies:
no extraction, runtime LOC delta 0 and concepts delta 0. Only this audit record
changed; no PHP/Bash syntax checks or deleted-symbol searches apply. Tests remain
on the testing VM/CI; cooling-period and protected harness files stay untouched.

Uniform observations use strict batches with `array_fill()`; repeated ordered pairs
use `array_merge(...array_fill())`. Tail, PID, RAID-activity and signal cases share
parent-owned inputs; expected counts and widths stay independent of returned rows.
Command, container-seed and account-command cleanup fixtures compare complete expected
row batches directly. Signal-registration fixtures derive their complete batch from the
signal order and three failure kinds. Build-probe, profile, memsw, restart-lock and backup-part
cleanup fixtures derive complete expected batches from parent-owned case matrices;
scenario labels stay in those matrices, and paired build probes reuse one expected batch.
Process-polling, socket-health, memsw input and transfer opt-out fixtures embed
parent-owned values with `var_export()` rather than fixture-only environment
encoders and decoders. Case matrices, CLI exits, dry-run arguments, ordered traces
and assertions stay at their existing boundaries.
Log, snapshot, rTorrent marker/report, Deluge throttle and rootless Docker fixtures
embed parent-owned inputs the same way, including binary paths and payloads.
Fio paths, Docker config read/write faults and MTU versions, nginx fragment recovery
scenarios and snapshot-close paths also embed their inputs directly.
Snapshot environment overrides and Docker package-change flags remain explicit
because runtime code reads them; isolated children retain umask and cache checks.
Strict results, fault identity, traces, launch fields and resource observations remain checked. Switch-lock
fixtures compare strict outcome tuples before JSON transport and check the fixed-size
boolean batch; configuration locks group result, ownership, path and notice checks.
Directory-assurance, root-guard signal, port-scan and fio bounds fixtures keep
scenario inputs beside expected outcomes in parent-owned matrices. SCGI cleanup
also derives fault phases from its parent catalog without echoing case labels;
complete ordered batches retain every result, fault identity and resource check.

Boundary fixtures import `ProcessFixture\operationObserve()` to reset the event
trace and return `[result, events]` for one operation. Arguments, defaults and
aggregate observations stay with callers; exceptions propagate unchanged.
`LogStreamMetadataSafetyTest` pins reset, ordering, results and fault identity.
FireQOS fixtures compose trace capture with shared stdout and exception snapshots;
traffic collection captures the original acquisition throwable. Case matrices,
strict traces, diagnostic bytes and throwable identity remain caller-owned.
Marker, verified-open, access-log, stream-close and benchmark signal fixtures
compose it around `pmssTestingOperationCapture()` for `[[result, throwable], events]`.
Reference outputs and observations before shutdown retries remain caller-owned.
Root-cleanup, fork-diagnostic and OpenVPN matcher fixtures compare the throwable
from `pmssTestingOperationCapture()` directly with the injected object; a normal
return yields `null` and fails the same strict identity check.
Traffic account fixtures pass exit-code references through the argument array;
blkio defaults retain omitted arguments. Benchmark target message capture composes
inside trace capture, while inode and ioping fixtures retain ordered multi-call observations.
Runtime availability, TTY, systemd-state, membership and throttle-reporting fixtures
reuse the same event recorder. Single-call probes share reset/result pairing;
membership and throttle fixtures retain their multi-call trace boundaries.
File-write and fork-entry shims also use this recorder; file writes share the
single-operation reset/result pairing. File-read completion and systemd capture
faults use its keyed dispatcher, retaining strict fault identity and cleanup checks.

Access-log metadata, read, mutation and final-size fixtures share namespace-local
memory-stream shims from `testing/lighttpdAccessLogFixture.php`. The existing function
exporter defines these shims beside the intercepted library; function imports alone
do not intercept calls compiled in that library's separate eval. Caller-selected
overrides retain their fault boundaries, close ordering, case matrices and assertions.

Eight capture shims across six runtime and storage suites share
`testing/matcherFixture.php` source assembly. Selectors, pre-match faults, native
statuses, by-reference captures and match-all flags retain their caller-owned policy.

`SystemStatusOpenvpnMatcherSafetyTest` checks the property reader in
`scripts/lib/systemStatus.php` with isolated matcher observations. Successful
matches require an array row and a string capture; malformed captures retain each
property's existing empty-value fallback. Coverage locks warning bytes, zero
restarts, container non-conversion, stream ownership and matcher fault identity
without host or service probes. Run on the testing VM/CI; devbox verification is
changed-file PHP syntax only (ADR 0155).

Torrent-client operation fixtures use `TestCase::pmssMakeCallbacks($results,
$events)` for callbacks that return a fixed value and, when an event array is
passed, append their operation name to it. Results remain explicit, including
`false`, `null` and backup arrays; callbacks share the event array by
reference. Socket-reader result tables, watchdog restart decisions, status
availability probes, and mount/device observations use that same factory.
Argument-dependent behavior, lock checks, filesystem effects and assertions
stay in the individual tests.

In-process environment fixtures use `TestCase::pmssWithEnv($values, $callback)`
to restore unset, empty and existing values even when the callback throws.
Use `pmssWithTrackedEnv()` when the operation also changes other environment
keys. When restoration must occur between resource cleanup steps, use
`pmssCaptureEnv()` and `pmssRestoreEnvMap()` at the original points instead of
copying `getenv()`/`putenv()` restoration branches.

`RuntimeEnvValueTest` covers `pmssConfigRows()` source keys, short-row filtering,
comment policies and bounded remainders; consumers retain field validation.

For in-process tests, `TestCase::pmssCaptureStdout($callback, $environment)`
returns `[result, output]` and restores temporary environment overrides on success
or exception. Pass `pmssPathPrefixedEnvironment()` for command stubs; keep
assertions outside the capture so only the operation's output is collected.
Use the same helper for discarded output and multi-operation captures, returning
an array from the callback when several results must be asserted together.
Isolated fixtures share `pmssTestingStdoutCapture()` from `testing/outputFixture.php`
for callable/argument capture without environment changes. It returns `[result, output]`
and releases its buffer on throws; shutdown captures remain explicit for `exit()`.

`pmssRunInlinePhpJson()` decodes stdout through the `shell_exec()` runner; it
does not check the child exit status. Keep explicit status assertions when using
`pmssExecInlinePhpWithTempStderr()` before JSON decoding, as in
`LocaleBaselineCharacterizationTest` and `IoPriorityAccountTasksCharacterizationTest`.
Valid JSON alone cannot prove successful process completion. The compression
survey retained those checks and the protected harness; no safe 5–15-target arc
was established before the uncertainty stop. Runtime LOC and concepts delta: 0.

Child-process fault-injection tests use `pmssInlinePhpLibraryInNamespace()` to
load a library behind namespace-local shims, preserving its `__DIR__` includes.
Define shims before loading; keep prerequisite imports and assertions in callers.
Command-pipe EOF, read, selection and lifetime fixtures, path predicates and systemd-state
capture use this loader without parent-side runtime imports or reflection export lists.
Their case matrices, traces, fault identity and resource ownership checks stay local.
Lock acquisition/lifetime, benchmark cleanup and host-stat path fixtures use the same
loader, with stream predicates and global parser dependencies loaded in the child.
Pass sibling and helper modules relative to the first library's directory in the loader's
ordered third argument instead of repeating namespace loads; each retains its own `__DIR__`.
Once a split is present in the baseline, list its modules explicitly rather than
retaining existence guards or function-source slicing for the former unsplit layout.

Check automated-lane test selection before extending a shared fixture module.
At `0f2d3542f`, literal filename searches found 159 development files naming
`inputFixture.php` and 271 naming `processFixture.php`.
Both already exceed this lane's 100-selected-test
limit before indirect consumers are traced. Consolidating setup into these
modules therefore needs a landing outside that scope limit; a new parallel
helper solely to evade selection would not justify duplicating their operation.

The DRY recheck at `0493a55ee` inventoried 5,449 tracked paths and selected
3,653 sources by PHP/shell/JavaScript extension, PHP prefix or shebang.
Three-significant-line variable-normalized windows across 1,089 paths outside
bundled, test and harness trees found 23 three-file groups at a 75-byte minimum.
PHP body comparisons, including embedded fixture fragments, found 105 three-file
groups of at least 12 tokens after variable/literal normalization. The largest
already delegates to `pmssTestingMemoryStreamClose()`; argv quoting spans customer,
operator and protected common-harness code. These thresholds do not exclude other duplication.
The facades and compatibility fixture retain [ADR 0322's delivery prerequisite](adr/0322-panel-facade-legacy-loader-compatibility.md)
and absent-batch-API contract. The architectural stop applies: no extraction or new behavior lock;
runtime LOC delta 0 and concepts delta 0. Consolidation remains unmet. Runtime,
cooling-period and protected harness files stay untouched. Only documentation changed; tests stay on CI/the VM.

The mode-4 survey at `0f2d3542f` selected 3,713 source candidates from 5,509
tracked paths by PHP/shell/JavaScript extension, PHP prefix or shebang.
Four-significant-line variable-normalized windows across 1,093 paths outside
selected bundled and test/harness trees found 11 overlapping three-file groups.
Literal-normalized windows and PHP body comparisons, including embedded fixture
source, also selected candidates; these fingerprints do not prove equivalence
or exclude other duplication. Review of the three facades and the legacy-loader
test reconfirmed ADR 0322's delivery prerequisite. The architectural stop applies:
no extraction, cumulative runtime LOC delta 0, concepts delta 0; consolidation
remains unmet. Documentation diff/whitespace review applies; no PHP/shell files
or symbols changed. Tests remain on the testing VM/CI; the devbox lesson records
the boundary. Cooling-period and protected harness files remain unchanged.

Refactor selection must also inspect existing source-location dependencies:
`QbittorrentWatchdogPortsTest` slices `pmssPortManagerRequestServicePort()` from
`scripts/lib/portManager/selection.php` to intercept socket availability. A move
must preserve that interception and its rejected-preference reservation checks.
The preference path also has two separate transactions: it first assigns or reads
through `pmssPortManagerAssignServicePort()`, then rechecks the assignment under a
second lock only for a different, valid preference. An occupied replacement keeps
the currently observed port; a failed reservation scan or write returns `null`.
Consolidation needs characterization of assignment changes/removal between those
transactions as well as both context checks. The 2026-12-10 decompose survey did
not establish a safe, substantial arc within 20 files/2,000 changed lines and
stopped under the uncertainty rule. Runtime LOC delta 0; concepts delta 0; no new
behavior lock. The net-negative objective remains unmet; tests stay on the testing VM/CI.
Report consolidation has separate behavior locks: `showTrafficFormatTest` checks
distinct external-account counts with duplicate inputs, while
`QuotaSnapshotOverageTest` checks that a later filesystem failure suppresses all
aggregate hard-limit diagnostics. Similar output envelopes do not establish
interchangeable aggregation or diagnostic timing.
`UpdateCompressionCharacterizationTest` also pins the web-stack helper and
lighttpd hardening block to `scripts/util/update-step2.php`; the inline lifecycle
ownership is documented in `docs/update.md`.
Statistics dispatch has a separate compatibility surface: both production
processors select inline aggregation, but `resourceStatsCliCharacterizationTest`
directly checks detached `spawnWorkers()` command bytes and startup failures.
Its `testStatsProcessorCliKeepsUserAndSpawnContracts()` also checks inherited
no-argument `runCli()` through a direct base-class subclass: discovered accounts
reach spawning without inline validation. Keeping direct `spawnWorkers()` calls
while changing the inherited dispatch default would still break this behavior
lock. Inspect both contracts before selecting execution-mode retirement as a
decomposition target; the compatibility prerequisite is tracked in `docs/TODO.md`.
`scripts/lib/tests/common/TrafficTestCase.php` overrides that API as well.
Inline production dispatch alone does not establish that the worker API is dead.
The architectural survey stopped under the uncertainty rule without runtime
changes or a new behavior lock: runtime LOC delta 0, concepts delta 0. The
net-negative objective remains unmet. This documentation records inspected
constraints, not a completed simplification; tests remain on the testing VM/CI.

Result/throwable fixtures call the global `pmssTestingOperationCapture()` from
`scripts/lib/testing/filesystem.php`; it returns the result and original throwable
without closing resources. Its optional argument array retains explicit references.
Select single-operation callables and arguments directly; keep callbacks for multi-operation observations.
Suspended-generator and process-retirement captures preserve the existing trace;
fresh audit calls use `ProcessFixture\operationCaptureObserve()` to reset it.
Keep unexpected-fault rethrow policies in the caller when projecting a sentinel.
Ordered export batches use `pmssTestingFunctionExports()` with caller-owned name
selection and substitutions. Its optional strict flag applies to every export;
single-function fixtures retain `pmssTestingFunctionExport()`.
Quota, port-scan, temporary-file, tail-reader and snapshot fixtures use that same
capture path, retaining their reference outputs and caller-owned cleanup timing.
Lock lifecycle, log readers, provisioning evidence, atomic publication and benchmark
job fixtures also share capture; keep fallback results and failure assertions local.
Stream and process capture wrappers share this invocation path while keeping their
own leak observations and cleanup boundaries.
Stream fault fixtures require `scripts/lib/testing/filesystem.php` directly;
`processFixture.php` already loads it. Export runtime functions only for I/O interception.
Use `pmssTestingMemoryStreamCreate()` for optional seeded readers and
`pmssTestingMemoryStreamClose()` for record/close/throw shims. Pass a stream registry
by reference to `pmssTestingStreamOperationCapture()`; it measures leaks before
cleanup and returns the result, actual throwable and original leak count.
Register each acquired stream, including repeated acquisitions in one operation,
so replacing a handle cannot hide an earlier leak. Keep boolean report fields explicit.
When a fixture must inspect transferred handles first, call
`pmssTestingStreamLeaksClose()` after those observations; it returns the live count
before native closure. Both capture and caller-owned cleanup share this primitive.
Keep fault selection, partial generator results, trace assertions and boolean/count
projections at callers. Execute these fixtures only on testing machines.
Process-fixture `caseStart()` accepts phase lists or keyed message maps, with a
null kind for ordinary runs. `caseKinds()` shares that reset for ordered exceptions
and errors, or one ordinary run, forwarding an optional message suffix to `caseStart()`.
Keep scenario selection and custom observations local; use `source()` for child imports.
When imports and shims precede unconditional warning promotion and namespaced
library loading, use `InputObservationTestCase::pmssObservationFixture()` for
that complete sequence. Nineteen log, lock, temporary-path, heartbeat, diagnostic,
benchmark, storage-health and journal fixtures share this assembler. Keep imports,
prerequisite includes, shim bytes, sibling-module order, scenarios and assertions
at callers; use its module list for ordered sibling loads. The assembler and
protected harness remain unchanged. Execute fixtures only on the testing VM/CI;
devbox verification is changed-file PHP syntax and source review.
Traffic-limit, build-probe and ioping fixtures reuse that source/observation setup;
port-scan fixtures use `observeNumbered()` for positional faults while retaining
completion snapshots and throwable identity. Ioping conversion traps and seeded
memory readers reuse the input helpers; case matrices and expected traces stay local.
Keep captured null results on throws and assert throwable identity separately;
parent-owned case order makes echoed scenario labels unnecessary in complete batches.
`caseObserve()` reads the current scenario from `$GLOBALS['case']`, like the other
process-fixture primitives. Import it directly for false/null outcomes and faults;
keep adapters only when they add scenario-specific observations or policy.
Single-caller apt-deadline, verified-open, Deluge-stop, download-range and transfer-path
fixtures keep setup and matching at their scenarios, preserving child source bytes,
closure references, first-match behavior and assertions without private forwarding methods.

Malformed-input fixtures use `pmssTestingStringableValue()` and
`pmssTestingClosedMemoryStreamCreate()` from `scripts/lib/testing/inputFixture.php`;
seeded readers reuse `pmssTestingMemoryStreamCreate()`. Keep conversion counts,
stream positions, refusal assertions and live-stream cleanup at the callers.
Single-use observation catalogs belong directly in their `foreach` expressions.
Value-only consumers can merge the named container catalog without reindexing;
retain `array_values()` when failure reports use numeric case indices.
Process-row, SCGI queue and storage capture/space refusal matrices share those
conversion objects while retaining their original values, case order and assertions.
Storage inventory and raw-column refusals use the same conversion objects.
Live-stat, sysfs-limit, host-path, pipe-channel and lighttpd evidence fixtures use
`pmssTestingFieldMutations()` for one-field substitutions. Live-stat and nginx-log
fixtures use `pmssTestingNulInsertions()` at every byte boundary. Keep each suite's
value order, complete refusal assertions, diagnostics and resource checks local.
Space-result cases keep their fixed root entry in a constant, retaining exact
payload comparisons independently of production parsing.
Storage capture cases share ordered field/value catalogs; nginx cursor conversion
traps reuse the input helper. Rebuild probe fault fixtures share paired exports and
cleanup substitutions, case traversal and strict JSON execution through
`scripts/lib/testing/QbittorrentBuildProbeTestCase.php`'s `buildProbeRowsFixture()`; Hermes
launch observations use `operationMessageTrace()` with the expected injected fault.
Case order, payload assertions and pre-cleanup resource observations stay explicit.
History, pinned-artifact and version-marker acquisition cases compare result, throwable
identity, leak count, event trace and nonblocking modes in one strict observation tuple.
Space fixtures likewise batch payload and probe observations, retaining their refusal
matrices, exact command bytes, continuation checks and independent expected metrics.
Storage inventory captures compare the complete fixed observation batch, and SMART
output cases use strict field batches with case/exit labels. Rejected mount selectors
share fixed-result callbacks while retaining the empty-call assertion. Isolated storage
tables read child stdout directly, preserving exact bytes without a second output buffer
or JSON transport. Command timeouts share the required/forbidden fragment assertion.
Resource-reader refusals use `pmssTestingTextContainerValues()` for the shared
container batch, including throwing conversions and incomplete objects.
RAID status and activity fixtures use `pmssTestingTextContainerCapture()` to
observe stream ownership and conversion counts before shared cleanup.
Seven status suites use `TextContainerTestCase::pmssAssertTextContainersUntouched()`
for nine in-process captures, sharing stream non-consumption, ownership and zero
conversion-hook assertions. Input matrices, warning scopes and result assertions
remain local. Callback-local failure lists in command-pipe and storage-health
suites use `TextContainerTestCase::pmssRunTextContainerRowsFixture()` for
initialization and return; scenarios retain fault identity, trace checks and cleanup.
Home-device, benchmark capture and dpkg recovery fixtures use `operationObserve()` for trace
reset and result pairing; capturing a throwable inside it retains the partial trace.
Quota refresh, dd range/summary and SMART output fixtures share that observation
boundary too. Fio cleanup and access-log size fixtures compose raw fault capture;
saved-report path fixtures compose stdout capture, retaining their original row shapes.
Pipe-read and observation fixtures pass nested capture callables and arguments directly;
snapshot acquisition retains metadata references and caller-owned stream cleanup.
Runtime, cgroup, resource-tail, benchmark, storage-history, host-stat, GRUB,
journal, nginx-reader and FireQOS fixtures compose child source at their return
or execution call without temporary accumulators.
Staging cleanup, heartbeat, inode identity, IOPS schema, package-baseline and locale
fixtures use the same composition, with scenario preparation before execution.
Keep embedded bytes, export order, scenario matrices, assertions and cleanup unchanged.

Reflected file-observation fixtures use
`FunctionObservationTestCase::pmssObservationFunctionsFixture()` for ordered
imports, caller-owned setup and function exports. Keep shim bytes, warning timing,
substitutions, export order, scenarios and assertions at each caller.

Namespace-only live-stat tail, resource-list, configuration-publication and package-baseline
fixtures use `LibraryFixtureTestCase::pmssLibraryFixture()` to assemble caller-owned
setup before ordered library loading. Scenarios and assertions remain with each caller.

Fio baseline, capture and cleanup fixtures, file-cleanup faults and invocation
matching use `InputObservationTestCase::pmssObservationLibraryFixture()` for
ordered imports, setup and library loading. Warning handlers remain in caller
setup; file-cleanup imports name only the primitives its scenarios use.

Storage-history fixtures share `ProcessFixture\jsonLineEntriesSource()` from
`testing/processFixtureCapture.php` for child-local JSONL interception. It retains
read-event timing, ordered callbacks and the true result. Storage, FireQOS and
descriptor-lock observations share `ProcessFixture\warningsThrow()` for unconditional warning promotion to
`ErrorException`, including suppressed warnings; handler installation order and
restoration remain caller-owned. Case matrices, assertions and cooling-period
fixtures stay local. Test execution remains on the testing machine and CI.

Atomic-publication fixtures share `pmssInlinePhpAtomicPublicationShims()` and
parameterize only the existing temporary-file failure label.
Complete-write interception uses `pmssInlinePhpFileWriteCompleteShim()` in each
child namespace. `pmssInlinePhpLimitedWriteShims()` shares byte-limit failures,
request recording, and successful fallback writes; callers still own scenarios.

`CertbotRenewalLogTest` injects failed seeks and reads, exceptions and errors into
the tail reader. Failed seeks retain an unknown summary without reading, thrown
objects propagate unchanged after stream closure, and growing logs cannot exceed
the requested tail byte budget. Whole-file and tail-summary fixtures preserve
the existing successful results.

`QuotaFstabOptionsTest` verifies that stale quota-file cleanup rejects raw NUL,
CR and LF bytes before trimming the mount path, leaves stale files intact on
rejection, and escapes the rejected path in its warning. Ordinary surrounding
spaces, tabs and trailing slashes retain the existing cleanup count and logs.

`StorageBenchSecurityTest` covers non-finite cached `diskUtil` samples, including
native NaN/infinity and overflowing numeric strings. These use the idle
preflight's existing missing-sample fallback and are omitted from JSONL evidence.
Finite signed samples retain their normalization and thresholds. Namespace-local
telemetry and log shims verify idle evidence without running disk probes; execute
these tests only on a testing machine.

`RtorrentScgiTransportSafetyTest` injects socket I/O failures using memory
streams. It checks closure and original exception/error identity at every I/O
boundary after connection, plus existing timeout, short-write, partial-read and
successful-response results. Request bytes, connection arguments and read sizes
remain covered without opening real sockets. Run it only on a testing machine.

Deluge compatibility-patch tests share fixture execution and symlink-refusal
checks in `DelugeAppTestCase`. Keep patch-specific source, expected bytes,
return-value assertions, and log expectations in each named test; the shared
harness only owns temporary file setup, patch invocation, and content reads.

### Statistics dispatch characterization

The 2027-01-01 mode-3 devbox review ranked tracked runtime PHP sizes beyond the
recent-file candidates and inspected statistics, pinned installers, watchdogs,
diagnostic acquisition and storage reporting. Resource buckets already share
sum/average projection; traffic retains its different daily selection. Diagnostic
file reads preserve bytes while command formats retain separate failure results.
Storage tables already share section traversal and cell projection. These paths
established no safe, substantial net-negative arc within 20 files/2,000 changed
lines, so the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0;
no behavior lock added; the simplification objective remains unmet. Only this
review record changes; diff/whitespace review applies, with execution left to
the testing VM/CI. Cooling-period files and the protected harness are unchanged.

`resourceStatsCliCharacterizationTest` locks the shared
`stats/userStatsProcessor.php` default detached-worker dispatch, argument quoting,
startup-status reporting and NUL refusal. Its direct subclasses exercise a
different contract from the two concrete statistics processors.
`statsDispatchCharacterizationTest` locks their inline preparation, run-lock,
validation and processing order, including shared comparison times across accounts.
Its `testTrafficProcessorInheritsTheNoOpRunHooks()` also uses reflection to require
that `beforeRunCli()` and `beforeSpawn()` remain declared by
`PmssUserStatsProcessor` for the traffic processor. Equivalent hook output alone
does not preserve that ownership contract when decomposing the shared dispatcher.
Both contracts matter when assessing removal of the shared dispatch branch;
counting only concrete runtime subclasses does not establish that it is dead.

Input preparation also retains two distinct line-count policies.
`PmssUserStatsProcessor::loadStatsDataLines()` counts with default `array_filter()`,
which excludes the string `"0"`; traffic requests trimming there and resources do
not. `resourceStatistics::collectWindowResultsFromData()` independently trims and
uses `pmssNonEmptyStrings()`, which retains `"0"` for parsing and parse-error
reporting. Its public direct-call path therefore cannot inherit the shared
loader's count policy without changing behavior. Both paths require at least two
candidate lines before parsing, rather than two successfully parsed samples.

The 2026-12-15 whole-tree recheck established no substantial safe reduction across
the reviewed statistics, backup, tracker-cleaner, installer and configuration
owners within 20 files/2,000 changed lines. The uncertainty stop applies: runtime
LOC delta 0; concepts delta 0; no new behavior lock; simplification remains unmet.
Only this documentation changed. Diff/whitespace review applies; no PHP/shell
files or symbols changed. Test execution stays on the testing VM/CI.

The 2026-12-12 recheck also inspected older account-statistics collection,
configuration backups, resource/traffic projections and web configuration
generation beyond the recent-file candidates. Returning to dispatch confirmed
the inherited detached contract above, triggering the architectural stop before
execution-policy retirement. This does not establish that other simplifications
are impossible. Runtime LOC delta and concepts delta are both 0; no new behavior
lock was added, and the simplification objective remains unmet. Runtime, tests,
cooling-period files and protected harness paths remain unchanged. Documentation
diff/whitespace review applies; no PHP/shell files or symbols changed. Execution
stays on the testing machine/CI.

The 2026-12-13 mode-3 survey inspected resource accumulation, stored-payload
projection and customer rendering alongside storage benchmarks, diagnostics,
tracker cleanup, MOTD, service configuration and path safety. Resource samples
default missing legacy operation counters, while stored window projections
require finite values and report current readings retain separate casts/defaults.
Customer projection preserves saved displays except for the derived CPU month;
short CPU windows use durations and daily CPU uses hours. Existing
`StatsResourceContractTest::testDisplayFallbacksPreserveSavedValuesAndStrictUnitBoundaries()`
and `testCpuAndDailySeriesKeepTheirDistinctConversions()` lock the customer
differences (ADR 0156). Storage benchmarks already share fio publication and dd
offset selection (ADR 0178); caller-specific schemas alone do not establish
another duplicated execution flow. No safe, complete net-negative arc was
established within 20 files/2,000 changed lines, so the uncertainty stop applies.
This survey does not exclude other refactoring opportunities. Cumulative runtime
LOC delta 0; concepts delta 0; no new behavior lock; simplification remains unmet.
Only this documentation and an untracked devbox lesson changed. Runtime, tests,
cooling-period files and protected harness paths remain unchanged. Documentation
diff/whitespace review applies; no PHP/shell files or symbols changed. Test
execution remains on the testing VM/CI.

The DRY survey at `8eb8950d8` inventoried 5,461 tracked paths and selected
3,744 source candidates by extension, PHP prefix or language shebang. Five-line
variable-normalized windows (140-byte minimum) across 1,089 paths outside known
bundled/test trees selected facade preflights, installer downloads and iterator
setup, including copies within one file. A 65-token PHP-window pass selected only
the facade preflights. Whole-body comparisons across 2,771 PHP-bearing candidate
files examined 12,100 named bodies of at least 25 tokens; variable/literal
normalization found bundled code, test shapes and argv quoting across operator,
customer-local and protected common-harness code. Source review reconfirmed
ADR 0322's independent-delivery prerequisite and the compatibility test's absent
legacy batch-API contract. The architectural stop applies: no extraction or new
behavior lock, cumulative runtime LOC delta 0, concepts delta 0; consolidation
remains unmet. These heuristics do not exclude other duplication.
Documentation diff/whitespace review applies; no PHP/shell files or symbols
changed. Tests remain on the testing VM/CI; the devbox lesson records the boundary.

### Customer archive publication characterization

`CustomerBackupTransactionTest::testScheduledAndSnapshotPublicationKeepTheirDistinctContracts()`
locks the two callers of `pmssCustomerBackupArchiveWrite()` in
`etc/skel/www/scriptsIncBackup.php`. Scheduled backups require exclusive `xb`
part-file creation, nonempty output, an unoccupied final name and final archive
verification; pre-restore snapshots retain `wb` creation and accept the fixture's
empty-output, final-name collision and verification cases. The archive namespace
test also pins scheduled-only part-file collision avoidance and the shared
100-name limit. ADR 0200 already unifies both transactions; removing their policy
branches would change these characterized results. ADR 0022 also constrains
extracting customer helpers to new files through the external guiv delivery set.

The mode-3 survey stopped without establishing a safe, substantial net-negative
arc. Cumulative runtime LOC delta 0; concepts delta 0; no new behavior lock was
added, and the simplification objective remains unmet. This documentation records
existing locks, not executed results. No PHP/shell files or symbols changed;
tests remain on the testing VM/CI and devbox verification is diff review only.

SMART acquisition in `storageHealth/deviceProbe.php` requires native `true` from
the readability probe before command lookup or device access. Unknown observations
use the existing unreadable-device entry. `StorageHealthSmartInventorySafetyTest`
covers scalar/container refusals, untouched resources and conversion hooks, and
readability throwable identity; existing native-success cases retain command bytes
and parsed entries. Execute fixtures on testing machines; devbox checks PHP syntax.

`StorageHealthMetricCaptureSafetyTest` covers direct calls to the shared parser
in `storageHealth/deviceParse.php` with native matches lacking counter group 1.
Rules without capturing groups and unmatched optional groups leave existing
metrics untouched and continue with subsequent rules/chunks. Present string
captures retain decimal validation, empty/overflow nulls, zero, target aliases
and ordered overwrite behavior. Warnings become exceptions in these hermetic
cases; run them on the testing machine, with changed-file PHP syntax checks here.

### Lint Opt-ins (safe defaults)
- To run all lints locally without impacting dev hosts:
  - `PMSS_LINT_CAMEL=1 scripts/testing/test-all.sh`
  - `PMSS_LINT_DOCBLOCK=1 scripts/testing/test-all.sh`
  - `PMSS_LINT_PHPSTAN=1 ALLOW_TOOL_SKIP=1 scripts/testing/test-all.sh`
  - `PMSS_LINT_CLASS=1 scripts/testing/test-all.sh`
  - `ALLOW_TOOL_SKIP=1` allows skipping tools not installed (e.g., phpstan) rather than failing.

### Advisory Lints (always on)
- `sharp-edges-lint.sh` runs with `PMSS_LINT_SHARP_STRICT=0` and reports destructive primitives used outside wrappers.
- `net-edges-lint.sh` runs with `PMSS_LINT_NET_STRICT=0` and reports raw network calls outside wrappers.

## CI Integration
GitHub Actions run PHP lint, development tests, and bash checks on pushes and PRs. See `.github/workflows/ci.yml`.

## Expectations

Traffic marker mutation and recovery share `pmssTrafficLimitMarkerPathCheck()`.
Characterization retains guard/log order and exact refusals; run on the testing VM/CI.

- Keep development tests hermetic. Seed variations via temp files and env vars (e.g., `PMSS_OS_RELEASE_PATH`).
- Document any production probe or destructive change in an ADR and PR notes.
- Track planned coverage gaps in `tests/TODO.md` and close them over time.

The 2026-12-22 DRY survey inventoried 2,883 tracked PHP/shell paths and compared
function bodies and repeated runtime blocks beyond the recent-file candidates.
Variable-normalized function-body matches across three or more files appeared
only in bundled ruTorrent code. These fingerprints do not establish equivalence or exclude other
duplication. The remaining row envelopes in `RestartUserLogPathMatcherSafetyTest`
call global `\json_encode()` deliberately: its namespace-local encoder requires
two arguments, whereas `FunctionObservationTestCase::pmssObservationRowsSource()`
emits an unqualified one-argument call. Substituting that assembler would change
dispatch and fail argument validation. No safe, substantial consolidation was
established; the uncertainty stop applies. Runtime LOC delta: 0; concepts delta:
0; the consolidation objective remains unmet. Only this record changes;
verification is whitespace review, with test execution left to the testing VM/CI.

`StorageBenchmarkDeviceDispatchSafetyTest` executes the member-device controller
and preflight-skip reporter with intercepted probes, job generators and output.
It covers exception/error identity at each boundary, publication before skip
reporting, inventory continuation, empty inventory, unavailable latency and failed
jobs without fabricated peer measurements. Runtime behavior, runtime LOC and
runtime concepts are unchanged. Changed-file PHP syntax is checked on the devbox;
execution remains on the testing VM/CI (ADRs 0178 and 0189).

`StorageBenchmarkSignalRegistrationSafetyTest` also covers asynchronous-mode and
each per-signal setup fault together with successful or throwing immediate cleanup.
It checks exception/error identity, cleanup-fault precedence, stopped setup before
preallocation, and the retained shutdown retry through intercepted operations.
Runtime behavior, runtime LOC and runtime concepts are unchanged. Changed-file PHP
syntax is checked on the devbox; execution remains on the testing VM/CI.

`StorageBenchmarkCleanupIsolationSafetyTest` crosses independent cache-clear,
inode-read and unlink exceptions/errors in two retained runs with each run's job
fault. It checks per-run cleanup-fault precedence, both retained reservations and
exact inode-checked retry traces in either callback order, including repeated
invocations. The matrix also injects each exception/error into the first retained
callback in either order, checking exact throwable identity, the stopped operation
trace and both untouched reservations before clearing the fault and retrying.
The no-fault callback path remains covered. All filesystem operations and callback
registration are intercepted.
Runtime behavior, runtime LOC and runtime concepts are unchanged; devbox checks
changed-file PHP syntax, with execution left to the testing VM/CI (ADR 0189).
