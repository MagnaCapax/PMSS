# PMSS Architecture Overview

A quick map for agents touching this repository:

## Usage Notes (agents only)
- Keep this doc compact; use it as a jumping-off point when diving into unfamiliar code.
- Testing philosophy: maintain fast dev-time suites that avoid network/system mutations, and plan for separate production probes that capture real-world health (package presence, service status) for logs once implemented.
- Tests live under `scripts/lib/tests/development` (unit-style) and `scripts/lib/tests/production` (post-provision probes). Use the matching runner for each tier.
- Never break old users: upgrades must be backward compatible and data-safe; treat the existing fleet as immutable requirements.
- Debian 13 (trixie) is experimental; do not assume full support until a Debian 13 dpkg baseline is captured and validated.
- Contracts and invariants: each module must declare its pre/postconditions (e.g., package phase leaves services runnable) and tests should enforce them.
- Repo detection prefers `VERSION_CODENAME`; if neither codename nor numeric version is known the updater skips rewriting `sources.list` and logs a warning (preventing accidental downgrades).
- `scripts/util/systemTest.php` offers a read-only CLI probe of system readiness (binary versions, config presence). Run it only on real hosts after provisioning.

## Bootstrap Flow
Keep the canonical installer/update details under `docs/install.md` and
`docs/update.md`. This section highlights the responsibility breakpoints:

1. **install.sh** – Thin bootstrapper; ensures core tools exist and then defers
   to `update.php`. See [`docs/install.md`](./install.md) for the authoritative
   checklist.
2. **update.php** – Snapshot fetch + staging. Logging, argument parsing, and
   hand-off behaviour live in [`docs/update.md`](./update.md#phase-1--scriptsupdatephp).
   Its source-request decoder shares option dispatch, source records and version
   label projection internally, preserving standalone recovery (ADR 0181).
   A further mode-3 devbox survey inspected the 2,185-line bootstrap after
   reviewing tracker cleanup, iostat, MOTD, status and resource/configuration
   modules across the tracked tree. Its standalone recovery requirement rules
   out mandatory library extraction; retaining the monolith conflicts with that
   run's 750-line landing limit for changed code files. No safe, substantial
   net-negative arc was established in the inspected alternatives, so the
   safety-uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0;
   no behavior lock added; the simplification objective remains unmet.
   Only documentation changed; test execution stays on the testing VM/CI.
3. **update-step2.php** – Orchestrator that consumes the staged tree and runs
   modules under `scripts/lib/update/`. Responsibilities and ordering are
   documented in [`docs/update.md`](./update.md#phase-2--scriptsutilupdate-step2php).
   A phase extraction also needs to migrate source-sensitive behavior locks:
   `UpdateStep2DpkgRecoveryOrderTest`,
   `UpdateStep2WebRefreshGuardTest` and `cgroupBfqUpdateFinalRestoreTest` pin
   ordering or wiring directly in the entrypoint. Moving statements alone
   does not preserve those tests. The mode-3 devbox survey established no safe,
   substantial net-negative arc within 20 files/2,000 changed lines and stopped
   under the uncertainty rule. Runtime LOC delta: 0; concepts delta: 0;
   no new behavior lock was added, and the simplification objective remains unmet.
   Only documentation changed; test execution remains on the testing VM/CI.

## Key Modules
- Fault fixtures share required/optional pending-fault enumeration in `testing/processFailureFixture.php`.
  Diagnostic, heartbeat, timeout and web-root install suites reuse its ordered throwable factories.
- The follow-up 2027-01-01 mode-4 devbox survey inventoried 5,842 tracked paths
  and 4,001 PHP, shell, JavaScript or PHP/shebang source candidates, including
  bundled code. Six-significant-line windows across the 3,987 extension-selected
  files found 474 groups spanning at least three files. Comparing 11,967 named
  PHP function bodies of at least 160 normalized characters found 12 repeated
  shapes, all in tests. Variables, literals and numeric tokens were normalized
  for the body comparison; fingerprints do not establish equivalent behavior.
  The three panel preflights retain the legacy-loader delivery contract in
  [ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md).
  Recursive iterator setup serves fixture copying, ownership inspection,
  content manifests and standalone snapshot-link validation with distinct
  validation and failure policies. Short launcher matches already share command
  preparation while retaining mode-specific dry-run reports and handoffs.
  Several shared fixture owners directly appear in 131–165 development files,
  exceeding the lane's 100-selected-test limit. Caller-only fixture/report
  review established no safe, substantial
  net-negative consolidation outside the cooling-period files. The uncertainty
  stop applies; the DRY objective remains unmet. Cumulative runtime LOC delta: 0;
  concepts delta: 0; no behavior lock added. Only this review record changes;
  diff/whitespace checks apply, with test execution left to the testing VM/CI.
- Verified regular-file acquisition suites require a fresh successful transfer
  after unusable boundary results, early probe faults, rejected metadata and
  cleanup faults in both independently delivered filesystem copies. Early
  acquisition faults also arm later probes and cleanup with pending exceptions
  and errors; exact throwable identity, metadata and caller-stream ownership
  remain observable. Runtime LOC and concepts deltas are 0; behavior is unchanged
  (ADR 0167). Devbox checks changed-file PHP syntax; tests stay on the testing VM/CI.
- The 2027-01-01 mode-3 devbox survey ranked operator libraries, cron/util
  entrypoints and customer-panel sources beyond the recent-file candidates.
  Reviewed CLI resource parsing, rTorrent template repairs, MOTD collection,
  traffic processing, host statistics, status probes and FireQOS already retain
  separate input or acquisition policies behind shared projections. The large
  LinuxServer catalog stores only source fields; its exporter already derives
  image/guide links in the standalone snapshot. Compacting that generated array
  alone would not remove a runtime concept. Splitting the media-stack panel
  still requires the external retrieval and ordered-delivery prerequisite in
  [the account-delivery contract](contracts.md), beyond its
  current two-file readback in `update/users/panelCompatibility.php`.
  A further operator-library size survey reviewed resource CLI metadata,
  rTorrent configuration/SCGI, network rules and account lifecycle code.
  `users::getUsers()` serves a refreshed-on-mutation snapshot, whereas inherited
  `UserRepository::all()` reads the store; merging those views changes the API.
  Termination rechecks resumed UID evidence after confirmation, then retires
  routes and refreshes nginx before releasing ports and purging synchronously.
  Extracting those phases alone adds modules without removing a runtime concept.
  These inspected paths established no safe, substantial net-negative arc;
  the follow-up stops under the safety-uncertainty rule.
  The architectural stop applies: runtime LOC delta 0; concepts delta 0;
  no behavior lock added; the simplification objective remains unmet.
  Only this review record changed; whitespace/diff review applies, and tests
  remain on the testing VM/CI. Protected and cooling-period files are unchanged.
- A further 2026-12-31 mode-3 survey inspected older statistics, pinned-app,
  cgroup cron, network shaping and storage-health modules beyond recent changes.
  Traffic daily totals use the month threshold; resource daily totals omit
  their first observed day. IOPS setting matches any exact device line, while
  bandwidth convergence uses the first parsed device record and rejects unknown
  state. Their acquisition and convergence policies must remain distinct.
  FireQOS already separates acquisition, rendering, publication and reconciliation;
  storage-health tables already share section traversal and row projection.
  No safe, substantial net-negative restructuring was established within
  20 files/2,000 changed lines, so the uncertainty stop applies. Runtime LOC
  delta: 0; concepts delta: 0; no behavior lock added; the objective remains unmet.
  Only this review record changed; test execution remains on the testing VM/CI.
- Directory assurance and complete-write safety suites cover pending exceptions
  and errors beyond terminal directory observations and invalid write selectors.
  Directory probe/creation faults retain exact throwable identity and event
  prefixes. Runtime LOC and concepts deltas are 0; runtime behavior is unchanged
  (ADR 0167). Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.
- Regular-file admission and acquisition suites arm pending exceptions and errors
  beyond refused paths, snapshots, failed opens and retired streams. Refusals
  retain null metadata, exact event prefixes and zero leaked streams; each admission
  refusal is followed by a fresh successful read. Retired acquisition/read faults
  retain their exact throwable identity without reaching later reads or closure.
  Runtime LOC and concepts deltas are 0; runtime behavior is unchanged (ADR 0167).
  Devbox checks changed-file PHP syntax; execution stays on the testing VM/CI.
- `RuntimeLockPathMetadataSafetyTest` exercises acquisition with the real inode
  matcher under metadata and close faults, including both contention policies
  and blocking modes. It checks exact throwable precedence, `busy=false`,
  closure of the acquisition-owned stream and refusal before locking.
  Pending path/lock faults cannot replace an earlier metadata fault. All I/O uses
  intercepted probes and memory streams; runtime LOC and concepts deltas are 0.
  Devbox verification checks PHP syntax; execution stays on the testing VM/CI.
- Five library chains across filesystem, watchdog and media-update fixture suites
  reuse the existing ordered library/module assemblers. Setup, load order and
  assertions remain local; runtime LOC delta: 0; assembly sites delta: -5.
- A whole-tree DRY scan of 5,807 tracked paths selected 2,690 first-party source
  candidates outside known bundled trees. Thirteen input/path-observation suites
  now execute fifteen case tables through the existing `CaseRowsTestCase` runner.
  Case bodies still run at child top level, preserving shim globals and row order;
  assertions and test names remain local. Runtime LOC and behavior concepts deltas
  are zero; fifteen local assembly sites are removed. Changed-file PHP syntax checks
  apply here; test execution stays on the testing VM/CI. Protected harness and
  cooling-period files are unchanged.
- The 2026-12-28 mode-3 devbox survey ranked tracked PHP/shell candidates across
  the tree, then inspected status probes, service configuration, diagnostics,
  resource/traffic processing, quota snapshots, torrent stores and tracker cleanup.
  `ResourceStatsAccumulator` already shares bucket accumulation and projection;
  daily buckets omit the first observed day while rolling windows retain it.
  `pmssAgentDiagnosticsSpecCollect()` already shares recursive acquisition and
  preserves format-specific failure results. Tracker cleanup already separates
  selection/mutation, verified backups, account logs and bounded execution.
  A follow-up ranked tracked runtime PHP sizes beyond the supplied candidates
  and inspected pinned installers, statistics dispatch, resource-log codecs,
  durable account settings and WireGuard guide provisioning. Installer download
  and publication already share helpers; rclone preserves its existing binary
  until verification, while Syncthing removes a stale binary before download.
  Resource-log schemas already share field definitions across serialization,
  parsing and accumulation. WireGuard guide reuse and generation retain distinct
  registration-failure recovery paths. These observations did not establish an
  additional safe, substantial simplification within the same budget.
  Another tracked-runtime size review inspected proxy routing, torrent-store
  installation/publication, traffic/resource processors, status rendering and
  customer statistics. `statsResourceModel.php` already shares period projection;
  `statsCharts.php` owns dataset normalization and Chart.js rendering for both
  traffic and resources. Their callers retain different missing-data notices
  and chart thresholds. The statistics dispatch and customer delivery contracts
  in `docs/contracts.md` still preclude simply deleting their compatibility paths.
  The 2026-12-29 follow-up ranked operator-library and customer/entrypoint sizes
  beyond recent commits, then inspected CLI/resource configuration, network
  discovery, reporting, resource acquisition/aggregation and WireGuard guides.
  Traffic's raw reader retains unchecked shell stdout and an unbounded line
  count above its minimum; the resource reader checks capture status and caps
  both lines and duration. Their daily aggregation policies also differ, as
  recorded in the resource-statistics contracts. WireGuard bootstrap preserves
  separate restore/remove recovery after a failed public-key write. No safe,
  substantial simplification was established in these inspected paths.
  A further runtime-size inventory included older operator libraries and customer
  entrypoints. Source review covered cgroup counter acquisition/projection,
  statistics processors/reports, quota aggregation and systemd slice setup.
  `resources/v1.php` already traverses scalar and key/value sources together;
  billing retains atomic IO and hierarchical memory while telemetry keeps
  partial IO and local memory (see the resource-statistics contracts).
  `systemdSlicesEnsure.php` already delegates sizing, mount policy, managed
  drop-ins, aggregate memory and live refresh to focused modules. These paths
  established no additional safe, substantial concept reduction; the report
  acquisition differences are recorded in the mode-3 recheck below.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; the uncertainty stop applies. Runtime LOC delta: 0; concepts
  delta: 0; no behavior lock added; the simplification objective remains unmet.
  Only this survey record changed; diff/whitespace review applies, with test
  execution left to the testing VM/CI. Cooling and protected harness files remain
  unchanged.
- The 2026-12-30 mode-4 DRY resurvey inventoried 5,827 tracked paths. A
  PHP/shell pass compared 2,645 sources outside selected bundled/harness trees;
  a separate runtime/support pass included 1,151 sources selected by extension,
  PHP prefix or shebang, including JavaScript, CSS and extensionless commands.
  Four-significant-line windows (variable normalization, 100-byte minimum)
  found ten overlapping three-file groups: facade preflights, recursive-iterator
  setup and account-local process cleanup. Matching fragments alone do not
  establish interchangeable operations. Restart-audit fixture review retained
  distinct stream registration, callback timing and closure observations.
  Direct name searches find 111–280 development test files per fixture base
  for four existing bases, exceeding the lane's 100-selected-test limit.
  The 2026-12-31 follow-up inventoried 5,838 tracked paths and compared 2,661
  PHP, shell, JavaScript and CSS candidates outside selected bundled/harness
  trees. Five-significant-line windows found five overlapping three-file
  groups; shorter windows, literal normalization and function-body comparisons
  (including embedded nowdoc fixtures) broadened the search. Source review
  retained older-loader group preflights, iterator traversal policies and
  distinct stream-retirement observations. Remaining fault and row-execution
  wrappers already have shared primitives; no substantial additional extraction
  was established. Four general fixture bases have 105–268 direct development
  test-file references, still exceeding the lane's selection limit.
  A further devbox pass inventoried 5,841 tracked paths and compared 2,671
  PHP, shell, JavaScript and CSS/shebang candidates outside selected bundled
  and protected harness trees. Four/six-line windows, literal-normalized token
  windows, 3,721 nontrivial runtime function bodies and 2,024 embedded fixture
  blocks broadened the comparison beyond recent files. Reviewed process scans
  retain different executable, mount-namespace and config-visibility policies;
  recursive walks retain ownership, manifest and standalone-bootstrap duties.
  Fixture reports also retain observable boundaries: restart-audit matcher tests
  explicitly call the global JSON encoder to bypass their local encoder shim,
  while stream-lifetime reports observe ownership before cleanup. The existing
  report assembler emits an unqualified encoder call after its scenario, so
  replacing these envelopes mechanically would not preserve their behavior.
  No safe, substantial consolidation was established; the safety-uncertainty
  stop applies. Runtime LOC and concepts deltas: 0; consolidation remains unmet.
  Only this record changed; diff/whitespace review applies, with tests left to CI/the testing VM.
- A further 2026-12-22 mode-3 survey ranked tracked runtime PHP sizes beyond
  recent candidates and inspected critical-config backups, traffic reporting,
  quota snapshots, MOTD, Docker lifecycle and system-status probes. Backup/prune
  preparation already shares `pmssConfigBackupsPrepareContext()`; traffic text
  layouts share row and summary projection; system/component status shares
  `pmssStatusProbeViews()`. Quota aggregation replaces usage while preserving
  primary limits and grace state, rather than duplicating display normalization.
  Follow-up source review covered torrent catalogs, host/resource statistics,
  diagnostic definitions and pinned installers. Resource acquisition and
  window/day aggregation already share implementations. Moving the LinuxServer
  snapshot data would retain its [generated-source contract](contracts.md#customer-apps-controls--etcskelwwwscriptsincappsstatusphp-and-related-parts);
  installer unification must retain the distinct [replacement policies](update.md#app-installer-matrix).
  Neither direction established an additional execution concept to remove safely.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; the uncertainty stop applies. Runtime LOC delta: 0; concepts
  delta: 0; no behavior lock added; the simplification objective remains unmet.
  Only this record changed. Diff/whitespace review applies; test execution stays
  on the testing VM/CI. Cooling files and the protected harness are unchanged.
- The 2026-12-22 mode-3 devbox survey ranked runtime sizes beyond recent
  candidates and inspected provisioning, web configuration, installers, diagnostics,
  resource metering and service-port allocation. Port assignment and release already
  share their locked transaction; their CLI reporting deliberately runs after and
  inside the lock, respectively. Reservation scans already share root rechecks and
  completion tracking. Resource billing and telemetry already share v1 acquisition,
  with atomic versus partial IO projection at the consumer boundary. No safe,
  substantial net-negative arc was established within 20 files/2,000 changed lines;
  the uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0; no behavior
  lock added; the simplification objective remains unmet. This record changes only
  documentation; whitespace review applies, with tests left to the testing VM/CI.
- The next mode-3 devbox survey compared tracked runtime sizes beyond recent
  candidates and inspected configuration, statistics and command execution.
  `rtorrentConfig::migrateConfig()` already shares guarded migration writes;
  `pmssCommandProcessCapture()` already owns both piped and inherited-TTY
  lifecycles. Their terminal grouping, deadline comparisons and failed-status
  results deliberately differ. Direct IOPS and bandwidth writers also retain
  different read-failure and convergence rules. No safe, substantial net-negative
  arc was established within 20 files/2,000 changed lines; the uncertainty stop
  applies. Runtime LOC delta: 0; concepts delta: 0; no behavior lock added;
  simplification remains unmet. This record changes documentation only; cooling
  files and the protected harness are unchanged. Verification is diff/whitespace
  review; test execution stays on the testing VM/CI.
- A further mode-3 survey inspected older traffic/resource processors, tracker
  cleanup, diagnostic acquisition, storage-health reporting and cgroup planning
  after ranking tracked runtime sizes beyond the supplied candidates.
  Storage-health tables already share section traversal and status derivation;
  cgroup planning already separates flag parsing, profile expansion, IO planning
  and ordered application. No safe, substantial net-negative restructuring was
  established, so the uncertainty stop applies. Runtime LOC delta: 0; concepts
  delta: 0; no behavior lock added; the simplification objective remains unmet.
  This record changes documentation only; tests remain on the testing VM/CI.
  The 2026-12-31 follow-up ranked tracked runtime sizes across the tree and
  reviewed storage reports, host statistics, root cleanup, panel actions and
  per-account statistics. Root cleanup's recursive rotated-log scan retains
  partial results on traversal failure, excludes atop paths and checks the
  deletion policy; the atop glob instead checks its resolved dated-log prefix.
  Their common age and size checks alone do not establish one discovery policy.
  Panel action extraction also retains the external delivery prerequisite
  documented below. No safe, substantial arc was established within 20 files
  and 2,000 changed lines; the uncertainty stop applies again. Runtime LOC and
  concepts deltas remain 0, with no new behavior lock or runtime changes.
- The next mode-3 devbox survey ranked tracked operator PHP sizes beyond the
  supplied candidates and inspected installer orchestration, diagnostics, CLI
  parsing, customer rendering, storage health, iostat and resource aggregation.
  `diskIostat/sample.php` already shares final-report selection through
  `pmssDiskIostatLatestReport()`. Its disk projection preserves textual values
  and throws for missing headers/rows; its CPU projection requires six valid
  percentages and retains nullable failure results. Resource aggregation already
  shares window/day accumulation and projection in `ResourceStatsAccumulator`.
  These inspections established no safe, substantial net-negative arc within
  20 files/2,000 changed lines; the uncertainty stop applies. Cumulative runtime
  LOC delta: 0; concepts delta: 0; no behavior lock added; simplification remains
  unmet. Only this record changed. Diff/whitespace review applies; test execution
  stays on the testing VM/CI. Cooling-period and protected harness files are
  unchanged.
- A further 2026-12-20 mode-3 survey reviewed the tracked runtime size inventory
  beyond recent commits, then inspected CLI parsing, rTorrent configuration,
  integer settings, ruTorrent compatibility delivery, storage reporting and
  host/resource statistics. Resource billing and telemetry already share
  `pmssResourceV1ReadMetrics()`; billing requires paired IO bytes/operations,
  whereas telemetry retains partial IO observations. The resource accumulator
  already shares window/day totals, and storage tables already share section
  rendering. These inspections did not establish a safe, substantial
  net-negative arc within 20 files/2,000 changed lines. The uncertainty stop
  applies: cumulative runtime LOC delta 0; concepts delta 0; no behavior lock
  added; the simplification objective remains unmet. This record changes only
  documentation. Diff/whitespace review applies; test execution stays on the
  testing VM/CI. Cooling-period files and the protected harness are unchanged.
- The 2026-12-20 mode-3 follow-up surveyed tracked PHP/shell sizes beyond recent
  commits and inspected web rendering, statistics, storage reports, diagnostics,
  durable configuration and provisioning. The largest first-party PHP library
  candidate, `wireguard/guides.php`, still reaches the credential-transport
  prerequisite in [the WireGuard contracts](contracts.md#wireguard-provisioning--scriptslibwireguardphp):
  bootstrap recovery and address synchronization both call `wgDerivePublicKey()`.
  The 2027-01-01 whole-tree runtime size review also traced bootstrap publication:
  an unreadable existing guide/key stops provisioning; failed key registration
  removes a newly created guide, restores a replaced guide, or leaves a recovered
  managed guide intact. Address synchronization instead requires a matching
  derived peer key and records a user as seen only after that match. A shared
  read/write envelope must preserve these separate recovery and selection rules.
  Moving the guide code alone neither resolves that boundary nor removes an
  execution concept. The architectural stop applies before implementation.
  Runtime LOC delta: 0; concepts delta: 0; no behavior lock added; the requested
  net-negative simplification remains unmet. Only this record changed; cooling
  files and the protected harness remain untouched. Documentation whitespace
  review applies; test execution stays on the testing VM/CI.
  A subsequent tracked PHP size survey and source review also covered installer,
  MOTD, customer-statistics, network and sysctl modules. Resource aggregation
  already shares window/day totals, while traffic keeps its month-gated daily
  selection; the shared processor retains detached dispatch. FireQOS already
  separates acquisition, pure rendering, application and reconciliation, with
  the same decoder used before and after application. Sysctl likewise separates
  hardware discovery, settings, text projection, summary and application;
  settings iteration preserves duplicate keys for change reporting while the
  summary materializes their last values. These boundaries did not establish a
  safe, substantial net-negative arc within 20 files/2,000 changed lines. The
  uncertainty stop applies: runtime LOC delta 0, concepts delta 0, no behavior
  lock added and the simplification objective remains unmet. This continuation
  changes documentation only; tests remain on the testing VM/CI.
  A further runtime inventory and source survey covered benchmark jobs, CLI
  parsing, MOTD, storage reports, cgroup allocation/planning, web configuration
  and customer statistics. Customer quota readers retain different grammars:
  `index.php` removes stars before size parsing, whereas
  `statsAccountResourcesState.php` accepts only an optional trailing star and
  rejects non-finite or integer-overflowing sizes. Daily chart gates likewise
  use different evidence: CPU series length, I/O label count or outbound daily
  traffic count. The account-limits collector already shares its section-failure
  boundary. No safe, substantial net-negative arc was established; the
  uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no behavior
  lock added; the requested simplification remains unmet. Only this record
  changed; whitespace review applies, with test execution left to the testing
  VM/CI. Cooling-period and protected harness files remain untouched.
- The 2026-12-19 mode-3 survey reviewed older operator libraries and entrypoints
  alongside the supplied candidates, including diagnostics, service setup,
  durable account configuration, host statistics and direct cgroup-v1 controls.
  The throttle writers retain different contracts: `directBandwidth.php` rejects
  malformed reads before convergence or preview, compares the first device
  record numerically, checks the environment dry-run flag and requires a complete
  write. `directApply.php` retains read coercion, any-exact-line set matching,
  first-record clear matching, mode-specific writability order and non-false
  write success. `CgroupDirectThrottleCharacterizationTest`, `CgroupBandwidthTest`
  and `CgroupBandwidthReadSafetyTest` execute these boundaries with intercepted
  I/O. Reporting already shares `pmssCgroupThrottleResultLog()`. A shared writer
  must preserve these policies; similar result arrays do not establish a simpler
  common lifecycle. No safe, substantial net-negative arc was established within
  20 files/2,000 changed lines, so the uncertainty stop applies. Runtime LOC delta:
  0; concepts delta: 0; no new behavior lock; simplification remains unmet.
  This survey changes documentation only; cooling-period files and the protected
  harness remain untouched. Tests remain on the testing VM/CI.
- `scripts/lib/storageHealth/raidHome.php` requires an array capture with a string
  array name after successful home-device matching. Malformed matcher observations
  return the existing `null` unavailable result without conversion. Native matches,
  direct-md fallback and matcher throwables retain their behavior.
  `StorageHealthHomeArrayMatcherSafetyTest` covers this boundary without host I/O;
  execution stays on the testing machine, with changed-file PHP syntax checks here.
- The 2026-12-17 mode-3 survey reviewed the tracked runtime size inventory and
  older MOTD, status rendering, storage-health reporting, network configuration,
  diagnostic collection, resource aggregation and statistics dispatch modules.
  Five-significant-line comparisons across operator libraries selected account
  identity setup, recursive-iterator construction and stderr excerpt cleanup;
  these fragments do not establish interchangeable surrounding policies.
  Resource aggregation already shares window/day arithmetic and emits the
  persisted schema; traffic retains its different daily selection and sums.
  The base statistics processor's detached dispatch remains characterized in
  `resourceStatsCliCharacterizationTest.php`. No safe, substantial net-negative
  arc was established within 20 files/2,000 changed lines; the safety-uncertainty
  stop applies. Cumulative runtime LOC delta: 0; concepts delta: 0; no new
  behavior lock was added, and the simplification objective remains unmet.
  Only this survey record changed. Documentation diff/whitespace review applies;
  no PHP/shell files or symbols changed. Tests remain on the testing VM/CI;
  cooling-period and protected harness files remain unchanged.
- **scripts/lib/user/userConfigResourceSpecs.php** is already the ordered resource
  schema for account CLI parsing and persisted-field selection.
  `userConfigParse.php` retains three input policies: an empty named value
  suppresses its positional fallback in raw creation, permits that fallback in
  explicit updates, and becomes integer zero for integer fields in resolved
  updates. `userConfigCliCharacterizationTest::testResourceModesKeepRawCreationAndUpdatePresenceSemantics()`
  locks these distinctions; `userConfigCliSpecificationTest` locks metadata
  order and standalone loading. Treat the modes as contracts when assessing
  further consolidation. The 2026-12-15 mode-3 survey also reviewed resource
  acquisition/aggregation, traffic reports, rTorrent configuration, MOTD,
  FireQOS and phase-2 orchestration. No substantial safe reduction was established
  within 20 files/2,000 changed lines; the safety-uncertainty stop applies.
  Runtime LOC delta: 0; concepts delta: 0; no new behavior lock was added.
  The simplification objective remains unmet. This record changes documentation
  only; tests remain on the testing VM/CI.
- The mode-3 recheck at `f18c8fa36` also inspected older tracker-cleaner,
  quota-snapshot, host-statistics, CLI-help and report modules. Resource and
  traffic report acquisition retain different failure and duplicate policies:
  `resources/show.php` records rejected payloads as missing and keys rows by
  account, while `traffic/reportModel.php` omits rejected payloads, retains
  duplicate accepted rows and lists only absent files as missing. Resource
  totals still include every accepted occurrence even when the row key repeats.
  `resourceReportTest.php` and `showTrafficFormatTest.php` contain existing
  characterization; ADRs 0157 and 0365 preserve traffic's input-order totals
  and distinct-account versus per-row counts. A shared report traversal must
  preserve these policies rather than standardize them. No substantial safe
  net-negative arc was established within 20 files/2,000 changed lines; the
  safety-uncertainty stop applies. Runtime LOC delta: 0; concepts delta: 0;
  no new behavior lock was added, and the simplification objective remains
  unmet. Only this survey record changed; protected and cooling-period files
  remain untouched. Review is documentation-only; tests remain on the testing
  VM/CI.
- `scripts/lib/pathSafety.php` retains distinct lexical, traversal and target
  policies. Absolute-string validation rejects interior empty segments and permits
  root only by option; filesystem traversal permits empty segments by default but
  rejects root after trailing-slash removal. Traversal accepts the exact FHS
  symlink targets, while optional immediate-parent validation still rejects a
  symlinked parent. Sharing these checks requires preserving both their accepted
  inputs and filesystem observation order. The mode-3 path-safety review stopped
  under the safety-uncertainty rule without establishing a substantial safe
  restructuring. Runtime LOC delta: 0; concepts delta: 0; no new behavior lock;
  the simplification objective remains unmet. This record changes documentation
  only; tests remain on the testing VM/CI and protected paths remain unchanged.
- Storage benchmark target and device guards require native no-match evidence
  before filesystem inspection, free-space discovery or file reservation.
  The `dd` summary decoder requires native match success before consuming captures.
  Matcher failures retain existing unsafe-target or unavailable-measurement results;
  successful inputs, commands and output shapes remain unchanged (ADR 0189).
  `StorageBenchmarkMatcherEvidenceSafetyTest` intercepts these boundaries without
  host probes; tests run on the testing machine, with changed-file PHP lint here.
- `StorageBenchmarkReservationLifetimeSafetyTest` also covers failed acquisition
  and competing metadata/close faults: no later I/O follows an open fault, live
  streams close before propagation, and cleanup throwables retain PHP's finally
  precedence over metadata faults. False close results cannot suppress an earlier
  fault or establish a reservation. Only memory streams and intercepted filesystem
  operations are used; runtime behavior is unchanged. Execution stays on the
  testing VM/CI; cumulative runtime LOC delta: 0; runtime concepts delta: 0.
- The 2026-12-13 mode-3 survey reviewed older terminal-statistics, resource and
  traffic aggregation, customer-statistics rendering, and application installers
  beyond the recent-file candidates. Resource daily totals omit the first observed
  day; traffic daily totals instead use the month threshold. Resource memory/tasks
  are sample averages and RAM-hours depend on sample intervals. These distinctions
  remain documented in `docs/contracts.md`; similar traversal does not establish
  a shared aggregation policy. ARR activation and portable application installation
  already have shared controllers (ADRs 0190 and 0180). No substantial, safe
  net-negative arc was established within 20 files/2,000 changed lines, so the
  uncertainty stop applies. Cumulative runtime LOC delta 0; concepts delta 0;
  no behavior lock added; the simplification objective remains unmet. Only this
  documentation record changed. Cooling-period and protected harness files remain
  unchanged; test execution stays on the testing VM/CI.
  The subsequent recheck at `8ca8c679e` also inspected service-port allocation,
  config backup retention, cgroup CLI planning, disk-iostat acquisition and
  publication, network rule application, durable account configuration, and
  customer panel frame/action code. Port allocation already shares locked
  assignment transactions; iostat already separates discovery, parsing, probes
  and publication; resource windows and days already share bucket arithmetic.
  The action-script contract requires external heal allowlist/sync-list delivery
  before activating extracted siblings (ADRs 0022 and 0099); the local skeleton
  inventory does not establish that prerequisite. No safe, substantial
  net-negative arc was established within this run's budget. The uncertainty
  stop applies again: runtime LOC delta 0, concepts delta 0, no new behavior
  lock, and the simplification objective remains unmet. This recheck changes
  documentation only; tests remain on the testing VM/CI.
  The 2026-12-14 devbox recheck inspected storage report selection/cell/layout
  modules, host-statistics parsing/acquisition/publication, resource CLI metadata
  and projections, pinned installer helpers, and the phase-2 entrypoint.
  These sources already separate those responsibilities; the reviewed phase-2
  ordering and shutdown guards do not establish redundant execution paths.
  No substantial safe reduction was established, so the safety-uncertainty stop
  applies. Runtime LOC delta: 0; concepts delta: 0; no behavior lock added.
  The net-negative objective remains unmet. This record changes documentation
  only; cooling-period files and the protected harness remain unchanged.
  No PHP/shell syntax checks apply; tests remain on the testing VM/CI.
- **scripts/lib/runtime/system.php** rejects empty and NUL-containing systemd
  runtime-directory paths before the directory probe, retaining the unavailable
  `false` result. Valid paths keep their exact bytes and require native `true`
  directory evidence. `RuntimeAvailabilityProbeSafetyTest` intercepts the probe
  to cover refusal and valid forwarding; execution stays on the testing machine,
  with changed-file PHP syntax checks on the devbox.
- **scripts/cron/cgroupIopsLimitApply.php** retains strict CLI flag dispatch and
  exit-status forwarding. `cgroup/directIopsCycle.php` owns the existing ordered
  preflight, allocation, census, budget reconciliation and account write cycle.
  Full and `--demand` mutations share the cron lock and read writer. Only a
  full pass advances host steering. Two intervening demand checks redistribute
  its curbed pool on eligible hosts (ADR 0256).
  `directThrottleApply.php` shares positive-cap reporting between IOPS and
  bandwidth, and read-cap clearing between budget release and dynamic-off policy.
  The low-level IOPS and bandwidth writers retain their separate validation,
  read, dry-run and write contracts (ADRs 0249 and 0345). Recorded-cap ownership,
  private audit sources, diagnostics and counter semantics remain covered by
  memory-only characterization; tests run on the testing VM/CI, with changed-file
  PHP syntax checks on the devbox.
- The 2026-12-15 mode-3 survey also reviewed direct cgroup writers, CLI
  planning, diagnostic acquisition, MOTD generation and account lifecycle
  entrypoints beyond the recent-file candidates. Direct IOPS setting matches
  any exact device line, while bandwidth setting compares the first parsed
  device value. IOPS clearing delays its writability check until a write is
  needed; bandwidth requires a writable non-symlink target before reading,
  rejects corrupt reads, honors the environment dry-run flag and checks complete
  writes. These are distinct contracts, not interchangeable throttle lifecycles.
  The CLI planner already shares one plan across parsing, display and application;
  diagnostic collection already uses one recursive spec traversal. No substantial,
  safe net-negative restructuring was established within 20 files/2,000 changed
  lines, so the safety-uncertainty stop applies. Runtime LOC delta: 0; concepts
  delta: 0; no behavior lock added; the simplification objective remains unmet.
  This survey record changes documentation only; cooling-period and protected
  harness files remain untouched. Tests remain on the testing VM/CI.
- **scripts/lib/runtime/systemdProperties.php** owns pure `systemctl show` query
  construction, capture decoding, integer projection, time spans and CPU quotas.
  The existing `systemdSliceProperties.php` include retains host queries and
  account lookup and exports every original helper. Cgroup planning uses the
  pure include; lighttpd planning declares its decoder dependency directly.
  Resource-list fields share an ordered decoder catalog, preserving distinct
  numeric rules, field types and observation order. Boundary and projection
  characterization tests run on the testing machine; devbox checks syntax only.
  Acquisition requires a string execution result, a native zero exit status and
  an array of string rows before joining the capture. Malformed observations
  retain the empty requested-property map without conversion hooks or partial
  snapshots. `SystemdPropertyCaptureSafetyTest` covers this boundary with an
  intercepted executor; valid captures retain filtering, order and precedence.
  Requested and projected property keys reject containers and resources before
  key conversion or assignment, returning an empty capture or unavailable projection.
  Scalar/null key behavior, duplicate precedence and ordering remain unchanged.
  `SystemdPropertyKeyInputSafetyTest` covers these boundaries without host I/O;
  tests run on the testing VM/CI, with changed-file PHP syntax checks here.
  Time-span extraction and `runtime/ioping.php` sample and summary parsing check
  matcher failure before consuming captures. Summary parsing requires native
  integer `1`; malformed truthy observations cannot certify an average, even
  with populated captures. Failed extraction retains the unavailable
  `null` duration/average or empty sample list, including partially populated captures;
  successful parsing, units, ordering and rounding stay unchanged (ADR 0220).
  `RuntimeMetricMatcherSafetyTest` injects matcher failures and throwables;
  execution stays on the testing machine, with changed-file PHP syntax checks here.
- **scripts/lib/runtime/commandPipes.php** requires a native nonnegative readiness
  count bounded by the selected stream count, and string read results before
  concatenation or mirroring. Zero readiness requires an empty selection;
  positive counts retain descriptor-alias handling. Before any read, the entire
  selection must come from the watched streams, preserving their alias counts.
  Foreign, extra duplicate and already-retired channels use the stream-failure
  result before consuming any selection. `RuntimeCommandPipeSelectionSafetyTest`
  covers these observations, reordered selections, empty polls and input aliases
  with memory streams. Malformed observations use the existing stream-failure
  result, retaining captured bytes, optional diagnostics and caller-owned streams.
  Borrowed channels are rechecked before EOF probes, polling and reads; selection
  validation also rejects streams closed during polling before consuming either
  channel. `RuntimeCommandPipeLifetimeSafetyTest` closes memory streams at these
  boundaries and checks retained bytes, mirroring and surviving caller ownership.
  Valid polling, empty reads, binary payloads, buffer tails and mirroring remain
  unchanged. `RuntimeCommandPipeObservationSafetyTest` intercepts observations with
  memory streams; execution stays on testing machines, with changed-file PHP lint here.
- **scripts/lib/cgroup/bonusCpuWeight.php** rejects NUL-containing systemctl
  observations before selecting slice properties. The existing unknown-state
  result prevents CPU-weight writes even when the corruption is in an ignored
  or superseded property. Valid output retains duplicate-property precedence,
  nullable weights and active-state selection. `CgroupBonusCpuWeightApplyTest`
  covers these boundaries; tests run on the testing machine, with changed-file
  PHP syntax checks on the devbox.
- **scripts/lib/cgroup/ResourceSizing.php** owns pure account memory and weight
  arithmetic without loading CLI, policy or host interfaces. The cgroup Manager
  inherits the existing sizing API; bonus CPU weights and slice-health expectations
  use the same implementation directly (ADR 0369). Explicit and derived scalar properties
  share one ordered projection. Characterization locks property types/order,
  memory bounds, quota sentinels, legacy casts and standalone loading; tests run
  on the testing machine, with changed-file PHP syntax checks on the devbox.
- **scripts/lib/lighttpd/watchdogCustomConfig.php** requires a native nonzero
  integer parse status, an explicit false timeout and NUL-free text in both
  capture streams before a diagnostic may select a customer fragment. Empty or
  NUL-containing home paths also retain the existing unattributed `null` result.
  Valid diagnostics, duplicate attribution and ambiguous-fragment refusal retain
  their behavior (ADR 0222). `LighttpdCustomConfigEvidenceSafetyTest` covers the
  boundary without service or filesystem probes; execution stays on testing
  machines, with changed-file PHP syntax checks on the devbox.
- **Customer native-process selectors** retain distinct identity and failure
  policies. `configureTorrentClientsProcess.php` accepts known qBittorrent paths
  and roots; `transmissionLaunch.php` requires the selected executable;
  `console.php` checks real/effective UID and reports idle/busy/other states.
  `scriptsIncAppProcess.php` also recognizes interpreter-backed scripts.
  The customer/operator `qbittorrentAccountProcess.php` guards may count another
  mount namespace when it mounts account configuration. The whole-tree DRY audit
  identified similar traversal, not interchangeable selectors; any extraction
  must preserve these policies, probe order, fallbacks and ADR 0016 delivery.
- **scripts/lib/user/userProcHeldBlocks.php** requires native integer stat fields
  before descriptor selection, inode deduplication or block aggregation. Fractional,
  non-finite, numeric-string and otherwise malformed metadata retain the unknown
  `null` result, preserving the conservative quota diagnosis. Native stat records,
  ownership/device filtering and checked sums retain their behavior.
  `UserProcHeldBlocksTest` covers the metadata boundary and duplicate-inode refusal;
  execution stays on testing machines, with changed-file PHP syntax checks here.
- **scripts/lib/user/qbittorrentThrottleStopped.php** owns operator-side stopped
  throttle reconciliation, including previous-cap ownership and cap removal.
  The similarly shaped `etc/skel/www/qbittorrentThrottleStopped.php` applies
  positive caps only and uses customer-local readers and writers. These are two
  policy implementations; their nested callbacks do not constitute extra copies.
  Sharing their orchestration requires an explicit customer-local delivery design
  that preserves both policies and the ADR 0016 tree boundary.
- **scripts/lib/accountIntegrity/report.php** retains the schema-1 report include,
  defaults, deadline and source order (ADRs 0356 and 0361). `collection.php` owns service/auth
  log acquisition and bounded ownership-summary decoding; `findings.php` owns
  filtering, shared ranking and human rendering. Passwd classification and report
  assembly project directly into ordered finding maps. The bounded tail reader
  remains in `logs.php`, with its existing interception fixtures. Characterization
  locks schema/text bytes, rejection order, caps, summary limits and budget faults;
  tests execute on the testing machine.
  The 2027-01-02 mode-3 review ranked operator-library and customer/entrypoint
  sizes beyond recent candidates, then inspected configuration, statistics,
  application lifecycle, backup, WireGuard and integrity modules. Integrity's
  user logs skip old files and report truncated recent coverage; shared logs
  admit unstamped lines only from fresh files. Auth collection skips compressed
  rotations, marks an unreadable live log as partial and uses year-aware
  timestamps. Their deadline exits also preserve different partial-source lists.
  Ranking already shares
  filtering, scoring and capping (ADR 0361); combining these collectors did not
  establish a safe concept reduction. The safety-uncertainty stop applies:
  runtime LOC delta 0; concepts delta 0; no behavior lock added; the requested
  simplification remains unmet. Only this review record changes; tests remain
  on the testing VM/CI, with cooling-period and protected harness files untouched.
- **scripts/lib/runtime/values.php** shares exact unsigned-decimal record decoding
  across daemon ages, journal counters, SCGI queues and subordinate ID ranges.
  Callers retain bounds, field order and failure policy; watchdog proc reads reuse
  the validated requested PID when checking the process-stat header.
  Both size parsers reject NUL bytes before whitespace normalization, retaining
  their nullable failure result for corrupt quota and systemd size observations.
  MiB parsing also rejects arrays, objects and resources before text conversion,
  without warnings, conversion hooks or stream consumption; scalar and null
  handling retain their existing behavior.
  Units, parser options, numeric acceptance and MiB rounding remain unchanged;
  `RuntimeSizeInputSafetyTest` covers these boundaries on the testing machine.
- **scripts/lib/update/managedPath.php** retains the updater's managed-file include
  and completion marker. `managedPathWrite.php` owns validation, publication and
  removal; `managedPathRefresh.php` owns convergence and installation diagnostics;
  `managedPathBackup.php` owns timestamped backup acquisition and backup-before-write
  transactions (ADR 0353). Convergence shares one successful completion path, and
  backup attempts share one retirement path for ordinary failures and throwables.
  Public helpers, diagnostics, metadata, collision retries and cleanup order stay
  covered by characterization and fault fixtures; tests run on testing machines.
  Backup copies require native integer size and mode fields from the opened source,
  with a nonnegative size. Failed or malformed metadata reads skip copying and
  permission changes, close both streams and attempt removal of the unpublished destination.
  Both stream closes and backup mode application require native `true` before
  publication or managed-file replacement. Malformed results use the existing
  warning and incomplete-copy removal path; native booleans retain their behavior.
  `ManagedPathBackupCloseSafetyTest` intercepts these operations with memory streams,
  checking cleanup order and that refused backups never authorize a managed write.
- **scripts/lib/resources/v1Devices.php** refuses empty or NUL-containing sysfs
  roots before mount discovery or topology reads, retaining the unknown-topology
  `null` fallback. Valid roots, device scope and default-root caching stay unchanged.
  `ResourceHomeDeviceRootInputSafetyTest` intercepts probes to cover refusals,
  path forwarding and cache isolation; execution stays on testing machines.
- **scripts/lib/cgroup/userSliceMemsw.php** rejects empty, NUL-containing and
  option-shaped output paths and values other than unsigned decimal digits or
  `-1` before launching its bounded sysfs writer. Invalid requests return false
  without acquiring a child. Planner outputs, valid relative paths, command bytes
  and cleanup retain their contracts (ADR 0298). `UserSliceMemswWriteSafetyTest`
  covers the boundary with intercepted process operations and memory streams;
  execution stays on testing machines, with changed-file PHP lint on the devbox.
- **scripts/lib/mediaStackBootRelaunch.php** rejects empty or NUL-containing boot
  observation paths before file I/O and NUL-containing observations before trimming.
  Non-finite uptime readings also retain the existing zero fallback; unusable boot
  IDs retain the empty fallback. Valid readings, default proc paths and relaunch
  policy stay unchanged (ADR 0302). `MediaStackBootInputSafetyTest` intercepts
  reads to cover these boundaries without inspecting the host; execution belongs
  on the testing machine, with changed-file PHP syntax checks on the devbox.
- **scripts/lib/runtime/filesystemHost.php** requires complete meminfo counter
  rows: unsigned decimal digits, an optional `kB` unit, and whitespace. Decimal,
  exponent, attached-unit and trailing-junk suffixes cannot certify a memory
  reading or replace a valid duplicate. Valid counters, unitless counts, ordering
  and missing-field fallbacks remain unchanged. `RuntimeMeminfoInputSafetyTest`
  covers malformed suffixes and valid neighbouring rows using private fixtures;
  execution stays on testing machines.
- **scripts/lib/runtime/commandProcess.php** owns terminate-then-reap failure
  cleanup through `pmssProcessTerminateAndClose()`. Command capture, account
  commands, root-stage publication, web-root migration and stdout heartbeats
  retain their live-handle guards, pipe cleanup and termination policy. Reaping
  still runs after termination faults with normal `finally` precedence; injected
  process fixtures export the real helper into their interception namespace.
  Command capture requires native `true` from a supplied working-directory
  probe before process-group wrapping or launch. Unknown observations retain
  the existing `unsafe proc_open cwd` failure without conversion or child setup.
  Native booleans, omitted directories, path bytes and I/O-mode forwarding stay
  unchanged. `RuntimeCommandCwdEvidenceSafetyTest` intercepts directory probes
  and launch operations; execution stays on the testing machine, with changed-file
  PHP syntax checks on the devbox.
- **scripts/cron/checkGui.php** retains GUI-watchdog traversal, logging and the
  CLI guard. `gui/watchdogPaths.php` owns account normalization, path/ownership
  checks and sentinel-gated reconciliation; `gui/watchdogRepair.php` owns
  directory and managed-file recovery. The original include and all public
  helpers remain available (ADR 0291).
- **scripts/cron/checkWireguard.php** retains the cron entrypoint and loads
  `wireguard/watchdog.php` for configuration preflight and service dispatch.
  `watchdogPeers.php` owns module/peer observations and reconciliation;
  `watchdogCommands.php` owns bounded commands, config staging and reporting.
  Characterization locks output, command order and failure boundaries (ADR 0290).
- **etc/skel/bin/pmssAccountAgent.php** keeps account command capture local to
  the customer tree. Pipe I/O faults attempt both pipe closes, then terminate
  and reap only the child acquired by that invocation. An already-reaped child
  is left alone; later cleanup runs even when an earlier cleanup stage throws.
  Lone throwables propagate unchanged, with normal `finally` precedence for
  combined faults. Successful command bytes, environment, merged output and
  exit-status results retain their contracts. `AccountAgentCommandCleanupSafetyTest`
  covers these paths with memory streams and fake process operations; execution
  stays on testing machines.
- **scripts/cron/rtorrentPortReservationsReconcile.php** owns the home-directory
  enumeration probe through `finally`, releasing it even when the passwd read
  throws. Existing enumeration refusals, JSON output and exit codes remain intact.
  `RtorrentReservationPreflightSafetyTest` covers cleanup and downstream ordering
  with in-memory handles; execution stays on testing machines.
- **etc/skel/bin/pmssSupport/diagnostics.php** owns the support snapshot writer.
  The account's `bin/support` executes its delivered `pmssSupport/supportCommand.php`;
  the full dependency set is synced before the wrapper by the user-file updater.
  Small `local*.php` helpers preserve only the required runtime primitives without
  loading operator code. Root usage alerts load config/mail from the installed
  `/etc/skel/bin/pmssSupport/` copy. `identity.php` resolves identity; `collect.php` builds
  diagnostics directly in the returned record. `mail.php` selects the transport,
  `envelope.php` owns message bytes, and `sendmail.php` and `smtp.php` own their
  transport lifetimes. SMTP commands, body and quit share one ordered exchange
  loop. Public helpers, snapshot permissions and failure behavior remain stable
  (ADR 0260).
- **scripts/lib/rtorrent/processInspection.php** retains process observations and
  one `ps` acquisition path. `processRows.php` owns PID validation and pure
  executor/state decoding; `processReadiness.php` owns startup stability, reboot
  grace and staggering. Signals and launches remain in `processLifecycle.php`.
  Existing public helpers, raw diagnostic references, command bytes and polling
  order are covered by characterization fixtures (ADR 0251). The watchdog's healthy
  check reads `/proc` instead of `ps` and uses the same decoder (ADR 0211 amendment).
- **scripts/lib/user/watchdogSnapshot.php** reads the process table once per lighttpd
  or rTorrent watchdog pass and only confirms healthy accounts. Each hit is read again
  from `/proc`; every miss is asked through the live probes (ADR 0211 amendment).
- **scripts/lib/user/watchdogProcess.php** keeps watchdog process observations and
  guarded actions behind the existing include (ADR 0211). Option-shaped process
  selectors use the invalid-request result before pgrep runs; valid command bytes
  stay unchanged. Proc start-time reads reject NUL paths and invalid PIDs, and
  unrepresentable kernel fields or timestamp sums retain the inode-time fallback.
  Process-stat records must begin with the requested numeric PID and an opening
  command parenthesis before field offsets are trusted. Malformed or mismatched
  headers retain the inode-time fallback; command names containing spaces or
  parentheses remain supported by `WatchdogProcessBoundaryTest`.
  Lock acquisition closes its stream if child-descriptor export throws, then
  propagates the original throwable. Successful exports still transfer the open
  lock to the caller; `WatchdogLockSafetyTest` covers both ownership paths.
- **scripts/lib/systemStats.php** retains host snapshot collection, while
  `systemStats/observe.php` owns host probes (including the `/home` journal read; pure jbd2 parsing is `systemStats/jbd2.php`, ADR 0253) and `systemStats/log.php` owns
  legacy line rendering and checked append. `diskIostat/observe.php` appends
  supplemental observations to the pure iostat fields; its facade retains
  checked publication and one runner invocation path (ADRs 0162 and 0226).
  Supplemental latency and blocked-task captures require native match success
  and textual capture fields. RAID activity requires a native match or no-match;
  matcher failure retains the nullable unknown result rather than reporting idle.
  Valid values, sibling metrics and field order remain unchanged (ADR 0229).
  `DiskIostatMatcherSafetyTest` intercepts these boundaries without host probes;
  tests run on the testing machine, with changed-file PHP syntax checks here.
  `diskIostat/sample.php` retains distinct report-selection contracts: disk
  fields use the first `grp1` row after the last Device header and throw when
  that header or row is absent; CPU fields use the first nonempty row after
  the last avg-cpu header and return nullable fields for invalid counters.
  Both reject NUL-containing captures before selecting any report. A shared
  scanner must preserve these different row predicates and failure results.
  The bounded decompose survey inspected these paths alongside resource
  accumulation, config backups, tracker cleanup, dynamic IOPS, web configuration
  and transfer orchestration. It established no safe, complete net-negative arc
  within 20 files/2,000 changed lines and stopped under the uncertainty rule.
  Runtime LOC delta and concepts delta are both 0; no new behavior lock was
  added, so the simplification objective remains unmet. Runtime and tests stay
  unchanged; test execution remains on the testing machine/CI.
  A follow-up survey also inspected host-pressure publication, per-user metrics,
  quota report aggregation, media-stack boot planning and pinned installers.
  Host and per-user PSI already share `pmssSystemStatsPsiMetricFromRaw()`:
  the host log requires some/avg10 and preserves eight ordered fields with `na`
  placeholders, while per-user telemetry independently omits unavailable
  some/full avg300 and total fields. The public host-pressure payload projects
  full/avg300 from that established host-log order. Consolidating these output
  shapes would need to preserve their separate absence policies. No additional
  safe, substantial arc was established; the uncertainty stop and zero deltas
  above apply to this follow-up too, with no new behavior lock.
- **scripts/lib/userTransfer/** keeps metadata interpretation behind the existing
  transfer includes. `sessionBencode.php` owns pure session decoding,
  `qbittorrentCategoryPreservation.php` owns category probes and preservation
  ordering, and `homeStats.php` owns aggregate probes and result interpretation.
  Inode-safe session mutation, category JSON publication, ownership checks and
  advisory execution stay with their existing controllers (ADR 0223).
  The mode-3 whole-tree follow-up inspected category metadata after reviewing
  CLI parsing, status probes, host statistics, network rendering and rTorrent
  configuration. Category preservation skips populated local JSON, prefers
  nonempty source JSON and otherwise reads legacy Qt metadata. Save-path
  rewriting belongs only to that legacy reader; JSON option normalization has
  a different contract. No safe, substantial net-negative arc was established
  within 20 files/2,000 changed lines, so the uncertainty stop applies. Runtime
  LOC delta: 0; concepts delta: 0; no behavior lock added; simplification remains
  unmet. Only this record changed; test execution stays on the testing VM/CI.
- **scripts/lib/update/runtime/profile.php** retains the profiling include and
  shared command/status row capture. `profileCallables.php` owns PHP invocation
  and classified exceptions; `profileSummary.php` normalizes and counts in one
  pass before sorting, logging and guarded report publication. Shell execution
  stays in `commands.php`, with no reverse dependency from capture (ADR 0217).
- **scripts/lib/rtorrent/watchdogProcessFlow.php** retains the transition include.
  `watchdogMissing.php` owns missing-process recovery, `watchdogEscalation.php`
  owns escalation markers and bounded retries, and `watchdogScgi.php` owns live
  SCGI grace, wedge decisions and recovery. Marker I/O stays in `watchdogState.php`
  and signals/launches stay in `processLifecycle.php`. Pending SCGI decisions
  and restart completion each share one path (ADR 0212).
- **scripts/lib/update/services/systemd.php** retains the service include, cron
  containment and shared restart-drop-in writer. Its `systemd/guard.php` module
  owns disabled-service policy, boot activation and bounded Exim cleanup;
  `timer.php` owns weekly TRIM, and `resolver.php` owns failed-Unbound diagnosis
  and recovery. Includes only define helpers; callers retain execution order
  and the existing fail-soft command path (ADR 0210).
- **scripts/lib/lighttpd/watchdogSocketProbe.php** retains the socket-health include
  and connection API. `watchdogSocketListeners.php` owns live listener snapshots
  and restart verification; `watchdogSocketState.php` owns consecutive-failure
  markers. Both probe consumers use `watchdogSocketRetry.php` for timing, and
  `watchdogSocketHealth.php` supplies the cron's socket restart decision (ADR 0209).
- **etc/skel/www/console.php** distinguishes shell completion from connection loss
  with the account-private `~/.lighttpd/console.ended` marker (GH #1232).
  The shell wrapper writes it when the shell returns; the next launcher request
  consumes it and shows **Session ended** with a **Start a new session** link.
  Without the marker, the reconnect overlay still reloads the launcher as in
  ADR 0031's GH #1001 update. Persistent links retain `mode=persist` so the next
  launch reattaches to tmux. `BrowserConsoleArtifactsTest` covers wrapper exit,
  hangup, marker consumption and both page states; execution stays on testing machines.
- **etc/skel/www/welcome.php** keeps customer app presentation in one local catalog
  and tile projection. **userMediaStackPanel.php** projects installed-state
  observations after its existing reads. Both keep their delivery boundaries,
  output contracts and action policies (ADR 0203).
  Panel decomposition must also preserve source-based behavior locks:
  `PanelBackgroundStartSessionTest` reads the launch command from this helper;
  `RestartUserTest` and `AppsCatalogTest` check its local recovery-helper load.
  A file move alone does not establish equivalent behavior or helper delivery.
- **etc/skel/www/appsRuntime.php** and **userMediaStackPanel.php** close their
  log-tail streams in `finally`, including when seek or read throws. Existing
  paths, limits, fallback results, whitespace and HTML escaping stay intact.
  `CustomerPanelLogTailCleanupSafetyTest` injects I/O faults with memory streams
  and checks original throwables and cleanup order on the testing machine.
- **etc/skel/www/scriptsIncFiles.php** preflights complete local helper groups before loading them in order.
  Statistics, storage notices and memory status share this loader; incomplete deliveries retain their unavailable fallbacks.
  Facades paired with an older Files part preflight every local sibling before
  using its checked single-file API (#1254). Missing, linked or unreadable siblings
  still leave the whole group unavailable; no new delivered dependency is required
  (ADR 0322).
  The 2026-12-07 DRY recheck inventoried 5,369 tracked paths: 2,506 PHP files
  and 3,579 sources selected by PHP/shell/JavaScript extension, PHP prefix or
  PHP/shell shebang. Three- and six-line runtime passes and four- and five-line
  fixture passes normalized variables; further passes normalized strings and compared
  45-token PHP windows. Runtime grouping excluded ruTorrent, `_lib`, vendor and
  test trees; the whole-tree function pass retained them. Repeated ruTorrent login
  methods remain upstream code outside the permitted refactoring scope.
  Candidate matches do not establish equivalence. ADR 0322's delivery prerequisite
  still governs the three facades; `PanelFacadeLoaderCompatibilityTest` requires
  the batch API to remain absent with a legacy loader. Recursive-iterator setup
  matches ownership inspection, manifest generation, fixture copying and snapshot
  link validation, not a shared operation; the bootstrap remains self-contained.
  Five boot, locale and account-I/O fixtures repeat checked child execution and JSON
  decoding. `pmssRunInlinePhpJson()` lacks their exit-status assertion and captured
  stderr diagnostic; extending the common harness is prohibited in this run.
  Native-process matches retain the identity policies and ADR 0016 boundary above.
  Installer download and checksum fallbacks repeat within `install-ai-tools.sh` and
  `install-media-stack.sh`; both can re-execute downloaded temporary scripts, so
  a sibling shell library needs delivery guarantees for that standalone path.
  Token-window matches also distinguish child cleanup contracts:
  `pmssDockerLsioSeedCapture()` and `pmssAgentRun()` close two pipes, then attempt
  termination and reaping; `pmssToggleAppQuiAccountCommand()` closes three pipes
  before the same child cleanup. `pmssHermesStart()` closes three pipes and reaps
  without termination. Nested `finally` blocks preserve cleanup after a close
  throws; any shared implementation must retain pipe ownership and termination
  policy. The audit stops at the existing harness and delivery prerequisites.
  No runtime extraction was made: runtime LOC and concepts deltas remain 0. No
  PHP/shell syntax checks apply; execution tests remain on the testing VM and CI.
  The follow-up at `339d78331` inventoried 5,379 tracked paths and 3,589 source
  paths by extension, PHP prefix or PHP/shell shebang. Variable-normalized
  five-significant-line windows across 1,070 selected runtime sources found
  twelve overlapping three-file groups; additionally normalizing quoted strings
  in four-line windows found 113 groups, including declarations and data layouts.
  A function-token pass across 2,228 selected PHP files found no three-file
  group of at least 40 tokens with variable normalization. Shorter literal-normalized
  matches include package membership, systemd unit names and memory-limit units:
  their different regular expressions enforce different contracts, not one policy.
  The facade delivery prerequisite remains unresolved (ADR 0322), so the
  architectural stop rule applies; no shared runtime dependency was introduced.
  The recheck at `1df65e775` inventoried 5,387 tracked paths and selected 3,597
  source paths by PHP/shell/JavaScript extension, PHP prefix or PHP/shell shebang.
  Variable-normalized twelve-significant-line windows found five overlapping
  three-file matches outside bundled code and protected harness paths: customer
  command cleanup and these facade fallbacks. Six-line runtime comparisons,
  including repeated windows within one file (150-byte minimum), selected only
  the facades. Five-line comparisons additionally normalizing quoted literals
  selected data catalogs, filemanager markup and standalone installer downloads.
  Runtime function-body comparisons above nineteen normalized tokens found no
  three-file group after variable, identifier and literal normalization.
  Reading the facades, ADR 0322 and `PanelFacadeLoaderCompatibilityTest`
  reconfirmed the delivery prerequisite and legacy absent-batch-API contract.
  The architectural stop applies; no extraction was made. Runtime LOC delta 0;
  concepts delta 0. Only this record changed; no PHP/shell syntax checks or
  deleted-symbol searches apply, and tests remain on CI/the testing VM.
  The DRY recheck at `41d82ce4c` inventoried 5,416 tracked paths, skipping two
  non-file entries, and identified 3,624 source candidates by extension, PHP
  prefix or PHP/shell shebang. Six-significant-line windows across 1,089
  runtime/support sources outside test trees, testing entrypoints and bundled
  code (140-byte minimum, variable normalization) found six overlapping
  three-file groups, all in these facade fallbacks. Complete-body comparisons
  examined 3,585 named runtime/support functions with interpolation-aware brace
  balancing; variable/literal normalization found no three-file group of at
  least 35 tokens. These thresholds do not exclude other duplication. Reading
  the facades, customer statistics contract and compatibility fixture confirmed
  ADR 0322's unresolved delivery prerequisite. The architectural stop applies;
  consolidation remains unmet, with runtime LOC delta 0 and concepts delta 0.
  Only documentation changed; tests remain on CI/the testing machine.
  The recheck at `f790485bf` inventoried 5,433 tracked paths and 3,732 source
  candidates, including extensionless commands and bundled sources. Across 1,097
  paths outside known bundled/test directories, variable-normalized six-line
  windows (140-byte minimum) found seven three-file groups, all in these facade
  fallbacks. Four-line windows (95-byte minimum) also selected iterator setup,
  frontend action setup and process cleanup. Complete-body comparisons covered
  3,998 function declarations, with no three-copy group of at least 25 tokens
  after variable/literal normalization. These thresholds do not exclude other
  duplication. Source review and `PanelFacadeLoaderCompatibilityTest` reconfirmed
  ADR 0322's delivery prerequisite. The architectural stop applies; consolidation
  remains unmet. Runtime LOC delta 0; concepts delta 0. No PHP/shell files or
  symbols changed; execution tests remain on CI/the testing machine.
  The 2026-12-10 DRY recheck inventoried 5,440 tracked paths and 3,644 source
  candidates. Variable-normalized 45-token windows across 1,030 eligible PHP
  files included repeated occurrences within a file and found 82 overlapping
  groups with at least three occurrences. Four-line variable/literal-normalized windows
  across 1,085 runtime/support sources selected 44 distinct repeated file sets;
  a five-line variable-normalized development-test pass selected 40 file sets.
  These thresholds do not exclude other duplication. qBittorrent projection
  matches retain different selection rules: build discovery returns the first
  matching release, while frontend disk-I/O selection retains the last matching
  compatibility family. Process matches retain native mount-namespace versus
  config-mount ownership policies. The facade compatibility fixture still pins
  ADR 0322's absent-batch-API contract, so its delivery prerequisite triggers
  the architectural stop. Consolidation remains unmet: runtime LOC delta 0;
  concepts delta 0. No PHP/shell files or symbols changed; tests remain on CI/the VM.
  The follow-up at `df66dc9fb` examined all 2,575 tracked PHP files for
  variable-normalized function matches and 2,317 non-bundled sources for
  seven-significant-line matches (170-byte minimum, including within-file copies).
  The latter found twelve overlapping groups, selecting facade fallbacks and
  test setup/assertions. Four-line variable/literal normalization across 1,091
  runtime/support sources found 57 overlapping groups, including catalogs and
  include lists. Runtime function-body normalization at twenty tokens also
  matched package-hold, systemd-unit-column and memory-unit predicates; their
  distinct anchoring, whitespace, case and suffix rules remain caller policy.
  These thresholds do not exclude other duplication. Reading all three facades,
  ADR 0322 and the legacy-loader fixture reconfirmed the delivery prerequisite;
  the architectural stop applies. Consolidation remains unmet: runtime LOC
  delta 0; concepts delta 0. Only this record changed; no PHP/shell lint or
  deleted-symbol checks apply. Execution tests remain on CI/the testing machine.
  The DRY recheck at `a4d3105ec` inventoried 5,449 tracked files and 3,733
  source paths by PHP/shell/JS/CSS extension, PHP prefix or shebang. Four-line
  variable-normalized windows (100-byte minimum) found 112 three-file groups
  after path exclusions; matches include imports and fixture scaffolding.
  Three-line variable/literal-normalized windows (90-byte minimum) across
  1,084 runtime paths found seven groups, including the facade preflights.
  These thresholds do not prove equivalence or exclude other duplication.
  The facades and compatibility test retain ADR 0322's delivery prerequisite
  and absent-batch-API contract: the architectural stop applies; consolidation
  remains unmet. Runtime LOC and concepts deltas are 0; tests stay on CI/the VM.
  The DRY recheck at `d8dad5144` inventoried 5,454 tracked paths and tokenized
  2,594 PHP-bearing files. Complete-body comparisons at fifteen tokens found
  47 three-file groups after variable normalization or additional identifier/literal
  normalization; matches include bundled code and caller-specific fixture adapters.
  Three-significant-line windows (100-byte minimum, variable normalization)
  across 1,084 non-bundled, non-test sources found eleven overlapping groups.
  A 65-token runtime pass also selected data catalogs and these facade guards.
  These thresholds neither prove equivalence nor rule out other duplication.
  Reading all three facades, ADR 0322 and `PanelFacadeLoaderCompatibilityTest`
  confirmed the independent-delivery prerequisite and absent-batch-API contract.
  The architectural stop applies: no extraction, cumulative runtime LOC delta 0
  and concepts delta 0; consolidation remains unmet. Only this record changed;
  documentation diff/whitespace review applies, no PHP/shell files or symbols
  changed, and test execution remains on the testing VM/CI.
  The 2026-12-11 DRY recheck at `cacdb3cf1` inventoried 5,463 tracked paths
  (two non-file entries) and 3,668 source candidates by extension, PHP prefix or
  shebang, including extensionless commands and bundled sources. Four-line
  variable-normalized windows (95-byte minimum) across 1,086 paths outside
  selected bundled and test/testing trees found 28 overlapping groups with
  three occurrences, including within-file copies. PHP token windows and
  complete-body comparisons also normalized literals and identifiers; no runtime
  body group reached 35 tokens with three copies. These thresholds do not exclude
  other duplication or prove equivalence. Source and compatibility-test review
  reconfirmed ADR 0322's delivery prerequisite and legacy absent-batch-API contract.
  The architectural stop applies: consolidation remains unmet, runtime LOC delta
  0 and concepts delta 0. Only this record changed; documentation whitespace
  review applies, no PHP/shell files or symbols changed, and tests remain on
  CI/the testing machine. Cooling-period and protected harness files stay unchanged.
  The recheck at `fe1a87d1e` inventoried 5,472 tracked paths and selected 3,676
  sources by extension, PHP prefix or shebang. Across 1,105 runtime candidates
  outside selected bundled/test trees, 3,163 PHP bodies of at least 25 tokens
  produced no three-file group after variable/literal normalization with
  interpolation-aware brace balancing. Three-line windows (80 normalized bytes)
  found ten overlapping three-file groups. These thresholds do not exclude other
  duplication. Direct facade and compatibility-test review retained ADR 0322's
  delivery prerequisite and absent-batch-API contract. Repeated child execution,
  exit-status assertion and JSON decoding belong beside the existing methods in
  the protected common TestCase; that target was skipped. The architectural stop
  applies: consolidation remains unmet, cumulative runtime LOC delta 0, concepts
  delta 0. Only this record changed; documentation diff/whitespace review applies,
  no PHP/shell files or symbols changed, and tests remain on the testing VM/CI.
  The mode-4 recheck at `5173c4701` scanned all 2,616 tracked PHP files;
  variable-normalized function bodies selected only bundled login methods at
  eight lines/140 bytes with three copies. Ten-significant-line windows across
  2,358 sources outside selected bundled and protected harness trees found seven
  overlapping groups after variable/literal normalization. Shorter windows across
  1,046 runtime sources also selected imports, iterator construction and facade
  fallbacks. These thresholds do not exclude other duplication or prove equivalence.
  Source review and the legacy-loader test retain ADR 0322's independent-delivery
  prerequisite. The architectural stop applies: no extraction, cumulative runtime
  LOC delta 0 and concepts delta 0; consolidation remains unmet. Only this audit
  record changed in the tracked tree; the devbox lesson is separate. Documentation
  whitespace review applies; no code files or symbols changed, and tests remain
  on the testing VM/CI. Cooling-period and protected harness files are unchanged.
  The 2026-12-09 decomposition survey used runtime size rankings beyond the
  supplied recent-commit list, reviewing welcome-page responsibilities, pinned installers,
  diagnostic catalogs, critical-config backups, statistics processors, system
  status, MOTD, RAID-check planning, iostat, account restart/configuration,
  tracker cleanup, integer settings and cgroup CLI planning. The inspected
  operator modules already separate responsibilities or retain distinct policies;
  large customer-page splits still have the delivery prerequisite above.
  No safe, complete net-negative arc was established within 20 files/2,000
  changed lines. Selection stopped under the uncertainty rule, without runtime
  edits or a new behavior lock: runtime LOC delta 0; concepts delta 0. The
  simplification objective remains unmet. This documentation-only record needs
  no changed-file PHP/shell checks; test execution stays on the testing VM/CI.
  A further whole-tree size survey inspected operator configuration, provisioning,
  transfer codecs, benchmark execution and development tooling. The 904-line
  `development/lib/codex-common.sh` combines launcher parsing, command normalization,
  prompt assembly and post-run checks, but its own `codex_scan_frozen_paths()`
  protects all of `development/` as a pipeline self-modification boundary.
  ADR 0056 explicitly retains that prohibition; preserving edits does not authorize
  a decomposition there. Selection stopped without a safe net-negative runtime
  arc or new behavior lock. Runtime LOC delta 0; concepts delta 0; the objective
  remains unmet, with only documentation changed and execution left to CI.
- The 2026-12-12 mode-3 survey compared whole-tree runtime size rankings with
  older port allocation, torrent configuration, tracker cleanup, backup, MOTD,
  status and storage-health modules. Port allocation already shares locked
  transactions and reservation scans; storage health already shares ordered
  metric parsing, threshold selection and report sections. SMART and NVMe
  acquisition retain different failure results and capture requirements.
  The 2,163-line `scripts/update.php` explicitly prohibits mandatory dependency
  extraction for standalone recovery; splitting it to meet this run's code-file
  ceiling would violate that boundary. No complete safe net-negative arc was
  established within 20 files/2,000 changed lines, so selection stopped.
  Runtime LOC delta 0; concepts delta 0; no new behavior lock; the simplification
  objective remains unmet. Only this record changed in the tracked tree, with a
  separate devbox lesson. Documentation whitespace review applies; no PHP/shell
  files or symbols changed. Tests remain on the testing VM/CI; cooling-period
  and protected harness files are unchanged.
- **etc/skel/www/configureTorrentClientsVersion.php** owns switch-lock acquisition
  until a successful return transfers the stream to its caller. A thrown `flock()`
  closes the stream; busy locks still close before the unchanged refusal is built.
  `TorrentClientsSwitchLockTest` covers retained ownership, acquisition and close
  faults, throwable precedence and refusal payloads with memory streams. Execution
  verification stays on testing machines.
- **scripts/lib/agentDiagnostics.php** – Stable diagnostic CLI and text renderer.
  `agentDiagnostics/catalog.php` defines ordered probes, `command.php` owns checked
  PHP-script execution, and `collect.php` acquires and projects recursive results.
  `supportView.php`, `accountSupport.php` and `accountProcesses.php` hold the support
  facts and the names-free `--support` view (ADR 0418).
  Root/user guards and existing payload/error shapes remain at their original
  boundaries (ADR 0193).
  Script execution rejects NUL-containing paths before trimming and arguments
  before shell quoting, returning an rc-1 result without echoing malformed bytes.
  Valid path whitespace, scalar argv conversion and command results are preserved.
  The 2026-12-17 mode-3 survey also checked older diagnostic, statistics,
  durable account-store and installer sources against whole-tree size rankings.
  Diagnostic acquisition already has one recursive traversal; the catalog's
  embedded probes do not establish another acquisition flow. Account-store
  `set()`, `setValue()` and `persist()` retain different field-preservation and
  cache-publication contracts. Pinned portable installers already share their
  installation controller. No substantial safe net-negative restructuring was
  established within 20 files/2,000 changed lines, so the safety-uncertainty stop
  applies. Runtime LOC delta: 0; concepts delta: 0; no new behavior lock was
  added, and the simplification objective remains unmet. This survey changes
  documentation only; tests remain on the testing VM/CI and protected paths
  and cooling-period files remain unchanged.
- **scripts/util/userDocker.php** – Stable rootless-Docker CLI wrapper.
  `user/docker/cli.php` validates requests and dispatches to daemon start, checked
  shutdown, status, and transferred-container handlers. `command.php` preserves
  account-shell execution; `process.php` owns process observations and UID-checked
  signals. Shutdown scans fail at one boundary before restart may proceed
  (ADR 0154); the existing non-systemd launch and account policies remain intact.
- **scripts/restartUser.php** – Root-only, one-account restart entry point for
  billing. It holds the recreate/restart locks, signals only that account's
  processes as the account, and starts rTorrent, marked media-stack apps, then
  lighttpd. Its root-side media-stack bridge loads the root-owned skeleton
  command helper; customer PHP loads the per-user copy (ADR 0086).
  Lock acquisition closes the first stream if resolving or acquiring the second
  lock throws. Successful calls still transfer both streams to the caller;
  ordinary refusals keep their reasons and lock order. Memory-only fault cases
  in `RestartUserLockCleanupSafetyTest` run on the testing machine.
- **scripts/lib/lighttpd/accountPath.php** – `pmssAccountPathRun()` checks paths
  against an existing account home and launches account-owned file work as that
  account. `pmssReplaceAccountFile()` in the adjacent managed writer streams
  content to an atomic replacement. Root-owned managed entries use a private
  stage beside the home and one publish rename while keeping their ownership
  class. Small account-owned directory creation
  and file-mode repairs run as the account, with managed repair for older owners.
  The shared `userFileWrite.php` facade loads separate path, handle, metadata,
  replacement/append, account-execution, and serialized-target modules (ADR 0164).
- **scripts/util/lighttpdSymlinkRepair.php** – Explicit root-only repair for stale
  account lighttpd upload and log symlinks. It requires a healthy live quota
  result, replaces only those links under the account identity, audits each
  change, and then invokes the existing lighttpd starter.
- **scripts/lib/runtime/commands.php** – Stable command facade. `commandProcess.php`
  owns launch/retry/reaping for both I/O modes; `commandPipes.php` drains output,
  `commandTimeout.php` retains ADR 0035 deadlines and group signals,
  `commandEnvironment.php` builds shell environments, and `commandDiagnostics.php`
  reports fork exhaustion. Only piped commands receive process-group wrapping;
  inherited terminals keep their foreground group and empty capture buffers.
  The 2027-01-01 mode-3 review also considered coalescing command-preparation
  modules after inspecting older diagnostic, quota, statistics and tracker-cleaner
  code. Moving lookup definitions into `environment.php` would require changing
  `RuntimeAvailabilityProbeSafetyTest`'s explicit `commandLookup.php` fixture load;
  that test is in this run's cooling period. The WireGuard guide alternative
  retains [its credential-transport prerequisite](contracts.md#wireguard-provisioning--scriptslibwireguardphp).
  No substantial safe net-negative arc was established within 20 files/2,000
  changed lines, so the uncertainty stop applies. Runtime LOC delta: 0; concepts
  delta: 0; no behavior lock added; the simplification objective remains unmet.
  Only this review record changes; tests remain on the testing VM/CI.
  Group leadership requires a process resource and a native positive integer PID;
  malformed observations skip group lookup. Only native signal success suppresses
  direct-child fallback. Both signal entrypoints require a live process resource;
  invalid values, closed handles and other resource types skip signals and polling,
  retaining the timeout helper's `SIGTERM` fallback and caller-owned streams.
  `RuntimeCommandGroupObservationSafetyTest` intercepts
  process observations and both signal paths; execution stays on testing machines.
  Fork diagnostics close their process-scan directory even when enumeration
  throws, preserving the original exception and normal diagnostic output.
  Kernel reads reject NUL bytes and results exceeding the requested byte limit
  before trimming, using the existing unavailable fields or omitted sections.
  Reads at or below the limit retain diagnostic bytes and acquisition order;
  `RuntimeForkDiagnosticsInputSafetyTest` covers these boundaries without host probes.
- **scripts/lib/runtime/environment.php** – Command lookup rejects NUL bytes before
  trimming binary names or raw lookup output; ioping probes reject NUL targets before shell quoting.
  These boundaries retain their empty-string/null failure results and preserve
  ordinary whitespace normalization and valid probe arguments.
  This stable include owns environment defaults and loads pure numeric values,
  config rows, executable lookup, shell construction and latency observations
  from focused runtime modules. Command capture shares one status-polling loop
  while retaining each I/O mode's deadline and failed-status policy (ADR 0220).
- **scripts/lib/runtime/filesystem.php** – Stable include for path/inode primitives,
  temporary workspaces, stream writes, file reads, and host values. Its sibling
  modules keep those responsibilities separate. Bounded and unbounded readers
  share one checked-open lifetime and the existing inode matcher (ADR 0167).
  Regular-file and lock-target path predicates require native boolean type,
  symlink and existence observations. Malformed probes retain the false result;
  native results preserve path bytes, short-circuit order and absent-lock support.
  `RuntimePathProbeEvidenceSafetyTest` intercepts these probes without host I/O;
  execution stays on the testing machine, with changed-file PHP syntax checks here.
  Contents and opened-inode metadata are returned only after successful stream
  closure; a failed close retains the null read-failure result and null metadata.
  Read and close throwables retain PHP's `finally` precedence. Valid bytes,
  bounded owner/size checks and unbounded pseudo-file support stay unchanged.
  `RuntimeFileReadCompletionSafetyTest` covers closure faults with memory streams,
  including early opened-metadata refusals: no read occurs, stale output metadata
  is cleared, acquired streams close, and close throwables retain their identity.
  Malformed closure results cannot authorize publication after these refusals;
  execution stays on testing machines, with changed-file syntax checks on the devbox.
  `RuntimeFileReadAcquisitionSafetyTest` runs the reader, verified opener and inode
  matcher together with intercepted native I/O. It covers early probe faults,
  acquisition/read cleanup precedence, native refusals and successful empty/binary
  reads without changing runtime behavior or the shared test harness.
  `RuntimeFileReadBoundsSafetyTest` also checks pseudo-file growth at an isolated
  eight-byte cap: overreads consume at most one extra byte, oversized snapshots
  skip reads, and refusals clear metadata and close the acquired stream.
  `RuntimeFileReadCompletionSafetyTest` covers cleanup faults after refusal above
  the production cap. Runtime LOC delta: 0; behavior concepts delta: 0; tests execute
  on the testing VM/CI, with changed-file PHP syntax checks on the devbox.
  `PrivateTempFileCleanupSafetyTest` exercises rejected-file cleanup through both
  file and directory acquisition, including malformed unlink results, replacement
  paths and cleanup throwable precedence. Refusal or cleanup faults cannot enter
  directory conversion or repeat cleanup; all filesystem mutations are intercepted.
  Runtime LOC delta: 0; runtime concepts delta: 0. Tests run on the testing VM/CI.
- Private temporary workspace probe, mutation and removal-status suites also
  exercise arrays, conversion-capable objects, incomplete objects, and live/closed
  streams. They check refusal results, cleanup ownership and operation boundaries,
  zero conversion-hook calls, and live borrowed streams retaining their position.
  Runtime LOC delta: 0; runtime concepts delta: 0. Execution stays on the testing VM/CI.
- Verified regular-file acquisition and its customer-local support copy clear
  opened-inode metadata before closing a rejected stream, including when inode
  matching or closure throws. Successful acquisition still transfers the live
  stream and its metadata unchanged. `VerifiedOpenMetadataSafetyTest` covers
  refusal, exception/error precedence and ownership with memory streams;
  execution stays on testing machines, with changed-file PHP lint on the devbox.
- **scripts/lib/log/append.php** requires a native no-match for forbidden path
  bytes, native directory presence and native symlink absence before accepting a
  log target. Failed or malformed observations retain the existing false result;
  valid paths keep trimming, probe order and append behavior (ADR 0266).
  `LogWritePathEvidenceSafetyTest` intercepts these observations without host
  probes or writes; execution stays on the testing machine, with changed-file
  PHP syntax checks on the devbox.
- **scripts/lib/log.php** and **lighttpd/watchdogNginxLogReader.php** snapshot regular
  logs before non-blocking acquisition and verify the opened device/inode before
  reading. Failed snapshots, opens and inode checks retain their false/empty
  results without invoking JSON handlers or publishing nginx recovery state.
  Hard-linked logs remain supported; acquired streams close on refusals and
  throwables. `LogReaderAcquisitionSafetyTest` covers these boundaries on the
  testing machine alongside the existing decoding and cursor fixtures.
  The nginx event parser ignores NUL-containing records and malformed header
  times, so corrupt observations cannot advance or reset recovery state. Only
  the explicit `-` header-time marker can classify a no-header 502 as a failure;
  valid numeric header times retain the healthy-hop classification.
  `LighttpdWatchdogNginxEventSafetyTest` covers parsing and recovery-state effects
  without reading logs or restarting services; execution stays on testing machines.
- **scripts/lib/update/environment.php** – dpkg/apt guards plus helper to apply release-specific package selections.
- `scripts/lib/update/dpkgRecovery.php` requires an array of query rows and native
  regex match success before accepting reinstall-required package names. Invalid
  containers retain the empty scan; invalid matches skip their rows. Successful
  command bytes, row order, duplicate handling and exception propagation stay
  unchanged. `DpkgRecoveryEvidenceSafetyTest` intercepts these boundaries and
  checks pending-configuration continuation; execution stays on the testing VM/CI.
- **scripts/lib/update/filesystem.php** – warning-only filesystem preflights, including `/home` inode density detection for media-stack-heavy hosts.
- **scripts/lib/update/arrRootExecutionBlock.php** – occupies `/root/.config/<App>` with a regular file so a root launch cannot create its data directory and aborts before binding; leftover config directories are moved aside, never deleted. Root has no legitimate Servarr instance, and `/opt` stays fully usable by customers (ADR 0034). Backstopped by **scripts/lib/arrRootGuard.php**, which the every-2-minute media-stack cron uses to kill root-owned `/opt/<App>/` processes and any known ARR process holding its default listener.
- **scripts/lib/update/kernelHardening.php** – module blacklist hardening that writes PMSS-owned `modprobe.d` entries and attempts runtime eviction so already-loaded modules do not silently persist. Interim blacklists such as `pmss-algif-blacklist.conf` are reverted by deleting the PMSS-owned file after patched kernels are deployed fleet-wide.
  The Dirty Wrap entry blocks only `rtnl-link-bond` and `tcp-ulp-tls` autoload aliases.
  Host bond members/declarations or unreadable bond surfaces skip that entry and
  remove its stale block before any unload or flag write; installed module trees
  are audited for additional non-bus aliases even when skipped or in dry-run mode.
  Dependency loads remain available; residual/built-in TLS requires a fixed kernel.
- **scripts/lib/update/kernelHardeningAllowlist.php** – the `modallow` registry entry (ADR 0391): renders `/etc/seedbox/config/kernel-modules.allow` from `template.kernel-modules.allow` (plus `+bonding` on a bonded host), proves `scripts/util/kernelModuleAllowlist.php` with its own `--selftest`, then points `kernel.modprobe` at it. The helper loads only listed or built-in modules for kernel `request_module()` calls and logs each refusal to the kernel log (the two that repeat by design, `PMSS_KMOD_EXPECTED_REFUSALS`, once per boot and then counted under `/run`). Per-server changes go in `/etc/seedbox/config/kernel-modules.allow.local` (`+name`, `-name`). `scripts/dev/kernelModuleAllowlistGenerate.php` rebuilds the template from a fleet census.
- **scripts/lib/update/repositories.php** retains repository refresh orchestration
  and the frozen MediaArea implementation. `repositoryDocker.php` and
  `repositorySonarr.php` own their respective prerequisites. The existing
  `apt.php` include dispatches release policy; `aptSources.php` owns template
  discovery, planning and backed-up publication, and `aptMaintenance.php` owns
  archived-release housekeeping. Public helpers and prerequisite order remain
  available through the original includes (ADR 0295).
- **scripts/lib/update/systemPrep.php** – Cgroups, systemd slices, base permissions, locale setup.
- **scripts/lib/update/systemPrep/systemdSlicesEnsure.php** – Shared slice setup
  controller. Sibling sizing, I/O policy, drop-in and live-refresh modules keep
  policy interpretation outside orchestration. Integer overrides share one
  table, and manager artifacts share one managed-write loop (ADR 0192).
- **scripts/lib/update/systemPrep/sysctlTuning.php** – Applies the managed sysctl baseline. `sysctlProfile.php` detects host inputs and `sysctlSettings.php` builds, filters, and renders the ordered settings; the entrypoint writes the config and hardware summary.
- **scripts/lib/update/systemPrep/dbusPolicyHardening.php** – One ordered artifact registry renders and converges the systemd1/login1 D-Bus policies, `/run/systemd/{users,sessions,transient}` and linger-flag directory protections; the update flow has one installer and no per-channel implementations.
- **scripts/lib/update/services/** – Runtime templates (rc.local, systemd, sshd), legacy service disablement, mediainfo installer, security tweaks.
- **scripts/lib/update/users/** – User maintenance (context, HTTP, home maintenance, ruTorrent refresh).
  `userMaintenance.php` retains the single queue and final summary;
  `users/refreshState.php` owns resume markers, `legacyCpuQuota.php` owns the
  legacy repair and `maintenanceAccount.php` owns account convergence. Optional
  checks share ordered phase/exit-policy metadata, and summary accounting feeds
  both the return value and JSON event directly (ADR 0275).
  Resume signatures remain distinct from the incomplete-run marker in
  `runtime/userMaintenanceState.php`: completion markers authorize per-account
  resume skips, while the timestamped JSON marker records a skipped maintenance
  tail and is cleared by a complete summary. Their path predicates, payloads and
  lifecycle decisions must survive any consolidation of their similar writes.
  `filesystem.php` retains ordered skeleton delivery. Its path maintenance,
  guarded text patches and legacy panel-index repair live in `filesystemPaths.php`,
  `filesystemPatch.php` and `panelCompatibility.php`. `panelFiles.php` supplies
  the twelve panel-helper names to both updater delivery and the GUI watchdog;
  each caller retains its existing surrounding order (ADR 0244).
  Web-root migration keeps `webRoot.php` as its stable include and state dispatcher.
  `webRootAccount.php` owns account execution, `webRootMutation.php` owns inode-checked
  moves, and `webRootMigration.php` and `webRootMisfile.php` own durable moves and
  verified misfile copies. `webRootInspection.php` owns one read-only traversal
  with snapshot, link and ownership policies,
  `webRootPaths.php` owns destination conflicts, and `webRootReconcileCopy.php`
  owns skeleton traversal. The locked reconciler retains full/partial recovery
  orchestration; `webRootReconcileRestore.php` owns streamed installation and full
  publication. Staging cleanup and migration rollback each have one failure path
  (ADRs 0172 and 0319).
- **scripts/lib/user/qbittorrentBuildProbe.php** and its customer-tree copy reject
  failed stdout reads through the existing `null` result before further polling,
  then run the existing child, pipe and private-profile cleanup. Empty nonblocking
  reads remain valid; successful output, deadlines and limits retain their contracts.
  `QbittorrentBuildReadSafetyTest` covers first and partial read failures, an exited
  child, empty reads and successful captures using memory streams and fake processes.
  Both probes also reject empty or NUL-containing executable paths before quoting,
  profile allocation or process launch, returning `null`. Valid path bytes and
  command construction stay unchanged. `QbittorrentBuildInputSafetyTest` checks
  these refusals and launch-failure cleanup with intercepted profile/process I/O.
  Execution stays on testing machines; devbox checks changed-file PHP syntax only.
- **scripts/lib/user/qbittorrentWebUiAuth.php** – Opt-in qBittorrent WebUI config reconciliation. It checks the same path predicate as the writer, updates every managed key copy, and stops a matching native daemon at most once per account per day until a stopped pass applies the file. The customer panel's password-required helper lives under `etc/skel/www/`.
- **scripts/lib/user/deluge.php** and **delugeManagedConfig.php** retain provisioning
  and maintenance entry points. Template rendering and file/port publication live
  in `delugeTemplates.php` and `delugeProvisioning.php`; `delugeConfigCodec.php`
  owns the dual-JSON format and one transform path for core and hostlist updates.
  `delugeHostlist.php` retains localclient selection and metadata-preserving writes.
  Writer ownership policies and credential generation remain unchanged (ADR 0199).
- **scripts/lib/update/apps/** – Application installers (rtorrent, deluge, docker, etc.) called during phase 2. These modules perform one-time bootstrap tasks only; ongoing configuration and scheduling belong under `scripts/util` and `scripts/cron`.
- **scripts/lib/update/apps/delugePatches.php** retains the compatibility entrypoints
  and ordered candidate catalog. Four line transforms share guarded acquisition,
  unchanged-input detection and publication in `deluge/patchFile.php`;
  `delugeWebBasePatch.php` retains the venv preflight. Legacy Python 2 discovery
  and cleanup live in `deluge/legacyArtifacts.php`, loaded by the original installer.
  Patch bytes, diagnostics, candidate order and cleanup outcomes retain their
  characterization contracts (ADR 0289).
- **scripts/lib/update/apps/arr.php** – Shared ARR installer facade and app dispatch.
  `arr/config.php` retains input guards, `arr/release.php` owns metadata-only
  version reading and asset selection, and `arr/activation.php` runs explicit
  download/extract/replace steps inside one workspace lifetime (ADR 0190).
- **scripts/lib/update/apps/remoteBinary.php** – Pinned executable refresh facade.
  `remoteBinary/artifact.php` owns one verified-download callback lifetime;
  specialized callers retain explicit dry-run and diagnostic options.
  `remoteBinary/archive.php` owns source extraction and the shared portable
  install/marker controller used by qui, Scryer and slskd (ADR 0180).
  Its paired archive-listing helper rejects empty or NUL-containing commands
  before either launch, using the existing empty-list failure result. Valid
  command bytes, listing order and member pairing remain unchanged;
  `ArchiveListingCommandSafetyTest` intercepts execution on the testing machine.
  Installed-version markers likewise use a nonblocking, inode-verified regular
  file open. Failed, incomplete or substituted reads cannot certify a version;
  acquired streams close on refusals and exceptions. Marker whitespace trimming,
  hard links and binary symlinks retain their behavior. `PinnedVersionMarkerSafetyTest`
  covers acquisition and cleanup faults on the testing machine.
- **scripts/lib/torrentClients/** – Versioned torrent-client store and identity predicates, converged on every normal update (ADR 0163). Account links seed the installed rTorrent catalog default only when neither a default entry nor a prior-switch `lastRun` record exists, the custom rc is absent or matches the current skeleton, and all three ruTorrent compatibility markers are present in regular non-symlink files (ADR 0146). rTorrent defaults to 0.16.25; jesec 0.9.8-r16 is offered again. qBittorrent and Deluge retain system defaults, and Transmission stays opt-in. Configure offers projection-listed qBittorrent, Deluge, Transmission and rTorrent versions through password-guarded per-account switches; the customer-side helpers repoint under a per-client lock, restart, and restore the previous selection on failure (ADRs 0106, 0119 and 0130). The qBittorrent and Deluge Apps toggles and their watchdog launches honor the selected version and the switch lock; without a selection link, the toggles retain their system launch commands. The rTorrent executor resolves a published store selection on each restart and otherwise retains its system launch command. After three consecutive runs under 20 seconds of the same store command, it keeps using the system build until the resolved command changes (ADR 0146). Its picker reuses the existing customer restart consumer.
  The mode-3 review also checked the store's artifact lifetimes:
  `storeInstall.php` stages archived versions only at absent destinations;
  `delugeVenv.php` verifies mirrored wheels and retires the installer's temporary
  CLI link even on exceptions. `transmissionWeb.php` replaces an existing web
  tree, preserves the saved tree if rollback fails, and isolates web failure from
  daemon convergence. These are different publication and recovery contracts;
  sharing pinned transport does not establish a common installation transaction.
  Review of resource acquisition, media-stack boot planning, configuration CLI
  dispatch and status probes likewise established no safe, complete net-negative
  arc within this run's budget. The uncertainty stop applies: runtime LOC delta 0;
  concepts delta 0; no behavior lock added; the simplification objective remains
  unmet. This record changes documentation only; tests stay on the testing VM/CI.
- **scripts/lib/trackerCleaner.php** – Cron-facing facade for the tracker cleaner. The `trackerCleaner/` modules own selection policy, logs, guarded backups, and the bounded run separately (ADR 0076).
- **scripts/lib/user/scheduledConfigBackup.php** retains the scheduled-backup queue,
  CLI and original include. `scheduledConfigBackupCommand.php` owns customer
  command construction, bounded capture and JSON decoding;
  `scheduledConfigBackupAccount.php` owns opt-in policy and create/verify/prune
  ordering. PHP selection, include checks and capture stay directly with their
  sole consumers (ADR 0279).
- **scripts/lib/portManager.php** – Stable service-port and CLI facade. `portManager/state.php` owns assignment files and shared reservation reads; `portManager/selection.php` owns bind checks and allocation. Legacy rTorrent markers remain part of the used-port set. Allocation stops if either reservation namespace cannot be scanned completely; an absent legacy namespace remains valid.
  Both reservation namespaces share one scan/recheck/decode path. The
  `assignment.php` controller owns the preflight/lock/recheck lifetime for assign
  and release; `cli.php` owns dispatch and one failure projection. Release
  reporting stays inside the lock, while assign reports after unlocking
  (ADR 0183).
- **scripts/lib/rtorrentConfig.php** retains configuration I/O and locked SCGI
  allocation. `rtorrent/configDefaults.php` resolves sources and shallow defaults;
  `configText.php` owns parsing and exact managed-line repairs. Both migrations
  share read/compare/write handling. `rtorrent/portSources.php` decodes ownership
  behind the existing reservation facade; reconciliation unions those sets.
  Template normalization dispatches directly from the legacy catalog and shares
  one duplicate gate (ADR 0247).
- **scripts/lib/blockDeviceLeaves.php** – One bounded sysfs topology walk supplies backing leaf disks to BFQ policy and `/home` iostat selection, and visits backing nodes for cgroup storage-class detection. Callers retain their own response to incomplete topology.
  `BlockDeviceLeavesTraversalLimitSafetyTest` exercises the existing depth-eight
  boundary and cycles through both slave and partition-parent discovery. It also
  checks valid siblings around a cycle, independent branch budgets and repeated
  subgraph visits with ordered leaf deduplication. Filesystem probes are intercepted;
  a fixture-only visit cap bounds failures when the runtime guard is broken.
  Runtime behavior is unchanged; execution stays on the testing VM/CI.
  BFQ scheduler reads in `cgroup/readIopsStorage.php` require NUL-free text before
  matching the active elevator. Malformed reads use the existing unknown-topology
  path; a valid BFQ sibling still establishes activity. Valid scheduler text,
  any-leaf selection and unreadable-file handling remain unchanged.
  `CgroupBfqSchedulerInputSafetyTest` intercepts topology and scheduler probes;
  execution stays on the testing machine, with changed-file PHP syntax checks here.
- **scripts/lib/cgroup/readIopsPolicy.php** – Derived read-IOPS policy loads the runtime value helpers directly; passive ceiling computation remains in `cgroup/ioCeiling.php`.
- **scripts/lib/cgroup/dynamicIopsAllocation.php** retains cohort and quota
  allocation behind the existing policy include. `dynamicIopsPool.php` owns pure
  host-pool steering and curbing; ordered projection maps share charging, water
  filling and proposal generation. Bounded demand and its row annotations are
  built together, preserving payload order and enforcement policy (ADR 0280).
  The 2026-12-09 simplification survey retained the two projection records:
  explicit accounts contribute floor shortfall only to `would_be` charging,
  and enforcement selects `would_be` bounded by a lower valid explicit cap.
  `DynamicIopsAllocationCharacterizationTest` locks complete payloads, distinct
  charged pools and mixed account keys; `DynamicIopsMonitoringTest` separately
  locks independent floor charges. No further safe reduction was established;
  the uncertainty stop left runtime LOC and concepts deltas at 0, with no new
  behavior lock. The requested net-negative outcome remains unmet; tests stay
  on the testing VM/CI.
- **scripts/lib/cgroup/plan.php** – Finalizes the CLI's single plan after input
  and profile expansion: retain live properties, display, guard, build and apply
  ordered steps. `cliInput.php` owns actions and IO selectors; `ioPlan.php` owns
  ordered device/profile/latency/cost planning and policy fallback. Manager keeps
  orchestration and public sizing helpers (ADR 0175).
- **scripts/lib/nginxConfig/** – Generates the public user subdomain route and reconciles obsolete private hash routes. The template catalog contains only active and suspended public variants.
  Global `setup.php` retains ordered orchestration and the render context;
  `setupFilesystem.php`, `setupTls.php`, `setupDefaultSite.php` and
  `setupAccountUi.php` own filesystem diagnostics, existing-certificate selection,
  default-site publication and account-UI defaults. Both legacy UI defaults share
  one ordered convergence loop and one shared-page attempt (ADR 0284).
  Native Hermes uses the existing panel path via `template.nginx-user` and
  the account lighttpd relay, with no port-846 server (ADR 0125 amendment, ADR 0150).
  The account UI facade retains publication and preflight; simplified, Hermes
  and chooser routes share server framing, headers, origin checks, proxy bodies,
  offline locations and protocol fragments; policy stays explicit (ADR 0185).
- **scripts/lib/stats/userStatsProcessor.php** shares statistics CLI dispatch.
  Both concrete resource and traffic processors aggregate inline; batch runs
  take the run-lock hook before discovery and validation. The base defaults to
  detached workers: `testStatsProcessorCliKeepsUserAndSpawnContracts()` in
  `resourceStatsCliCharacterizationTest.php` locks inherited batch dispatch,
  separately from direct `spawnWorkers()` command and refusal tests. Keeping
  only the direct method would lose the inherited dispatch contract (ADR 0188).
  `statsDispatchCharacterizationTest.php` locks concrete inline event order and
  shared windows. Neither execution policy is dead solely because both concrete
  processors select inline work; relocating workers alone removes no concept.
- **scripts/lib/resources/log.php** – Resource-log entrypoint with one IO baseline
  invalidation path, using the same ordered IO fields for interval ceilings and
  group resets. `resources/counters.php` selects the hierarchy; `v1Billing.php`
  projects billing counters. `resources/v1.php` retains the shared acquisition
  traversal, loading scalar/stat parsers from `v1Counters.php`, home-device
  discovery from `v1Devices.php`, and BFQ/throttle selection from `v1Blkio.php`.
  Existing includes and public helpers remain available (ADRs 0161 and 0349).
  Device-key normalization rejects NUL bytes before trimming sysfs observations.
  A corrupt array or leaf key retains the unknown-topology `null` result and
  all-device accounting fallback; valid whitespace, zeroes and scope stay intact.
  `ResourceHomeDeviceScopeTest` covers raw keys and private topology fixtures;
  execution stays on testing machines, with changed-file PHP lint on the devbox.
  `resources/counterState.php` retains locked delta persistence shared with
  traffic ingress (ADR 0078).
- **scripts/lib/storageHealth/** keeps snapshot and report entrypoints stable.
  Device backends share metadata validation and finding-status derivation;
  `raidParse.php` owns pure RAID findings and performance policy, while
  `raidHome.php` resolves the home array and observes its activity. Report
  grouping, timestamp selection and filtering live in `reportModel.php`;
  `reportRows.php` projects cells for the single section loop in `reportTable.php`.
  Probe commands, refusal guards, payload order and terminal bytes retain their
  contracts, covered by storage report model/table characterization tests.
- **scripts/lib/traffic/report.php** – Stable traffic CLI facade. `reportModel.php` reads accepted rows and derives totals and summary counts before sorting; `reportDisplay.php` projects that model to JSON and terminal output without filesystem reads (ADR 0157).
  The shared monthly reader in `traffic/storage.php` requires array-valued raw
  windows before indexing persisted data. Malformed nested containers retain the
  null/zero unavailable-data fallbacks; numeric monthly conversions are unchanged.
- **scripts/lib/user/trafficThrottlePolicy.php** – Configuration normalization and
  the stable throttle-policy include. `trafficThrottle/tiers.php` owns tier rules;
  `plan.php` owns progressive arithmetic and one ordered plan/result path (ADR 0195).
- **scripts/lib/user/integerSetting.php** retains storage and path helpers, loading
  value policy and verified reads from `integerSettingValue.php` and
  `integerSettingRead.php`. Both readers share parsing while retaining distinct
  absent/unreadable defaults. Traffic throttle display operations retain their
  include; `trafficLimitMarkers.php` owns runtime markers and
  `trafficLimitReconcile.php` owns recovery with one assertion-age decision.
  `trafficLimitAccount.php` owns GiB CLI account resolution. Existing public
  helpers, guards, errors and retry order stay stable (ADR 0269).
- **scripts/lib/update/apps/templates/pmss-ai-launch.php** retains the account-side
  AI launcher include and CLI. `pmssAiLaunch/` separates shared key/JSON observation,
  Codex, Claude and Gemini precedence, and runtime/execution helpers. The installer
  inlines those literal source parts through `aiTools/publication.php` before both
  convergence checks and atomic publication: accounts still execute one standalone
  file without operator-tree dependencies. Missing parts refuse publication.
  JSON refusal, CLI config consumption, default insertion order, provider dispatch,
  fallback execution and isolated bundle loading have characterization locks;
  execution belongs on the testing VM, with changed-file PHP syntax checks here.
- **scripts/lib/storageHealth/** – SMART/NVMe backends own device eligibility and
  bounded probes; `deviceParse.php` interprets text without I/O. `deviceMetrics.php`
  shares ordered matching, threshold selection, counter growth and entry status.
  SMART retains last-line precedence; NVMe retains first-match precedence (ADR 0173).
  Acquisition policies also differ: SMART parses combined stdout/stderr and
  annotates parsed timeout findings; NVMe returns null for failed, empty or
  NUL-containing stdout. RAID retains its array entries when bitmap inspection
  is unavailable. Keep those contracts explicit when considering shared probes.
  SMART rejects NUL-containing stdout or stderr before parsing, using its existing
  unavailable-output result. Valid text retains SMART exit-code bitmask handling,
  timeout findings and standby status. `StorageHealthSmartOutputSafetyTest` covers
  these boundaries with injected probes on the testing machine.
  Both device snapshots require array-valued history records before reading
  their metrics. Malformed records use the existing no-history fallback without
  object offset access; valid counters and SMART's legacy CRC alias retain their
  growth findings. `StorageHealthDeviceHistorySafetyTest` covers both backends
  with in-memory probes; execution remains on the testing machine.
  Direct SMART/NVMe parser calls also reject NUL-containing text before health,
  standby or metric extraction, retaining each parser's empty-input record and
  nullable metrics. Acquisition keeps its separate unavailable results above.
  Valid text, match precedence, field order and findings remain unchanged.
  `StorageHealthDeviceTextSafetyTest` covers direct parsing without host probes;
  execution stays on the testing machine, with changed-file PHP syntax checks here.
  The shared metric helper also skips non-string and NUL-containing chunks before
  matching, retaining existing metrics and continuing with intact chunks. Direct
  calls cannot invoke conversion hooks or extract a plausible corrupt prefix.
  Clean chunk order, first-match extraction, target aliases and overflow handling
  are covered by `StorageHealthMetricChunkSafetyTest` on the testing machine.
- **scripts/lib/storageBenchmark.php** – Stable CLI and guarded probe facade.
  `storageBenchmark/cli.php` owns option policy, `file.php` owns reservation and
  inode-checked cleanup, `device.php` owns member-device reads, and `fio.php`
  owns the fio process lifetime with one direction-based metric aggregation.
  `jobs.php` owns the ordered catalogs and shared fio/dd job execution;
  `homeDeviceInspection.php` inspects the mounted device without
  running jobs. The mounted-device controller retains its fio-unavailable
  fallback, and `report.php` owns live and saved summaries (ADRs 0178, 0189).
  `StorageBenchmarkJobLifetimeSafetyTest` checks producer exceptions and errors
  at every runner/publication position, preserving the completed result prefix
  and original throwable identity. Clearing the fault, inspecting, resuming and
  destroying the failed generator cannot restart jobs or publish more results.
  Runtime behavior is unchanged; operations are intercepted, with execution left
  to the testing VM/CI and changed-file PHP syntax checks on the devbox.
  Target-directory preflight requires native `true` directory and, for file jobs,
  writability observations before authorizing a benchmark target. Unknown evidence
  retains the existing target error; read-only mode still skips the access probe.
  Valid path normalization, diagnostic text and probe order remain unchanged.
  `StorageBenchmarkTargetInputSafetyTest` covers both boundaries without host I/O;
  execution belongs on testing machines, with changed-file PHP syntax checks here.
  File reservation accepts only live streams and rechecks liveness after metadata
  inspection before closure. Retired streams use the existing `null` failure;
  metadata faults retain their identity without a second close. Native reservation
  identities, exclusive creation and close-result policy remain unchanged.
  `StorageBenchmarkReservationLifetimeSafetyTest` covers these boundaries with
  memory streams; execution belongs on testing machines, with changed-file PHP
  syntax checks on the devbox.
  Fio text options reject arrays, resources and objects without text conversion
  before shell quoting or output allocation, using the existing `fio failed`
  result. Scalar conversions, string-convertible objects and their exceptions,
  optional-null defaults and valid command bytes remain unchanged.
  `StorageBenchmarkTextInputSafetyTest` intercepts quoting and all probe I/O;
  execution belongs on testing machines, with changed-file PHP lint on the devbox.
  Command-field reads require a native zero exit status and string stdout before
  trimming or numeric validation. Non-text or NUL-containing stderr also makes
  the observation unavailable, even alongside plausible stdout. Ordinary text
  diagnostics and the missing/null stderr fallback retain their handling.
  Malformed capture fields retain the unavailable result; valid text, positive
  integer bounds and device-size reads stay unchanged.
  `StorageBenchmarkCaptureSafetyTest` covers these boundaries with intercepted
  captures, without launching commands or reading devices.
  Single-line command fields also require native no-match evidence before numeric
  validation. Matcher failures retain the unavailable `null` result and the required
  field wrapper's existing diagnostic; matcher throwables propagate unchanged.
  `StorageBenchmarkFieldMatcherSafetyTest` intercepts captures and matching to
  cover these paths and successful field bytes on the testing machine. Devbox
  verification checks changed-file PHP syntax only.

## Package Strategy
- Per-release bootstrap baselines live under `scripts/lib/update/dpkg/`; the installer only ensures core tools. System-level apps are built via update-step2 modules, while per-account media-stack apps stay in the skeleton/user maintenance tooling.
- Release-specific dpkg snapshots: `scripts/lib/update/dpkg/selections-debian10/11/12.txt`. Apply via `pmssApplyDpkgSelections()` once per run (update-step2 picks the codename-resolved version or logs if unavailable).
- #TODO #Debian13: Debian 13 (trixie) is experimental; add `scripts/lib/update/dpkg/selections-debian13.txt` (captured from a real host) before promoting beyond experimental.
- `pmssApplyDpkgSelections()` is the sole package-state authority during update-step2 package phase; the retired per-app package queue has been removed.
- Always recover pending dpkg configuration first, then run repository refresh +
  package installation at the start of phase 2; no other orchestration steps may
  run before package recovery completes.
- Tests that touch package logic should remain hermetic—seed inputs via temp files and environment overrides (e.g., `PMSS_OS_RELEASE_PATH`, `PMSS_APT_SOURCES_PATH`).

## Testing Layout
Fifteen acquisition, cleanup, quota and tail suites share sixteen memory-stream
open shims through `testing/streamFixture.php`. The builder retains pre-open
observations and refusals before allocation, then evaluates seed and registry
expressions inside the child shim. Existing cases retain exact events, fault
identity, bytes and ownership checks; test names and runtime behavior are unchanged.
Devbox verification checks changed-file PHP syntax; execution stays on the testing VM/CI.

RPC forwarding, CA-bundle, published-config, moved-account, media-refresh and
kernel-pin fixtures reuse `testing/booleanFixture.php`'s JSON report builder at
eleven sites. Initialization order, scenario statements and test names stay local;
runtime LOC and behavior concepts deltas: 0; test PHP delta: -9. Devbox checks
changed-file PHP syntax; execution stays on the testing VM/CI.

Fifteen backup, delivery, permissions, Docker, bind-probe, log, storage and
diagnostic suites reuse `FunctionObservationTestCase::pmssObservationRowsSource()`
for 27 child result-collection and JSON envelopes. Setup prefixes stay before
row initialization; keyed results, fault identity, cleanup and assertions remain
local. Static expansion preserves the original fixture bytes after normalizing
only child accumulator names, and reversing the substitutions reconstructs all
fifteen original files byte-for-byte. Runtime LOC delta: 0; test PHP LOC delta:
-37; behavior concepts delta: 0; duplicated envelopes: -27. Changed-file PHP
syntax checks run on the devbox; execution stays on the testing VM/CI. Shared
helpers, protected harness and cooling-period files are unchanged.

Quota, restore, discovery, watchdog, socket, logging, projection and property
fixtures also share the row/JSON assembler below. Setup prefixes stay before
row initialization; keyed results, scenario loops and assertions remain local.
Only child accumulator names change to the shared `$rows` convention.

Six file-identity, stream-cleanup, live-statistics and iostat suites reuse
`FunctionObservationTestCase::pmssObservationRowsSource()` for eleven more
row/JSON envelopes. Static expansion reconstructs their original sources after
normalizing child accumulator names and rejoining one setup string. Runtime LOC
delta: 0; test LOC delta: -14; behavior concepts delta: 0; duplicate envelopes:
-11. Changed-file PHP syntax passes; execution stays on the testing VM/CI.
Protected harness, shared helpers and cooling-period files remain unchanged.

Fifteen partition-discovery, log-lifetime, tail-metadata, resource-directory,
private-temp, inode-density and version-marker suites share
`FunctionObservationTestCase::pmssObservationRowsSource()` for 47 row-collection
and JSON envelopes. Setup prefixes retain their original position, and expanded
fixture source reconstructs all fifteen original files byte-for-byte. Runtime
LOC delta: 0; test PHP LOC delta: -77; behavior concepts delta: 0; duplicated
envelope sites: -47. Devbox checks changed-file PHP syntax; test execution stays
on the testing VM/CI. Protected harness and cooling-period files are unchanged.

- Development runner: `php scripts/lib/tests/development/Runner.php`
- Production scaffolding: `php scripts/lib/tests/production/Runner.php`
- Shared helpers: `scripts/lib/tests/common/`
- Slice fixtures use the shared temporary-directory prefixes; each preparation
  still creates unique tracked directories, with explicit paths kept for migration checks.
- Process, HTTP, plugin, logging, resource, transfer and path-guard fixtures use `TestCase::pmssWriteFiles()`
  and `pmssWriteFile()` for checked publication and parent creation. Keep deliberately
  empty directories, append operations and injected runtime writes explicit.
  AI-launcher, Apps-catalog and private-UI fixtures use the same writers for
  account state, launcher copies and certificate stubs, retaining directory
  creation modes and explicit permission transitions at their callers.
  Support, configuration-permission, memory-panel and installer fixture data
  share those writers too; append operations and injected runtime writes stay explicit.
- Generated text and repository source contracts share `TestCase::pmssAssertStringContract()`
  for required/forbidden fragments, regexes and ordered fragments. Required and
  forbidden maps retain per-fragment diagnostic messages.
  Fragment-only repository checks call the direct batch helpers, including
  `pmssAssertRepoFileContainsAndOmitsStrings()` for forbidden diagnostic maps.
  Repository-only checks use the `pmssAssertRepoFile*` helpers for file reads and
  assertion batches; reuse returned source for later parsing, counts or ordering.
  Ordering-only checks call `pmssAssertRepoFileContainsOrderedStrings()` directly.
  Panel initialization, backup routing, console lifecycle, rTorrent stop and CI
  skip checks share these ordering assertions, retaining independent order pairs.
  Adjacent required/forbidden checks share one read; reuse that source for later
  regexes or checks with distinct diagnostic prefixes, preserving assertion order.
- Generated CLI, service-command and torrent-client fixtures use the same batch
  assertions as source contracts; case labels stay in fragment-to-message maps.
  Keep loops that perform fixture operations or compute distinct diagnostics explicit.
  Installer, storage, live-statistics and memory-status text checks reuse these
  batches too; associative fixture values become lists before forbidden checks.
- Structured result checks share `TestCase::pmssAssertArraySubsetSame()` for
  required fields and strict values. Keep expected field order and fixture cases
  at callers; custom diagnostics, transformed values and exact-shape assertions
  remain explicit.
  Panel, worker-pool, terminal-resource, storage and runtime fixtures also batch
  sibling fields this way; nested records remain separate assertion targets.
  App profiles, launcher environments, panel sessions, fatal reports, scanner
  diagnostics and command results share these batches too, retaining strict
  nested values and keeping exact-shape and ordering checks explicit.
- CLI probes: `/scripts/util/systemTest.php`, `/scripts/util/componentStatus.php`, `/scripts/util/agentDiagnostics.php`
  The OpenVPN service health check requires a NUL-free string command capture
  before parsing any properties. Corrupted captures retain the unavailable result
  (no report row); ordinary state reports, command bytes and exception propagation
  remain unchanged (ADR 0155). `SystemStatusOpenvpnServiceTest` covers this boundary
  with injected observations; execution stays on the testing VM/CI.

String-only fixture observations reuse `TestCase::pmssMakeArrayLogger()` for
diagnostics, failed paths, fetched filenames and command traces. Callers retain
record transformations and callbacks that inspect publication ordering.
Log substring assertions use `pmssAssertMessagesContain()` for shared search and
failure reporting, retaining caller-owned fragments and custom diagnostics.
Ordered cgroup apply steps reuse `pmssMakeStepRunner()`. Fixed statistics, RPC,
socket, client-link, hardware, quota, account-lookup and incomplete-write probes
use `pmssMakeCallbacks()` with caller-owned results, including console process
snapshots and discarded repository, installer and watchdog logs.
Argument-dependent, stateful and throwing callbacks remain explicit.

Test fixtures call constructors and shared helpers directly when a private
adapter adds no policy. Single-use setup and assertions stay with their scenario,
preserving fixture bytes, strict comparisons, stderr redirection and sandbox skips.
Benchmark fixtures inline six value bindings and reuse the shared cleanup-row envelope.
TTY retirement, RAID, device and space capture reports reuse `pmssTestingJsonReportSource()`;
status capture lookup reports reuse `pmssTextContainerRowsSource()`. Seven local report
envelopes are removed; report shapes, JSON flags, cleanup and test names are preserved.
Panel-index source copies use private constants; mount paths, Python stub PATHs
and preflight log captures compose the shared fixture helpers at their scenarios.
Tar headers stay with archive assembly; traffic CLI case tables and panel-asset
collection stay with their sole scenario, retaining checks and traversal order.
Stub command paths use `pmssWithPathPrefix()` / `pmssWithPathPrefixedEnv()` for
callback scopes, or `pmssPathPrefixedEnvironment()` with tracked overrides for
whole-test scopes. These share PATH construction and restoration, including
absent or empty prior values, without local prepend or try/finally adapters.

Development tests must avoid network/system changes; production tests and the CLI probe are intended for curated post-provision runs.

Process cleanup fault fixtures share case-state initialization, ordered fake-process
acquisition and operation capture through `scripts/lib/testing/processFixture.php`.
Namespace loading, launch recording and paired exception/error case resets use
the same helper; observation and release return selected results after fault checks.
Account I/O, locale, boot-tuning and nginx setup characterization fixtures also
use its namespace source builder directly. Account I/O, locale, boot-tuning and
permission-convergence fixtures share its one-based positional fault observer;
named event-key adapters remain local.
Callers retain their fault matrices, throwable messages, exact traces and assertions;
leak observation precedes explicit memory-stream cleanup. These helpers are used
only by tests. Shared primitives are imported; runtime functions retain local I/O shims.
Parent-owned stream, cleanup and input-boundary cases are embedded with `var_export()`
rather than private JSON environment channels; child processes retain their I/O interception.
Live-stat text, lock acquisition/payload, path-probe, benchmark identity/report,
support-filesystem and memsw-pipe fixtures use `testing/InputObservationTestCase.php`
for ordered imports, input helpers, shims, warning promotion and namespaced libraries.
Callers retain import lists, dependency order, sibling modules and all cases/assertions;
the support-local module still loads independently after the runtime module.
Command-pipe EOF, clock and observation suites, ioping captures and SMART
readability use `TextContainerTestCase` for their callback/JSON envelopes.
Their scenario bodies, setup order and assertions stay local; the SMART inventory
projection keeps its custom conversion diagnostic and result selection.
Its stateless `pmssTextContainerSource()` assembler is also callable by fixtures
with other base classes. Seventeen more command, kernel, systemd, file-mode and
iostat suites share it for twenty-three literal-text callback/JSON envelopes,
retaining child-local captures, warning boundaries, scenarios and assertions.
Child-computed text and callbacks returning intermediate results keep their
existing assembly. Production runtime LOC delta: 0; behavior concepts delta: 0.
Test/support PHP delta: -14; duplicated envelope implementations: -23.
Tests run on the testing VM/CI; devbox checks changed-file PHP syntax only.
Creation, dashboard-start/status, Docker launch/report, BFQ, FireQOS, quota-header,
session-reset CLI and account-command fixtures likewise embed parent-owned inputs;
runtime environment overrides remain explicit.
Command, port-reservation and sendmail cleanup fixtures expand throwable families
with `caseKinds()` at execution, keeping one parent scenario and paired expected rows.
Inline child fixtures omit self-assignments between top-level variables and their
same-named `$GLOBALS` entries, which already share PHP's global symbol table.
Case resets and function- or callback-local publication remain explicit, as
described in `docs/refactoring.md`.
Stream fixtures likewise require `scripts/lib/testing/filesystem.php` and import
its global helpers directly. Media-stack, host-statistics, FireQOS and
cgroup-throttle fixtures use `InputObservationTestCase::pmssObservationLibraryFixture()`
for imports, caller-owned setup and ordered library loading. Selective exports
remain where whole-module loading would redeclare caller-owned shims.
Production runtime LOC delta: 0; test LOC delta: -14; behavior concepts delta: 0.
Fourteen duplicate assembly sites now use the existing shared owner.
Tests run on the testing VM/CI; devbox checks PHP syntax and source preservation.
Eleven more account-command, web-root, torrent-lock, pipe-setup, package and
customer-discovery fixtures reuse the existing function-export or library assembler.
Import lists, setup order, substitutions, warning policy and assertions remain caller-owned.
Restart-audit, watchdog-lock, rsyslog-candidate and three command-cleanup fixtures
also reuse this assembler, with unused default imports removed. Embedded PHP,
warning policy, library order and assertions stay unchanged. Runtime LOC delta: 0;
test LOC delta: -7; behavior concepts delta: 0; duplicate assembly sites: -6.
Fifteen namespace/setup/library builders across thirteen ARP, cgroup, I/O,
isolation, managed-path, nginx, mail, Docker and transfer suites reuse
`LibraryFixtureTestCase::pmssLibraryFixture()`. Includes, shims and module order
stay caller-owned; the separate snapshot/audit loads retain their exact paths.
Entrypoint source preparation uses `EntrypointFixtureTestCase::pmssEntrypointSource()`; dependency regexes, substitutions, exit handling and assertions stay caller-owned.
Static source comparison preserves nowdoc bodies apart from the extracted namespace,
ordered library arguments and assertion-call order. Runtime LOC delta: 0; test PHP
LOC delta: -18; behavior concepts delta: 0. Tests run on the testing VM/CI;
devbox checks changed-file PHP syntax only, plus source-preservation review.
Single-call process observations pass the namespaced callable and its arguments
directly to `operationCapture()`, including explicit references for output arguments.
Keep callbacks that perform several operations or select different operations local.
Quota report/header, live-stat reader, storage inventory and build-probe fixtures
use `operationObserve()` for per-operation trace resets and result/event pairs.
Compound cache checks retain their trace across calls; resource observations follow the operation.
Media-stack boundary and snapshot fixtures compose the same observer with throwable
capture; iostat composes stdout capture, and CLI resolution retains its RuntimeException-only message boundary.
The whole-tree DRY survey compared 2,532 first-party source paths from 5,611
tracked paths, including extensionless commands and embedded fixture bodies.
Fifteen quota, account-log, cleanup, resource, media-stack and cgroup suites reuse
`testing/outputFixture.php`'s `pmssTestingCaseRowsSource()` for sixteen more
case serialization, iteration and JSON envelopes. Tuple assignments stay before
each scenario in child top-level scope, preserving namespace-shim globals;
case matrices, shims and assertions stay local. Runtime LOC delta: 0; test PHP
LOC delta: -22; behavior concepts delta: 0; duplicate envelopes: -16.
Devbox verification checks changed-file PHP syntax and source preservation;
tests run on the testing VM/CI. Protected and cooling-period files are unchanged.
Block-device probe, host availability, logging-umask, private allocation and
command-cwd suites also use the case-row assembler. Nested fault loops and
availability bindings stay in child top-level scope; expected results and
resource observations remain local to each scenario.
Callable stdout fixtures require `testing/outputFixture.php` directly and call its global
`pmssTestingStdoutCapture()`; operation arguments, fault snapshots, filtering and assertions stay local.
Result/message fixtures use `pmssTestingOperationMessageCapture()` from that same
module, selecting their original caught class; other faults propagate unchanged.
Identity-sensitive fixtures retain `pmssTestingOperationCapture()` and reference arguments.
Twelve benchmark, storage-parser, command-cwd and temporary-cleanup suites share
`ProcessFixture\operationFaultRows()` or `operationFaultArgumentRows()` for ordered
phase/type/argument traversal, strict fault identity and per-call event capture.
The single-argument wrapper retains its tuple contract; scenario inputs and assertions stay local.
Fixtures that exit use `pmssTestingStdoutShutdownCapture()` from the same module;
it releases the output buffer at shutdown before rendering the caller's report.
Memory-stream fixtures reuse `testing/filesystem.php`'s constructor, seeded-content
and leak-cleanup helpers; closed-stream inputs use `testing/inputFixture.php`.
Root-cleanup age, metadata and discovery safety fixtures share that module's
`pmssTestingDirectoryIteratorSource()` for their in-memory directory and iterator
classes. Entry construction and acquisition observations remain local, preserving
fault order, constructor arguments and the existing assertions without host I/O.
Matcher fixtures share `testing/matcherFixture.php` for selected result overrides,
capture replacement and independent capture/status projection. Native capture
generators share declarations and argument forwarding; result-only overrides keep
native matching lazy. Ten suites replace eleven local matcher declarations while
retaining their selections, observation order, fault identity and test methods.
Production runtime LOC delta: 0; behavior concepts delta: 0; combined test/support
PHP delta: -4. Tests run on the testing VM/CI; devbox checks changed-file PHP syntax.
Traffic and storage NUL-refusal fixtures use that module's `pmssTestingNulInsertions()`
for every byte boundary, retaining explicit compound corruption and ignored-text cases.
Restart-audit and held-block metadata matrices reuse `pmssTestingFieldMutations()`;
discovery and RAID fault expectations expand identical paired rows with `array_fill()`.
Block-device visit expectations follow their caller-owned ordered leaf catalog.
`CustomerAppProcessCleanupSafetyTest`, `CustomerContextDiscoverySafetyTest` and
`CustomerPanelLogTailCleanupSafetyTest` already delegate their `fclose()` adapters
to `pmssTestingMemoryStreamClose()`. Keep case selection local: resource release,
event recording and fault injection are shared. Duplication audits must inspect
nowdoc fixture bodies separately from PHP declarations and include single-line
functions, so these adapters are assessed against the existing shared primitive.

## Config Templates
- The 2026-12-11 bounded decomposition survey retained the existing sysctl
  projection boundaries: `sysctlText.php` yields repeated settings in group order
  for change reporting, while `sysctlSummary.php` materializes the last value per
  key and sorts the applied map. Resource acquisition similarly retains distinct
  duplicate policies: `resources/v1Counters.php` lets the first numeric row claim
  a requested field even when it overflows; `resources/counters.php` overwrites
  matching memory fields. Sharing these projections requires preserving those
  contracts, not merely replacing their loops. No substantial safe reduction was
  established within 20 files/2,000 changed lines, so the uncertainty stop ended
  selection. Runtime LOC delta 0; concepts delta 0; no behavior lock added; the
  simplification objective remains unmet. Only documentation changed; runtime,
  cooling-period files and protected harness paths remain untouched. Review is
  documentation-only; test execution stays on the testing VM/CI.
- `/etc/seedbox/config/template.*` (rc.local, systemd.conf, nginx, proftpd, etc.) are copied by service helpers.
- `/etc/seedbox/config/template.sources.<suite>` defines apt sources for each distro.
- Generated configs under `/etc` must be idempotent: invoking the matching `scripts/util/*Config*.php` multiple times converges on the same safe state without accumulating duplicate directives or diverging permissions.
- `etc/skel/www` first-party files are editable normally. Bundled vendor/third-party trees remain read-only unless explicitly approved.

## Logs & Profile
- JSON Lines traversal in `log/jsonFiles.php` reports completion only after EOF
  and successful stream closure. Read, decoder and handler throwables still close
  the reader; close throwables retain PHP's `finally` precedence. Record order,
  skipped malformed lines and the collecting wrappers' partial results remain
  unchanged. `LogReaderCompletionSafetyTest` covers these boundaries with memory
  streams; execution belongs on the testing machine.
- Diagnostic line compaction and suffixed byte excerpts share `log.php` helpers.
  Callers retain their control-byte policy, cutoff and truncation suffix: snapshot
  fields truncate silently, scheduled backups use `...`, and storage benchmark
  output uses ` ...`. Scalar logging retains its broader control-byte cleanup.
- Plain log: `/var/log/pmss-update.log`
- JSON events: `/var/log/pmss-update.jsonl`
- Optional profile: `PMSS_PROFILE_OUTPUT` or `<json>.profile.json`
- `runStep()` in `install.sh` and update modules logs every command; respect fail-soft principle.
