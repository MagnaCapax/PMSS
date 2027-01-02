# Refactoring Guidelines

The 2027-01-02 mode-3 devbox review ranked operator libraries and entrypoints
beyond the recent-file list, then inspected statistics, torrent-client stores,
watchdogs, storage observations, installers, transfer payloads and panel delivery.
Capture checks have different contracts: SMART consumes both streams even on
nonzero status, RAID requires integer-zero status and stdout text, and filesystem
space rejects corrupt stderr as well. A common success-only capture path would
lose those distinctions. Statistics already share CLI traversal while retaining
the base class's detached-worker interface and resource run-lock lifetime.
Transfer SSH probes and rsync passes already share framing and pass selection;
panel helper extraction still requires the external delivery coordination in
[ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines; the uncertainty stop applies. Cumulative runtime LOC delta: 0;
concepts delta: 0; no behavior lock added; the simplification objective remains
unmet. Only this review record changes. Diff/whitespace review applies; test
execution remains on the testing VM/CI. Cooling-period and protected harness
files are unchanged.

The next 2027-01-01 mode-3 devbox review ranked operator libraries and commands
across the tracked tree, then inspected statistics aggregation, rTorrent config,
lifecycle entrypoints, lighttpd rendering and cgroup allocation/planning beyond
the recent-file candidates. Read-IOPS allocation already shares floor charging,
water filling and proposal generation over projection keys
([ADR 0280](adr/0280-read-iops-pool-and-projection-boundaries.md)). Its full-payload
characterization preserves numeric types, key order and independent explicit-cap
charges; algebraic similarity is insufficient to change that calculation order.
Statistics also retain distinct daily selection and inherited worker dispatch
([contracts](contracts.md#resource-statistics)). No safe, substantial net-negative
arc was established within 20 files/2,000 changed lines; the uncertainty stop
applies. Cumulative runtime LOC delta: 0; concepts delta: 0; no behavior lock added;
the simplification objective remains unmet. Only this review record changes.
Diff/whitespace review applies; test execution stays on the testing VM/CI.

The next 2027-01-01 mode-3 survey compared tracked runtime sizes and PHP symbol
references beyond the recent-file candidates, then inspected cgroup planning,
resource counters, FireQOS, iostat, account limits and config backups. The three
unreferenced application wrappers in `net/iptables.php` remain documented APIs;
[ADR 0179](adr/0179-network-setup-policy-and-acquisition-boundaries.md) explicitly
retains that shim. No internal caller is not evidence that an external API is
retired. AppProcess and ActionJs extraction still requires the external delivery
prerequisite in ADR 0022. No safe, substantial net-negative arc was established
within 20 files/2,000 changed lines; the safety-uncertainty stop applies.
Cumulative runtime LOC delta: 0; concepts delta: 0; no behavior lock added;
the simplification objective remains unmet. Only this review record changes.
Diff/whitespace review applies; test execution stays on the testing VM/CI.

The next 2027-01-01 mode-3 devbox survey ranked tracked operator PHP sizes
and reviewed reporting, network, provisioning and counter acquisition beyond
the recent-file candidates. Storage tables already share section traversal and
cell projection. Diagnostic files retain raw bytes, while command formats have
distinct exit-code, fallback and decoding contracts. Quota normalization preserves
unchanged lines; aggregate usage replaces selected columns only after successful
filesystem reports, and deadline capture discards expired output. Resource billing
requires complete IO operations, while telemetry retains partial observations.
No safe, substantial net-negative restructuring was established within 20 files
and 2,000 changed lines. The uncertainty stop applies: cumulative runtime LOC
delta 0; concepts delta 0; no behavior lock added; the objective remains unmet.
Only this review record changes; whitespace/diff review applies. Test execution
stays on the testing VM/CI; cooling-period files and the protected harness remain
unchanged.

Fifteen observation suites reuse the existing evidence runner at 31 report sites, preserving scenarios, assertions, JSON flags and test names.
Runtime LOC/behavior concepts: 0; test LOC: -3; local execution envelopes: -31. Devbox checks PHP syntax; suites stay on the testing VM/CI.

The 2027-01-01 mode-3 resurvey ranked runtime file sizes across the tracked tree
and compared 1,086 PHP/customer-command paths outside the named vendor/test
directories. Five-significant-line windows, with variable names normalized and
a 160-byte minimum, produced 16 same-tree duplicate groups after overlapping
windows were grouped by file set. Matches include loader preflights, account
process setup and small panel fragments; larger cross-tree matches include the
customer/operator qBittorrent key maps, whose delivery boundary is governed by
ADR 0016. Source review also covered network rule publication, transfer payloads,
cgroup CLI planning and sysctl tuning. These already separate acquisition,
policy and publication, with distinct fallback and ordering contracts. No safe,
substantial net-negative restructuring was established within 20 files/2,000
changed lines; the uncertainty stop applies. Runtime LOC delta: 0; concepts
delta: 0; no behavior lock added; the simplification objective remains unmet.
Only this review record changed. Diff/whitespace review applies; test execution
remains on the testing VM/CI. Cooling-period and protected harness files are unchanged.

Snapshot stream-lifetime suites arm later setup, collection, flush and close
boundaries after retirement, covering both lock-availability paths and both
throwable families. They check exact fault identity, event prefixes, binary bytes,
zero leaked streams, umask restoration and fresh-call recovery. Live flush faults
also cover later close-fault precedence; successful callback-owned closure skips
pending flush faults. Runtime LOC and behavior concepts deltas: 0. Existing test
names, runtime code, cooling-period files and the protected harness are unchanged.
Devbox verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

The next 2026-12-31 mode-3 review ranked tracked operator PHP, customer commands
and first-party panel files beyond recent commits. Service-port allocation already
shares assignment transactions and reservation scans. Preferred-port replacement
reacquires the lock and rereads the assignment; a rejected replacement retains
the existing reservation. Legacy rTorrent reconciliation combines stored and
configured ownership but refuses uncertain ownership before removing markers
([ADR 0081](adr/0081-stop-reserving-rtorrent-dht-and-listen-ports.md)).
Startup recovery distinguishes a failed launcher, an unseen process and an
observed process that did not survive; only the last advances custom-config
quarantine. These inspected boundaries did not establish a safe, substantial
net-negative restructuring within 20 files/2,000 changed lines. The uncertainty
stop applies: cumulative runtime LOC delta 0; concepts delta 0; no behavior lock
added; the simplification objective remains unmet. This review changes only
documentation; diff/whitespace checks apply, with test execution left to CI/the
testing VM. Cooling-period files and the protected harness remain unchanged.

The 2026-12-31 mode-3 devbox review ranked tracked operator PHP and customer
commands beyond the recent-file list, then inspected configuration generation,
media-stack boot planning, AI installers and torrent-client store convergence.
Proxy selection retains native, Docker, idle-socket and absent-route outcomes;
store fallback repairs unavailable store selections while preserving custom builds.
`userShowLimits` keeps section-local helper checks and discards partial sections
on failure; its optional read-limit history preserves previously collected I/O
metrics (see [the collection contract](contracts.md#resource-statistics)).
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines, so the uncertainty stop applies. Cumulative runtime LOC delta: 0;
concepts delta: 0; no behavior lock added; the simplification objective remains
unmet. Only this review record changed. Whitespace/diff review applies; no PHP,
shell or symbols changed, and test execution remains on the testing VM/CI.

Five observation suites share row execution through the existing evidence trait.
Private builders return source; scenarios, assertions and child scope stay local.
Runtime LOC/concepts: 0; test/support LOC: -6; execution wrappers: -4.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

The next 2026-12-31 mode-3 review ranked operator libraries and customer commands
across the tree, then inspected statistics, quota snapshots, cgroup planning,
systemd publication, iostat, RAID checks and session rewriting. Resource log reads
bound tail execution and validate paths/counts; traffic reads retain a separate
legacy tail contract. Resource daily buckets omit the first observed day, while
traffic daily buckets use the month threshold. The shared processor also retains
the public detached-worker contract described in [the statistics contracts](contracts.md#resource-statistics).
These inspected paths did not establish a safe, substantial net-negative arc
within 20 files/2,000 changed lines. The uncertainty stop applies: cumulative
runtime LOC delta 0; concepts delta 0; no behavior lock added; the objective remains
unmet. Only this review record changed. Diff/whitespace checks apply; tests remain
on the testing VM/CI, and cooling-period files and protected harness paths stay unchanged.

Three root-cleanup and two fork-diagnostic suites return fixture source separately
from execution, replacing five custom execution wrappers with the existing case,
observation and text-container runners at ten sites. Seven redundant includes are
removed; catalogs, child source, assertions, test names and cleanup order remain.
Cumulative runtime LOC delta: 0; test PHP delta: -14; local execution concepts
delta: -5; runtime behavior concepts delta: 0. Devbox checks changed-file PHP syntax;
execution stays on the testing VM/CI. Cooling files and the harness stay unchanged.

Three filesystem suites pair unusable paths and malformed early probes with pending
exceptions and errors. Directory creation and file-path predicates check exact
first-fault identity and event prefixes with later probes armed; directory scans
also verify a fresh successful observation after a fault. Existing test names and
runtime behavior remain intact. Cumulative runtime LOC delta: 0; runtime concepts
delta: 0. Devbox verification checks changed-file PHP syntax; execution stays on
the testing VM/CI. Cooling-period files and the protected harness remain unchanged.

Five metric, size, tail and device suites reuse the case-row runner at eight sites.
Case order, trap ownership, assertions and test names remain. Runtime LOC and behavior
concepts deltas: 0; test PHP delta: -8; local execution envelopes: -8. Devbox checks
changed-file PHP syntax; test execution stays on the testing VM/CI.

Lock-descriptor input and metadata suites pair refused directory/handle evidence
with pending probe exceptions and errors. Live probe faults also cover discovery
after earlier descriptor matches, checking exact throwable identity, unchanged
exports, event prefixes and caller-owned streams. All observations are intercepted;
runtime LOC and concepts deltas are 0, with no runtime behavior change. Devbox
verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

The mounted-device and member-device benchmark dispatch suites cross each initial
exception or error with absent, exception and error faults at all later boundaries.
They retain exact throwable identity, completed output and event prefixes, covering
the fio path and dd fallback without executing commands or writing reports.
Runtime LOC delta: 0; runtime concepts delta: 0. Existing test names and runtime
behavior stay intact; devbox checks changed-file PHP syntax, with execution left
to the testing VM/CI (ADRs 0178 and 0189).

Eight cgroup, benchmark, storage-health, status and traffic-ring suites reuse
`testing/inputFixture.php`'s `pmssTestingFieldMutations()` at ten mutation sites.
Single-field calls preserve value-first traversal and missing-field interleaving;
child assignments still publish matcher captures through `$GLOBALS`. Cases,
assertions and test names remain intact. Runtime LOC and behavior concepts deltas:
0; test PHP delta: -8; duplicated mutation builders: -10. Devbox checks changed-file
PHP syntax; execution stays on the testing VM/CI. Protected and cooling files stay intact.

Five marker, profiling, device and latency suites reuse report-builder row
initialization, removing three local JSON envelopes and two redundant initializers.
Runtime LOC and behavior concepts deltas: 0; test PHP delta: -6. Cases, assertions,
test names and cleanup order stay intact; devbox checks syntax, CI runs the tests.

Five availability, ioping, lock-name, device and home-array suites reuse the
case-row runner for four more catalogs and fold a lock-case preamble into its
scenario. Child tuple assignments still publish shim globals at top level;
cases, expected results, warning policy, cleanup and test names remain intact.
Runtime LOC delta: 0; test PHP delta: -9; behavior concepts delta: 0;
duplicated loop envelopes: -4; source assembly boundaries: -1.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Five text, quota, relaunch and publication suites use `CaseRowsTestCase` at seven
case-execution sites, removing five redundant dependency declarations. Case bodies
remain at child top level; assertions, test names and cleanup order stay intact.
Runtime LOC and behavior concepts deltas: 0; test LOC delta: -9; local assembly
sites delta: -7. Devbox checks changed-file PHP syntax; tests stay on the testing VM/CI.

Five reader, cleanup, benchmark and RAID suites share accumulator initialization
and JSON reporting through the existing report builders at eight sites. Cases,
assertions, test names and report-before-close ordering remain intact. Runtime LOC
delta: 0; test PHP delta: -16; duplicate assembly sites: -8; behavior concepts: 0.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Five logging, watchdog, Docker-stop, discovery and ruTorrent row fixtures fold
independent setup into their existing row assembler, removing five source-string
boundaries. Cases, assertions, cleanup and test names stay intact. Runtime LOC
delta: 0; test PHP delta: -10; behavior concepts delta: 0; assembly boundaries
delta: -5. Devbox checks changed-file PHP syntax; tests stay on the testing VM/CI.

Eight probe, parser and watchdog suites fold fixture setup into their existing
row scenarios, removing eight source-concatenation boundaries. Cases, assertions,
cleanup and test names stay intact; empty rows initialize before independent setup.
Runtime LOC delta: 0; test PHP delta: -12; behavior concepts delta: 0.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Nine capture/reader suites fold nineteen fixture preambles into their existing
row/boolean scenario assemblers, removing newline-only source boundaries. Empty
accumulators initialize before independent input construction; setup still precedes
every observation. Cases, assertions, cleanup and test names remain unchanged.
Runtime LOC delta: 0; test PHP delta: -38; behavior concepts delta: 0; source
assembly boundaries delta: -19. Devbox checks changed-file PHP syntax; execution
stays on the testing VM/CI. Shared helpers, cooling files and the harness are unchanged.

Six ruTorrent delivery suites share `testing/RutorrentMaintenanceTestCase.php`
for temporary account files, maintained browser scripts, missing/link/custom
guards and repeat-write callbacks. Expected bytes and browser/RPC assertions
remain in each suite; the existing file-mode helper still checks bytes, inode
and optional permissions around the second pass. All test names are retained.
Runtime LOC and behavior concepts deltas are zero; fourteen local maintenance
callbacks become two shared callbacks. Devbox checks PHP syntax only; execution
stays on the testing VM/CI. Cooling-period and protected harness files are untouched.

The 2026-12-29 mode-3 devbox survey ranked tracked runtime PHP sizes across
operator and customer trees, then reviewed older reporting, statistics,
configuration and lifecycle modules beyond the supplied recent-file list.
Traffic reporting derives summaries before sorting to preserve floating-point
addition order and counts distinct accounts separately from per-row limit
counts. Resource accumulation already shares rolling-window and daily-bucket
projection. Cgroup input, profiles and application already consume one plan;
repeated IO flags retain their property-group order. rTorrent configuration
already separates acquisition, rendering, reservation and guarded writes, with
shared migration IO but different exact-line/newline repair contracts. Customer
backup publication already shares its archive lifecycle while retaining
exclusive scheduled creation and the pre-restore snapshot policy. These reviews
did not establish a safe, substantial net-negative restructuring within
20 files/2,000 changed lines, so the safety-uncertainty stop applies. Cumulative
runtime LOC delta: 0; concepts delta: 0; no behavior lock added; the requested
simplification remains unmet. This record changes documentation only; cooling
files and the protected harness remain unchanged. Verification is diff/whitespace
review; no PHP/shell files or symbols changed. Tests remain on the testing VM/CI.

The next 2026-12-28 mode-3 audit surveyed tracked runtime sizes and compared
six significant lines at a time across PHP and customer commands, normalizing
variable names while excluding selected bundled and testing trees. Source review
covered network rules, diagnostic acquisition, cgroup planning/allocation,
resource payloads/aggregation, rTorrent configuration and provisioning runtime.
Both atomic iptables facades already share `networkIptablesRuleSetsApply()`;
resource window/day totals already share accumulation and projection. Matching
customer/operator qBittorrent blocks remain separated by ADR 0016. These findings
do not establish a safe, substantial net-negative arc within 20 files/2,000
changed lines, so the uncertainty stop applies. Cumulative runtime LOC delta: 0;
concepts delta: 0; no behavior lock added; simplification remains unmet. This
audit note changes documentation only; diff/whitespace review applies, with
execution left to CI/the testing VM.

The 2026-12-28 mode-3 follow-up ranked tracked runtime files across the tree,
including customer commands and older operator libraries beyond recent commits.
Statistics dispatch retains directly tested detached-worker APIs even though the
shipped traffic/resource processors run inline. Direct IOPS and bandwidth writes
retain different read-failure, convergence and clear policies. Reconfiguration
also has a source-sensitive swap-order test in the cooling-period
`cgroupMemswLimitTest.php`; moving that wiring would require a prohibited test
edit in this run. No safe, substantial net-negative arc was established in the
inspected targets, so the uncertainty stop applies. Runtime LOC delta: 0;
concepts delta: 0; no behavior lock added; the simplification objective remains
unmet. Only this record changes; whitespace/diff review applies, with test
execution left to the testing VM/CI.

A further mode-3 devbox survey inspected resource acquisition, rTorrent config,
iostat collection, account-integrity reporting, transfer codecs and storage
reporting, then returned to the larger customer-panel candidates. The 798-line
`userMediaStackPanel.php` still has a two-file delivery readback in
`update/users/panelCompatibility.php`. Extracting required siblings needs
external retrieval allowlisting and dependency-before-caller delivery, as
documented in [the delivery contract](contracts.md) and ADR 0322.
That prerequisite triggers the architectural stop; no runtime extraction or
behavior lock was added. Cumulative runtime LOC delta: 0; concepts delta: 0;
the simplification objective remains unmet. Only this record changed; whitespace
review applies, and tests remain on the testing VM/CI.

`RuntimeFileReadMetadataSafetyTest` combines malformed read results with successful,
failed and throwing closure for both read policies. It checks cleared metadata,
exact cleanup throwable identity, released acquired streams, and untouched borrowed
streams and conversion hooks. All filesystem boundaries remain intercepted.
Runtime LOC delta: 0; runtime concepts delta: 0. Devbox verification checks
changed-file PHP syntax; execution stays on the testing VM/CI.

Five reader suites use the shared JSON runner and consume single-use expectation
values directly. One duplicate decoder and five local bindings are removed;
cases, test names and array-result validation remain. Runtime LOC delta: 0;
test LOC delta: -12; concepts delta: -6. Execution stays on the testing VM/CI.

The 2026-12-22 mode-3 survey ranked tracked runtime PHP sizes beyond the supplied
candidates and inspected statistics, collectors, installers, configuration and
customer-panel helpers. The panel action body must remain in its healed part:
extracting required siblings needs external heal/sync-list changes and verified
delivery first (`docs/contracts.md`, Customer Whole-Account Service Restart).
The skeleton inventory cannot establish that prerequisite. The architectural
stop applies; no runtime restructuring or behavior lock was added. Runtime LOC
delta: 0; concepts delta: 0; the simplification objective remains unmet. Only this
record changes; whitespace review applies, with tests left to the testing VM/CI.

Five logging, cgroup, rTorrent, watchdog and CA-hook fixture builders reuse the
existing namespace/setup/library assemblers. Shims, module order, native Throwable
imports and assertions remain local. Runtime LOC delta: 0; test LOC delta: -5;
duplicated builders: -5; behavior concepts delta: 0. Tests stay on the testing VM/CI.

`PrivateTempConversionCleanupSafetyTest` covers guarded file cleanup before
temporary directory creation succeeds: failed cleanup returns, probe/unlink
fault precedence, replacement paths and acquisition failures. All filesystem
boundaries are intercepted. Runtime LOC delta: 0; runtime concepts delta: 0.
Devbox verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

Five command-pipe suites inline eight single-use bindings; cases, probes and cleanup remain.
Runtime LOC delta: 0; test LOC delta: -3; staging concepts delta: -8. Tests stay on CI/the VM.

Five fork-diagnostic safety suites consume single-use observations and expected
projections directly in assertions, loops and result arrays. Fourteen local
bindings are removed; case tables, probe order, cleanup and test names remain.
Runtime LOC delta: 0; test LOC delta: -10; staging concepts delta: -14.
Devbox verification checks changed-file PHP syntax; tests stay on the testing VM/CI.

Diagnostics, repository, archive-listing, iprange and kernel-pin fixtures consume
single-use observations at their assertions. Six suites drop sixteen local
result bindings; multi-use observations and fixture/assertion tokens remain.
Runtime LOC delta: 0; test LOC delta: -11; staging concepts delta: -16.
Changed-file PHP syntax and static inline-expansion checks pass; test execution
stays on the testing VM/CI.

Cleanup, package-phase, web-recovery and logrotate observations now reach their
assertions directly across five suites; logrotate reuses the existing JSON runner.
Scenarios, child source and test method names stay unchanged. Runtime LOC delta: 0;
test LOC delta: -7; staging concepts delta: -10. Test execution stays on the VM/CI.

The whole-tree DRY inventory compared 2,577 source files across 5,657 tracked paths
outside selected bundled trees. Six cleanup, recovery, Docker, trust-bundle and
watchdog suites now reuse the existing observation-row assembler for twelve
envelopes. Static expansion preserves source tokens after accumulator renaming
and concatenation normalization; scenarios, assertions and shim scope stay local.
Runtime LOC delta: 0; test LOC delta: -13; behavior concepts delta: 0; duplicated
envelope builders: -12. Shared helpers, protected harness and cooling files stay
unchanged. Changed-file PHP syntax passes; execution stays on the testing VM/CI.

Network, Arr, rTorrent, file-manager and scratch fixtures compose child source at
its consumer, removing eight source buffers and one case-table alias. Runtime LOC
delta: 0; test LOC delta: -4; assembly concepts delta: -9. Tests stay on CI/the VM.

Deluge throttle, nginx setup, session-reset, tracker-route and watchdog fixtures
assemble source directly at its consumer; JSONL stall cases reuse the existing
row assembler. Child code, setup order and assertions retain their contracts.
Runtime LOC delta: 0; test LOC delta: -8; assembly concepts delta: -6 (five
buffers, one envelope). Devbox checks changed-file PHP syntax; test execution
remains on the testing VM/CI.

The next 2026-12-20 mode-3 survey ranked tracked runtime PHP sizes beyond the
recent-file candidates and inspected customer statistics rendering, account
limits, operator status, resource/traffic processors and transfer categories.
`systemStatus.php` already collects component and system probe views through
`pmssStatusChecks()`. In `etc/skel/bin/userShowLimits`, each section builder has
its own captured inputs; a throwable discards that section's accumulated metrics
while later sections continue. Moving those builders to includes alone would
not remove an execution concept and would need to preserve their scope and
failure isolation (ADR 0098). Customer charts already share dataset normalization
and rendering in `statsCharts.php`. No safe, substantial net-negative arc was
established within 20 files/2,000 changed lines, so the uncertainty stop applies.
Cumulative runtime LOC delta: 0; concepts delta: 0; no behavior lock added;
the simplification objective remains unmet. This documentation-only record
leaves runtime, tests, cooling-period and protected harness files unchanged.
Verification is diff/whitespace review; no PHP/shell files or deleted symbols
require checks. Test execution remains on the testing VM/CI.

The 2026-12-20 mode-3 survey used the tracked runtime size inventory to look
beyond recent commits, then inspected older rendering, statistics, network,
configuration and port-allocation modules. In `portManager/selection.php`, a
preferred-port request first calls assignment, then deliberately reacquires the
lock and rereads the reservation before replacing it. The two scans have
different failure outcomes: initial assignment reports a status; a rejected
replacement retains the current port. `assignment.php` already shares their
lock lifetime. Removing the second transaction would change that observation
sequence rather than merely decompose it. The catalog's generated-source
contract also rules out treating its expanded static records as removable
execution concepts (ADR 0174 and `docs/contracts.md`). No safe, substantial
net-negative arc was established within 20 files/2,000 changed lines; the
uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0; no behavior
lock added; the simplification objective remains unmet. This record changes
documentation only; runtime, tests, cooling-period and protected harness files
remain unchanged. Diff/whitespace review applies; test execution stays on the
testing VM/CI.

The follow-up 2026-12-19 mode-3 survey compared normalized function bodies in
tracked PHP under `scripts/lib` and `etc/skel/www`, excluding selected vendor
and test trees. Five matching function shapes were customer/operator
qBittorrent pairs; ADR 0016 forbids resolving them through customer imports
from `/scripts`. Matching token shapes alone do not prove equivalent behavior.
Installer review found shared AI launcher/publication helpers and pinned remote
artifact flows already in use. Service-port allocation already shares locked
assignment transactions; its CLI deliberately audits allocation after unlock
and release under lock. No safe, substantial net-negative arc was established
within 20 files/2,000 changed lines, so the uncertainty stop applies. Cumulative
runtime LOC delta: 0; concepts delta: 0; no behavior lock added; the objective
remains unmet. This documentation-only record leaves runtime, tests, cooling
files and the protected harness unchanged. Verification is diff/whitespace
review; no changed PHP/shell files or deleted symbols require checks.
Test execution remains on the testing VM/CI.

The next 2026-12-19 mode-3 survey inspected older quota, statistics, MOTD,
installer, network, cgroup and web-config owners alongside the supplied
candidates. Quota acquisition retains two contracts:
`quota/commands.php` joins stdout and stderr and treats only exit zero as success;
`quota/snapshotReport.php` preserves report exit codes, drops expired output,
rejects NUL-bearing output and returns trimmed lines. The snapshot refresh
accepts exit one with a recognized quota header and stops its sweep on timeout.
Combining these result paths requires preserving those distinctions.

A static comparison of five significant lines in two-level operator-library
paths found two repeated blocks of at least 180 characters: stderr excerpt
cleanup in account-path/stage publication and account identity setup in two
qBittorrent helpers. These limited fingerprints do not establish an equivalent
shared lifecycle or exclude duplication elsewhere. No safe, substantial
net-negative arc was established within 20 files/2,000 changed lines; the
uncertainty stop applies. Cumulative runtime LOC delta: 0; concepts delta: 0;
no behavior lock added; the simplification objective remains unmet. This record
changes documentation only. Runtime, tests, cooling-period and protected harness
files are unchanged. Diff/whitespace review applies; no PHP/shell syntax checks
or deleted-symbol searches apply. Test execution stays on the testing VM/CI.

The 2026-12-19 mode-3 runtime survey also checked older resource acquisition,
aggregation, host-statistics parsing, diagnostic collection and web-config
generation alongside the supplied candidates. Resource window/day aggregation
already shares its sum/average calculation; SMART/NVMe parsing already shares
counter extraction and finding rules; diagnostic acquisition already uses one
recursive spec traversal. The LinuxServer.io builder's expanded rows and exported
source fields serve distinct interfaces: the exported snapshot must load without
panel dependencies (`appsCatalogCharacterizationTest.php`). A static scan of
operator libraries found only three repeated four-statement windows of at least
180 characters, including overlapping account-identity setup and shared imports;
this is an exact-text observation, not proof that architectural duplication is
absent. No safe, substantial arc was established within 20 files/2,000 changed
lines, so the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0;
no new behavior lock was added, and the simplification objective remains unmet.
Only this survey record changed; no PHP/shell syntax checks or deleted-symbol
searches are applicable. Test execution remains on the testing VM/CI.

The whole-tree DRY inventory examined 5,633 tracked paths and compared 2,527
PHP, shell, JavaScript, CSS and PHP-bearing/shebang sources outside selected
bundled trees.
Six generated text-container callbacks across five suites now share the existing
`TextContainerTestCase` assembler, including child-side text expressions and
captures combined with later results. Scenario bodies, text expressions, capture
lists and test method names pass static preservation checks; shared row setup
precedes callback-local setup. Production runtime LOC delta: 0; test/support PHP
delta: -1; behavior concepts delta: 0; duplicated capture builders: -6.
Protected harness and cooling-period files are unchanged. Changed-file PHP syntax
checks run here; execution remains on the testing VM/CI.

Seven acquisition, metadata, convergence and account-effect suites reuse
`FunctionObservationTestCase::pmssObservationRowsSource()` for nine more row/JSON
envelopes. Static expansion reconstructs the original sources after removing the
added imports and rejoining one initialization line. Scenarios, shim globals,
fault identity, cleanup and assertions stay local. Runtime LOC delta: 0; test LOC
delta: -11; behavior concepts delta: 0; duplicated envelope sites: -9. The helper,
protected harness and cooling-period files are unchanged. Changed-file PHP syntax
checks pass; test execution stays on the testing VM/CI.

Five journal, media-discovery, process-discovery, ioping and mount-identity suites
reuse `FunctionObservationTestCase::pmssObservationRowsSource()` for fifteen more
row/JSON envelopes. Setup order, top-level shim inputs, cleanup and assertions
remain local; ioping's fractional JSON output keeps its specialized envelope.
Source-only reconstruction preserves the original PHP tokens and literal bodies
after expanding the helper and rejoining setup strings. Runtime LOC delta: 0;
test LOC delta: -21; behavior concepts delta: 0; duplicated envelope sites: -15.
The helper, protected harness and cooling-period files are unchanged. Devbox
verification checks changed-file PHP syntax; tests remain on the testing VM/CI.

The next 2026-12-18 DRY inventory examined 5,624 tracked paths and compared
2,560 first-party source files, including extensionless commands, JavaScript and
shell sources. Fifteen runtime matcher, capture, diagnostic and command-pipe
suites reuse `FunctionObservationTestCase::pmssObservationRowsSource()` for
34 more row-collection/JSON envelopes. Setup prefixes retain their original
position; specialized result projections and JSON flags stay local. Source-only
reconstruction matches all fifteen original files byte-for-byte after expanding
the helper and removing its added import. Runtime LOC delta: 0; test LOC delta:
-37; behavior concepts delta: 0; duplicated envelope sites: -34. The shared
helper, protected harness and cooling-period files are unchanged. Devbox checks
changed-file PHP syntax; test execution remains on the testing VM/CI.

The whole-tree DRY scan on 2026-12-18 inventoried 5,622 tracked paths and
compared 2,529 source files, including extensionless commands. Fifteen filesystem
observation suites now share `FunctionObservationTestCase::pmssObservationRowsSource()`
for 47 row-collection/JSON envelopes. The existing stateless method is public and
static so other fixture bases can reuse it without changing their inheritance.
Each migrated child source reconstructs byte-for-byte from its original envelope;
scenarios, shims, assertions, cleanup and top-level globals retain their scope.
Production runtime LOC delta: 0; test/support LOC delta: -79; behavior concepts
delta: 0; duplicated envelope sites: -47. Protected harness and cooling-period
files are unchanged. Devbox checks changed-file PHP syntax and source preservation;
test execution remains on the testing VM/CI.

Cron lock acquisition transfers only live streams, including when a watchdog
supplies the acquisition callback. Invalid results retain the existing skip
callback, message and exit policy without converting or closing unrelated
resources. PID recording requires a positive native integer before entering the
payload writer, preserving the previous bytes and offset when lookup is unusable.
Valid stream ownership and decimal PID payloads remain unchanged (ADR 0049).
`RuntimeLockResultSafetyTest` exercises both boundaries using intercepted
acquisition and memory streams. Tests run on the testing VM/CI; devbox checks
changed-file PHP syntax only.

Systemd duration decoding requires the extracted row count to match the reported
match count and each magnitude to be finite and non-negative before summing.
Incomplete captures and malformed magnitudes retain the existing unavailable
`null` duration and CPU-quota results. Native units, sums, rounding and matcher
throwables retain their behavior. `SystemdPropertyDecodedCaptureSafetyTest`
covers both decoding paths without querying the host. Runtime LOC delta: 0;
concepts delta: 0 (existing extraction guards strengthened). Tests remain on the
testing VM/CI; devbox verification checks changed-file PHP syntax only.

The whole-tree DRY scan at `b385da4db` inventoried 5,611 tracked paths and
compared 2,526 source paths. Fifteen cleanup and completion suites now reuse
`testing/outputFixture.php`'s existing `pmssTestingCaseRowsSource()` for case
serialization, top-level iteration and JSON output. Tuple destructuring stays
before each scenario so namespace shims retain their global inputs; four result
accumulators use the shared row name. Case catalogs, shims, nested fault loops,
resource observations and assertions remain local. Runtime LOC delta: 0;
test LOC delta: -20; behavior concepts delta: 0; duplicated case envelopes: -15.
The helper, protected harness and cooling-period files are unchanged. Tests run
on the testing VM/CI; devbox verification checks changed-file PHP syntax only.

Eight more stream-acquisition and cleanup suites reuse the existing case-row
and reflected-observation row emitters. Scenarios, shims, assertions and cleanup
remain local; child accumulators use the shared row name. Runtime LOC delta: 0;
test LOC delta: -16; duplicated envelope sites: -8; behavior concepts delta: 0.
Protected harness and cooling-period files remain unchanged. Devbox verification
is changed-file PHP syntax; test execution stays on the testing VM/CI.

Phase-2 orchestration is divided into lock, preflight/package, host-policy,
service, application, account and finalization parts under `scripts/lib/update/step2*.php`.
The public entrypoint retains dependency loading, recovery registration and lock
ownership; ordered includes retain its variable scope and shutdown references.
The two inventoried account-path operations retain their entrypoint ownership,
including the web-stack helper; no policy inventory exceptions are added.
Three completion-result failure dispatches share the existing classification
policy through one helper. Installer filtering no longer caches its single-use
basename. Runtime physical LOC delta: -4; independent result dispatch paths:
3 → 1; derived installer bindings: 1 → 0 (concepts delta: -3).
The flow fixture expands includes for execution, and runs the real package phase
and failure classifier with host effects intercepted. Behavior locks check exact
failure events, strict ownership success, benchmark casts, installer ordering,
cron recovery, quota ordering, final BFQ restoration and permission outcomes.
Tests run on the testing VM/CI; devbox checks changed-file PHP syntax only.

Hostname validation in `runtime/filesystemHost.php` requires the IPv4 filter to
return the exact input string before accepting its match. Malformed observations
return the existing `false` result before DNS matching; native IPv4 allowance,
DNS grammar, probe order and observation throwables remain unchanged (ADR 0167).
`RuntimeHostnameMatcherSafetyTest` covers malformed filter results alongside its
existing native-result and fault scenarios without host access. Tests run on the
testing machine; devbox verification checks changed-file PHP syntax only.

The 2026-12-17 DRY scan inventoried 5,593 tracked paths and compared 2,532
first-party source paths, including extensionless commands. Thirteen runtime,
cgroup and storage observation suites now reuse `TextContainerTestCase` for
fourteen more callback/JSON envelopes. An optional list retains each callback's
captured variable spellings; setup order, callback bodies, text inputs and
assertions stay local. Runtime LOC delta: 0; test/support LOC delta: -30;
behavior concepts delta: 0; duplicated envelope implementations: -14.
Tests run on the testing VM/CI; devbox verification checks changed-file PHP syntax
and source preservation. Protected harness and cooling-period files are unchanged.

Fork-failure memory and cgroup-event diagnostics require an array capture row
and a native string counter even after successful matching. Missing or malformed
captures omit only the affected field before offset access, decimal parsing or
concatenation. Valid counters, diagnostic bytes, field order and matcher throwable
identity remain unchanged (ADR 0220). `RuntimeForkDiagnosticsMatcherSafetyTest`
covers capture shapes, conversion hooks and borrowed streams without host probes.
Tests run on the testing machine; devbox checks changed-file PHP syntax only.

The next mode-3 devbox survey ranked tracked runtime PHP sizes beyond the
recent-file candidates and inspected statistics processing/reporting, MOTD,
web configuration and account resource configuration. The resource accumulator
already shares its sum/average projection between window and daily buckets.
`userConfigResourceSpecs.php` already owns the ordered resource catalog used
for persisted-field selection, positional arguments and cgroup flags; moving
those projections alone would retain their concepts. Traffic log acquisition
and resource log acquisition retain different bounds and command-failure
semantics, while statistics dispatch retains its documented detached interface
(`docs/contracts.md`, Resource Statistics). This survey established no safe,
substantial net-negative arc within 20 files/2,000 changed lines, so the
uncertainty stop applies. Cumulative runtime LOC delta: 0; concepts delta: 0;
no behavior lock added; the simplification objective remains unmet. Only this
survey record changed. Diff/whitespace review applies; no PHP/shell files or
symbols changed. Test execution stays on the testing VM/CI; cooling-period and
protected harness files remain unchanged.

Log-directory preparation in `log/append.php` requires native `true` from an
existing-directory probe, recursive creation or the concurrent-creation recheck.
Unknown truthy observations retain the existing `false`/`create` failure path
unless a later native success establishes the directory. Native boolean results,
short-circuit order, current-directory handling, path-policy arguments, requested
mode and throwable propagation retain their behavior (ADR 0266).
`LogDirectoryEvidenceSafetyTest` intercepts every filesystem boundary and checks
results, diagnostics and effects without creating directories. Runtime physical
LOC delta: +2; public behavior concepts delta: 0. Devbox checks changed-file PHP
syntax; test execution remains on the testing VM/CI.

The 2026-12-14 mode-3 survey inspected older installer, status, resource,
configuration and customer-panel sources beyond the recent-file candidates.
The selected 767-line `etc/skel/www/userMediaStackPanel.php` decomposition
stopped at the existing delivery boundary before implementation. The current
cooling list does not freeze `scripts/lib/update/users/filesystem.php`; changing
that explicit inventory alone would still leave the external delivery prerequisite
unresolved. The readback in `scripts/lib/update/users/panelCompatibility.php`
checks exactly `mediaStack.php` and `userMediaStackPanel.php`, not extracted
siblings. No `retrieve.php`, `version.php` or `guiFrames.php` source is present
in this checkout to establish the external delivery changes.
[The delivery contract](contracts.md) and
[ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md) also require
external retrieval allowlisting and dependency-before-caller delivery under
ADR 0022. The architectural stop applies; no runtime split or behavior lock was
added. Cumulative runtime LOC delta: 0; concepts delta: 0; the net-negative
objective remains unmet. Only this record changed; protected and cooling-period
files remain untouched. Documentation diff/whitespace review applies; no PHP,
shell or symbols changed, and test execution remains on the testing VM/CI.

Fourteen observation suites share `InputObservationTestCase::pmssObservationLibraryFixture()`
for ordered namespace imports, caller-owned setup and isolated library loading.
The warning-promoting observation helpers delegate to that same assembly; callers
with different warning policies retain their exact handler and dependency order.
Scenario catalogs, shims, imports, module order and assertions stay with each suite.
Production runtime LOC delta: 0; test-support delta: +8; test delta: -31;
combined PHP delta: -23. Behavior concepts delta: 0; assembly implementations: 15 → 1.
Tests run on the testing VM/CI; devbox checks changed-file PHP syntax and source
preservation. The protected harness and cooling-period files are unchanged.

Seventeen more input-observation suites use the existing `TextContainerTestCase`
for nineteen text-container callback and JSON envelopes. Scenario bodies, input
matrices, assertions and library setup remain local; callbacks without stream
checks simply leave the shared callback's stream argument unused. Production
runtime LOC delta: 0; test LOC delta: -38; behavior concepts delta: 0;
duplicated envelope sites: -19. Tests run on the testing VM/CI; devbox checks
changed-file PHP syntax and source preservation only.

Five more hostname, fork-entry, resource-reader, resource-directory and log-identity
fixtures reuse this assembler with the same import lists and warning timing.
Their embedded PHP, scenario catalogs and assertions are unchanged. This pass:
runtime LOC delta 0; test LOC delta -6; duplicated assembly sites -5; behavior
concepts delta 0. Tests remain on the testing VM/CI.

`scripts/startRtorrent` retains argument validation, prerequisite checks and the
account start-lock lifetime. Its ordered `rtorrent/startLaunch.php`,
`startPreflight.php` and `startRecovery.php` parts own command/stability helpers,
prelaunch readiness, and startup diagnostics/config recovery. The phase includes
execute in the entrypoint's existing scope; no alternate entrypoint or mode is
introduced. One process gate handles rTorrent then executor discovery, retaining
running-process precedence over probe errors, exact diagnostics and skip/failure
statuses. Snapshot acquisition uses `rtorrentProcessPsOutput()` without adopting
the different formatting/failure-warning contract of `rtorrentProcessSnapshot()`.
The redundant `rtorrentexecute` substring test is covered by the broader existing
`rtorrent` match. ADRs 0086 and 0219 still govern lock and quarantine policy.
`RtorrentStartPreflightCharacterizationTest`, `RtorrentStartRecoveryCharacterizationTest`
and the existing launch-failure tests share a memory-only fixture covering probe
order/statuses, snapshot bytes, marker order, quarantine refusal, executor
retirement, retry backoff and failed/stable/unstable retries. No real process is
started or signalled by that fixture. Runtime physical LOC delta: -3; concepts
delta: -2 (one duplicated process gate and one private ps capture removed).
Tests run on the testing VM/CI; devbox verification is changed-file PHP syntax
and source-reference review only.

Command output mirroring in `runtime/commandPipes.php` checks the borrowed console
sink before output, between output and flushing, and after flushing. Retired sinks,
incomplete stderr writes and non-native flush success use the existing stream-failure
result: retain captured bytes and tail limits, append the optional diagnostic once,
and leave `timed_out` false. Successful stdout echo, stderr writes, flush order and
disabled mirroring retain their behavior and caller ownership (ADR 0220).
`RuntimeCommandMirrorSafetyTest` intercepts console operations and uses memory pipes
to cover failure results, retirement, throwable identity and successful binary output.
Tests run on the testing machine; devbox checks changed-file PHP syntax only.

Restart audit writes in `scripts/lib/user/restartLog.php` recheck stream lifetime
after metadata, permission and output callbacks. Retirement retains the existing
`false` failure result and skips later operations; cleanup never closes an
already-retired stream or masks its original exception or error. Successful
existing/new logs retain JSON bytes, creation-only permission work and operation
order (ADR 0086). `RestartUserLogLifetimeSafetyTest` covers each boundary with
memory streams; tests run on the testing machine, with changed-file PHP lint here.

Temporary command deadlines require native `true` from `putenv()` before invoking
the callback. A failed installation raises `RuntimeException` without dispatching
work; a failed restoration cannot report a successful callback result. Callback
throwables retain their identity when restoration returns failure, and thrown
environment faults retain the existing finally precedence. Successful writes keep
argument forwarding, callback results and exact unset/empty/prior-value restoration
unchanged (ADR 0273). `RuntimeCommandTimeoutEnvironmentSafetyTest` intercepts all
environment operations without launching commands or changing process state.
Tests run on the testing machine; devbox checks changed-file PHP syntax only.

Colon-record lookup in `runtime/filesystemRead.php` requires a successful
no-match from the forbidden-byte matcher before probing or reading the record
file. Matcher failure returns the existing unavailable `null` result. Successful
lookups retain selector grammar, read flags, exact-prefix selection, first-record
precedence and field bytes; observation throwables still propagate unchanged.
`RuntimeColonRecordMatcherSafetyTest` intercepts matching and file access without
host reads. Tests run on the testing machine; devbox checks changed-file PHP syntax.

Five Welcome rendering fixtures share `WelcomeViewFixture` for helper-tail
extraction, closing-tag removal and ordered imports. Each caller retains its
staging path, imports, process options and output assertions; home-view execution
also lives in the trait. Runtime code and the common harness are unchanged.
Tests run on the testing machine; devbox checks changed-file PHP syntax only.

Runtime availability, membership, TTY, quiet-systemd and lock-descriptor fixtures
load their source modules with the existing namespace loader instead of maintaining
reflection export lists or importing runtime code in the parent test process.
Child runtime dependencies, probe shims, input matrices, fault identity and
assertions stay local. Production code is unchanged; tests run on the testing
machine, with changed-file PHP syntax checks on the devbox.
Account I/O and kernel boot fixtures use this loader too; status capture keeps
its strict export and loads input helpers only in the child.

Lock descriptor discovery in `runtime/lockDescriptors.php` rechecks its borrowed
stream after directory and metadata observations. Retirement returns the existing
empty list, discarding earlier matches before export; callback throwables still
propagate unchanged. `runtime/locks.php` retains the public include and all three
descriptor helper names. Valid identity checks, sorted unique descriptors, shell
prefix bytes and caller ownership stay unchanged (ADR 0049).
`RuntimeLockFdLifetimeSafetyTest` covers each observation with memory streams;
tests run on testing machines, with changed-file PHP syntax checks on the devbox.

Terminal detection requires native boolean evidence from the selected TTY probe.
Malformed observations use the existing caller-selected unavailable fallback
without conversion hooks, stream consumption or probing the lower-priority API.
Native results, stream guards and `stream_isatty` before `posix_isatty` precedence
remain unchanged. `RuntimeTtyProbeEvidenceSafetyTest` intercepts both probes with
memory streams; tests run on testing machines, with changed-file PHP syntax
checks on the devbox.

Byte-size parsing checks the converted result after unit multiplication, so
overflow in decimal conversion or scaling uses the existing unavailable `null`
result. Finite sizes retain their unit grammar, whitespace handling, option
policy and float values, including values above the native integer range.
`RuntimeSizeInputSafetyTest` covers both overflow stages and large finite
observations without host probes. Tests run on testing machines; devbox
verification checks changed-file PHP syntax only.

RAID inventory acquisition requires a string before passing an mdstat read to
typed helpers. Non-text observations retain the empty snapshot without invoking
conversion hooks, consuming streams, parsing arrays or launching detail probes.
Valid text, read failures, NUL refusal and bitmap findings retain their contracts
(ADR 0265). `StorageHealthCaptureResultSafetyTest` covers the type boundary and
unchanged text forwarding; tests run on testing machines, with changed-file PHP
syntax checks on the devbox.

Home-array resolution requires string mount-table rows before normalization or
selection, including rows after the first `/home` entry. Canonical-path observations
must be strings without NUL bytes or the existing `false` lookup failure; malformed
observations retain the unavailable `null` result without conversion hooks or
stream consumption. Direct-md fallback, escaped spaces, first-home selection and
valid canonical paths keep their contracts. `StorageHealthHomeArrayObservationSafetyTest`
intercepts both filesystem reads; execution stays on the testing machine, with
changed-file PHP syntax checks on the devbox.

FireQOS (ADR 0366) keeps its stable public include and acquisition helpers in
`network/fireqos.php`. `fireqosRender.php` owns template projection, applied-cap
decoding and drift descriptions; `fireqosApply.php` owns publication and activation;
`fireqosReconcile.php` owns the hourly rebuild and verification previously embedded
in the traffic-limit cron. One ordered account traversal builds parent matches and
leaf classes; one ordered key union describes additions, changes and removals.
The hourly before/after observations share one decoder. Characterization locks
complete rendered bytes, replacement cascading, localnet-before-cap acquisition,
failure gates, command bytes, diagnostics and verification order. Root marker
authority, ownership checks, modes and legacy loose comparison stay unchanged.
Execution belongs on testing machines; devbox checks changed-file PHP syntax only.

The mode-3 recheck at `545cacaa0` retained the separate FireQOS convergence and
diagnostic comparisons. For an integer desired cap `25` and a string observed
cap `'25'`, `networkFireqosNeedsApply()` returns false while
`networkFireqosCapChanges()` reports `25->25`.
`NetworkFireqosReconcileCharacterizationTest::testCapDiagnosticsRetainStrictDifferencesAndNulls()`
already locks both results. Deriving either decision from the other would change
that contract; ADR 0366 explicitly preserves the distinction. The broader size
and subsystem survey established no safe, substantial net-negative arc, so the
uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no new behavior
lock added; the simplification objective remains unmet. Only this record changed;
tests remain on the testing VM/CI and no PHP/shell syntax checks apply.

FireQOS applied-cap observations require a string read and reject NUL bytes in
the whole policy before line trimming or selecting an early users group. Invalid
observations retain the existing unknown-state result both before rebuilding and
when verifying afterward. Valid policies retain first-group selection, duplicate
cap precedence, loose convergence comparison, command bytes and diagnostics.
`NetworkFireqosAppliedEvidenceSafetyTest` intercepts reads and rebuild execution;
tests run on testing machines, with changed-file PHP syntax checks on the devbox.

Traffic OUTPUT acquisition rejects NUL-containing rows and non-scalar capture
values before string coercion or MARK filtering can hide corrupt evidence.
Malformed capture containers use the same unavailable result and warning as an
empty listing, without resetting counters. Valid captures, legacy scalar/null
coercions, command order and list-failure precedence stay unchanged (ADR 0365).
`TrafficCollectionCharacterizationTest` covers these boundaries with an injected
executor; tests run on testing machines, with changed-file PHP syntax checks here.

Access-log trim completion requires a native nonnegative final pathname size.
Failed or malformed observations return `stat_failed` through the existing error
result instead of becoming a fabricated zero-byte success. Size and age selection,
valid result ordering, concurrent append sizes and earlier failure precedence stay
unchanged (ADR 0337). `LighttpdAccessLogSizeSafetyTest` intercepts filesystem calls
and uses memory streams; execution belongs on testing machines, with changed-file
PHP syntax checks on the devbox.

Saved storage benchmark reports reject empty and NUL-containing log paths before
the file probe or JSONL reader, using the existing missing-log diagnostic and exit
code. Valid paths retain their bytes, probe order, run selection and report output
(ADR 0189). `StorageBenchmarkReportPathSafetyTest` intercepts the I/O boundaries;
execution belongs on testing machines, with changed-file PHP syntax checks here.

Live-statistics tail positioning reads size from the verified open stream rather
than its pathname, which rotation may already have removed or replaced. Failed
or malformed handle metadata retains the existing `null` fallback and closes
without seeking or reading. Stable-file offsets, the 1024-byte cap, partial-line
handling and throwable cleanup remain unchanged (ADR 0126).
`LiveStatsTailRotationSafetyTest` covers removed and differently sized replacement
paths; the existing boundary and cleanup fixtures cover handle metadata and faults.
Execution stays on testing machines; devbox checks changed-file PHP syntax only.

Read-IOPS storage observations reject empty sysfs roots before probes or
name-based md/NVMe classification. NUL-containing rotational records cannot
certify a direct or backing-device class after whitespace normalization.
Unusable observations retain the existing false/null fallbacks, while valid
backing devices retain their classification and precedence (ADR 0194).
`CgroupReadIopsStorageInputSafetyTest` intercepts root probes and uses private
sysfs trees for direct, stacked and sibling-device cases. Tests run on testing
machines; devbox verification checks changed-file PHP syntax only.

Iostat sample parsing rejects NUL-containing captures before header selection or
whitespace normalization. Disk fields use the existing missing-header exception,
so supplemental probes and publication are skipped; CPU fields use their existing
nullable result instead of retaining an earlier report. Valid captures retain
column precedence, first-group selection, partial-row defaults and string bytes
(ADR 0162). `DiskIostatSampleInputSafetyTest` covers both parsers and the controller
boundary with isolated host effects. Execution stays on testing machines; devbox
verification checks changed-file PHP syntax only.

The legacy rTorrent rebuild keeps `update/apps/rtorrent.php` as its entrypoint,
target selector and pinned source recipe. `rtorrent/prerequisites.php` owns the
libcrypto preflight and failure evidence, `xmlrpc.php` owns the static-library
bootstrap, and `activation.php` owns process retirement, template refresh and
final verification. One ordered package recipe replaces separate rTorrent and
libtorrent extraction/build paths; acquisition remains rTorrent-first and builds
remain libtorrent-first. Both target versions derive from their shared legacy or
udns build family. Checksums, command bytes, output, two prerequisite probes,
early refusals and fail-soft build statuses retain their existing contracts.
`RtorrentInstaller*Test` locks these behaviors with intercepted host effects and
also supports characterizing the pre-split include. Execution stays on testing
machines; devbox verification checks changed-file PHP syntax only.

Account-home ownership-scan state and unknown-summary writers release their state
lock in `finally` after loading, merging, encoding, event append or publication
throws. The existing `homeOwnerScanState.php` include loads the bounded
`homeOwnerScanStateWrite.php` module and retains every public helper. Successful
bytes, root-only modes, write order, short-circuit refusals and return values stay
unchanged (ADR 0359). Lone throwables propagate unchanged; combined cleanup faults
follow normal `finally` precedence. `HomeOwnerScanStateCleanupSafetyTest` covers
these paths with intercepted operations and memory streams. Tests run on testing
machines; devbox verification is changed-file PHP syntax checks only.

The account realtime-I/O migration retains its public include, helper names and
checkpoint controller in `update/ioPriorityAccountDemote.php` (ADR 0352).
`ioPriorityAccountPolicy.php` owns eligibility and bounds;
`ioPriorityAccountTasks.php` owns numeric discovery and single-task commands;
`ioPriorityAccountDemoteWalk.php` owns traversal and outcome accounting. Three
task-message emission paths become one, and checkpoint decisions share the final
return. Four UID comparisons remain equivalent to checking the lowest of the
four parsed integers against the unchanged floor. Characterization locks command
bytes, numeric sorting, all UID positions, probe order, interruption boundaries,
checkpoint bytes and log order, using in-memory operations. Tests run only on
testing machines; devbox verification is changed-file PHP syntax checks.

Customer Info statistics retain their existing includes and helper names while
separating cgroup source/counter access, server text, live window projection,
live visual primitives and the memory-pressure card. Local delivery preflights
the new parts with the existing statistics group; dependencies arrive before
the updated page, and older facades retain the reload notice. One ordered row
layout replaces the pressure card's repeated markup (HTML indentation changes);
base counters and server memory fields each use one ordered projection. Resource
periods share one traversal, including the CPU month's override of saved display
text. Live rendering calculates each window summary once for all four metrics.
Characterization locks server text and probe order, cgroup precedence, base-report
fallbacks, memory-card markup/escaping and partial deliveries. Existing resource
and live-statistics cases retain numerical and chart coverage. Execution belongs
on testing machines; devbox verification is changed-file PHP syntax only.

Fio integer options reject native floats outside PHP's integer range before
quoting, output allocation or command execution, using the existing `fio failed`
result. Negating the float form of `PHP_INT_MIN` gives the exclusive upper bound;
`PHP_INT_MIN` itself remains representable. Native integers, numeric strings,
optional-null defaults and representable float truncation keep their existing handling.
`StorageBenchmarkFioFloatCastSafetyTest` covers every integer option and both
bounds through intercepted operations. Tests run on testing machines; devbox
verification remains changed-file PHP syntax checks only (ADR 0189).

SMART and NVMe snapshots reject empty, NUL-containing and option-shaped device
paths before readability, command lookup, lock preparation or command capture.
Refusals retain the SMART `device_unreadable` entry and NVMe `null` result.
Ordinary absolute and relative
paths, including `./-name`, preserve probe arguments, timeouts and payloads
(ADR 0173). `StorageHealthProbeTargetSafetyTest` intercepts acquisition boundaries
to cover refusals, forwarding and existing unavailable-device/command fallbacks.
Execution stays on testing machines; devbox checks changed-file PHP syntax only.

The shared ioping probe rejects option-shaped targets before executable lookup,
quoting, lock preparation or command capture, retaining its unavailable `null`
result. Valid absolute and relative paths, including `./-name`, keep their command
bytes, optional keep flag, per-target lock and timeout policy (ADR 0274).
`IopingTargetInputSafetyTest` intercepts acquisition operations and covers both
latency wrappers, malformed targets and ordinary path forwarding. Execution stays
on testing machines; devbox checks changed-file PHP syntax only.

Cgroup-v1 blkio source selection rejects empty or NUL-containing slice directories
before composing either counter path. Unusable directories retain the unavailable
`null` result instead of selecting working-directory files. Valid path concatenation,
custom filenames, device scoping, BFQ precedence and throttle/zero fallback stay
unchanged (ADRs 0161 and 0349). `ResourceBlkioDirectoryInputSafetyTest` intercepts
counter reads to cover refusal and selection ordering without host I/O. Execution
stays on testing machines; devbox checks changed-file PHP syntax only.

Quota filesystem reports reject empty, NUL-containing and option-shaped selectors
before caching or command capture. Header inspection rejects empty or NUL-containing
paths before file I/O, so unusable paths cannot authorize fresh-file recovery.
Both retain their existing failure shapes; valid selectors, command bytes, cached
success/failure reports and header handling stay unchanged (ADRs 0254 and 0285).
`QuotaBoundaryInputSafetyTest` covers both boundaries with intercepted operations
and memory streams. Execution stays on testing machines; devbox checks changed-file
PHP syntax only.

Account reconfiguration keeps its CLI and `userConfigRuntime.php` include while
separating validated intent/persistence, optional limit publication and service
policy (ADR 0321). The CLI retains torrent configuration and guarded restart
ordering. A single positive-port comparison replaces the one-entry port loop
and dirty flag; billing defaults share one traversal. Characterization locks
mode results, persistence/refusal traces, limit failures and command bytes.
Execution stays on testing machines; devbox checks changed-file PHP syntax only.

Cgroup-v1 blkio readers require unsigned decimal `major:minor` device fields
before adding Read/Write counters. Malformed device rows use the existing
omission result and cannot select BFQ ahead of a usable throttle source.
Valid device rows, whitespace, zero counters and overflow handling stay unchanged
(ADR 0161). `ResourceV1CounterInputSafetyTest` covers rejected device forms,
valid neighboring rows and both collector projections using private fixtures.
Execution stays on testing machines; devbox checks changed-file PHP syntax only.

Web-root recovery retains both legacy includes and all public helpers while
separating account execution, inode-checked mutations, durable migration,
misfile-copy publication and full restoration (ADR 0319). Each staged transaction
uses its publication result for one `finally` cleanup; ordinary refusals and
throwables no longer have separate removal paths. Durable migration shares one
rollback after verification or symlink failure, and full/partial reconciliation
uses one dispatch expression. Existing cleanup-fault fixtures retain their exact
traces. Added characterization locks streamed command/payload bytes, accounting,
facade loading, migration probe order, rollback and diagnostic text. Execution
stays on testing machines; devbox checks changed-file PHP syntax only.

Scheduler drift inspection rejects NUL-containing explicit sources before basename
selection and NUL-containing mount paths before implicit source lookup. Empty,
whitespace-only or NUL-containing scheduler observations retain the existing unknown
topology result, including after an earlier leaf reported drift, so unusable reads
cannot authorize a boot-tuning restart or certify BFQ health (ADR 0315). Valid
observations, whitespace normalization and explicit-source precedence stay unchanged.
`SchedulerDriftTest` covers these boundaries with private sysfs fixtures; execution
stays on testing machines, with changed-file PHP syntax checks on the devbox.
Scheduler reads also require a string before parsing or normalization. Non-text
observations retain the unknown result without conversion hooks or stream
consumption, including after a valid leaf established health or drift.
`SchedulerDriftObservationSafetyTest` intercepts topology and reads to cover this
boundary, early refusal, device filtering and unchanged valid-text selection.

Aggregate user-slice memory sizing divides before rounding and caps the watermark
operand at the percentage reserve before scaling, preserving the ADR 0296 formula
without overflowing integer intermediates. An unrepresentable MemTotal-plus-balloon
sum logs a warning and leaves the existing drop-in untouched before reading min_free
or publishing. Ordinary bounds, rounding, publication and diagnostics stay unchanged.
`SystemdSliceAggregateArithmeticSafetyTest` covers extreme counters, rounding edges
and installer ordering with in-memory probes; execution stays on testing machines,
with changed-file PHP syntax checks on the devbox.

Fork-failure diagnostics omit `/proc/meminfo` counters above `PHP_INT_MAX`
instead of rendering saturated integer casts as memory readings. The existing
checked decimal parser preserves zero, leading zeroes, representable limits,
field order and independent valid counters. `RuntimeForkDiagnosticsCounterSafetyTest`
isolates all host reads and covers each memory field; execution stays on testing
machines, with changed-file PHP syntax checks on the devbox.

Fork-failure diagnostic reads require string observations before NUL checking,
trimming or parsing. Non-text values use the existing unavailable result without
object conversions or stream consumption; independent valid sources retain their
logs, read order and byte limits. `RuntimeForkDiagnosticsInputSafetyTest` covers
these observations at the kernel and cgroup process-list boundaries using memory
streams and intercepted reads. Tests run only on testing machines; devbox checks
changed-file PHP syntax.

Repository maintenance retains its `repositories.php` and `apt.php` includes and
public helpers while separating Docker/Sonarr prerequisites, source discovery
and publication, release dispatch, and APT housekeeping (ADR 0295). Source-line
transforms derive changes from their returned arrays instead of separate dirty
flags; the default clean command executes inside its existing exception boundary
without a callback adapter. The frozen MediaArea implementation stays unchanged.
Characterization locks source bytes, CRLF/trailing-newline behavior, dry-run
diagnostics, legacy-key retention on write failure, backups/restores, EOL cleanup,
prerequisite order and success-stamp policy. Execution stays on testing machines;
devbox verification checks changed PHP syntax only.

GUI watchdog traversal retains its cron entrypoint, include surface and logger
identity (ADR 0291). Account/path/ownership checks and sentinel reconciliation
live in `gui/watchdogPaths.php`; directory/file recovery lives in
`gui/watchdogRepair.php`. Three temporary aliases disappear; ownership failures
share one diagnostic path after the symlink refusal. Characterization locks
metadata probe order, warning bytes, queue skips, repair ordering, ignored failures,
the final directory check and exception propagation. Existing fixtures retain
source validation, full-read, atomic-publication and sentinel guards. Execution
stays on testing machines; devbox verification checks changed PHP syntax only.

Operator and customer qBittorrent version probes protect environment setup with
the existing profile cleanup lifetime immediately after directory creation.
Environment setup exceptions and errors attempt profile removal before propagating;
failed directory creation authorizes no cleanup. PATH fallback, launch arguments,
profile locations and normal results remain unchanged. Combined setup/cleanup
faults retain PHP's `finally` precedence.
`QbittorrentBuildEnvironmentCleanupSafetyTest` intercepts profile and process I/O
for both copies; execution stays on testing machines, with changed-file PHP
syntax checks on the devbox.

Operator and customer qBittorrent version probes reject NUL-containing stdout
chunks through the existing `null` result before further status polling. A
previously captured version cannot certify a corrupted capture; the existing
child, pipe and private-profile cleanup still runs. Non-NUL bytes, empty reads,
launch commands, deadlines and output limits retain their contracts.
`QbittorrentBuildReadSafetyTest` covers leading, embedded, trailing and later-chunk
NULs, an exited child, early read termination and unchanged non-NUL output for
both copies. Execution stays on testing machines; devbox checks changed PHP
syntax only.

Customer backup creation and pre-restore snapshots attempt unpublished `.part`
removal after output closure and pipe reaping, even when those operations or
publication throw (ADR 0200). Successful rename ends part-file ownership;
ordinary results, diagnostics and post-publication verification retain their
contracts. Lone throwables propagate unchanged; combined cleanup faults retain
PHP's `finally` precedence. `CustomerBackupPartCleanupSafetyTest` uses memory
streams and intercepted I/O; execution stays on testing machines, with changed-file
PHP syntax checks on the devbox.

Root-stage publication attempts to restore a cleared old immutable inode through thrown
command/publication failures before staging cleanup. Restoration retains the
old inode guard; successful publication still protects the new inode. Ordinary
results and failure text are preserved, with PHP's `finally` precedence for
combined faults (ADR 0164). `RootStageImmutableCleanupSafetyTest` intercepts all
filesystem/process mutations and uses memory streams; execution stays on testing
machines, with changed-file PHP syntax checks on the devbox.

Atomic managed-file replacement attempts unpublished staging-file removal even
when stream closure throws. Successful publication clears the staging name before
cleanup; close-before-unlink order and ordinary results remain unchanged. Lone
throwables propagate unchanged, and combined cleanup faults retain PHP's normal
`finally` precedence (ADR 0164). `ManagedFileReplacementCleanupSafetyTest` uses
memory streams and intercepted filesystem operations; execution stays on testing
machines, with changed-file PHP syntax checks on the devbox.

Private managed-file staging attempts directory cleanup even when staging-file
removal throws. The existing file-before-directory order and empty-directory
removal remain; lone throwables propagate unchanged and combined cleanup faults
follow PHP's `finally` precedence (ADR 0164).
`RootStageDirectoryCleanupSafetyTest` covers ordinary results, false returns,
exceptions and errors with intercepted I/O. Execution stays on testing machines;
devbox checks changed-file PHP syntax only.

Synchronous Hermes relay probes and sign-in exchanges own acquired streams through
`finally`. Failed or throwing listener rechecks close the untransferred backend;
readiness I/O, token inspection and login request/response faults close their own
streams before propagating. Successful connections still transfer to the caller.
Token claims, request bytes, cookies and ordinary results retain their contracts;
combined cleanup faults follow PHP's normal throwable precedence.
`HermesRelayCleanupSafetyTest` injects exceptions and errors with memory streams
and synthetic metadata. Execution stays on testing machines.

Global nginx setup retains its facade and public helpers while separating
filesystem operations, existing-certificate selection, default-site publication
and account-UI convergence (ADR 0284). The two legacy account-UI branches become
one ordered loop, retaining each entry's binary/port gate and one shared-page
attempt, including failed attempts. Certificate selection returns its fallback
directly; template reads populate the returned context without separate aliases.
Characterization locks context key order, template and command bytes, backup/link
ordering, diagnostics, trust refusals and throwable boundaries. Execution remains
on testing machines; devbox verification checks changed-file syntax only.

Account permission repair keeps validation, lock ownership and final exit
reporting in its CLI (ADR 0281). Home preparation, ordered policy, pruned owner
traversal and convergence have separate modules. Checked-file mode and group
repairs share one stream lifetime; the only recursive owner predicate uses the
validated account directly. Characterization locks policy lists, command bytes,
phase order, trust refusals, ordinary failures and throwable boundaries.
Execution remains on testing machines; devbox checks changed-file syntax only.

Scheduled configuration backups retain their cron entrypoint and original include
while separating customer command/protocol handling from account policy and queue
reporting (ADR 0279). Three single-caller helpers disappear into command construction
and capture. Characterization locks the customer program and command bytes, PHP
fallback order, capture arguments, last-line decoding, archive refusals, retention
ordering, outcome fields, diagnostics and queue exception handling. These fixtures
run on testing machines; devbox verification remains changed-file syntax only.

Account-local Docker first-run capture owns its pipes and child through thrown
write, read, close and reap failures. Cleanup attempts both pipe closes, then
termination and reaping of a still-owned child; an already-reaped child is left
alone. Lone throwables propagate unchanged, with normal `finally` precedence
for combined faults. Command bytes, stdin, suppressed stderr, successful output
and ordinary null results retain their contracts (ADR 0143).
`DockerLsioSeedCaptureSafetyTest` covers these paths with memory streams and fake
process operations; execution stays on testing machines.

User maintenance retains one queue and its original include/public helpers
(ADR 0275). Resume storage, legacy CPU-quota repair and account convergence have
separate modules. Optional checks pair presentation and exit policy in one
ordered table; the queue accumulates its returned summary directly. Invalid
entry reporting and completed-pass profiling each share one path. Characterization
traces retain resume short circuits, command order, busy-exit handling, partial
lighttpd results, exception boundaries, JSON field order and TTY output.
Execution verification stays on testing machines; devbox checks changed syntax.

Base system preparation retains its original include and public helpers while
separating temporary-mount policy, boot installation, locale/timezone convergence
and root-shell defaults (ADR 0267). Boot preflight, reads and publication share
one artifact list. Locale availability uses normalized membership; default locale
checks consume the existing assignment parser's last values directly. Duplicate
artifact metadata and separate locale match states disappear. Characterization
traces lock messages, command/write bytes, stage order and exception boundaries;
existing mount, shell and complete-write tests retain their facade entrypoint.
All execution verification belongs on testing machines.

Dpkg baseline maintenance retains the environment and selection includes and
public helpers (ADR 0261). Baseline discovery/staging, line policy, read-only
package/hardware observations, application and interrupted configuration have
separate owners. Application consumes sanitizer fields directly; candidate
selection returns during traversal, and configuration recovery has one retry
gate. Characterization cases retain fallback warning bytes, staging refusal,
command order, cleanup, failed selection results and systemd retry ordering.
Baseline data, validation and MediaArea handling retain their existing policy.
Run these tests on testing machines; devbox checks changed PHP syntax only.

Quota refresh retains its locked cron entrypoint and existing `quotaSnapshot.php`
include (ADR 0254). Account refresh and lifecycle reporting live in
`quota/snapshotRefresh.php`; pure display transforms and bounded report/sweep
operations live in `snapshotText.php` and `snapshotReport.php`. Refresh consumes
the probe result directly instead of copying its fields and keeping separate
validity/status/message state. Failure returns before successful publication;
the logging helper is a direct dependency rather than a captured callback.
Characterization traces lock home refusals, timeout stopping, snapshot recognition,
fallback bytes, write/log ordering and original exceptions. Run these only on
testing machines; the devbox permits syntax checks on changed files only.

Runtime service bootstrap keeps its original include and public helpers while
separating hostname convergence, SSH config transforms/publication, SSH recovery
and inherited OOM repair (ADR 0216). Normalization derives missing directives
from its rendered lines; self and tenant repairs share write/readback accounting;
SSH fallback validation has one retry path. Characterization cases preserve
config bytes, duplicate directives, warning order, failure counts and self-before-scan
ordering. Existing dry-run command and guarded-writer contracts remain in force.

Systemd service maintenance retains its existing include and every public helper
while separating disabled-service/boot policy, weekly TRIM and resolver recovery
(ADR 0210). Optional masking uses a fixed action traversal, spool membership uses
its original allowlist directly, and resolver rows split once at the first `=`.
Timer skip diagnostics share one return path. Characterization cases retain exact
state matching, last-property precedence, field bytes, quota boundaries and cleanup order.

Lighttpd socket health retains its existing include and public helpers while
separating connections, listener evidence, retry cadence, failure markers and
the cron decision (ADR 0209). Connection and post-restart observations share one
retry controller. The cron decision returns directly after the first unresolved
failure rather than maintaining a second cycle-failure flag. Characterization
cases lock result key order, timing, diagnostics, first-failure stopping and
exception propagation; existing tests retain marker and listener validation.

Customer app presentation uses one Welcome catalog and named tile/installed-state
projections within the existing delivered files (ADR 0203). Common ordering,
fallback descriptions, suggestions and icons share that catalog; toggle labels
retain precedence. The grid builds its overflow bucket directly, and media-stack
preflight has one result shape. Characterization cases retain action policy,
icon bytes, state payload order and recovery messages without new guiv dependencies.

Critical-config backups retain their original creation facade. Target preparation
and filename labels live in `configBackups/context.php`; pruning lives in
`configBackups/retention.php` (ADR 0201). Count expiry uses the sorted list position
directly, independently of TTL expiry. Existing warning bytes, guard order,
filename matching and backup metadata remain covered by characterization tests.

PMSS follows Linux kernel style expectations when restructuring code. Keep the
following points in mind whenever you touch large files:

- **Keep single source files short.** Target ~150 lines per file; if you are
  pushing past ~200 lines, extract cohesive helpers or move logic into
  `scripts/lib/…` so callers compose small units. Splitting early keeps review
  surface manageable and mirrors the Linux kernel guidance captured in the repo
  root `README.md`.
- **Prefer focused modules.** When breaking a script apart, group related
  routines (e.g. package helpers vs. orchestration code) into dedicated files
  under the same feature directory. Avoid dumping unrelated functions into
  shared files.
- **Preserve behaviour.** Always keep upgrade paths for Debian 10 and 11 working
  while modernising logic for newer releases. Add adapters or fallbacks instead
  of rewriting flows in place.
- **Comment new helpers.** Maintain the 1-in-10 comment ratio by documenting why
  the split exists and what each helper does. Favour short docblocks at the top
  of each file.
- **Re-run lint/tests.** After refactoring, execute `php -l` on the touched
  files and run `php scripts/lib/tests/development/Runner.php` so regressions
  surface before shipping.

These rules complement the “Linux kernel style” note already present in the
repository documentation and should be referenced before undertaking larger
clean-ups.

Customer memory status keeps its original include as a delivery preflight over
source acquisition, pure pressure policy, payload assembly and Welcome RAM
state/rendering (ADR 0198). Both memory-stat consumers share one ordered read
traversal with their existing required fields; severity bands share one threshold
table, and saved memory values normalize into one record. Status payload and RAM
HTML snapshots retain their original hashes. Missing modules leave the existing
page fallbacks active, and user maintenance delivers every module before the
facade. Characterization tests run on testing machines only.

Orphaned Apps status/action wrappers, the terminal uptime formatter, and the
bootstrap date and OpenVPN renewal boolean wrappers have been removed after
repository-wide reference checks. Callers already use the shared status reader,
bulk action handler, version facts, and renewal plan directly; uptime remains a
numeric field in the terminal stats payload.

Lifecycle audit helpers merge payloads at their consumer and derive step status
from the dry-run flag and command result. Per-user log path selection and nginx
fallback returns likewise avoid intermediate state. Audit field order, override
precedence, command order, output bytes and return codes retain their contracts.

Read-only projections avoid redundant intermediate state: host load/PSI parsers
format their validated fields directly, resource counters merge the nullable
memory breakdown, and FireQOS returns its rendered template. Torrent-client
publication reuses its initialized per-client counters for membership checks;
cgroup status initializes its path map once. Validation, unavailable values,
field order and output bytes retain their existing contracts.

Storage-health tables sort and render the snapshot entries directly, without a
second display-row schema. SMART/NVMe findings merge once in their existing
order; probe commands still pass through the same guarded lock builder.
Severity/device ordering, model truncation, metric defaults and JSON bytes remain
unchanged, covered by the storage-health characterization tests.

Storage-health free-space probes reject non-string, empty, NUL-containing and
option-shaped mount selectors before command capture. Rejected selectors use the
existing `space_unreadable` record and leave later mounts eligible for collection.
Valid selectors retain command bytes, timeout, mount-device checks and metrics.
`StorageHealthSpaceInputSafetyTest` covers these boundaries with injected callbacks;
execution stays on testing machines, with changed-file PHP syntax checks on the devbox.

Free-space capture results require an array with integer zero status and string
stdout before parsing. Malformed results retain the `space_unreadable` record
without scalar casts or object conversion hooks, and later mounts remain eligible.
The documented command-capture result shape, valid metrics, command bytes and
timeouts stay unchanged. `StorageHealthSpaceResultSafetyTest` covers result shapes,
failure statuses and continued collection using injected callbacks; execution
stays on testing machines, with changed-file PHP syntax checks on the devbox.

qBittorrent throttle predicates read the selected build's value directly, and
successful stopped convergence clears its own deferred notice. These operations
have no separate single-caller adapters. The operator's trimmed integer reader
uses the shared unsigned-decimal parser; customer PHP retains its local parser
and includes. Cap ownership, stricter customer limits, overflow rejection,
notice path guards and stopped-write ordering retain their existing contracts.

Resource statistics keep bounded tail execution and payload persistence with
their sole consumers. Samples reuse the current memory/task readings; report
projections update their existing fields and accumulate into the returned model.
Serialized field order, missing-data defaults, write ordering and diagnostics
retain their contracts and existing snapshot coverage.

Statistics projections select the first quota row directly, assign validated RPC
fields in place, and share the traffic payload's acceptance guard. Host-pressure
publication passes its payload directly to encoding; missing PSI and diskstats
inputs use the existing parsers' unavailable results. Blkio fallback selects a
zero throttle sample immediately only when BFQ is absent, preserving positive
source precedence and BFQ's tie-breaking preference for idle samples.
Shadow-share variants likewise read weight and quota from their cohort rows.
Traffic ingress projections pass state and localnet keys directly to their consumers;
counter persistence uses its combined write/mode result for the warning gate.
Quota size columns share one substitution and preserve unchanged lines verbatim.
Arithmetic, payload key order, lock lifetime and write-before-chmod order stay intact.

Storage benchmark dispatch keeps single-use options, commands and callbacks at
their consumers. dd measurements return only after both fields validate; fio
peer reporting shares one success guard. Command bytes, JSONL field order,
fallbacks and cleanup retain the existing benchmark characterization contracts.
Saved report rows share an ordered metric projection for file, dd, random-read
and ioping output; scalar formatting also owns the preflight's empty-value
fallback. Existing mixed-run snapshots cover output order and format.
Pressure windows and fio latency means retain sums instead of sample lists;
only present latency samples count, including zero. Shadow shares reuse their
rows for normalization, and saved-run selection retains one latest entry.
Pressure windows share prefix sums; iostat reads raw rows; blkio/day gates carry their own state.

Cgroup allocation uses cohort rows for quota lookup, median and completeness;
missing quotas retain median share arithmetic and legacy proposals. Floor charging
shares one shortfall; pressure blends share one formula. Held counts and probe work
derive from their existing aggregates; ceiling summaries collect daily latency in
one traversal. BFQ/read-IOPS clamps, validation, rounding order, fallback precedence
and serialized field order retain their contracts.

## Minimal Contract Rules (Joukahainen)

Watchdog process observations reject NUL-containing PID rows before trimming,
retaining the existing invalid-PID omission. NUL-containing status reads retain
the conservative running result, so a matching zombie row cannot certify a
corrupted observation. Valid PID normalization, command bytes, zombie filtering
and short-circuit read order remain unchanged (ADR 0211).
`WatchdogProcessLivenessTest` intercepts all process and proc reads; execution
stays on testing machines, with changed-file PHP syntax checks on the devbox.

Watchdog process start-time reads reject NUL-containing boot and process-stat
observations before matching fields or normalizing whitespace. Corruption anywhere
in either read uses the existing inode-time fallback. Valid command names, clock
tick truncation, timestamp bounds and read order remain unchanged (ADR 0211).
`WatchdogProcessBoundaryTest` covers both raw observations with temporary proc
fixtures; execution stays on testing machines, with changed-file PHP syntax checks
on the devbox.

Boot-time fields require horizontal whitespace after `btime`, and process-stat
fields require a space after the command's final closing parenthesis. Malformed
separators use the same inode-time fallback before field offsets are trusted.
The boundary fixture covers vertical whitespace, attached suffixes, and valid
horizontal tabs while retaining command names containing spaces or parentheses.

Media-stack port discovery rejects NUL-containing home/configuration paths before
filesystem probes and NUL-containing configuration bytes before port matching.
These observations retain the existing null/empty-array fallbacks; valid paths,
catalog patterns, range checks and reservation publication remain unchanged.
`MediaStackPortInputSafetyTest` intercepts filesystem and allocation boundaries
to cover corrupt paths/content, unavailable reads and ordinary INI/XML/marker
ports. Execution stays on testing machines; devbox checks changed PHP syntax only.

The combined service-port reservation reader clears its completion output before
either namespace scan begins. A root probe, glob or decoder throwable cannot
leave a caller's previous successful scan certified; the original throwable
still propagates. Ordinary port sets, legacy-first ordering, missing-namespace
policy and completion results remain unchanged (ADR 0183).
`PortManagerScanCompletionSafetyTest` intercepts filesystem and decoding boundaries
to cover both namespaces, partial results and exceptions/errors. Execution stays
on testing machines; devbox verification checks changed PHP syntax only.

Read-only package-state probes reject NUL-containing package names, dpkg field
names and PCI roots before shell quoting, cache access or filesystem probes.
Malformed inputs use the existing empty-string/false unavailable results.
Valid command bytes, first-line selection, availability caching and hardware
matching remain unchanged (ADR 0261). `PackageStateInputSafetyTest` intercepts
package commands and PCI reads; execution stays on testing machines, with
changed-file PHP syntax checks on the devbox.

rTorrent SCGI transport and queue probes reject NUL-containing socket paths before
filesystem, connection or command probes, retaining their false/null fallbacks.
Queue observations reject NUL-containing raw rows before whitespace normalization;
corrupt rows do not hide later valid observations. Valid path bytes, queue parsing,
binary SCGI request framing and socket cleanup retain their existing contracts.
`RtorrentScgiTransportSafetyTest` and `RtorrentScgiTest` cover these boundaries with
synthetic observations; execution stays on testing machines.

Deluge, Transmission and rTorrent version switches own their account lock through
acquisition, callbacks, refusals and rollback in one `finally` lifetime. Unlock
faults still permit stream closure; lone throwables propagate unchanged and
combined faults retain PHP's normal `finally` precedence. Existing validation,
operation order, notices and ordinary results retain their contracts (ADR 0119).
`TorrentClientsOtherSwitchLockCleanupSafetyTest` uses memory streams to inject
exceptions and errors, including legacy acquisition. Execution stays on testing
machines; devbox verification checks changed-file syntax only.

qui account CLI capture attempts every remaining pipe close, then termination
and reaping of its still-owned child when I/O throws. An already-reaped child
is left alone; later cleanup still runs after earlier cleanup faults. Lone
throwables propagate unchanged, with normal `finally` precedence for combined
faults. Command bytes, credential stdin, stdout/stderr concatenation and ordinary
results retain their contracts (ADR 0101). `ToggleAppQuiCommandCleanupSafetyTest`
injects exceptions and errors with memory streams and fake process operations.
Execution stays on testing machines; devbox checks changed-file syntax only.

The panel usage-alert preference writer closes a newly created marker stream in
`finally`, including when writing throws. Marker bytes, ordinary write/close
results, permission repair and removal ordering retain their contracts. A lone
exception or error propagates unchanged; combined write/close faults follow PHP's
normal `finally` precedence. `IndexUsageAlertsCleanupSafetyTest` injects these
faults using memory streams without rendering the panel or sending mail. Execution
stays on testing machines; devbox verification checks changed-file syntax only.

Web-root reconciliation attempts lock release even when its final summary logger
throws. The summary still runs while the lock is held; ordinary return values,
summary bytes and recovery ordering stay unchanged. Lone exceptions and errors
propagate unchanged, and combined faults retain PHP's normal `finally` precedence.
`WebRootReconcileLockCleanupSafetyTest` checks success, refusals, contention,
acquisition faults and body/summary/release faults using memory-only boundaries.
Execution stays on testing machines; devbox verification checks changed PHP syntax.

Customer app process helpers close executable-header streams in `finally` before
process scanning or propagation of read faults. Toggle-start lock acquisition
shares the launch cleanup lifetime, and unlocking cannot prevent stream closure.
Normal header bounds, selected/system commands, contention results and close order
retain their contracts; later cleanup faults retain PHP's throwable precedence.
`CustomerAppProcessCleanupSafetyTest` injects exceptions and errors using memory
streams and synthetic observations. Execution stays on testing machines; no app
is launched or signalled.

Command-pipe cleanup retries a close once only while the stream remains live.
A false result or throwable before closure cannot strand a transiently failing
pipe; persistent faults remain bounded so later descriptors are still attempted.
The first close throwable propagates unchanged even when retry succeeds or throws
again. Already-closed streams and non-stream resources remain untouched; normal
close order, void results and command output contracts stay unchanged.
`RuntimeCommandPipeCloseRetrySafetyTest` covers both throwable families, false
results, faults before/after closure, persistent failures and later-pipe cleanup
with memory streams. Execution stays on testing machines; no process is launched.

Dpkg selections staging removes its private temporary file if payload assembly
or writing throws; only a complete write transfers cleanup to the application
controller. That controller removes the staged file in `finally`, including
summary, command and recovery failures, before propagating the original exception
or error. Normal cleanup still precedes the fuse3 hold. Package commands, retry
ordering, warnings, return values and staging refusal retain their contracts
(ADR 0261). `DpkgSelectionsWriteSafetyTest` and `DpkgBaselineRecoveryTest` inject
these faults; execution stays on the testing machine.

Operator and customer qBittorrent build probes attempt every cleanup stage even
when an earlier stage throws: process-group signal, direct-child termination,
stdout close, process reap, then private-profile removal. Later cleanup retains
PHP's normal exception precedence; a lone exception or error propagates unchanged.
Successful captures, exit-status precedence, deadlines and output limits retain
their contracts. `QbittorrentBuildCleanupSafetyTest` uses memory streams and
process/signal stubs for both copies; execution stays on the testing machine.

Shared-log creation and timestamped appends restore the caller's umask in
`finally`, including when exclusive open, line formatting or writing throws.
Original exceptions and errors propagate unchanged; no-mode appends leave the
mask alone. File guards, requested modes, write flags, bytes, close ordering and
boolean results retain their contracts. `LogUmaskSafetyTest` injects these
failures with memory streams; execution stays on the testing machine.

Managed-file publication and account-command stderr captures close in `finally`
even when diagnostic rewind, read or sanitization throws an exception or error.
The original diagnostic throwable propagates after close; ordinary command
results, failure stages, the 300-byte bound and sanitization order stay intact.
`StderrCaptureSafetyTest` exercises both helpers with memory streams and fake
process operations; execution stays on the testing machine (ADR 0164).

Managed-file acquisition owns each opened stream until inode verification
succeeds. Both existing-file opens and exclusive staging creation close on
verification exceptions or errors before propagating the original throwable.
Unverified staging entries remain untouched, and successful calls still transfer
the open stream to the caller (ADR 0142). `ManagedFileHandleSafetyTest` injects
metadata failures and checks refusal, ownership transfer, open modes and umask
restoration using only memory streams; execution stays on the testing machine.

Passive I/O history opens logs non-blocking and checks the opened device/inode
against its regular-file snapshot before seeking or reading. Failed metadata,
substituted files and failed opens skip that log; the other rotation can still
supply samples. Hard-linked regular logs, rotation order, byte/line budgets and
record parsing retain their existing behavior (ADR 0063). The existing `finally`
closes acquired streams on refusals and throwables. `IoCeilingHistorySafetyTest`
injects these boundary failures; execution stays on the testing machine.

Managed-path backups own their source and destination streams through nested
`finally` blocks. Inode checks, target opens, metadata reads and copy failures
release acquired handles before propagating the original throwable; the source
also closes if destination close throws. Normal destination-before-source close
order, collision retries, short-copy refusal, modes, return values and warnings
remain unchanged. `ManagedPathBackupSafetyTest` injects exceptions and errors
without opening managed files; execution stays on the testing machine.
Both close results must succeed before mode application and publication. A false
source close uses the existing failed-backup cleanup and warning, preventing the
backup-before-write caller from replacing its original configuration.
`ManagedPathBackupCloseSafetyTest` covers independent close failures and success
for empty and nonempty copies through both entry points using memory streams.
Backup acquisition also pins a regular-file snapshot before opening the source
non-blocking. Missing metadata, non-regular entries and substituted device/inode
values use the existing open-failure warning before any destination is created.
The current-path guard, complete-copy check, metadata and close order remain;
the same fixture covers acquisition refusals and snapshot exceptions.

Quota recovery header inspection closes its stream in `finally` when the read
throws an exception or error, preserving the original throwable. Normal header
decisions, short reads and pre-open refusals retain their existing results;
quota recount selection remains unchanged (ADR 0159). `QuotaFixGuardTest` covers
the stream lifetime with isolated read faults on the testing machine.

Quota header inspection also requires a string read and successful stream closure
before selecting fresh-file recovery (`-c`/`-b`). A failed read or close retains the
non-fresh recount path: an I/O error does not prove the stored header is corrupt.
Completed string reads retain the existing magic/version and short-read decisions.
`QuotaRecoveryStateInputSafetyTest` covers read/close refusals, read/close
exceptions and errors, original throwable identity and combined-fault precedence
using memory streams and intercepted quota observations. No live recount or dry
run is executed on the devbox; execution stays on testing machines.

Quota recovery also rejects NUL bytes anywhere in the combined `quotaon -p`
observation before header inspection or recount planning. A matching off line
cannot certify corrupted stdout or stderr; the existing empty-command refusal
applies (ADR 0159). Valid state text, per-type ordering and the successful
`quotaoff` path retain their contracts. `QuotaRecoveryStateInputSafetyTest`
intercepts command and header probes; execution stays on testing machines,
with changed-file PHP syntax checks on the devbox.

The 2026-12-09 decompose survey compared the quota state consumers across
`quota/mount.php`, `quota/state.php`, `quota/recovery.php` and `quota/commands.php`.
Remount deferral accepts enabled-type exit counts 1 or 2; enforcement verification
compares that count with declared types and skips queries when none are declared.
Recovery after failed quotaoff instead requires exit zero, explicit off rows for
every declared type, no contradictory on rows and no NUL bytes. These decisions
cannot share a command-success boolean; command acquisition is already shared.
No safe, complete net-negative arc was established, so the uncertainty stop rule
ended runtime work. Runtime LOC delta 0; concepts delta 0; no new behavior lock.
The simplification objective remains unmet. This documentation-only record needs
no PHP/shell syntax or deleted-symbol checks; tests remain with the testing VM/CI.

Watchdog state projections share socket-failure results and escalation timestamp
normalization, select recent-restart grace once, and consume single-use fields
directly (ADRs 0209 and 0212). Marker guards, complete writes, thresholds, payload
order and diagnostics retain their contracts. Characterization fixtures cover
persistence and transitions; grace boundary cases run on the testing machine.

Opened-file mode and group repairs include home/owner metadata inspection in
their existing `finally` lifetime. Inspection exceptions and errors propagate
unchanged after the acquired stream closes, before any permission mutation.
`UserPermissionsStreamSafetyTest` isolates each inspection boundary and retains
success, refusal, mutation-failure and diagnostic ordering. Owner, inode and
home-containment policies remain unchanged; tests run on testing machines.

CLI wrapper prefix inspection closes its stream in `finally` when the read
throws, preserving the original exception or error before delegation. Successful,
empty, short and failed reads retain their existing include/shebang dispatch;
`CliWrapperCharacterizationTest` checks cleanup and target ordering with isolated
prefix-I/O stubs. These fixtures run only on testing machines.

Stored resource projections reject non-null scalar/object metric and raw-window
containers before indexing them. Invalid cached rows follow the existing
missing-user path; optional-reading casts, zero defaults, field order and other
accepted users remain unchanged. `resourceReportSafetyTest` covers nested
serialized objects, malformed containers and legacy conversions, including
non-finite optional readings that retain the CLI's JSON-encoding failure.

Resource-log path resolution rejects empty or NUL-containing directories before
path checks or command lookup. Explicit empty overrides cannot become root-level
account paths; unusable inputs retain the existing null-path/empty-data fallback.
Valid directory normalization, username policy, path checks and tail command bytes
stay unchanged. `ResourceLogDirectoryInputSafetyTest` intercepts path and command
operations to cover refusals and forwarding without host I/O. Execution stays on
testing machines; devbox verification checks changed-file PHP syntax only.

Lighttpd watchdog inode diagnosis requires a successful `df -i` exit and a
percentage from 0 through 100. Failed probes with partial rows and malformed
percentages retain the unavailable-result fallback instead of selecting the
inode error page. Successful probes retain their arguments and 95% threshold;
`LighttpdWatchdogErrorPageTest` covers both mounts with isolated command stubs.

Network interface normalization rejects NUL bytes before trimming, including
raw default-route output. Sysfs and ethtool speed probes accept only decimal
values that fit a PHP integer; overflow retains their unknown-speed result.
Valid interface whitespace, speed values, command arguments, configured shaping
caps and detection fallbacks retain their contracts. `NetworkInfoTest` and
`NetworkInfoCharacterizationTest` cover malformed inputs and valid boundaries.

Stdout heartbeat startup rejects a failed or nonpositive parent PID before
building its liveness loop. A failed child-status read, invalid child PID, or
already-exited child returns `null` after stopping and reaping the child.
Shutdown ignores non-process resources without closing them. Valid starts keep
the inherited stdout, blank-line cadence, PID result, and shutdown behavior;
`StdoutHeartbeatTest` covers these boundaries with isolated process stubs.

Startup also requires a process resource from acquisition before publishing the
handle, registering shutdown or polling status, matching shutdown's ownership
guard. Other resources and malformed results retain the unavailable `null`
result without closing caller-owned handles or invoking conversion hooks.
`StdoutHeartbeatStatusSafetyTest` covers acquisition with memory streams and
intercepted process operations; valid process lifecycle coverage remains intact.
Tests run on testing machines; devbox verification checks changed-file PHP syntax.

The iostat collector checks the command exit status before parsing or publishing
captured output. Failed and timed-out probes may contain an initial sample;
they leave the current snapshot and histories untouched and use the existing
stdout diagnostic/zero-exit failure path. Successful captures and the legacy
string-returning runner callback retain their behavior. `DiskIostatTest` checks
failure statuses, missing status, and successful publication with isolated stubs.

Legacy per-user installer cleanup preserves the old installer when its crontab
entry is non-regular or cannot be read. A missing crontab, or one read
successfully without the old installer reference, retains cleanup behavior.

The account restart audit writer rejects empty or NUL-containing paths and
records that cannot be encoded as JSON before creating a directory or opening
the log. Valid records retain their existing JSON Lines bytes and append result.
It also rejects CR/LF bytes, dot segments, and symlinked ancestors before
directory creation, and rechecks the path after a new parent is created.
The default audit directory requires a native integer permission observation
before testing writable bits; failed or malformed observations return `false`
before opening the log. Directory creation and new-log mode/group changes require
native `true` results. Existing ownership, mode and group policies, custom-path
handling, JSON Lines bytes and successful operation order stay unchanged.
`RestartUserLogPermissionSafetyTest` intercepts filesystem operations and uses
memory streams to cover refusals, successful writes and throwable cleanup.
Execution stays on the testing machine; devbox checks changed-file PHP syntax only.

`StorageBenchmarkDdJobResultSafetyTest` also covers dd offset selection below,
at and above the two-MiB read plus four-MiB tail-margin threshold, including both sampled endpoints.
Random-source exceptions and errors preserve their identity before any device
read, publication or display; unsampled jobs do not consult the random source.
The fixture intercepts sampling and execution, retaining runtime behavior and
the existing JSONL and display contracts. Execution stays on the testing VM/CI;
the devbox checks changed-file PHP syntax only.

The file-backed storage benchmark reserves its random output name with exclusive
creation before preallocation or fio runs. A name collision fails without
touching the existing entry. Normal and shutdown cleanup compare device and
inode before unlinking, so a replaced path is left alone. Successful benchmark
jobs and their report format remain unchanged.
The file controller rejects nonpositive requested sizes and runtimes before free
space probes, reservation or preallocation, retaining the existing size/runtime
diagnostics. This enforces the CLI and fio work bounds before filesystem mutation;
positive sizes retain the 80% free-space cap, command order, summary and cleanup.
`StorageBenchmarkFileBoundsSafetyTest` intercepts all host operations for boundary
and compatibility cases; execution belongs on testing machines, with changed-file
PHP syntax checks on the devbox.
Reservation and inode-checked cleanup reject empty or NUL-containing paths before
filesystem calls, retaining their null/false failure results. Reservation closes
its stream in `finally` if metadata inspection throws, preserving the original
throwable. `StorageBenchmarkFileSafetyTest` covers these guards and stream
ownership; the existing benchmark safety tests retain normal cleanup coverage.
The read-only home-device probe parses md degraded counts as representable
unsigned integers. Malformed or overflowed sysfs values retain its existing
preflight failure result; valid counts keep the same report shape.
Empty or whitespace-only md array-state and level reads use that same status-read
failure instead of certifying an incomplete inspection. Nonempty metadata,
whitespace normalization and the raid0/linear missing-counter fallback remain
unchanged. `StorageBenchmarkMdStatusSafetyTest` covers these observations with
intercepted I/O on the testing machine; devbox checks changed PHP syntax only.

Fio results require an array of job objects and array-valued read/write sections
when present. Malformed job containers use the existing invalid-JSON result;
any reported job error uses the existing fio-failure result, including errors
after a successful job. Successful metrics, optional-field defaults, raw JSON
and temporary-output cleanup retain their contracts. `StorageBenchSecurityTest`
covers these cases with command and output shims, without running fio.
Nested `clat_ns` and `percentile` containers also require arrays when non-null;
malformed scalars use the same invalid-JSON result instead of a zero latency.
Absent, null and empty optional containers retain their existing zero defaults.

Fio bandwidth counters must be unsigned integers within the PHP integer range;
IOPS and supplied latency percentiles must be finite, non-negative numbers.
Counter sums and floating-point aggregates are checked before reporting success.
Malformed metrics use the existing invalid-JSON result, while absent optional
metrics retain their zero defaults. Read-only dd probes publish measurements only
after a successful command with finite numeric elapsed time and throughput.
Failed commands and malformed summaries retain the unavailable measurement shape.
`StorageBenchSecurityTest` covers these boundaries with isolated command shims;
valid probe metrics, JSONL field order and temporary-file cleanup are preserved.

Boot-default convergence logs nonzero `/proc` remount and `update-grub` results
through the caller logger after managed configuration is persisted. Both steps
retain their fail-soft flow and successful command sequence.

Managed directory creation reports failure when its requested mode cannot be
applied, even if the directory exists. Existing successful calls retain their
directory and mode; callers can use their current failure path instead of
writing into a directory with unintended permissions.

Disk iostat snapshot publication validates all three output paths before the
first write. Symlinked targets or ancestors and missing parent directories use
the existing invalid-path failure result; ordinary snapshot and history bytes
remain unchanged.

The `/home` disk topology readers distinguish an empty slave list from a failed
slave scan. On scan failure, iostat retains its discovered-device fallback and
the BFQ probe returns its existing unknown result; a successful empty scan still
classifies a leaf device normally.
The BFQ probe also returns unknown when any backing member's scheduler is
missing or cannot be read and no other member proves BFQ active. A partial
read cannot prove that BFQ is inactive across the backing topology.
The BFQ probe follows stacked devices to leaf schedulers with a bounded walk,
and resolves partition members through their parent disks. Unreadable or
overdeep topology remains unknown rather than reporting BFQ inactive.
The shared block-device walk rejects `.` and `..` as device names before
building sysfs paths. Other valid dotted names retain their leaf result;
invalid names retain the incomplete-topology result without visiting nodes.

The shared walk also requires native boolean directory and partition-file
observations. Malformed results mark only that branch incomplete before any
derived lookup or leaf publication; a partition's parent requires native `true`
directory evidence. Native false retains missing-node partition discovery and
non-partition leaf selection. Valid traversal order, sibling retention, leaf
deduplication and probe throwable identity remain unchanged.
`BlockDeviceLeavesProbeSafetyTest` intercepts every filesystem call to cover
these boundaries with scalar and container observations. Tests run on testing
machines; devbox verification checks changed-file PHP syntax only.

Nginx's fallback self-signed certificate command accepts only a valid host name
and quotes the complete OpenSSL subject as one shell argument. Valid host names
retain the same certificate subject; malformed host names skip the command.

Managed serialized file targets accept integer modes or decimal digit strings
within the Unix permission range (0 through 07777). Malformed or out-of-range
modes follow the existing failed-target callback path before any file is
replaced; valid integer modes and decimal strings retain their previous values.
`ManagedFileWriteSafetyTest` covers rejected modes and accepted forms.

Support SMTP response reads accept up to 1000 reply lines, including the final
status line. A peer sending more continuation lines raises an error instead of
keeping support mail delivery occupied indefinitely. Ordinary single-line and
multiline replies retain their status-code handling.

Incomplete user-maintenance markers warn on a failed or short write. Tracker
cleaner verbose logs reach the per-user append step only after the complete
temporary payload is written. Both retain their existing successful bytes and
failure cleanup paths.

Locale baseline writes likewise report creation or append success only after
the entire `/etc/locale.gen` payload is written. Failed and short writes warn;
locale generation keeps its existing best-effort sequence.

Watchdog and vnStat config rewrites also require the full payload byte count
before service activation or restart. Failed and short writes keep their
existing warning and skip paths.
When the watchdog uses an alternate device, an unreadable or unrewritable
installed configuration also skips activation; otherwise it could start with
the template's default device despite selecting a different one.

Locked PID and counter-state streams share one seek, truncate, complete-write,
and flush sequence. Their existing entrypoints and failure results are retained.

Strict device/inode snapshot comparisons share `pmssFilesystemStatSameInode()`
in the existing runtime filesystem facade. Callers retain metadata validation,
stat/open ordering, ownership, permissions, and mutation policy. Supplied stream
snapshots keep their null-field comparison; numeric lock comparisons retain
their explicit integer casts. The standalone updater remains self-contained.
The existing `pmssUserFileStatIsSingleRegular()` predicate also lives in that
facade, shared by readers, writers, staging, config guards, and identity cleanup;
its public name and single-link regular-file policy remain unchanged.

Blocking stream writers share `pmssStreamWriteAll()` for partial-write progress
and failure handling. Callers retain validation, flushing, closing, diagnostics,
and publication policy; empty payloads perform no I/O. Deadline-aware nonblocking
writers and one-shot complete-write checks retain their separate semantics.

Private temporary directory creation returns a path only after its 0700 mode
has been applied. A failed chmod or replaced symlink returns `null` and attempts
to remove the newly created directory; successful callers retain the same path
and private permissions, including under a restrictive process umask.
Its cleanup lifetime also covers the initial file unlink and directory creation:
conversion exceptions and errors attempt the existing guarded file removal.
Only a successful `mkdir()` authorizes empty-directory cleanup, so a failed
conversion never removes another actor's directory. Ordinary results, modes and
operation order remain unchanged; later cleanup faults retain PHP's normal
throwable precedence. `PrivateTempAcquisitionSafetyTest` covers these cases with
memory-only operations on the testing machine.
Temporary-file acquisition also includes its initial symlink inspection in that
cleanup lifetime. Inspection exceptions and errors attempt regular-file-guarded
removal before propagating; replacement symlinks remain untouched. Both direct
file callers and directory conversion use the same acquisition path. The same
fixture covers this first probe, cleanup refusals and cleanup-fault precedence;
successful paths and ordinary symlink refusals retain their existing results.

Private temporary directory removal requires a native integer status from a
custom command runner; missing or malformed results return failure (`1`) rather
than becoming successful cleanup through a cast. Integer statuses, scoped command
bytes, validation order, default `runStep()` handling and thrown faults retain
their behavior (ADR 0004). `PrivateTempRemovalStatusSafetyTest` intercepts validation
and execution without removing files; tests run on the testing machine, with
changed-file PHP syntax checks on the devbox.

For any optimization/refactor touching existing CLI/API output, follow this
minimal loop before merge:

1. **Name the consumer**: State who parses the output (human, cron, WHMCS,
   callback, etc.).
2. **Freeze baseline behavior**: Capture current input -> output + exit-code
   behavior before changes.
3. **Refactor behind the contract**: Internal code may change, but default
   output contract must remain byte- and parser-compatible.
4. **Prove compatibility**: Add/extend tests that assert legacy contract
   behavior on the default path.
5. **Version if change is required**: Introduce an explicit new flag/path and
   keep legacy behavior as default until migration is complete.

Non-negotiable guardrail: machine-consumed stdout is payload-only. Any
diagnostics go to stderr/logs.

Reject the refactor if any of these are true:
- Default invocation output format changed.
- Default invocation exit-code meaning changed.
- Machine payload channel (stdout) now includes diagnostics/noise.
- No compatibility test proves legacy default behavior still works.

Command launch safety belongs before shell quoting and before `proc_open()`:
`pmssCommandCapture()`, `runCommand()`, and the shared process launcher reject
literal NUL bytes with the existing failure result shapes. They must never
execute the prefix before a NUL or log the malformed command. Empty shell
commands, shell syntax, and binary stdout/stderr retain their existing behavior;
`RuntimeTest` covers these boundaries for piped and inherited-terminal callers.

Systemd unit and action validators likewise reject NUL bytes before whitespace
normalization. Updater callers must validate the original argument before
trimming it, retaining existing invalid-unit/action skip paths. Valid names,
allowed actions, whitespace normalization, and generated commands are unchanged;
`SystemdRuntimeProcessesTest` exercises these contracts without service operations.

Process termination treats `pgrep -x` exit 1 as no match and other nonzero exits
as probe failures. A failed probe before signaling skips the kill; a failed
probe after a signal stops escalation instead of claiming the process exited.
Normal no-match, graceful-stop, and SIGKILL paths retain their prior behavior.
`UpdateRuntimeProcessesTest` covers both probe failures with stub commands.
The per-user watchdog PID reader also rejects zero and integer-overflow lines
from `pgrep` before returning process targets. Raw probe output remains available
to callers for diagnostics.

rTorrent process inspection and signal delivery share positive, representable PID
validation before integer conversion. Malformed types, NUL bytes, numeric prefixes,
and overflow cannot become process targets. Valid integer and decimal-string PIDs,
surrounding whitespace, normalization order, raw probe details, and repeated signal
calls retain their previous behavior. `RtorrentProcessTest` covers parsing and both
signal backends with recording stubs that never signal real processes.

Monthly IOPS enforcement uses the managed-user scan result, returning a nonzero
cron status when the scan fails or emits diagnostics. A successful empty scan
still returns success without changing any per-user state; `IopsLimitHelpersTest`
covers both outcomes with an isolated list command.

The current-process cgroup membership reader rejects NUL-containing paths before
calling `file()`. Malformed and unreadable paths return the existing empty entries
result, and path selection returns an empty string. Valid v1 and unified entries
retain their parsing order; `cgroupModeDetectTest` covers both paths with fixtures.

Config backup and prune helpers reject NUL bytes in source paths and service
keys before trimming, so malformed inputs cannot select an existing backup for
replacement or deletion. Rejections retain the null/no-op failure paths and
do not echo malformed bytes. Ordinary whitespace normalization, filenames, and
retention rules remain unchanged; `ConfigBackupsCharacterizationTest` verifies
both rejection and compatibility using temporary fixtures.

The shared log-path guard checks NUL, CR, and LF bytes before trimming, so
malformed paths stay on the existing false/empty read and append failure paths.
`LogWriteSafetyTest` covers leading, embedded, and trailing control bytes across
JSONL readers and both append helpers. Ordinary path whitespace normalization,
payload bytes, and successful log formats remain unchanged.

Root shell defaults validate their managed target before reading or replacing
it. Symlink and non-regular targets are left untouched, unreadable files are not
treated as empty, and atomic replacement preserves existing metadata. Success is
logged only after a complete write; `RootShellDefaultsSafetyTest` preserves the
historical content and skip behavior while covering rejected targets.

Rsyslog rate-limit candidates require a complete temporary write before syntax
validation. Validation exceptions still propagate, but the temporary copy of the
configuration is removed before control returns to the caller. Normal validation,
backup, and publication behavior remains unchanged; `RsyslogRateLimitTest`
covers cleanup and preservation of the original configuration.
The candidate must also acquire mode 0600 before validation. A failed mode
change removes the candidate and skips replacement, while the successful path
keeps the same bytes and backup behavior.

Managed-path backups validate the source before opening it and confirm the open
handle still names that regular file before creating a copy. A backup is usable
only after a complete copy, close, and mode application. The user slice drop-in
repair leaves its original file in place when backup creation fails; valid
repairs keep their content and backup format.
An exception or error during copying, closing or mode application also attempts
to remove the uncompleted backup after both stream close attempts. Removal is
authorized only after the exclusive destination open succeeds; failed opens and
pre-existing candidates remain untouched. The original throwable propagates
unless cleanup itself throws, retaining PHP's usual exception precedence.
`ManagedPathBackupSafetyTest` checks these fault paths with memory streams on
the testing machine; normal warnings, copy bytes and successful backups stay unchanged.

The exhausted-backup write scenario lives in `ManagedPathTransactionCharacterizationTest`
and pins the child namespace's clock through the existing library loader. All ten
occupied candidates therefore match the writer's timestamp regardless of wall-clock
rollover. Refusal, original contents and warning assertions remain intact; the
scenario also checks that every occupied backup retains its bytes. Production
timestamp selection and collision handling are unchanged. Tests run on the testing
machine; devbox verification checks changed-file PHP syntax only.

Snapshot log writers ignore invalid, closed, and non-stream handles without
consuming unrelated resources. Task cleanup tolerates a callback closing its
stream, so its return value or original exception survives and the prior umask
is restored. Valid streams retain the same newline-terminated bytes and warning
normalization; `RuntimeStreamSafetyTest` and `RuntimeTest` cover these boundaries.
Snapshot log tasks reject symlinked ancestors, redirected leaves, and non-regular
targets before append, then confirm the opened stream still matches the path
before changing its mode or invoking the collector. Valid paths retain their
append bytes, mode, lock, callback result, and umask restoration.
The task restores the prior umask in a nested `finally` even if closing the
stream throws. Close exceptions retain their existing propagation and precedence
over callback exceptions; normal callback results and append bytes are unchanged.

JSON Lines readers close their stream in `finally`, including when the handler
throws an exception or error. The original throwable propagates unchanged;
valid entries keep their ordering and invalid/scalar JSON is skipped. A read
failure before EOF returns `false`; normal EOF still returns `true`, including
empty files and a final line without a newline. Already delivered entries remain
available to handlers and the read/last convenience helpers. `LogWriteSafetyTest`
verifies these results and cleanup on read failures and handler exceptions.

The reader in `log/jsonFiles.php` also rechecks its acquired stream after reads,
decoding and handlers, and after the EOF probe. Retirement returns the existing
incomplete-scan `false` result without another read or close; throwables retain
their identity when the stream is already closed. Only string read results and
native `true` EOF/close results can certify completion. Valid traversal, skipped
JSON records, record order and previously delivered rows remain unchanged.
`LogReaderLifetimeSafetyTest` intercepts these boundaries with memory streams;
execution stays on the testing machine, with changed-file PHP syntax checks here.

Operator-side JSON readers share `pmssJsonDecodeAssoc()` for array-only decoding;
callers retain file guards, schema checks, and missing/malformed-data fallbacks.

## Helper Extraction Rules

Seven boundary suites share phase-name pending-fault maps through
`testing/processFailureFixture.php::pmssTestingPhasePendingFaults()`. It retains
strict lookup, later-phase order, null entries and the original throwable objects;
primary faults, cleanup precedence and assertions remain caller-owned. Positional
traversals keep their index semantics. Runtime LOC and behavior concepts: 0;
test/support PHP LOC: -1; duplicated phase-name map recipes: -6.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

The follow-up 2027-01-01 mode-4 devbox sweep inventoried 5,843 tracked paths
and selected 4,002 source paths by extension, PHP prefix or shebang. Across
2,654 paths outside bundled/protected exclusions, variable-normalized six-line
windows found two file sets spanning at least three files: panel preflights and
proxy authorization text paired with test expectations. Four-line runtime
windows with additional literal normalization found seven file sets, including
dependency lists and recursive iterator setup. Fingerprints identify candidates,
not equivalent behavior. The three preflights remain local under ADR 0322.
Review also found repeated exception/error construction beside the existing
`pmssTestingFaults()` factory. Caller-local reuse needs helper loading; widening
the inspected fixture bases affects broad test selections:
`TextContainerEvidenceTestTrait.php` and `FunctionObservationTestCase.php` have
direct mentions in 140 and 144 development files, beyond the lane's 100-test cap.
No safe, substantial net-negative arc was established; the uncertainty stop
applies and the DRY goal remains unmet. Cumulative runtime LOC delta: 0;
concepts delta: 0. No code or symbols change; test execution stays on the testing VM/CI.
Whitespace/diff review applies. Cooling-period and protected harness files remain unchanged.

The whole-tree DRY scan covered 5,810 tracked paths and 3,976 source files.
Eleven reflected-function builders across ten suites reuse the existing
`FunctionObservationTestCase::pmssObservationFunctionsFixture()` assembler.
Static comparison preserves embedded source, literal inventories, ordered exports,
substitutions, test method names and assertion calls. Runtime LOC delta: 0;
test PHP delta: -10; behavior concepts delta: 0; duplicate assembly sites: -11.
Changed-file PHP syntax passes; execution stays on the testing VM/CI.

Twelve case-table builders share `CaseRowsTestCase` assembly; six also share its JSON runner. Loops and cleanup remain local.
Runtime LOC delta: 0; test/support PHP delta: -4; assembly concepts delta: -11. PHP syntax passes; execution stays on CI/the VM.

Eight more traversals across five storage-benchmark suites use the existing
case-row runner, removing redundant imports and a fixture-wide case export.
Case order, top-level shim inputs, assertions and test names remain unchanged.
Runtime LOC delta: 0; test PHP delta: -13; duplicate traversal assemblies: -8.
Devbox checks changed-file PHP syntax; execution stays on CI/the testing VM.

The 2026-12-20 whole-tree DRY inventory examined 5,643 tracked paths, tokenized
2,775 PHP-bearing files and compared significant-line windows across 3,917
source paths, including extensionless commands and bundled sources. Fourteen
backup, HTTP, watchdog, statistics, CA-bundle, transfer and provisioning fixture
builders across eight suites now reuse `LibraryFixtureTestCase::pmssLibraryFixture()`.
Caller setup, library/module order, scenarios and assertions stay local. Static
comparison preserves embedded literals after accounting for the shared namespace
prefix, ordered loader descriptors and test names. Runtime LOC delta: 0; test PHP
LOC delta: -15; behavior concepts delta: 0; duplicated assembly sites: -14.
Shared helpers, cooling-period files and protected harness paths are unchanged.
Changed-file PHP syntax passes; test execution stays on the testing VM/CI.

Ten process-cleanup, nginx-cursor, mount and traffic suites reuse the existing
`FunctionObservationTestCase::pmssObservationRowsSource()` for ten more row
envelopes. Static reconstruction recovers the original suites byte-for-byte,
apart from the helper import. Runtime LOC delta: 0; test LOC delta: -10;
behavior concepts delta: 0; duplicated envelopes: -10. PHP syntax passes on the
devbox; execution remains on the testing VM/CI.

Ten media-stack, cgroup, host-statistics, managed-backup, JSON-reader, rsyslog
and quota suites reuse `testing/outputFixture.php`'s `pmssTestingCaseRowsSource()`
for case serialization, top-level traversal and JSON output. Setup, tuple bindings,
fault loops, shims and assertions stay with each suite; four accumulators adopt
the helper's row name. Runtime LOC delta: 0; test LOC delta: -9; behavior concepts
delta: 0; duplicated case envelopes: -10. The shared helper and protected harness
are unchanged. Devbox checks PHP syntax; execution stays on the testing VM/CI.

Web-root lock cleanup, blkio selection, iptables input, rTorrent readiness and mdadm
root-input fixtures use `FunctionObservationTestCase::pmssObservationFunctionsFixture()`
for imports, caller setup and ordered exports. Embedded PHP, export order, warning
policy, scenarios and assertions stay unchanged; production runtime LOC delta: 0;
test LOC delta: -10; behavior concepts delta: 0; duplicated assembly sites: -5.
Tests run on the testing VM/CI; devbox checks changed-file PHP syntax only.

Fourteen input-observation fixtures share `testing/InputObservationTestCase.php`
for ordered observation imports, child-local input helpers, caller shims, warning
promotion and namespaced library loading. Callers retain namespaces, import order,
module order, shim bodies, input matrices and assertions. Fixtures with different
helper dependencies or warning timing retain their own setup. Runtime code and the
protected harness are unchanged; tests run on the testing VM/CI, with changed-file
PHP syntax checks on the devbox.

Duplication fingerprints select candidates; they do not prove equivalence.
For fixtures that assemble PHP strings, compare the embedded source before
extracting the surrounding wrapper. Treating a heredoc as one normalized literal
hides different shims, input traversal and result projections, as seen in
`BlockDeviceLeavesInputSafetyTest`, `MediaStackBootInputSafetyTest`,
`MediaStackPortInputSafetyTest` and `RootCleanupJournalInputSafetyTest`.
Likewise, process-cleanup matches must retain pipe count, close order,
terminate-versus-reap policy and throwable precedence. Similar syntax alone
does not establish a shared operation. Customer command cleanup also requires
the [delivery prerequisite](security/testing.md#customer-command-cleanup-consolidation-prerequisite)
under ADR 0022 before extraction; the local skeleton inventory cannot prove
external retrieval allowlisting or helper delivery order.

Command-pipe, lock-lifetime, fio-cleanup, IOPS-tail, private-temp and paired
build-probe fixtures pass single-use child-source compositions directly to
their runner or return them from the source factory.
Kernel-state, link-speed, root-guard, verified Docker-read and ownership-cleanup
fixtures follow the same composition, without intermediate program variables.
Standalone distro, CLI-exit, executor-freshness, Node.js and version-cache
fixtures also compose single-use preparation stages at their consumers.
Keep reusable scenario bodies and incremental export loops explicit; preserve
embedded source bytes, export order, case matrices and assertions.
Heartbeat, memsw, metadata-fetch, port-manager and restart-grace fixtures follow
this composition too. Docker installer fixtures reuse the entrypoint file-source
helper's default directory relocation and retain dependency includes.

Ioping latency extraction requires array captures with string value and unit
fields before field access or conversion. Malformed summaries retain `null`;
malformed sample containers retain `[]`, and malformed rows use the existing
skip path. Native units, ordering, zero and overflow handling stay unchanged
(ADRs 0162 and 0220). `RuntimeIopingCaptureSafetyTest` substitutes capture shapes
after native matching without launching probes; execution stays on the testing
machine, with changed-file PHP syntax checks on the devbox.

Median calculations retain their sorting, arithmetic and empty-input contracts.
`runtime/ioping.php` sorts numerically and casts both middle samples before its
overflow-aware average (ADR 0162). `storageBenchmark/report.php` uses default
sorting and adds the selected native values before division, with an overflow
fallback. `cgroup/dynamicIopsAllocation.php` sorts numerically and computes
`low + (high - low) / 2`; changing that order can change floating-point rounding.
Their empty-input defaults are respectively `null`, `0.0` and `1.0`. The whole-tree
DRY audit identified these as candidates, not three interchangeable copies;
any shared primitive must preserve these distinctions at the existing callers.

Fio option-boundary tests share `testing/StorageBenchmarkFioTestCase.php` for
output stubs, the baseline job and fixed success payload. Five suites consume
command, input and fixture values directly, removing six single-use bindings.
Quoting faults, matrices, command expectations, event assertions and test names stay local.

Invalid stream fixtures share `pmssTestingInvalidStreamValues()` in
`testing/inputFixture.php` for scalar, container, closed-stream and live-context
inputs. Callers retain scalar variations, additional live streams/processes and
non-consumption assertions. Resource-reader and fio fixtures reuse that module's
counted conversion objects and memory-stream builders; fault scenarios stay local.
Traffic collection, custom-config diagnostics and mount-identity fixtures reuse
the counted conversion trap too. Inventory capture and bounded stream-write fixtures
share memory-stream construction; input matrices, position checks and cleanup stay local.
Ten text-container fixtures share `pmssTestingTextContainerCapture()` for input
construction, pre-close resource observation, native cleanup and conversion counts.
Callbacks retain case matrices, warning-handler restoration, stream-position checks
and assertions; custom reports select the captured result. Original throwables
propagate after cleanup. The two RAID fixtures in the cooling period retain their
existing lifecycle. Tests run on testing machines; devbox checks syntax only.
File-reader and managed-backup fixtures also share its path-snapshot and opened-file
metadata mutations. Callers retain native or synthetic baselines, type modes,
substitution fields, unavailable-case names, observation order and assertions;
the history fixture applies mutations only to its rotated source.

Storage-history metadata, dd capture streams, SCGI queue counters, access-log
metadata and scheduled-backup result fixtures use `pmssTestingFieldMutations()`
for one-field substitutions. Baselines, malformed values, missing-field cases,
resource observations and assertions stay local; production code is unchanged.

Account-command, staged-file and web-root recovery fault fixtures import the
existing `processFixture.php` case, capture and memory-stream primitives. Keep
scenario selection, first-attempt fault policy, output records and assertions
local; observe leaked handles before shared fixture cleanup closes them.
Use `source()` for namespace/import setup and `caseKinds()` for keyed exception/error
resets; select imports explicitly when a fixture retains local adapters.
Fio cleanup/quoting, benchmark removal and stream-close fixtures use these resets;
reservation metadata and close faults share `observe()` / `releaseThenObserve()`.
Keep throwable identity, paired-case order and post-release observations explicit.
Compound cases share `caseFaultKeys()` for ordinary outcomes and refusal markers;
callers retain any unavailable-operation markers and throwable-identity projections.
Import the shared observer directly when a local wrapper only forwards its result.
Case-dependent wrappers and operation shims reuse that return value, retaining
their refusal policy and performing required resource mutations before observation.
Benchmark, log, reservation, SCGI, stderr and watchdog fault fixtures reuse
`pmssTestingOperationCapture()` for results and throwable identity. Pipe-close
fixtures share `pmssTestingStreamOperationCapture()` for leak counts before cleanup.
Descriptor-free web-root fixtures pass operations and arguments directly to
`pmssTestingOperationCapture()`, retaining references for mutable statistics.
Integrity-budget, root-cleanup, GPU-creation, artifact-callback, transfer-handover
and GUI-queue fixtures also share result/throwable capture. Their original catch
classes, sentinel messages, exit-code projections and identity assertions stay local.
Config-lock and support-command fixtures share `releaseThenObserve()` for
post-release faults and selected return values, keeping their fault matrices local.
Restart-lock, dpkg and iptables staging fixtures also share result/throwable capture;
retain output sentinels, reference arguments and diagnostic projection at each caller.
Root-cleanup discovery, access-log readers, managed-file refresh and relay cleanup
fixtures share `ProcessFixture\observe()` and `fault()` for event recording and
selected throwable dispatch. Keep event-field projection and relay close-fault
precedence in local adapters; case matrices, throwable identity, event order and
stream-lifetime assertions remain explicit. Boot, integer-setting, umask, lock
metadata and backup fixtures use the same observer; parser diagnostic mutation
still precedes its fault. Lock snapshots reuse ordered field substitutions and
the shared string-conversion trap. Resource field/tail and storage-health inventory,
NVMe metadata and capture-result fixtures use that observer too. Inventory capture
setup and ordered SMART/NVMe/RAID snapshots each have one local adapter; input
matrices, payload checks, command bytes and timeouts stay at their scenarios.
Resource-reader/tail, ioping-target, account-directory and network-transaction
fixtures use `ProcessFixture\operationObserve()` for trace reset and result pairing.
Multi-reader callbacks retain call order and pair their result tuple with the trace;
scenario inputs, expected values, command bytes and refusal checks stay local.
Benchmark commands, rTorrent transitions, account I/O checkpoints, moved-service
stops and support diagnostics share that capture too. Numbered fault positions,
compound lifecycle observations and expected traces remain with their scenarios.
Tests execute on testing machines;
devbox verification checks changed-file PHP syntax only.
WebUI marker readers select a callable and argument list before capture, without
a dispatch callback. Fault matrices, ownership observations and assertions stay local.
Characterization fixtures share `pmssTestingOperationSnapshot()` for result and
exception class/message records; identity-sensitive fixtures retain the raw capture API.
Single-fault stream fixtures iterate `ProcessFixture\caseFailures()` for ordinary
runs or paired exceptions/errors. It decodes trailing `-throw` cases or accepts
an explicit phase, resets common observations and preserves throwable identity.
Scenario-specific state, phase selection for unsuffixed cases and assertions stay local.

Udev rule appliers share `pmssUdevRulesApply()` in the existing updater command
library: reload failure stops activation; later action failures still allow settle.
Callers retain selectors, warnings, managed-file gates and render-deny ACL read-back.

Systemd slice text fixtures call `pmssSystemdSliceRender()` directly and reuse
`pmssSystemdSliceTasksTemplate()` for the common TasksMax template. Keep fixture
records explicit when a scenario mutates prepared files or reruns convergence.

In-process stdout fixtures use `TestCase::pmssCaptureStdout()` for buffer setup,
capture and exceptional cleanup. Deluge patch catalogs, boot relaunch passes,
Pikkumies pages/status and RAID tables retain their calls and assertions at the
scenarios. Installer, reservation, storage, Docker, throttle, tracker, delivery
and web-root fixtures reuse `testing/outputFixture.php` for stdout capture. Installer faults retain
class/message snapshots; reservation faults retain throwable identity and leak
observations. Child fixtures use `pmssTestingRemoveTree()` for temporary-tree
cleanup instead of declaring another recursive remover. Execution belongs on
testing machines; devbox verification checks changed-file PHP syntax only.
Benchmark dispatch, account-refresh retry, compression delivery, legacy qBittorrent
launch and Welcome feed fixtures also share `pmssTestingStdoutCapture()`; reports,
by-reference diagnostics, fault identity and buffer-balance assertions stay local.

The 2026-12-04 whole-tree DRY audit scanned 3,488 tracked source files. Remaining
stdout-buffer sites need their scope and observation contracts preserved:
`FilemanagerSkeletonContractTest` uses the include-created `$cfg` after capture,
and `userUpdateEnvironmentCharacterizationTest` reads variables assigned by its
injected action. Moving either body into a callback changes those bindings unless
they are explicitly preserved. `IndexRemoteFramesFailoverTest` deliberately opens
an unclosed payload buffer and checks the resulting buffer balance. The audit
stopped without a code change; runtime LOC and concepts deltas were both zero.

The 2026-12-06 recheck inventoried 3,557 source paths by extension, PHP prefix or
shebang, including extensionless commands and bundled code. Eight-line windows
(200-byte minimum, variable normalization) matched the three panel loader fallbacks.
[ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md) retains their local
preflight until helper-version delivery is guaranteed; `PanelFacadeLoaderCompatibilityTest`
covers legacy/current loading and refusal. Complete-body comparisons found no
three-copy function group of at least 45 tokens after normalizing variables,
identifiers and literals across non-bundled, non-test PHP-bearing paths.
Comparing 566 embedded function-bearing fixture fragments found two exact
three-file groups of at least 25 tokens: customer close adapters already delegate
to `pmssTestingMemoryStreamClose()`, while lighttpd adapters snapshot surviving
bytes before closing. These matches do not establish a substantial runtime arc
or resolve the customer delivery prerequisite. No extraction was made; cumulative
runtime LOC and concepts deltas remain zero. Tests stay on the testing machine.

Watchdog, switch-lock, managed-handle, permission and SCGI close shims also use
`pmssTestingMemoryStreamClose()`, retaining scalar/array event shapes, close-fault
identity, false results and ownership observations before fixture teardown.

The recheck at `feda8b0f2` compared normalized function bodies across 2,170
non-bundled PHP paths and six-line windows across 1,072 non-test source paths,
including extensionless PHP and shebang commands. Five matching windows above
180 normalized bytes all selected the same three panel-loader fallbacks.
Literal-normalized function groups above that threshold selected development
tests only. These fingerprints do not prove semantic equivalence or resolve
ADR 0322's helper-version delivery prerequisite; the architectural stop rule
ended the run without extraction. Runtime LOC and concepts deltas remain zero.

The recheck at `aaea2db5d` inventoried 3,574 tracked source paths, including
extensionless commands and bundled code. Seven-line runtime windows (170-byte
minimum, variable normalization) again selected the three panel-loader fallbacks;
five-line windows above 140 bytes found no three-file group in the additional
non-`.php` first-party sources. Short token windows also matched account selectors
and process cleanup across delivery boundaries, without establishing equivalent
policies. ADR 0322 still requires independent facade delivery. A fixture-report
extraction into `testing/processFixture.php` would select 179 development test
files by direct include references, exceeding this lane's 100-file test-scope
limit. No extraction was made: the architectural stop applies, protected and
cooling-period files stay untouched, and runtime LOC and concepts deltas are zero.

The 2026-12-07 recheck at `e84e6c00d` inventoried 3,671 tracked source files by
extension, PHP prefix or shebang. Six-significant-line windows across 1,119
non-bundled, non-test files (140-byte minimum, variable normalization) found six
overlapping three-file groups, all in the same panel-loader fallbacks. Function
body comparisons across 2,200 non-bundled PHP-bearing files found no three-file
group of at least 35 tokens after normalizing variables, identifiers and literals.
Reading the three facades and ADR 0322 confirmed that shared loading still needs
the delivery guarantee specified there; `PanelFacadeLoaderCompatibilityTest`
retains the absent-batch-API contract for older loaders. The architectural stop
rule applies: no extraction, runtime LOC delta 0 and concepts delta 0. No runtime,
cooling-period or protected harness files changed; tests remain on the testing VM.

The recheck at `96a77d8e3` inventoried 3,681 source paths from 5,376 tracked
paths by extension, PHP prefix or shebang. Six-significant-line windows across
1,139 paths outside tests and known bundled trees (140-byte minimum, variable
normalization) found seven overlapping three-file groups, all in the same panel
loader fallbacks. Reading the three facades, ADR 0322 and
`PanelFacadeLoaderCompatibilityTest` confirmed the unresolved delivery prerequisite
and the legacy loader's absent-batch-API contract. The architectural stop applies;
no extraction was made. Runtime LOC and concepts deltas are zero. Only this audit
record changed; no PHP or shell syntax checks apply, and tests stay on CI/the VM.

The recheck at `a33dd9163` inventoried 3,589 source paths from 5,378 tracked
paths by extension, PHP prefix or shebang. Six-significant-line windows across
1,077 paths outside tests and known bundled trees (140-byte minimum, variable
normalization) found seven overlapping three-file groups, all in the same panel
loader fallbacks. Comparing 4,015 function declarations in non-test, non-bundled
`.php` files found no three-file body group of at least 35 tokens after variable
and literal normalization. These thresholds do not exclude other duplication.
Reading the three facades, ADR 0322 and `PanelFacadeLoaderCompatibilityTest`
confirmed that extraction still requires the unresolved delivery guarantee.
The architectural stop applies: no extraction, runtime LOC delta 0 and concepts
delta 0. Only this audit record changed; tests remain on CI/the testing VM.

The 2026-12-09 recheck at `4006bce0d` inventoried 3,731 source paths among
5,430 tracked paths, including bundled code and extensionless entrypoints.
Six-significant-line windows (140-byte minimum, variable normalization) found
945 repeated groups; only eight contained three eligible first-party files,
all overlapping panel-loader fallbacks. The non-test/support comparison covered
1,099 first-party paths. A separate five-line variable/literal-normalized pass
also selected include lists, iterator construction and path-segment setup.
Eight-line development-test windows (250-byte minimum, variable normalization)
found no three-file group. These thresholds do not exclude other duplication.
The facades, customer statistics contract and `PanelFacadeLoaderCompatibilityTest`
retain ADR 0322's unresolved delivery prerequisite and absent-batch-API contract.
The architectural stop applies: no extraction, runtime LOC delta 0 and concepts
delta 0; consolidation remains unmet. No PHP/shell files or symbols changed,
so syntax checks and deleted-symbol searches do not apply. Tests stay on CI/the VM.

The recheck at `5a0e0ec4c` inventoried 3,733 source paths among 5,432 tracked
paths, including extensionless commands and bundled sources. Variable-normalized
three-significant-line windows (80-byte minimum) across 1,098 paths outside
known bundled, test and testing-support trees found 18 three-file groups. Matches
included panel-loader fallbacks, iterator setup and customer command cleanup;
source review retained their distinct delivery, traversal and cleanup contracts.
Complete-function comparisons covered 4,011 runtime and 11,289 test declarations,
balancing interpolation braces and normalizing variables and literals. No group
spanning three files reached 35 tokens. These thresholds do not exclude other
duplication. The facades and
`PanelFacadeLoaderCompatibilityTest` retain ADR 0322's unresolved delivery
prerequisite and absent-batch-API contract. The architectural stop applies;
consolidation remains unmet. Runtime LOC delta 0; concepts delta 0. Only this
audit record changed: no PHP/shell syntax checks or deleted symbols apply; tests stay on CI/the VM.

The 2026-12-10 recheck at `4cf841fb9` selected 3,647 tracked source paths by
extension, PHP prefix or shebang, including bundled and extensionless sources.
Five-significant-line windows (140-byte minimum, variable normalization) across
1,084 paths outside known bundled and test/testing trees found seven overlapping
three-file groups: panel-loader fallbacks and recursive-iterator construction.
Complete-body comparisons found no three-file runtime group of at least 50
tokens after variable/identifier/literal normalization. A fuzzy pass over 2,304
named functions outside excluded bundled/test trees (50–1,500 tokens, seven-token
shingles, Jaccard similarity at least 0.55) also found no three-file group.
These thresholds do not exclude other duplication or establish equivalence.
Reviewed iterator callers inspect ownership, build a validated manifest or
validate standalone bootstrap snapshot links; their shared setup does not
establish interchangeable traversal policies. The facades, customer statistics
contract and compatibility test retain ADR 0322's unresolved delivery prerequisite
and absent-batch-API contract. The architectural stop applies: consolidation
remains unmet, runtime LOC delta 0 and concepts delta 0. Only this existing audit
record changed; syntax/symbol checks do not apply. Tests remain on CI/the VM.

Warning-free input fixtures share `pmssAssertNoPhpWarnings()` for PHP error-handler
installation, capture and restoration. Keep malformed inputs and expected values
at the callers. Every captured warning fails the shared empty-capture assertion;
callback exceptions still propagate after handler restoration. Stream cleanup
stays outside the callback when it must run after the handler is restored.

Operator path-occupancy checks share `pmssPathExistsOrLink()` so dangling links
still count as occupied. Keep type, owner, parent and operation guards at callers.

Customer native shutdown polling shares `pmssCustomerNativeWaitForExit()` in the
existing AppProcess part. Apps, Configure and qBittorrent containment retain
their PID selectors, signal checks, budgets and return values. Only an empty
PID array proves exit; every failed probe retains its pause, including the last
one. Boundary and fault fixtures use injected observations and pauses only.

The 2026-12-21 mode-3 review compared exact and variable-normalized significant
line windows across operator libraries and customer PHP, then inspected older
traffic/resource processors, cgroup CLI planning and transfer category handling.
The three-file matches were panel facade compatibility preflights governed by
ADR 0322. AppProcess and ActionJs decomposition also reaches ADR 0022's external
delivery prerequisite; the existing TODO records why native start/stop helpers
remain in the independently healed AppProcess part. The architectural stop
applies before extraction. Runtime LOC delta: 0; concepts delta: 0; no behavior
lock added; the simplification objective remains unmet. Only this record changed;
verification is documentation diff/whitespace review, with tests left to CI/the VM.

Operator CLI, anchored permission paths and pinned archive validators reuse
`pmssPathRelativeStringIsSafe()` for lexical components. Absolute-path framing,
control-byte rules, archive types, prefixes and empty-component policies stay
with each caller; the shared check performs no filesystem access.

Source-contract fixtures use the existing repository assertion helpers for
required and forbidden fragments. Keep each file's checks together so shared
contract tables avoid duplicate reads and local assertion loops.
Template defaults, torrent-client launch/configuration, package-change signals,
panel-session decisions, crontab ownership, installer self-update and watchdog
lock handoff use these same helpers. Keep test methods,
fragment bytes, ordering checks and per-fragment diagnostics at the callers;
the protected common harness needs no change for additional adopters.
Console, Deluge proxy, nginx defaults, bootstrap, mail and service-watchdog
contracts also use those shared readers and assertions. Required, forbidden and
ordered checks reuse one acquired source when combined; scoped parsing and
generated-file observations retain their own reads. Individual test methods,
fragment bytes and ordering diagnostics remain at their callers.
Ioping, dist-upgrade, watchdog locks, Pikkumies documentation and customer helper
inventory checks use the same readers, preserving file-type guards, section
boundaries, substring counts and diagnostic messages.
Bootstrap, cron-audit, rotation and moved-state source fixtures reuse the checked
repository reader; prologue stripping, section parsing and child execution stay local.
First-occurrence ordering checks use `assertOrderedStrings()` or
`pmssAssertRepoFileContainsOrderedStrings()` instead of local position variables.
Keep offset searches and last-occurrence checks explicit; they have different semantics.
Positive regex-only observations use `assertMatches()` directly, preserving pattern
bytes and custom diagnostics. Capture extraction, exact match counts and compound
predicates keep their explicit `preg_match()` or `preg_match_all()` observations.
Fragment-only source assertions call the corresponding direct repository helper,
including combined required/forbidden checks across several files. Reserve
contract tables for regex checks or checks combining fragments with ordering.
Preserve fragment order, one read per file and diagnostic prefixes when removing wrappers.
Forbidden-only batches use the combined helper with an empty required list to avoid
per-fragment reads; custom prefixes use the string assertion after one checked read.
Installer contracts follow the same rule: fragment-only cases call direct helpers,
while checksum regex cases retain individual rich contracts in their original order.
Account configuration, managed writes, proc isolation and lifecycle/maintenance
guards use direct fragment assertions too; maintenance phase ordering retains
its single rich contract without an outer file map.
Generated panel, route, quota, launch, preflight and PHP-ini text checks use
`assertStringContainsAllStrings()` and `assertStringContainsAndOmitsStrings()`
for repeated fragments, retaining caller-owned bytes and assertion order.
Generated-text checks with only fragments call these assertions directly;
reserve `pmssAssertStringContract()` tables for regex or ordering checks too.
CI excerpts and lighttpd rendering use the same direct text observations;
Transmission ordering checks reuse their acquired source. Fixed TLS fixture
paths live in a private constant rather than a forwarding method.

Dynamic IOPS policy, cycle, latency, monitoring and probe fixtures group strict
field checks with `TestCase::pmssAssertArraySubsetSame()`. Expected values and
field order stay at the callers; exact-shape checks, numeric tolerances and
scenario loops remain explicit.
Package recovery, cleanup, diagnostics, quota, firmware, timer, nginx and
torrent-client result fixtures use that same helper for adjacent field checks.
Null expectations still require a present key; nested arrays keep strict equality.
Positional command observations use the same subset helper without unpacking
fields solely for assertions; command-fragment checks stay at the caller.
Resource-list columns, maintenance event slots, frame definitions and Docker PID
maps use the same strict batches, preserving expected order and extra fields.
Welcome/support payloads, rootless Docker publication, storage notice CLI results,
network rule sets and boot activation traces follow the same batching rule;
distinct per-field diagnostics stay explicit and case labels remain batch prefixes.
Catalog flags, BFQ counter samples, provisioning summaries and certificate-renewal
plans use these strict field batches too, keeping scenario boundaries explicit.
Cleanup fault fixtures compare complete expected batches directly; equality also
checks row counts, retaining all fault cases, leak checks and ordered event traces.
Acquisition and cleanup fixtures derive batches from parent-owned cases, omitting
echoed case/reader labels; pinned-file mode counts come from expected opens, not observed counts.
Backup-close, web-root rollback/copy/restore and paired build-probe fixtures use
these batches without separate row indexes or count assertions. Build read cases
and path-dependent launch expectations stay parent-owned; copy/path inputs are
embedded directly rather than encoded through fixture-only environment keys.
The rTorrent launch, process inspection/readiness, watchdog transition and session
preflight fixtures also embed parent-owned cases with `var_export()`, retaining
child isolation, default overlays, virtual clocks, exit capture and ordered traces.
Quota report/header recovery, media-stack port and user-creation rollback fixtures
use the same parent-derived batches; port observations project only their existing
asserted fields. Short-header and user-creation inputs are embedded directly too;
short-header cases retain compact JSON and native float metadata in the inline argument.
Backup-close, verified-open metadata, traffic-marker/cooldown and version-source
fixtures expand their input combinations in the parent alongside expected records.
Children consume those ordered inputs without duplicating the scenario catalogs.
Managed-backup, rebuild-probe and opened-permission fixtures compare complete
batches without manual row cursors. Memsw write and cleanup-age fixtures build
expected batches from parent-owned inputs; fault families, cutoff extremes,
resource observations and operation order remain explicit.
Permission and private-workspace fixtures share parent-owned phase catalogs;
direct-throttle cases batch isolated observations, and kernel snapshots share one traversal.
Managed-handle, torrent-lock and configuration-publication fixtures keep scenario
catalogs in the parent and compare ordered batches without echoed case labels.
Systemd timer matrices likewise compare complete batches, retaining exit checks.

Inline child fixtures run at PHP's top level, where loop variables already share
storage with same-named `$GLOBALS` entries. File, pipe, snapshot, systemd and
throttle fixtures omit redundant self-assignments; callback-local publication,
per-case resets, input matrices and assertions remain explicit.

Process and monitoring fixtures use `TestCase::pmssWriteFiles()` for ordered
file trees and `pmssWriteSymlinks()` for executable, namespace and descriptor links. The shared
fixture trait creates parents once; callers retain field bytes, absent entries,
directory modes and link targets, including dangling targets. Monitoring callers
retain newline normalization and explicitly create deliberately empty directories. Process-selection
assertions stay with their tests and execute only on testing machines.

Torrent store, virtualenv, web archive, port and custom-config fixtures reuse
the same checked writers for parent creation and payload writes. Selected-build
links use `pmssWriteSymlinks()`, preserving relative and dangling targets. Keep simulated
installer return values and staged missing-file cases explicit; these exercise
runtime failure boundaries rather than fixture setup. Empty directories and
permission transitions remain separate from file publication.
Archive cleanup and config-backup fixtures reuse shared parent creation too,
retaining creation modes, explicit byte-count checks and post-operation observations.
Torrent selection, recovery, convergence and launch fixtures delegate populated
link parents to that writer too; retain empty directories observed before selection.
Repository discovery, bootstrap staging and ruTorrent fixtures batch related writes
through the same helper, preserving publication order and exact payload bytes.
Let checked writers create populated parent directories; retain explicit setup
for empty directories and pass the original creation mode to the writer.
Media-stack fixtures create empty temporary directories directly, without
placeholder files, and batch adjacent payload writes through `pmssWriteFiles()`.
Nginx, systemd, refresh-marker and resource-metric fixtures follow this rule;
empty fixture trees call the temporary-directory allocator directly.
Resource-counter trees and virtualenv executables call the checked writers directly;
avoid local forwarding helpers that add unused parameters or another publication name.
Resource-state, port-namespace and user-file fixtures call `pmssMakeTempDir()` and
`pmssEnsureDir()` directly instead of private directory-forwarding methods. Keep
prefixes, modes, per-call allocation and missing-home scenarios at their callers.
Temporary PAM files, repository refusals and ARR installer fixtures likewise
delegate cleanup to tracked paths. Compose allocation with checked publication;
a freshly allocated empty log needs no second write. Keep metadata checks,
cache resets and cleanup of updater-created workspaces explicit.

Traffic, resource-limit, filesystem-reader and watchdog setup writes use these
checked writers too. `pmssWriteSerializedFixture()` retains object and scalar
rejection payloads; simulated runtime writes remain explicit operation callbacks.
Tracker backups, refresh/preinstall markers, host-stat logs, WireGuard sentinels,
legacy-installer spools, journald templates, Deluge patches and panel frames share this path.
Session-history modes, kernel blacklists, benchmark samples and backup archives
also delegate populated parent setup to the checked writers, retaining creation modes.
PSI samples, benchmark reservations and invocation logs use the same writers;
malformed JSONL/BOM bytes retain explicit append fixtures, and named RAID links
delegate parent creation to the shared symlink writer.
Keep deliberate file-type changes, permission transitions and injected writers explicit.

Executable test fixtures use `pmssWriteExecutableFile()` for the shared write
and mode application. Keep stub bytes and paths at each test, passing the
existing file mode explicitly when it differs from 0755. Permission-failure
scenarios and later mode transitions retain their explicit `chmod()` calls.

Temporary account fixtures share their home-root setup through
`TemporaryHomeRootTestCase`; individual cases opt in with
`TestCase::pmssTrackTempRootAsHomeRoot()`. Both retain the existing temporary-root
fallback and restore absent, empty, or populated prior overrides after each test.

Development fixtures use `TestCase::pmssExecShellCommand()` for captured shell
results, with explicit redirection overrides when stderr must remain inherited
or go to a file. The shared account-path callback adapter and gzip tar fixture
builder use that same execution path. Fixture-specific arguments, archive
members, malformed-member transforms, exit checks and content assertions stay
with their tests; these fixtures run only on testing machines.

CLI and source-contract fixtures call `pmssRunRepoPhpScript()`,
`pmssRunRepoPhpScriptCommand()` and `pmssReadRepoFile()` directly instead of
local forwarding methods. Keep script paths, argument order, environment
overrides and output assertions at the scenario; fixture trees compose the
existing temporary-directory and checked-publication helpers directly.
Error-page contracts likewise call the shared assertion reader directly;
nginx failure events and single-use archive inspections stay with their scenarios.
FireQOS apply/reconcile scripts, paired stream/stat fixtures and boot sysfs trees
also stay at their sole call sites, preserving embedded bytes and scenario order.
Systemd, TTY, command-setup and benchmark fixtures consume single-use case catalogs
at their traversal, preserving case order, numeric diagnostic keys and assertions.
RAID scrub fixtures read optional command logs through `pmssReadFileOrEmpty()`
directly, preserving the empty-string fallback without a local forwarding method.
App-profile observations and discarded rTorrent logs use the fixed-result
callback factory, retaining argument-dependent and recording callbacks explicitly.
Unobserved repository logs use the same no-op callbacks; single-use loggers go
directly to their consumer. Log-only captures use `pmssArrayLoggerMessages()`.
GRUB observations use the shared array logger; storage probes, console cleanup
and watchdog grace fixtures share fixed-result callbacks and invocation recording.

Torrent-client fixtures, hardware probes, watchdogs, account restart space,
held-block observations and installer gates use `TestCase::pmssMakeCallbacks()`
for fixed operation results, with optional call-order recording. Literal results,
including false, null and empty arrays, stay in each test's operation map;
argument-dependent, stateful and throwing callbacks remain explicit. This shares
one callback factory without changing assertions or runtime service behavior.
Media-stack launch captures and php-cgi drift probes share these existing callback helpers;
boot and network watchdog fixtures batch checked writes and reuse acquired source text.
Torrent configuration, port and transfer fixtures also use it for fixed mutation,
account, PID, restart and RPC results. Child-process stubs stay self-contained;
identity mutators and callbacks that validate arguments or record effects stay explicit.
Network routes, netconsole logging/steps, systemd recovery and refused rewrite
results use the same factory; partial Deluge writes retain each injected byte count.
Fixed-result invocation checks use its event log instead of custom counters,
including refusal gates, Deluge patching and stopped-client restore. Empty or
single-event assertions retain the expected call counts; stateful callbacks stay explicit.

AI launcher tests share their temporary-directory setup, valid account state,
passthrough cases, explicit-environment matrix and result assertions through
`AiToolsLauncherTestCase`. Provider-specific arguments and refusal variants stay
in each test; runtime launcher code and its credential handling are unchanged.

Pikkumies preinstall markers and detached-job cleanup validate the entire state
directory path with the shared path guard before creating directories or touching
account files. Empty, relative, NUL-containing, dot-segment and redirected paths
use the existing false/null or updater skip results. Valid missing directories,
trailing slashes, marker names and leaf-symlink cleanup keep their prior behavior;
`PikkumiesPreinstallHookTest` covers rejected ancestors and unchanged file bytes.

Pinned remote installers share the version-match and guarded stale-binary
decision. The stale-binary helper handles absent paths as success; its path
safety and failed-removal checks remain in one place.

The Deluge command-link helper rejects a destination identical to its package
binary source before unlinking anything. NUL-containing paths also fail before
filesystem access. Normal `/usr/bin` to `/usr/local/bin` links and dry runs keep
their existing results; `DelugeCommandSymlinkTest` covers the rejected inputs.

Per-user nginx generation shares one guarded subdomain write and one final
primary-route write for active and suspended accounts. Their prerequisite
checks remain distinct: suspended users need a static template, while active
users need the torrent marker and a usable lighttpd port. An absent active
primary template still leaves the generated subdomain route in place.
`NginxConfigWriteGuardTest` locks the rendered routes and cleanup decisions.
Primary-route templates use the same token substitution for active and suspended
accounts; only active routes resolve port tokens, and unknown tokens remain intact.
Legacy Deluge port lookup runs only when the selected active template uses its token.

Pinned remote archive steps reject control bytes in archive names, source
directory names, and workspace paths before downloading or constructing the
destructive cleanup command. Valid names keep the existing extraction flow;
`RemoteBinaryHelperTest` covers rejected inputs without network access.

Torrent-client store scans reject group- or world-writable existing directories
in the managed path chain, even when ownership is correct. Ordinary private and
read-only directories retain their previous result; `TorrentClientsStoreTest`
covers rejection before installation.

The lighttpd watchdog's incremental nginx reader closes its log stream in
`finally`, including when metadata checks, state loading, seeking, or parsing
throws. Exceptions continue to propagate without publishing a new cursor.
Normal cursor bytes, partial-line retries, and recovery decisions are unchanged;
`LighttpdWatchdogNginxLogTest` covers exceptional cleanup and legacy behavior.
Failed reads, partial-line rewind failures, and unavailable cursor positions
leave the prior state untouched so a later run can retry the same evidence.
Complete lines before a partial final line still advance the cursor normally.
Opened-log sizes must be native nonnegative integers before state loading or
cursor selection. Missing or malformed sizes return no actions and close the
stream without consuming saved state. Valid first-run baselines, empty logs,
rotation handling and recovery thresholds remain unchanged.
`LighttpdNginxReaderCloseSafetyTest` covers this metadata boundary with memory
streams; execution stays on the testing machine, with changed-file PHP lint here.

Counter-state updates release their lock even when reading prior state or
calculating deltas throws, as well as when persistence throws. The original
throwable propagates; normal deltas, payload bytes, and failed-open behavior
remain unchanged. `ResourceLogHelpersTest` injects read, decode, encode, and
write exceptions and errors, and verifies stream closure and lock reacquisition.

The shared directory reader rejects empty and NUL-containing paths before
calling `scandir()`, retaining `false` for scan failures across PHP versions.
Valid scans preserve ordering, numeric keys, literal names, and caller-owned
symlink policy. `RuntimeDirectoryEntriesTest` covers these boundaries with
temporary fixtures; an empty directory still returns an empty array.
Operator archive, store, staging, installer, linger and process scans share this
reader, retaining their failure policies and entry validation. The standalone
bootstrap and warning-emitting restore scan keep their separate scan contracts.

Web-root reconciliation treats a failed directory scan as a failed traversal,
including during skeleton validation, copy, ownership application, and root
classification. Partial merges report a failed copy instead of proceeding to
state migration. `UserWebRootReconcileTest` covers unreadable skeleton entries.

rTorrent escalation markers are encoded before opening the destination. Failed
JSON encoding returns `false` without creating or truncating a marker; valid
payload bytes and retry timing remain unchanged. `rtorrentWatchdogDecisionTest`
covers malformed UTF-8, existing and absent markers, and legacy JSON escaping.
The shared marker writer reports success only for a complete payload write;
short writes return `false` like other write failures. It retains the existing
locking, empty-payload behavior, and marker bytes without retrying or deleting
partial state. The same test class injects failed, zero, short, and full writes
for scalar and escalation markers.

JSONL and timestamped log append helpers require the complete byte count,
including the newline, before reporting success. Short or zero writes return
`false` like other write failures; timestamped logging can use its existing
fallback and applies the optional mode only after a complete write. Partial
bytes remain in place: no truncation or retry risks overwriting concurrent logs.
`LogWriteSafetyTest` injects incomplete writes and checks successful byte output.
Operator-side watchdog state, pinned-version markers, CLI stubs and catalog
writers share `pmssFileWriteComplete()` with caller-owned path and cleanup rules.

Rootless Docker config publication rejects empty or NUL-containing targets and
requires a complete temporary-file write before metadata changes or rename.
Failed or short writes keep the prior `daemon.json` and remove the partial temp file.
`UserDockerCgroupDriverTest` covers both rejected targets and short writes.

Storage benchmark integer options and block-device/free-space command output
must fit a PHP integer before casting. Size options must also be finite and
below the representable integer limit. Oversized values retain the existing
input/command failure paths; ordinary decimal values keep their output shape.
Size options reject NUL bytes before trimming, including leading and trailing
bytes that would otherwise disappear. Valid whitespace, binary suffixes and
minimum-size diagnostics retain their existing behavior.
`StorageBenchSecurityTest` covers the boundary and oversized inputs.

Regular-file integer reads reject decimal values above `PHP_INT_MAX` before
casting, returning the caller's default instead of a saturated integer.
Representable values, zero, and leading zeroes keep their previous results;
`RuntimeTest` covers these file-boundary cases.

System-stats PSI parsing accepts finite percentage averages up to 100 and
representable integer microsecond totals. Malformed or oversized fields render
as `na`, while valid fields keep the existing slash-joined order and formatting.
`SystemStatsCollectTest` covers the malformed boundary and legacy snapshot.

Systemd integer counter mapping rejects unsigned decimal values above
`PHP_INT_MAX` before casting, including values with leading zeros. Oversized
samples return the existing missing-sample result instead of a saturated counter;
representable values retain their integer mapping. The systemd slice property
characterization test covers both boundaries.

CLI diagnostic-and-return paths use `pmssCliReturnWithStderr()`, passing the
complete message and status unchanged; the helper does not exit or add a newline.

Whitespace column parsing belongs in `pmssConfigLineColumns()` from the runtime
library. Pass the existing minimum column count and `[]` for command output
whose `#` tokens are data; keep field validation and failure reporting in callers.
Raw observations that already reject NUL corruption use `pmssObservedLineColumns()`
in the same module. It refuses non-strings and NULs before normalization, then
shares column splitting with no comment filtering. Host/CPU statistics, resource
records, package recovery, SCGI queues and socket-collision observations retain
their existing type, numeric, duplicate, fallback and bounded-remainder policies.
ARP and module tables use `pmssConfigRows()`. WireGuard peer blocks keep `# user`
markers with `[]`; account public-key lists filter `['#', ';']` while retaining
source indices for diagnostics. Monitoring rules and legacy port cleanup use the
default `#` policy. Default-route and running-peer readers keep every nonempty row.
APT source/mount-info readers share raw text splitting; rsyslog and proc rows use the filtered/column helpers.
LF/CRLF text readers use `pmssConfigTextLines()` and `pmssConfigTextRows()`;
array readers retain `pmssConfigLines()` and `pmssConfigRows()`. The text helpers
share the array parsers' trimming, source indices, internal spacing, inline
comments, literal `0` rows, minimum columns and split limits. Pass `[]` when
every nonempty line is data, including diagnostic stack traces beginning with
`#`. Readers using other newline rules retain their explicit splitting.
The rTorrent config, monitoring rules, default routes, disk inventory and
WireGuard public-key registry use these text helpers directly. Public-key
deduplication uses one insertion-ordered map; invalid-key diagnostics retain
their original source line numbers.

Parser compression retains source positions and result bytes. Certbot scans
backwards to the last summary marker; whole-file and tail reads share that path.
Cgroup fields consume their wanted map at the first numeric row, even overflow.
Quota normalization preserves trailing empty split fields,
and PSI fields share one unavailable-value path while keeping their existing bounds.
Both Certbot file-read branches enforce the requested byte budget, including
when file size is unavailable or the log grows after stat. Nonpositive budgets
return the existing empty-log summary before file-size or data reads. Stable
whole-file and tail summaries, read-failure summaries, and exception propagation
remain unchanged; `CertbotRenewalLogTest` injects these boundary conditions.

Systemd skip reporting belongs in `pmssSystemdActionSkip()`: pass the existing
reason and description, with `false` for legacy callers that do not record a
profile entry. Keep reason evaluation at its original point in each flow.

Shared slice setup projects numeric overrides into its template token map and
publishes manager artifacts through one ordered managed-write loop. Sizing,
I/O policy, related drop-ins and live refresh have separate owners behind the
original setup include (ADR 0192). The 19-scenario characterization lock retains
rendered bytes, writer metadata, diagnostics, failure boundaries and command order.

Systemd unit discovery matches the complete first column of `list-unit-files`
output. A unit whose name only begins with the requested service name does not
prove that the requested unit exists; on-disk and `systemctl cat` fallbacks
remain available.

When a helper pattern reaches three similar implementations, extract the shared
shape before shipping the third clone. The third implementation is the refactor
trigger, not proof that a duplicated pattern should persist.

WireGuard key derivation needs a credential-transport review before structural
consolidation. `wgEnsureKeys()` in `scripts/lib/wireguard.php` and
`wgDerivePublicKey()` in `scripts/lib/wireguard/guides.php` place private keys
in shell pipeline text passed through `wgKeyMaterialResolve()` to
`pmssCommandCapture()`. That capture helper embeds the text in a `bash -c`
argument, then the process helper passes it to `proc_open()`. Quoting preserves
shell argument boundaries but does not remove private material from process
arguments. Source inspection alone does not establish cross-account visibility
on deployed hosts. A code move would retain this transport; changing it requires
security-focused characterization of private input, overrides, validation,
diagnostics, modes and cleanup. The architectural simplification audit stopped
on this boundary without modifying runtime code or claiming a LOC reduction.

The guide-provisioning split also reaches this prerequisite: both
`wgBootstrapUserGuide()` recovery and `wgSyncUserGuideAddresses()` derive a public
key from an embedded private key. Separating text transforms, bootstrap recovery
and address synchronization must retain that credential boundary in the behavior
lock, including derivation failures before publication. The 2026-12-11 whole-tree
size survey still places `guides.php` first among first-party PHP libraries under
`scripts/lib/` (332 lines, excluding tests). Size alone does not clear this
prerequisite: the survey stopped before implementation under the architectural-issue
rule. Runtime LOC delta and concepts delta are both 0; no new behavior lock was
added, and the net-negative objective remains unmet. Test execution stays on the
testing VM/CI.

The 2026-12-19 mode-3 resurvey compared tracked runtime file sizes and inspected
older diagnostics, resource metering, report rendering, CLI parsing, SCGI and
RAID-check modules alongside the supplied candidates. The WireGuard guide
candidate still reaches the credential-transport prerequisite above:
`wgDerivePublicKey()` builds a shell pipeline containing the private key, and
`wgKeyMaterialResolve()` passes it to `pmssCommandCapture()`. Moving guide
functions would preserve that transport; changing it needs the security-focused
behavior lock described above. The architectural-stop rule applies before
implementation. Runtime LOC delta: 0; concepts delta: 0; no behavior lock added;
the net-negative simplification objective remains unmet. This record changes
documentation only. Cooling-period and protected harness files are untouched;
test execution remains on the testing VM/CI.

Unsigned decimal values that must fit a PHP integer use
`pmssUnsignedDecimalIntParse()` from the runtime value module. It rejects raw
whitespace, signs, non-digits, and overflow before casting, while accepting zero
and leading zeroes. Callers retain their own defaults, minimums, and error text.
Its opt-in whitespace normalization rejects NULs before trimming; scalar readers share that path.
`pmssUnsignedDecimalIntFieldsParse()` decodes string fields atomically while preserving their keys.
Storage, device, transfer and live-stat parsers retain their own shape and arithmetic checks.
Live-stat node parsing rejects NUL bytes in every raw proc snapshot and interface
selector before matching counters; traffic parsing rejects NULs before trimming
log lines. Corrupt observations retain the existing null/zero fallbacks, while
valid counters, whitespace, ignored guest fields and freshness rules stay intact
(ADR 0126). `LiveStatsObservationInputSafetyTest` covers every NUL insertion
position and ordinary inputs using text only. Execution stays on testing machines;
devbox verification checks changed-file PHP syntax only.
`pmssEnvReadDigits()` keeps its documented saturating cast contract.
The sysctl profile's sysfs NIC speed read uses this bounded parser; malformed or
oversized samples retain its 1000 Mbps fallback, while explicit environment
overrides keep their existing `pmssEnvReadDigits()` behavior.

Finite numeric scalars use `pmssFiniteFloat()` from the runtime value module;
`pmssFiniteNonNegativeFloat()` adds the existing non-negative range policy.
Resource and traffic reports, saved benchmark metrics, idle evidence and ioping
readers share the numeric conversion and overflow check. Callers retain their
own regexes, missing-value defaults and whitespace rules. Benchmark idle evidence
also retains its historical float-to-string normalization before conversion.

The sysctl swap-device probe rejects NUL bytes and dot path components before
reading sysfs. Valid device names retain their rotational checks; malformed
names return the existing slow-device result.

The 2026-12-07 decompose survey also inspected storage-health reporting and
acquisition, traffic/resource aggregation, MOTD, quota snapshots, service setup,
and the larger provisioning and panel entrypoints beyond the recent-file list.
It did not establish a substantial, behavior-preserving reduction within the
20-file/2,000-line budget. The 2,163-line bootstrap retains its standalone
recovery contract; the 552-line phase-2 entrypoint explicitly retains its
one-caller web-stack step (`updateCompressionCharacterizationTest`). The
2026-12-10 source review also found that `WebStackSystemdHelperWiringTest` pins
the system-account cleanup selectors there, while `UpdateStep2WebRefreshGuardTest`
checks regeneration, account recovery and final refresh order in that same file.
A phase-2 split therefore needs to preserve those assertions across the new
owners; moving the body alone is neither a behavior lock nor a concept reduction.
The review stopped at the documented WireGuard credential-transport prerequisite
above, with runtime LOC delta 0, concepts delta 0 and no new behavior lock.
The net-negative objective remains unmet; runtime and harness files are unchanged.
Resource codec/live-reader loading must remain independent of aggregation classes
(`ResourceLogCodecCharacterizationTest`). SMART combines both capture streams
and annotates timeouts, whereas NVMe requires successful stdout; sharing their
acquisition policy would change these contracts. Customer helper moves also
need their existing delivery preflight preserved. These observations do not
prove that no further simplification exists. The uncertainty stop rule ended
this survey without runtime edits or a new behavior lock: cumulative runtime
LOC delta 0, concepts delta 0. The net-negative objective remains unmet; existing
tests and the protected harness remain unchanged. No PHP/shell syntax checks
apply to this documentation-only record; test execution stays on the testing VM.

The 2026-12-09 whole-tree size survey additionally compared network-speed
acquisition and resource counter readers. `network/linkSpeed.php` returns
integer Mbit/s, bounds decimal observations, and suppresses host fallback when
a sysfs fixture root is supplied. `motd/network.php` returns display strings,
retains ethtool tokens, and falls back to the configured shaping rate when the
result does not start with a digit. Their similar sysfs/ethtool sequence alone
does not establish an interchangeable reader. Likewise, `resources/v1Counters.php`
lets the first numeric row claim a requested field even when its value is
unrepresentable or reaches the sentinel; the defensive memory-breakdown reader
in `resources/counters.php` overwrites duplicate fields and casts digit strings
directly. Unifying either pair needs those distinctions characterized first.
No safe, substantial reduction was established within this run's scope; the
uncertainty stop applies. Runtime LOC and concepts deltas are both 0, with no
new behavior lock: the requested net-negative outcome remains unmet. This
record changes documentation only; tests remain assigned to the testing VM.

### Third-Instance Refactor Trigger

When code review identifies that a proposed function has the same API shape as
an existing two-function pair, file the refactor issue first, or complete the
refactor if it is already tracked, and represent the third case as data or
configuration. The existing "extract at three call sites" threshold describes
when extraction is warranted; this rule defines when the work must happen. For
example, a proposed
`pmssEnsureXyzBlacklist()` sibling to `pmssEnsureAlgifAeadBlacklist()` and
`pmssEnsureDirtyFragBlacklist()` should become a registry entry behind one
shared blacklist helper instead of a third near-duplicate function.

A subsequent bounded survey examined CLI parsing, agent diagnostics, resource
aggregation, MOTD generation, application installers, AI launchers and web-server
configuration generation beyond the supplied recent-file list. The resource
accumulator already shares window/day accumulation; the AI launcher already
dispatches providers through shared state/decision interfaces while retaining
provider-specific precedence. Merely moving these owners would not establish
fewer runtime concepts. The large `filemanager.php` identifies itself as upstream
Tiny File Manager and remains outside structural-refactor scope. The survey did
not establish a safe, complete net-negative arc within 20 files/2,000 changed
lines; the uncertainty stop rule ended target selection. Runtime LOC delta and
concepts delta are both 0, so the simplification objective remains unmet. No
behavior lock was added, and runtime, tests, cooling-period files and protected
harness paths remain unchanged. Documentation-only diff review and whitespace
checks apply; execution stays with the testing VM/CI.

The next 2026-12-08 survey at `6c8760d53` reviewed system-statistics parsing and
publication, sysctl detection/rendering, systemd slice convergence, AI installer
publication, traffic/resource processing, torrent-client catalog validation and
nginx route generation. These paths already share ordered projections or retain
distinct policies: for example, Gemini convergence checks directory metadata and
refreshes stat caches, while Codex convergence permits omitted file-mode checks.
The IOPS controller's fixed namespace-export fixture still has the prerequisite
recorded in `docs/TODO.md`; moving its body behind an ordinary include would not
preserve intercepted operations. No safe, substantial replacement was established
within this run's constraints, so the uncertainty stop applies. Runtime LOC delta
0; concepts delta 0; no behavior lock added. The net-negative objective remains
unmet. Runtime, tests and the protected harness are unchanged; only documentation
diff/whitespace review applies here, with test execution left to the testing lane.

The 2026-12-09 architectural survey also inspected older orchestration and
customer terminal code beyond the supplied candidate list. Kernel module
hardening already uses an ordered registry; system-status probes already share
system/component projection; diagnostic collection already has one recursive
spec walker. `etc/skel/bin/userShowLimits` isolates failures in eight section
builders and checks for root execution before those builders load account-owned
panel PHP. Hoisting those loads during a split would change both boundaries.
Tracker cleanup likewise separates in-memory mutation from verified backup and
publication; a trackerless result is discarded by the run controller.
These observations did not establish a substantial, behavior-preserving
reduction within 20 files/2,000 changed lines. Target selection stopped under the
uncertainty rule without runtime edits or a new behavior lock. Cumulative runtime
LOC delta 0; concepts delta 0; the net-negative objective remains unmet. The
documentation-only record requires diff/whitespace review; no changed PHP or
shell files require syntax checks, and test execution remains with the testing
VM/CI. Cooling-period files and protected harness paths remain unchanged.

A further 2026-12-09 survey compared media-stack metadata beyond the recent
changes. `mediaStackPorts.php` includes dashboard and torrent-client reservations;
`mediaStackWatchdog.php` includes Cloudplow and preserves a different app order.
They describe different populations, rather than duplicate interchangeable
catalogs. The LSIO catalog already derives image and guide fields in one mapping;
reformatting its snapshot alone would not remove a runtime concept. No safe,
substantial net-negative arc was established, so the uncertainty stop applies.
Runtime LOC delta 0; concepts delta 0; no behavior lock added; the simplification
objective remains unmet. Only this record changed; runtime, cooling-period files
and the protected harness remain untouched. Tests stay with the testing VM/CI.

The next whole-tree DRY survey at `64c92eeb8` inventoried 5,447 tracked paths
and selected 3,650 PHP/shell/JavaScript sources by extension, PHP prefix or
shebang. A function-body pass also tokenized embedded PHP fixture heredocs:
13,795 bodies of at least 15 tokens produced 61 three-file groups after variable
and literal normalization. Many matches already delegate to shared `observe`,
`release` or capture primitives; their small adapters retain caller-specific
events and results. Fingerprints alone do not establish another shared operation.
The three facade preflights still require ADR 0322's delivery guarantee before
consolidation; the legacy-loader test explicitly retains the absent batch API.
The architectural stop applies. Runtime LOC delta 0; concepts delta 0; no runtime
extraction or new behavior lock. Consolidation remains unmet. Documentation diff
review applies; no PHP/shell syntax checks or deleted-symbol searches apply,
and test execution remains on the testing VM/CI.

Command output draining rechecks both borrowed output handles after the EOF
sweep, before accepting completion or polling the remaining channels. An EOF
callback can retire its own handle or a previously completed channel, so checking
only the pending read set can hide a stream failure or consume more output first.
Retired handles retain the existing stream-failure result, captured bytes,
optional diagnostic and caller ownership of surviving streams. Valid EOF,
polling, mirroring and tail limits retain their behavior (ADR 0220).
`RuntimeCommandPipeLifetimeSafetyTest` covers both complete and partially complete
EOF sweeps with intercepted callbacks and memory streams. Both handles are also
rechecked after polling and reading, before evaluating the deadline: retirement
during a read or an empty poll retains the stream-failure result even if the
deadline has just expired. Already captured bytes, mirroring, tail limits and
surviving caller-owned streams retain their behavior. The same fixture covers
empty and nonempty reads with coincident deadlines and both channel lifetimes.
Both borrowed handles are also checked immediately after polling, before any
selected stream is read. A polling callback that retires an unselected or
already-completed channel retains the same stream-failure result without
consuming or mirroring further bytes from the survivor. The fixture covers both
channels, empty selections and valid single-channel completion.
Execution stays on testing machines; devbox verification checks changed-file
PHP syntax only.

The 2026-12-10 decompose survey also inspected older library owners beyond the
recent-file candidates. Storage benchmarks already share
`storageBenchmarkFioJobsRun()` and `storageBenchmarkDdTestRun()` in
`scripts/lib/storageBenchmark/jobs.php`: fio entries are persisted before each
yield, while dd shares the randomized offset and four-MiB tail-margin policy.
File, member-device and home-device callers retain distinct parameter projections.
In `scripts/lib/user/userConfigStore.php`, whole-record `set()` preserves
`VALUE_KEYS`, `setValue()` edits a selected value, and `persist()` additionally
writes the customer-readable cache. A generic setter must retain those contracts.
No complete, safe net-negative arc was established; the uncertainty stop applies.
Cumulative runtime LOC delta 0; concepts delta 0; no behavior lock added, so the
simplification objective remains unmet. Only this survey record changed.
Documentation diff/whitespace review applies; no PHP/shell syntax checks or
deleted-symbol searches apply. Test execution stays on the testing VM/CI.

The 2026-12-11 decompose survey inspected older backup, iostat, quota, traffic,
resource, storage-report and root-cleanup owners beyond the recent-file list.
`diskIostat/sample.php` deliberately projects disk cells as strings with zero
fallbacks, while CPU cells require bounded finite numbers and retain nullable
results. Root cleanup already separates policy, discovery, execution and reporting;
its security-log tier additionally rechecks free space between removals, unlike
ordinary rotated-log cleanup. Resource payload projections distinguish missing
legacy operation counters from required metrics and retain separate casts for
optional current readings. These are contracts to characterize before sharing
more machinery, rather than evidence of interchangeable implementations. No safe,
substantial net-negative arc was established within 20 files/2,000 changed lines;
the uncertainty stop applies. Cumulative runtime LOC delta 0; concepts delta 0;
no new behavior lock, so the simplification objective remains unmet. Only this
survey record changed. Documentation diff/whitespace review applies; no PHP/shell
syntax checks or deleted-symbol searches apply. Tests remain on the testing VM/CI.

The 2026-12-11 DRY recheck inventoried 5,461 tracked paths and selected 3,746
source files by extension, PHP prefix or shebang, including extensionless commands
and bundled code. Three-significant-line windows (80-byte minimum, variable
normalization) across 1,090 paths outside known bundled and test/testing trees
found 21 overlapping groups. Matches included facade preflights, imports,
iterator setup and process cleanup; these fingerprints do not prove equivalence.
Embedded-PHP body comparisons also matched close adapters already using
`pmssTestingMemoryStreamClose()` and argv quoting across operator, customer-local
and protected common-harness code. Reading the three facades and
`PanelFacadeLoaderCompatibilityTest` reconfirmed ADR 0322's unresolved delivery
prerequisite and legacy absent-batch-API contract. The architectural stop applies:
no extraction, runtime LOC delta 0 and concepts delta 0; consolidation remains
unmet. Only this record changed. Diff/whitespace review applies; no PHP/shell
syntax checks or deleted-symbol searches apply. Tests remain on the testing VM/CI.

The subsequent mode-4 recheck at `a1d10737d` inventoried 5,471 tracked paths
and selected 3,676 sources by extension, PHP prefix or shebang. Exact PHP body
matches spanning three files occurred only in bundled ruTorrent code. Four-line
windows (145-byte minimum, variable normalization) across 2,354 paths outside
selected bundled and protected harness trees also matched imports, child-result
decoding and the facade fallbacks. Five-line literal-normalized windows selected
fixture setup and iterator construction too. A fuzzy pass compared 2,903 named
first-party runtime PHP bodies of 25–1,000 tokens using four-token shingles;
its 12 three-file groups at Jaccard similarity >= 0.43 included unrelated literal
catalogs and distinct path policies. These fingerprints do not prove equivalence
or exclude other duplication. Facade and compatibility-test review reconfirmed
ADR 0322's delivery prerequisite and absent-batch-API contract, triggering the
architectural stop. No extraction was made: runtime LOC delta 0; concepts delta
0; consolidation remains unmet. Only this audit record changed; no PHP/shell
syntax checks or deleted-symbol searches apply. Tests remain on the testing VM/CI.

The mode-4 recheck at `3f4a7d2b9` inventoried 5,479 tracked paths and selected
3,683 sources by extension, PHP prefix or shebang. Three-significant-line windows
(80-byte minimum, variable normalization) across 1,088 paths outside known
bundled, test and testing-support trees found 20 overlapping three-file groups.
Seven-line windows (190-byte minimum) including eligible tests selected only
the three panel-loader fallbacks. PHP body fingerprints, including embedded
fixtures, also selected fixture composition, assertion wrappers and argv quoting;
these structural matches do not establish interchangeable behavior or exclude
other duplication. The three facades, customer statistics contract and
`PanelFacadeLoaderCompatibilityTest` retain ADR 0322's delivery prerequisite and
legacy absent-batch-API contract. The architectural stop applies: no extraction,
cumulative runtime LOC delta 0; concepts delta 0; consolidation remains unmet.
Only this survey record changed. Diff/whitespace review applies; no PHP/shell
syntax checks or deleted-symbol searches apply. Tests remain on the testing VM/CI.

The mode-4 survey at `127e37718` inventoried 5,482 tracked paths and selected
3,765 source paths by extension or PHP/shebang prefix. Four- and seven-significant-
line windows (27 bytes per line minimum average, variable normalization) across 2,365
paths outside selected bundled and protected harness trees found 47 overlapping
three-file groups. A separate variable/literal-normalized PHP body pass found
22 three-file groups among 13,040 bodies of at least 18 tokens; heredocs were
single literals, so these fingerprints do not establish embedded-source equality.
Forty-five-token windows across 1,050 runtime PHP paths found 111 overlapping
groups, including literal catalogs, process selectors and known facade fallbacks.

Independent review of the seven matching topology/discovery fixture factories
confirmed that they already share `testing/processFixture.php` and the namespace
loader. Their embedded shims retain different observations, topology results and
injected-reader policies. The identical exit-check/JSON-decoding triplet in
`BootTuningStagesCharacterizationTest`, `LocaleBaselineCharacterizationTest` and
the three `IoPriorityAccount*CharacterizationTest` fixtures belongs with the
inline-PHP methods in `scripts/lib/tests/common/TestCase.php`. That target is
excluded by this run's hard harness restriction; replacing it with
`pmssRunInlinePhpJson()` would lose its explicit exit-status assertion and
separate stderr diagnostic. No safe, substantial extraction was established;
the uncertainty stop applies. Cumulative runtime LOC delta 0; concepts delta 0;
consolidation remains unmet. Only this record changed. Diff/whitespace review
applies; no PHP/shell syntax checks or deleted-symbol searches apply. Tests remain
on the testing VM/CI.

The mode-4 recheck at `42ce135b1` selected 3,692 PHP, shell, JavaScript and
prefix-detected source paths from 5,488 tracked paths. Runtime PHP token windows
and significant-line comparisons also covered older callers beyond the supplied
candidate list. Review confirmed three terminate/reap copies in `pmssAgentRun()`,
`pmssDockerLsioSeedCapture()` and `pmssToggleAppQuiAccountCommand()`; the Hermes
launcher only reaps. ADR 0022 already records their unresolved external delivery
allowlist and ordering prerequisite. The architectural stop applies before
introducing a shared customer dependency. No extraction was made: cumulative
runtime LOC delta 0; concepts delta 0; consolidation remains unmet. Only this
record changed; documentation diff/whitespace review applies, no PHP/shell files
or symbols changed, and test execution remains on the testing VM/CI.

The 2026-12-12 mode-3 size survey also examined provisioning runtime, updater
services, web configuration, host statistics, storage benchmarks, traffic/resource
aggregation, MOTD, rTorrent configuration, WireGuard, transfer and path safety.
The provisioning summary candidate retains distinct contracts:
`finalizeProvision()` permits extra fields to override its JSON summary, while
the lifecycle event uses original arguments and maps status separately. Logging
hooks run between these projections, so deriving them from one captured record
would also change observation order. `addUserProvisioningGuardTest` pins the
marker strings and initializer to `user/add/provisioningRuntime.php`.
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines; the uncertainty stop applies. Cumulative runtime LOC delta 0;
concepts delta 0; no behavior lock added; the simplification objective remains
unmet. Runtime, tests, cooling-period files and protected harness paths are
unchanged. Documentation diff/whitespace review applies; test execution stays
on the testing VM/CI.

The mode-4 recheck at `72a0da8c9` inventoried 5,495 tracked paths and selected
3,699 PHP, shell, JavaScript and prefix-detected source files. Four-significant-
line windows (140-byte minimum, variable normalization) across 1,094 paths
outside selected bundled and test/testing trees found five overlapping groups
spanning at least three files. Three matched the panel-loader fallbacks; two
matched recursive-iterator construction in tree-copy, ownership, manifest and
standalone-bootstrap code. Short PHP token windows also selected imports,
catalogs and fixture scaffolding; fingerprints do not establish equivalence
or exclude other duplication.

The three facades, customer statistics contract and
`PanelFacadeLoaderCompatibilityTest::testLegacyLoaderLoadsCompleteGroupsInOrder()`
retain ADR 0322's delivery prerequisite and absent-batch-API contract. The
architectural stop applies: consolidation remains unmet, cumulative runtime LOC
delta 0 and concepts delta 0. Only this audit record changed; no PHP/shell files
or symbols changed. Documentation diff/whitespace review applies; tests remain
on the testing VM/CI. Cooling-period and protected harness paths are unchanged.

The mode-4 recheck at `8e7459ecb` inventoried 5,576 tracked paths and selected
3,870 source files by extension, PHP prefix or shebang, including extensionless
commands and bundled sources. Static comparisons used variable/literal-normalized
PHP function bodies (18-token minimum) and four-significant-line windows across
non-bundled sources, requiring three distinct paths. Matches included bundled
tracker functions, dependency lists, fixture catalogs and the three customer
facade preflights. The argv-quoting group spans operator code, customer-local
support and the protected common test harness; it is not an eligible shared
runtime dependency. Fingerprints neither prove equivalence nor exclude other
duplication.

Reading all three facades, the customer statistics contract and
`PanelFacadeLoaderCompatibilityTest::testLegacyLoaderLoadsCompleteGroupsInOrder()`
reconfirmed ADR 0322's delivery prerequisite and absent-batch-API contract.
The architectural stop applies: consolidation remains unmet, cumulative runtime
LOC delta 0 and concepts delta 0. Only this audit record changed; no symbols,
PHP/shell files, cooling-period files or protected harness paths changed.
Documentation diff/whitespace review applies; tests remain on the testing VM/CI.

The subsequent mode-3 survey inspected older subsystem owners alongside the
candidate list and rechecked the service-port allocator. Its transaction and
reservation traversal already share controllers (ADR 0183). CLI allocation
reports after unlocking, while release reports inside the locked callback;
`portManagerCharacterizationTest::testPreflightAndLockFailureChannelsAndAudits()`
explicitly locks this difference. The success and release-failure cases retain
the same distinction. Moving reporting to one shared transaction exit would
change this contract rather than remove redundant orchestration.
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines; the uncertainty stop applies. Cumulative runtime LOC delta 0;
concepts delta 0; no new behavior lock added; the simplification objective remains
unmet. Runtime, tests, cooling-period files and protected harness paths remain
unchanged. Documentation diff/whitespace review applies; test execution stays
on the testing VM/CI.

A further mode-3 survey compared the cgroup-v1 acquisition and projection
modules with disk-iostat and host-statistics readers, alongside older installer,
panel, provisioning and reporting owners. The v1 readers are not interchangeable:
`resources/v1Counters.php` omits scalar sentinels, while its key/value reader lets
the first digit-only row claim a field even when that value overflows.
`resources/v1Blkio.php` instead sums valid per-device rows and rejects a sum at
the sentinel. `resources/v1.php` already shares source traversal and preserves
the BFQ-read/throttle-write recovery; `resources/v1Billing.php` requires both
operation counters before publishing the IO baseline. Telemetry deliberately
retains partial observations. Collapsing those policies into one generic reader
would require an equivalence proof this survey did not establish.
The safety-uncertainty stop applies: no substantial net-negative arc or new
behavior lock was implemented. Cumulative runtime LOC delta 0; concepts delta 0;
the simplification objective remains unmet. Only this survey record changed;
runtime, tests, cooling-period files and protected harness paths are unchanged.
Documentation diff/whitespace review applies; tests remain on the testing VM/CI.

The mode-4 recheck at `ef789b174` inventoried 5,510 tracked paths and selected
3,715 source paths by extension or PHP/shebang prefix, including bundled and
extensionless sources. Outside selected bundled and test/testing trees,
variable-normalized three-significant-line windows (95-byte minimum) found 11
overlapping three-file groups. Eight-line PHP/shell/JavaScript source windows
(180-byte minimum) found five overlapping groups, all in the panel facades.
Shorter matches included iterator construction, frontend setup and imports;
these fingerprints neither prove interchangeable behavior nor exclude other
duplication. Ownership inspection, release manifests, fixture copying and
standalone snapshot validation retain different traversal responsibilities.

Reading all three facades and
`PanelFacadeLoaderCompatibilityTest::testLegacyLoaderLoadsCompleteGroupsInOrder()`
reconfirmed ADR 0322's delivery prerequisite and absent-batch-API contract.
The architectural stop applies: no runtime consolidation was made, and the
simplification objective remains unmet. Cumulative runtime LOC delta 0;
concepts delta 0. Only this audit record changed; cooling-period and protected
harness paths are unchanged. Documentation diff/whitespace review applies;
no PHP/shell syntax checks or deleted-symbol searches apply. Tests remain on
the testing VM/CI.

The mode-4 recheck at `0ea7dc244` inventoried 5,517 tracked paths and selected
3,813 source files by extension, PHP prefix or shebang, including bundled and
extensionless sources. Six-significant-line windows (140-byte minimum, variable
normalization, lines over 2,000 bytes omitted) examined 243,689 windows and found
928 groups spanning at least three files. Seven groups spanned three paths
outside the selected bundled and test/testing trees; all seven overlapped the
three panel-loader fallbacks. These fingerprints identify candidates without
proving equivalence or excluding duplication outside their thresholds.

Review of the three facades, customer statistics contract and
`PanelFacadeLoaderCompatibilityTest::testLegacyLoaderLoadsCompleteGroupsInOrder()`
reconfirmed ADR 0322's independent-delivery prerequisite and absent-batch-API
contract. The architectural stop applies: consolidation remains unmet.
Cumulative runtime LOC delta 0; concepts delta 0. Only this audit record changed;
no PHP/shell files or symbols changed. Documentation diff/whitespace review
applies; tests remain on the testing VM/CI. Cooling-period and protected harness
paths remain unchanged.

The 2026-12-13 mode-3 recheck inspected older subsystem owners alongside the
candidate list and searched exact five-significant-line PHP windows across
operator libraries, including pairs rather than requiring three matching files.
Matches included account identity-drop scaffolding, stderr excerpt cleanup and
recursive-iterator construction; these fragments alone do not prove equivalent
surrounding policies. The largest library candidate remains WireGuard guide
provisioning. Reading its bootstrap and address-sync paths reconfirmed the
credential-transport prerequisite documented above, so the architectural stop
applies before implementation. Cumulative runtime LOC delta 0; concepts delta 0;
no new behavior lock was added, and the simplification objective remains unmet.
Only this record changed. Documentation diff/whitespace review applies; no
PHP/shell syntax checks or deleted-symbol searches apply. Tests remain on the
testing VM/CI; cooling-period and protected harness paths remain unchanged.

The 2026-12-14 mode-3 survey reviewed the tracked source-size inventory and
older quota, cleanup, tracker, MOTD, traffic/resource reporting, iostat,
read-IOPS allocation, installer, service and web-rendering owners. The socket
watchdog's retry cadence is already shared; connection success and post-restart
listener coverage retain separate evidence policies, and ADR 0209 explicitly
preserves the stale-index path's two state clears. Read-IOPS allocation already
shares charged-pool and water-fill traversal across its two projections.
No safe, substantial net-negative restructuring was established within the
20-file/2,000-line budget. The uncertainty stop applies: cumulative runtime LOC
delta 0; concepts delta 0; no new behavior lock; simplification remains unmet.
Only this survey record changed. Documentation diff/whitespace review applies;
no PHP/shell files or symbols changed. Test execution stays on the testing VM/CI;
cooling-period and protected harness paths remain unchanged.

Thirteen library fixture builders across twelve runtime safety suites share
`LibraryFixtureTestCase::pmssLibraryFixture()` for namespace, setup and ordered loading.
Caller-owned includes, shims, warning policy, scenarios and assertions stay local.
Runtime LOC delta: 0; test-support delta: +14; test delta: -23; PHP delta: -9.
Behavior concepts delta: 0; assembly implementations: 13 → 1. Tests run on the
testing VM/CI; devbox checks changed-file PHP syntax and source preservation.
Five more dist-upgrade, metadata-command, tracker-cleanup, runtime-process and
Docker-dependency fixtures reuse that assembler. Their dependency order, shims,
scenarios and assertions stay local; single-use execution/JSON intermediates
are removed. Runtime LOC delta: 0; behavior concepts delta: 0; assembly sites: -5.

The subsequent 2026-12-14 mode-3 review compared older statistics, diagnostic,
terminal-report, installer and network owners with the supplied candidates.
`resourceStatistics::getData()` bounds reads to 10,080 lines, resolves `tail`,
uses a five-second capture deadline and rejects nonzero exit status;
`trafficStatistics::getData()` instead retains its direct shell invocation,
5,050-line default and minimum-only count clamp. Sharing their acquisition
requires preserving those differences, not adopting either reader's policy.
Their processors already share discovery and dispatch; resource daily totals
omit the first observed day while traffic totals use the month threshold.
The 2026-12-28 mode-3 recheck confirmed these differences in
`resources/accumulator.php` and `traffic/processor.php`. Beyond the recent-file
candidates, it also inspected path safety, MOTD, host-statistics parsing,
CLI plumbing and pinned installers. Path safety separates lexical checks,
filesystem traversal and pinned inode operations; the inspected installer and
D-Bus hardening flows already use shared helpers or an artifact registry.
This recheck established no additional execution concept to remove safely.
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines. The uncertainty stop applies: runtime LOC delta 0; concepts
delta 0; no new behavior lock; the simplification objective remains unmet.
Only this record changed. Documentation diff/whitespace review applies; no
PHP/shell files or symbols changed. Tests remain on the testing VM/CI, and
cooling-period and protected harness files remain unchanged.

Numeric and size conversions in `runtime/values.php` require native `true`
from numeric and finiteness validators before casts or publication. Malformed
probe results retain the existing `null` fallback without consuming borrowed
streams or invoking conversion hooks. Native numeric grammar, integer truncation,
unit acceptance, rounding and overflow behavior remain unchanged (ADR 0220).
`RuntimeNumericValidationEvidenceSafetyTest` intercepts these validators and
covers malformed evidence, native results and throwable identity. Tests run on
the testing machine; devbox checks changed-file PHP syntax only.

The 2026-12-15 mode-3 runtime survey also checked storage benchmark execution,
web configuration, rTorrent configuration, statistics collection/aggregation,
backup orchestration and app installers beyond the recent-file candidates.
The statistics dispatch mode is not dead merely because both production
processors set `detachedWorkers` to false: `resourceStatsCliCharacterizationTest`
constructs a direct `PmssUserStatsProcessor` subclass and locks its default
detached dispatch, escaped commands and rejection diagnostics. The protected
`scripts/lib/tests/common/TrafficTestCase.php` also overrides `spawnWorkers()`.
Deleting the worker API or changing the base default would break existing
characterization; removing only the concrete flags would enable detached work.
The bootstrap's explicit standalone recovery constraint also excludes a
dependency-based split of `scripts/update.php`. The 2026-12-24 whole-tree size
and repeated-block recheck also inspected quota snapshots, network rules,
RAID checks and slice installation. Both atomic iptables facades already use
`networkIptablesRuleSetsApply()`; slice artifacts share
`pmssRefreshManagedPathFile()`. Matching qBittorrent legacy-key blocks span the
customer/operator boundary, whose separate helpers are intentional
([ADR 0016](adr/0016-customer-php-tree-separation-from-operator-scripts.md)).
These observations establish no additional execution concept to remove safely.
No safe, substantial reduction
was established within 20 files/2,000 changed lines; the uncertainty stop applies.
Cumulative runtime LOC delta: 0; concepts delta: 0; no new behavior lock was
added, and the simplification objective remains unmet. This survey changes
documentation only. Diff/whitespace review applies; no PHP/shell files or symbols
changed. Tests remain on the testing VM/CI; cooling-period and protected harness
files remain unchanged.

The next mode-3 devbox survey compared the tracked runtime size inventory with
older statistics, CLI presentation, cgroup planning and durable account-config
owners. Status commands already share `pmssStatusEmit()`; cgroup sizing already
separates pure arithmetic from IO planning and application. A config-store
consolidation must preserve `set()` retaining stored `VALUE_KEYS`, `persist()`
projecting its caller's payload into the home cache, and `setMovedUntil()` writing
only the authoritative store. `applyFallbacks()` normalizes both before and after
its RAM fallback; collapsing those stages needs a behavior-equivalence proof.
This survey established no safe, substantial net-negative arc within the
20-file/2,000-line budget, so the uncertainty stop applies. Cumulative runtime
LOC delta 0; concepts delta 0; no new behavior lock; simplification remains unmet.
Only this survey record changed. Diff/whitespace review applies; no PHP/shell
files or symbols changed. Test execution stays on the testing VM/CI, and
cooling-period and protected harness files remain unchanged.

Numeric marker reads in `runtime/filesystemRead.php` require native `true`
digit-validation evidence. Systemd counter and duration decoding in
`runtime/systemdProperties.php` requires native booleans before selecting
numeric parsing, counter defaults or unit syntax. Unknown validator results
retain the existing null/default failure paths; native grammar, whitespace,
leading zeroes, overflow handling and throwable identity remain unchanged
(ADR 0220). `RuntimeDigitReaderEvidenceSafetyTest` intercepts reads and validation
without host I/O. Cumulative runtime physical LOC delta: +2; concepts delta: 0.
Tests run on the testing machine; devbox checks changed-file PHP syntax only.

The next whole-tree DRY inventory examined 5,643 tracked paths and compared
2,540 source files outside selected bundled trees. Seven shadow-read, quota-read,
native-stop and watchdog fixtures across five suites reuse `LibraryFixtureTestCase`
for namespace setup and ordered loading. Shims, scenarios and assertions stay local;
static reconstruction reproduces the original sources. Runtime LOC delta: 0;
test PHP delta: -12; behavior concepts delta: 0; duplicated assembly sites: -7.
Changed-file PHP syntax and whitespace checks pass; execution stays on the testing
VM/CI. Cooling-period files and the protected harness remain unchanged.

A further 2026-12-22 mode-3 survey inspected older operator and customer
subsystems alongside the supplied candidates. Deluge's compatibility callbacks
already share read, transformation, unchanged-input, dry-run and write handling
through `deluge/patchFile.php`; its venv preflight separately distinguishes a
required legacy repair from an unsupported newer layout. Tracker cleanup already
separates in-memory selection, backup verification and guarded replacement.
The LinuxServer catalog's generated-source and standalone-loading contracts are
recorded in [the customer apps contracts](contracts.md#customer-apps-controls--etcskelwwwscriptsincappsstatusphp-and-related-parts).
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines; the uncertainty stop applies. Runtime LOC delta: 0; concepts
delta: 0; no behavior lock added; simplification remains unmet. This record changes
documentation only; tests remain on the testing VM/CI.

A further mode-3 devbox survey ranked tracked runtime PHP sizes beyond the
recent candidates and inspected traffic reporting, host statistics, quota
snapshots, storage benchmarks, AI-tool installation and customer statistics.
Traffic already separates acquisition and projections; storage jobs share fio
and dd execution; AI tools share publication while preserving tool-specific
convergence gates (ADR 0241); customer charts share dataset normalization and
rendering. No safe, substantial net-negative arc was established within
20 files/2,000 changed lines, so the uncertainty stop applies. Runtime LOC
delta: 0; concepts delta: 0; no behavior lock added; simplification remains unmet.
Only this record changed. Diff/whitespace review applies; no PHP/shell files or
symbols changed. Tests remain on the testing VM/CI; cooling files and the
protected harness remain unchanged.

### 2026-12-25: ruTorrent compatibility patch protection (#1454 follow-up)

The review following the compression delivery repair covered the normal account
update, full-tree upgrade, shared compatibility patcher, metadata-preserving
publication and CI. `pmssUserPatchWritableStrings()` now splits around complete
patched spans, replaces only the gaps and rejoins them. This removes generated
markers, hashing and the marker-collision loop (runtime physical LOC -5; no new
helper, dependency or configuration). It also fixes a marker-corruption edge:
replacing `a` with `ab` in `a ab a` previously rewrote the temporary marker itself
and left it in the output; the required result is `ab ab ab`.

The existing characterization test now covers that defect, overlapping protected
spans, multiple matches, binary/CRLF account edits, identical/empty replacements
and no-write reruns. The added marker case fails against the old implementation.
An additional differential check compared all content strings of length 0–6
and search/replacement strings of length 0–3 over `g,h`: 28,575 identical results.
Those letters intentionally avoid the old marker alphabet; `a,b` exposed the
defect above. File read refusals, ownership/mode preservation, atomic publication,
per-patch write order and exception propagation retain their existing boundaries.

Transformation-only measurements used PHP 8.4.27, in-memory reads/writes through
the same guarded entry point, and the median of five batches of 10,000 calls.
The bundled files supplied the payload; reversing each exact patch created its
legacy variant. Times are milliseconds per batch, not end-to-end updater times:

| File / variant | Bytes | Before | After |
| --- | ---: | ---: | ---: |
| RSS action / legacy | 8,097 | 122.3 | 119.0 |
| RSS action / patched | 8,098 | 187.8 | 92.6 |
| Spectrogram init / legacy | 4,240 | 47.7 | 45.5 |
| Spectrogram init / patched | 4,264 | 77.4 | 42.9 |
| Settings interval / legacy | 12,026 | 47.9 | 44.8 |
| Settings interval / patched | 12,047 | 23.1 | 23.0 |

CI for compression commit `278011da8` completed successfully in
[run 51743980482](https://github.com/MagnaCapax/PMSS/actions/runs/51743980482):
8,472 tests, zero failures, 81 environment-dependent skips, both PHP 7.3 jobs and
all required lint checks passed. Advisory PHPStan reported 1,500 findings; a green
workflow does not mean a clean advisory scan. The duplicate PHP 7.3 job names are
retained because required-status consumers were not established. No validation
gate is removed, skipped or weakened. The full-tree upgrade's configuration
regeneration remains separate from the bounded, additive compression migration
under ADRs 0036/0213; consolidating those paths would change preservation semantics.

For this follow-up, the local targeted run selected 142 tests: 141 passed and one
pre-existing PHP 8.4 failure remained in `testOnlyFixedHttprpcModesUseTrustedCalls`
(the fixture's absent `apiVersion` property emits a warning into its JSON).
That same failure occurs before the runtime change. Production deployment and
live full-disk/quota acceptance are outside this change.

Changed-file syntax, `test-bash.sh`, `php73-compat-scan.sh`, `php-lint-compat.sh`,
`docblock-lint.sh`, `doctrine-lint.sh` and whitespace checks passed locally.
The shell runner exercised syntax/trailing-return/timeout checks; shellcheck and
shfmt were unavailable locally and are installed by CI. No callable was removed;
the marker remains only as an account-content preservation fixture. Replacing
the new protection with plain `str_replace()` in an isolated archive made the
characterization test fail, confirming the test detects lost protection.

Five monitoring, snapshot, benchmark and delivery suites consume single-use values
at their assertions and expected projections; case catalogs and test names remain.
Runtime LOC delta: 0; test LOC delta: -6; staging concepts delta: -8.
Changed-file PHP syntax is checked here; test execution stays on the testing VM/CI.

Six observation suites consume four single-use bindings directly and use the
existing text-container runner at three sites. Cases, assertions, test names,
warning restoration and cleanup order stay intact. Runtime LOC and behavior
concepts deltas: 0; test LOC delta: -7; staging/assembly concepts delta: -7.
Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.

Five capture, matcher and filesystem suites execute thirteen reports through the
existing observation runner, removing three redundant includes and five explicit
report/initializer lines. Boolean accumulators, report expressions, JSON flags,
cases and test names remain intact. Runtime LOC and behavior concepts deltas: 0;
test PHP delta: -8; local source/execution assembly sites delta: -13. Changed-file
PHP syntax is checked here; test execution stays on the testing VM/CI.

The 2027-01-01 mode-3 review ranked runtime file sizes across operator scripts,
customer commands and panel files, then inspected older quota, resource, traffic,
installer, transfer, status and path helpers beyond the recent-file candidates.
Resource billing and telemetry already share v1 acquisition; billing requires an
atomic IO group and hierarchical memory, while telemetry retains partial IO and
local memory ([contracts](contracts.md#resource-statistics)). Path validation
separates lexical grammar from filesystem traversal: relative lexical paths can
permit dot segments, while traversal rejects them and checks ancestor/leaf types.
These observations did not establish a safe, substantial net-negative arc within
20 files/2,000 changed lines. The uncertainty stop applies: cumulative runtime LOC
delta 0; concepts delta 0; no behavior lock added; the objective remains unmet.
Only this review record changes. Whitespace/diff review applies; no PHP, shell or
symbols changed, and test execution remains on the testing VM/CI.

A further mode-3 devbox review compared the tracked runtime size ranking with
older diagnostics, iostat, statistics, lifecycle and media-stack owners beyond
the supplied candidates. Diagnostic acquisition already has one recursive spec
collector; file nodes retain raw bytes while command nodes apply format-specific
exit and decoding policies. Iostat already shares latest-report selection across
disk and CPU projections. Boot relaunch records preserve pending app selections
after subsequent snapshots overwrite their original states; a completed decision
remains latched for that boot. These are retained behavior boundaries, not
additional interchangeable implementations established by this review.
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines. The uncertainty stop applies: cumulative runtime LOC delta 0;
concepts delta 0; no behavior lock added; the simplification objective remains
unmet. Only this review record changes. Whitespace/diff review applies; no PHP,
shell or symbols changed. Tests remain on the testing VM/CI; cooling-period and
protected harness files remain unchanged.

Five cleanup, audit, inode-density and peer-report suites reuse the case-row
runner at eight more sites. Exported catalogs retain order, malformed values and
binary bytes; peer setup stays outside traversal and shim inputs stay at child
top level. Test names and expected results remain intact. Runtime LOC/concepts
delta: 0; test LOC delta: -12; local traversal envelopes: -8. Devbox checks
changed-file PHP syntax; test execution stays on the testing VM/CI.
