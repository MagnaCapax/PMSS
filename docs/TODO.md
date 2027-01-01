PMSS TODOs and Near‑Term Improvements

This document tracks small, stability‑focused improvements and medium‑term refactors. Items are grouped to align with our doctrine (KISS, DRY, Pit of Success) and are intentionally brief. Each entry explains the motivation so prioritization is easier.

## Tracking

Active work items are tracked in GitHub issues to avoid duplication between this file and the issue tracker. Keep this document as a short index rather than a second backlog.

- #112: Correlation / run ID (end-to-end tracing)
- #113: Repository signing hygiene (`signed-by=` scoping without deb822 migration)
- #114: Config backups with TTL (sshd/nginx/proftpd)
- #115: Test hooks and hermeticity (path overrides + patterns)
- #116: Defensive directory creation (idempotent mkdir+perms in user maintenance)
- #121: Cgroup policy extension backlog (remaining scheduler-aware IO auto-policy, burst allowances, and policy-level network shaping hints) — see `docs/cgroup.md`
- #111: Debian 13 (trixie) validation roadmap (experimental → supported) — see `docs/dpkg-baseline.md`

## Code Quality Audits

- [ ] Preserve fixture-local observation policies before sharing stream-close shims.
  The 2026-12-29 mode-4 survey inventoried 5,822 tracked paths and selected 4,079
  source candidates; four-significant-line comparisons covered 2,629 files outside
  selected bundled and protected harness trees. PHP token comparisons also checked
  variable-normalized windows and literal-normalized named function bodies.
  These fingerprints neither establish equivalence nor exclude other duplication.
  `IoCeilingHistorySafetyTest` suppresses observations for the live-log fallback;
  `HermesRelayCleanupSafetyTest` maps local observations to operation/close faults;
  `RestartUserFinalCleanupSafetyTest` distinguishes faults before and after release.
  Replacing these local observers with `ProcessFixture\releaseThenObserve()` would
  lose those policies. No safe, substantial consolidation was established, so the
  uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; consolidation
  remains unmet. Only this audit changed; whitespace review applies, and tests
  remain on the testing VM/CI. Cooling and protected harness files are untouched.
  A 2026-12-31 follow-up inventoried 5,838 tracked paths and compared five-line
  windows across 4,076 sources, including bundled code. A focused four-line pass
  covered 2,671 sources outside selected bundled and harness trees; named-function
  comparisons covered 2,600 PHP files, and a 45-token pass covered 1,084 runtime PHP files.
  Embedded fixture functions were compared separately. Matches do not establish
  interchangeable behavior: restart-log fixtures retain different registration,
  retirement and byte-capture observations; recursive iterators copy fixtures,
  inspect ownership or validate manifests. The three facade fallbacks retain
  [ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md)'s delivery
  prerequisite. `CaseRowsTestCase` has 135 direct development-test references,
  exceeding the lane's 100-file selection limit for shared-base changes.
  No safe, substantial consolidation was established; the uncertainty stop
  applies. Runtime LOC and concepts deltas: 0; consolidation remains unmet.
  Only this audit changed; whitespace review applies, with tests left to CI/the VM.

- [ ] Establish a concrete concept reduction before consolidating presentation data.
  The next 2027-01-01 mode-3 review ranked operator-library and customer PHP
  sizes beyond recent candidates, then inspected resource accumulation, storage
  reporting, diagnostics, cgroup planning/allocation and the panel entrypoint.
  In `etc/skel/www/index.php`, custom tabs stream through `SplFileObject` after
  an existence check; priorities require a nonlinked file of at most 4096 bytes.
  They also retain different key casing and URL requirements. A shared reader
  must preserve both acceptance policies ([tab-order contract](contracts.md#customer-server-status--etcskelwwwwelcomephp-and-statsphp),
  [ADR 0148](adr/0148-panel-tab-priority-openclaw-first-and-ai-credits-card.md)).
  Allocation already shares projection-keyed floor charging and water filling;
  resource accumulation already shares rolling-window and daily total projection.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; the uncertainty stop applies. Runtime LOC delta 0; concepts
  delta 0; no behavior lock added; the simplification objective remains unmet.
  Only this review record changes; verification is documentation diff/whitespace
  review, with test execution left to CI/the testing VM. Cooling and protected
  harness files remain unchanged.
  A further 2027-01-01 mode-3 review ranked operator-library sizes across the
  tree, then read resource CLI parsing, traffic reporting, rTorrent observation,
  tracker cleanup, service convergence and pinned installers. Resource parsing
  already shares raw/explicit/resolved traversal (ADR 0221); traffic summaries
  retain input-order floating-point addition before sorting (ADR 0365).
  rTorrent observation separates row decoding, live acquisition and readiness
  (ADR 0251), while pinned installers already share verified artifact lifetimes
  and preserve distinct tar/zip checks (ADR 0180). No safe, substantial
  net-negative arc was established within 20 files/2,000 changed lines; the
  safety-uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no
  behavior lock added; the simplification objective remains unmet. Only this
  review record changes; diff/whitespace review applies, with tests left to
  CI/the testing VM. Cooling-period and protected harness files are untouched.
  The 2027-01-01 mode-3 review ranked first-party runtime PHP sizes beyond the
  supplied candidates and inspected statistics, CLI planning, diagnostics,
  installers, config backups, allocation, provisioning and tracker cleanup.
  AI artifact comparison already shares traversal ([ADR 0241](adr/0241-ai-tool-launcher-artifact-publication.md));
  backup count expiry already uses sorted position ([ADR 0201](adr/0201-critical-config-backup-responsibility-boundaries.md)).
  Provisioning keeps credential stdin diagnostics separate from ordinary command
  logging; termination retains route retirement before port release and purge.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines, so the uncertainty stop applies. Runtime LOC delta 0; concepts
  delta 0; no behavior lock added; the simplification objective remains unmet.
  Only this review record changed; whitespace/diff review applies, and behavioral
  execution remains on the testing VM/CI. Cooling and harness files are untouched.
  A focused 2027-01-01 installer follow-up found distinct workspace lifetimes:
  `arr/activation.php` uses guarded recursive removal through `runCommand()`;
  `rclone.php` skips workspace allocation and cleanup in dry runs;
  `aiTools/codexInstall.php` separately attempts binary unlink and directory removal;
  `opensslSsh2Compat/debInstall.php` unholds packages before its guarded transaction.
  [ADR 0180](adr/0180-pinned-artifact-installation-boundaries.md) already shares
  verified artifact lifetimes. No safe, substantial reduction was established by
  sharing these remaining workspace paths; the uncertainty stop applies. Runtime
  LOC delta 0; concepts delta 0; no behavior lock added; simplification remains unmet.
  Only this review record changed; execution remains on the testing VM/CI.
  A further 2026-12-31 mode-3 review ranked runtime PHP across the tree and
  inspected installer, diagnostics, SCGI, MOTD, traffic-throttle, torrent-store,
  resource-listing and dynamic-IOPS owners beyond the supplied recent files.
  Allocation already shares proposed/counterfactual projection; explicit caps
  retain different floor charges. Demand-only observations retain their baseline
  age and persistence-before-write requirements, while full observations advance
  steering ([allocation contracts](contracts.md#utilities-script-contracts)). Traffic
  recovery handles missing usage, lost markers and cleared limits with different
  cooldown and removal behavior. No safe, substantial
  net-negative arc was established within 20 files/2,000 changed lines; the
  uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no behavior
  lock added; the objective remains unmet. Only this review record changed;
  diff/whitespace review applies, with test execution left to CI/the testing VM.
  The 2026-12-20 mode-3 devbox review surveyed tracked runtime sizes beyond recent
  commits and inspected statistics, rTorrent configuration, MOTD, diagnostics,
  tracker cleanup, installers and the delivered application catalog. Resource
  charts already share dataset normalization and JavaScript emission; diagnostics
  already traverse one recursive spec tree. A further tracked-runtime size review
  confirmed distinct chart gates: CPU counts its value series, I/O counts labels,
  and traffic requires outbound daily samples. `statsResourceModel.php` also
  preserves stored display values except CPU month; CPU raw values use `isset`,
  while byte and RAM-hour fallbacks require numeric values. Consolidating these
  paths must preserve those policies rather than replace them with one gate.
  The large LinuxServer snapshot is
  generated data with standalone loading and exact generator reproduction
  contracts, not separate execution paths ([catalog contracts](contracts.md#customer-apps-controls--etcskelwwwscriptsincappsstatusphp-and-related-parts)).
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; the uncertainty stop applies. Runtime LOC delta 0; concepts
  delta 0; no behavior lock added; the simplification objective remains unmet.
  Only this audit changed. Verification is documentation diff/whitespace review;
  tests remain on the testing VM/CI. Cooling and protected harness files are untouched.
  A further mode-3 survey ranked tracked runtime PHP sizes and compared exact
  seven-line and variable/function-normalized six-line windows beyond recent
  candidates. Source review covered CLI parsing, transfer category preservation,
  Qt decoding, configuration rendering, benchmark jobs and statistics processors.
  The repeated panel-loader branches retain the documented delivery prerequisite;
  statistics retain their [detached dispatch contract](contracts.md#resource-statistics).
  Benchmark publication accepts partial fio metrics, whereas fio decoding builds
  the complete ordered measurement payload; those boundaries are not redundant
  validators. No safe, substantial net-negative arc was established within
  20 files/2,000 changed lines. Selection stopped under the uncertainty rule:
  runtime LOC delta 0; concepts delta 0; no behavior lock added; simplification
  remains unmet. Only this audit changed; diff/whitespace review applies, and
  test execution remains on the testing VM/CI.
  The 2026-12-21 follow-up ranked operator-library, utility/cron and customer
  PHP sizes beyond the supplied candidates, then inspected older reporting,
  diagnostics, CLI, cgroup, network and provisioning owners. Diagnostic spec
  collection already shares recursion but preserves raw file bytes, command
  text fallback, line filtering and JSON error records. Provisioning already
  shares step accounting; its stdin path separately runs the credential process,
  excludes stdout from persistent diagnostics and redacts stdin in failure
  excerpts. These distinct result policies must survive any common execution
  path. No safe, substantial net-negative arc was established within 20 files/
  2,000 changed lines; the uncertainty stop applies. Runtime LOC delta 0;
  concepts delta 0; no behavior lock added; the objective remains unmet.
  Only this audit changed; documentation diff/whitespace review applies.
  Runtime, tests, cooling-period and protected harness files are untouched;
  execution remains on the testing VM/CI.
  A further 2026-12-21 review ranked runtime PHP sizes across operator and
  customer trees, then inspected SCGI, statistics, network rendering, web-config
  generation and older app installers. AI-tool installers already share stub
  rendering, artifact comparison and ordered publication; portable installers
  already share verified-download and install/marker lifetimes. Remaining stale
  binary replacement timing is an explicit [installer contract](contracts.md):
  Syncthing removes before downloading, while rclone replaces only after zip
  verification. This review established no safe, substantial net-negative arc
  within 20 files/2,000 changed lines. The uncertainty stop applies: runtime LOC
  delta 0; concepts delta 0; no behavior lock added; the objective remains unmet.
  Only this audit changed; documentation diff/whitespace review applies, with
  execution left to the testing VM/CI. Cooling and protected files are unchanged.
  The 2026-12-28 mode-3 recheck ranked tracked operator/customer runtime sizes
  beyond recent candidates and inspected statistics, configuration, diagnostics,
  network, installers and cgroup planning. `PmssUserStatsProcessor` retains its
  public detached-worker path alongside the inline traffic/resource processors.
  Portable archive installation already shares download and marker lifetimes;
  tar and zip retain different target-path checks and extraction commands.
  Cgroup planning already separates parsing, profile expansion and ordered apply.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; selection stopped under the uncertainty rule. Runtime LOC
  delta 0; concepts delta 0; no behavior lock added; simplification remains unmet.
  Only this audit changed. Verification is documentation diff/whitespace review;
  tests stay on the testing VM/CI. Cooling and protected files remain untouched.
  A further 2026-12-28 review compared tracked runtime sizes and normalized
  four-line operator-source windows, then inspected reporting, installers,
  cgroup planning/allocation and resource acquisition. In
  `dynamicIopsAllocation.php`, proposed floor charging excludes explicit caps;
  counterfactual charging includes them. Both already share projection-keyed
  calculation, reusing water filling when charged pools match
  ([allocation contracts](contracts.md#utilities-script-contracts)). Resource billing
  requires complete IO byte/operation groups; telemetry retains partial IO.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; the uncertainty stop applies. Runtime LOC delta 0; concepts
  delta 0; no behavior lock added; simplification remains unmet. Only this audit
  changed; whitespace/diff review applies, with tests left to the testing VM/CI.
  A further 2026-12-28 mode-3 review ranked tracked operator/customer runtime
  PHP and shell sizes beyond recent candidates and inspected configuration,
  client stores, network observations, host statistics and reporting. Storage
  reporting already shares section traversal and row projection; resource CLIs
  already share ordered option metadata. A subsequent whole-tree size survey
  and source review also covered durable settings, diagnostic specifications,
  traffic/resource processors, RAID selection and cgroup planning. Diagnostic
  acquisition already shares recursion; file records preserve raw bytes while
  command records retain format-specific fallbacks. Resource accumulation
  shares bucket totals, but excludes the first observed day from daily results;
  traffic daily totals instead use the month threshold. Unifying those gates
  would change persisted results. `getDetectedLinkSpeed()` returns a
  bounded integer with an explicit sysfs-fixture policy, while MOTD retains
  textual ethtool labels and a configured-speed fallback. Combining those
  readers must preserve their distinct parsing and fallback contracts. No safe,
  substantial net-negative arc was established within 20 files/2,000 changed
  lines; the uncertainty stop applies. Runtime LOC delta 0; concepts delta 0;
  no behavior lock added; simplification remains unmet. Only this audit changed;
  documentation diff/whitespace review applies, with tests left to the testing
  VM/CI. Cooling-period and protected harness files remain untouched.
  The 2026-12-29 recheck ranked tracked operator/customer runtime sizes and
  inspected option parsing, configuration, client catalogs, SCGI, reporting and
  IOPS allocation. `pmssUserConfigCliResourceSpecs()` already owns resource option
  metadata, and `pmssStatusProbeViews()` already shares binary/path report
  projection. The traffic/resource daily gates and explicit-cap floor charging
  retain the differences above. No additional safe, substantial concept reduction
  was established; the uncertainty stop still applies. Runtime LOC delta 0;
  concepts delta 0; no behavior lock added; the objective remains unmet.
  A further 2026-12-29 review ranked tracked runtime sizes beyond recent
  candidates and inspected older installers, MOTD, diagnostics, traffic,
  maintenance and quota modules. Config backup/prune already share
  `pmssConfigBackupsPrepareContext()` with distinct source-readability requirements.
  `pmssQuotaCommandRun()` joins stdout/stderr and treats only exit zero as success;
  `pmssQuotaReportCapture()` retains exit codes, drops expired output and rejects
  NUL-bearing reports. Tracker cleanup retains ordered account/path guards,
  backup-before-write and counters updated only after successful writes.
  These inspections established no safe, substantial net-negative arc within
  20 files/2,000 changed lines; the uncertainty stop applies. Runtime LOC delta 0;
  concepts delta 0; no behavior lock added; simplification remains unmet.
  Only this audit changed; documentation diff/whitespace review applies, with
  tests left to the testing VM/CI. Cooling and protected harness files are untouched.
  The next 2026-12-29 mode-3 review inspected older RAID-check, host-statistics,
  status, CLI, quota and transfer helpers after ranking operator runtime sizes.
  RAID selection distinguishes an empty host from unreadable mdstat or recognizable
  array rows the parser cannot enumerate: only the latter cases use `checkarray --all`.
  Quota recovery separately requires exit zero and every declared type reported
  off before recounting after failed quotaoff. Existing status projections and
  transfer option metadata already share their respective traversals. No safe,
  substantial net-negative arc was established within 20 files/2,000 changed
  lines; the uncertainty stop applies. Runtime LOC delta 0; concepts delta 0;
  no behavior lock added; simplification remains unmet. This documentation-only
  record leaves cooling and harness files unchanged; diff/whitespace review
  applies, with execution left to the testing VM/CI.
- [ ] Preserve terminal snapshot failure boundaries in a future decomposition.
  The 2026-12-20 devbox size survey reached older runtime and customer commands
  beyond recent commits. `userShowLimits` catches failures per section and
  discards that section's partial metrics; explicit unlimited CPU state is
  human-only and differs from an unreadable quota. `UserShowLimitsTest` executes
  missing-helper isolation, JSON/JSONL output and unlimited/unreadable cases.
  Any split must retain these contracts and customer-only helper loading
  ([ADR 0098](adr/0098-customer-terminal-commands-reuse-panel-helpers.md)).
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; the uncertainty stop applies. Runtime LOC delta 0; concepts
  delta 0; no new behavior lock; the simplification objective remains unmet.
  This documentation-only record leaves cooling-period and protected harness
  files untouched. Verification is diff/whitespace review; tests stay on the
  testing VM/CI. No PHP/shell files or symbols changed.
- [ ] Preserve fixture-local interception when consolidating remaining source
  exports. The 2026-12-12 DRY survey inventoried 5,486 tracked paths and selected
  3,691 sources by extension, PHP prefix or shebang. Variable-normalized
  three-line windows across 1,093 non-bundled runtime/support sources found
  21 overlapping three-file groups; similarity does not establish equivalence.
  `PrivateTempMutationEvidenceSafetyTest` replaces `pmssCreatePrivateTempFile()`
  and `pmssPrivateTempDirRealpath()`, both declared by `filesystemTemp.php`;
  whole-module loading would redeclare those shims. qBittorrent build input/read
  fixtures instead rewrite cleanup calls to their local `profileClean()` shim.
  Their function exports already use `pmssTestingFunctionExports()`, while the
  matching customer stream-close adapters already use `pmssTestingMemoryStreamClose()`.
  No safe, substantial extraction was established; the uncertainty stop applies.
  Consolidation remains unmet: cumulative runtime LOC delta 0, concepts delta 0.
  Only this audit changed; documentation diff/whitespace review applies, no symbols
  were deleted, and tests remain on the testing VM/CI. Protected and cooling-period
  files remain untouched; retain the [testing boundaries](testing.md).
- [ ] Preserve configuration policy boundaries before another generator split.
  The 2026-12-21 mode-3 review compared operator-library sizes across the tree
  and inspected configuration, cgroup allocation, statistics, reporting,
  installers and customer backup/restore helpers beyond the recent candidates.
  `userConfigStore.php` reads normalized configuration through the JSON reader;
  `billingIds.php` instead requires bounded, owner-verified reads and preserves
  the recorded positive integer's spelling. Sharing those reads must retain
  both trust policies. `ResourceStatsAccumulator` omits its first observed day,
  while `TrafficStatsProcessor` selects daily samples by the month threshold.
  The 2026-12-30 source recheck also confirmed that store mutations already
  share `update()`: `set()` preserves stored `VALUE_KEYS`, while `persist()`
  publishes its caller's payload to the home cache after the canonical write.
  `setMovedUntil()` writes only the canonical store. A common mutation/cache
  path must first characterize those different payload and publication rules,
  including the documented [locking limitation](contracts.md#user-management-cli).
  This recheck established no safe net-negative restructuring; runtime LOC and
  concepts deltas remain 0, with no behavior lock added. The uncertainty stop
  leaves the simplification objective unmet; tests remain on the testing VM/CI.
  Installer replacement also differs: Syncthing removes a stale binary before
  acquisition; rclone preserves its current binary until the verified install.
  These observations do not establish a safe common lifecycle. No substantial
  net-negative arc was established within 20 files/2,000 changed lines; the
  uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no behavior
  lock added; the requested simplification remains unmet. Only this assessment
  changed. Diff/whitespace review applies; no PHP/shell files or deleted symbols
  need static checks. Test execution stays on the testing VM/CI; cooling-period
  and protected harness files remain untouched.
  The 2026-12-20 recheck inspected the cgroup input/profile/IO/finalization
  modules, user-config normalization/resource projections and diagnostic
  acquisition alongside resource/traffic processors. Cgroup planning already
  shares the handoff defined by [ADR 0175](adr/0175-cgroup-cli-plan-handoff.md);
  user-config normalization already uses ordered numeric/toggle tables
  ([ADR 0246](adr/0246-user-config-payload-and-persistence-boundaries.md)).
  Diagnostics already use one recursive collector. Resource and traffic daily
  selection, averages and interval accounting remain distinct
  [aggregation contracts](contracts.md#resource-statistics). No safe substantial
  net-negative arc was established within 20 files/2,000 changed lines; the
  uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no behavior
  lock added; simplification remains unmet. This audit changes documentation
  only; tests stay on the testing VM/CI. Cooling and harness files are untouched.
  The 2026-12-18 devbox review surveyed tracked runtime sizes beyond the recent
  candidates and inspected statistics, MOTD, diagnostics, installers, storage
  parsing and cgroup CLI planning. The cgroup CLI already passes one plan from
  `cliInput.php` through `profiles.php`, `ioPlan.php` and `plan.php`; Manager
  retains orchestration and inherits pure arithmetic from `ResourceSizing`.
  Finalization preserves live-property filtering before display, root checking
  before command construction, and attempts later commands after an apply failure.
  Moving these responsibilities alone would not reduce concepts. No safe,
  substantial net-negative arc was established within 20 files/2,000 changed
  lines; the uncertainty stop applies. Runtime LOC delta 0; concepts delta 0;
  no new behavior lock; the simplification objective remains unmet. This record
  changes documentation only; tests remain on the testing VM/CI and protected
  harness and cooling-period files remain untouched.
  The 2026-12-17 devbox survey reviewed the tracked runtime size inventory and
  older configuration, installer, diagnostics, statistics, MOTD and tracker-cleaner
  owners alongside the supplied candidates. Tracker-cleaner pruning preserves
  tier duplicates while its removed/remaining tracker lists deduplicate in
  encounter order. Scrubbing mutates the tier list before reading and replacing
  the primary announce URL; a trackerless result is reported to the run controller
  after that in-memory mutation. `TrackerCleanerLibraryTest` already locks the
  ordered result and duplicate-preserving mutation snapshot under
  [ADR 0076](adr/0076-tracker-cleaner-responsibility-boundaries.md).
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines; selection stopped under the uncertainty rule. Cumulative runtime
  LOC delta 0; concepts delta 0; no new behavior lock; simplification remains unmet.
  Only this audit changed. Documentation diff/whitespace review applies; no PHP,
  shell or symbols changed. Tests remain on the testing VM/CI; cooling-period
  and protected harness files remain untouched.
  The 2026-12-15 devbox recheck surveyed tracked runtime file sizes beyond the
  recent candidates and inspected managed proxy routing, service drop-ins,
  torrent-client catalog/path helpers, media watchdog planning, backup retention
  and skeleton delivery. These already share their principal controllers.
  An exact six-line runtime scan also selected the duplicated incomplete-user
  marker preflight in `update/runtime/userMaintenanceState.php`; that fragment
  alone does not establish a substantial architectural reduction. No complete,
  safe net-negative arc was established within 20 files/2,000 changed lines,
  so the uncertainty stop applies. Runtime LOC delta 0; concepts delta 0;
  no behavior lock added; simplification remains unmet. Only this audit changed;
  protected and cooling-period files remain untouched. Documentation diff review
  applies; tests remain on the testing VM/CI under [the testing boundaries](testing.md).
  The 2026-12-12 broader size/source survey inspected nginx generation/reconciliation,
  lighttpd rendering/resource planning, phase-2 orchestration, diagnostics,
  path safety, app installers, quota snapshots and WireGuard beyond recent commits.
  `nginxConfig/userConfigsGenerate.php` distinguishes suspended, moved and live
  accounts before publication and stale-route reconciliation; these are different
  prerequisite and failure policies. `lighttpd/configRender.php` also owns guarded
  php.ini publication, not just text projection. Moving these responsibilities
  alone does not remove a concept. The guide-library recheck reached
  the WireGuard credential-transport prerequisite documented in
  [the refactoring guide](refactoring.md), including derivation failures before
  guide publication. Selection stopped under the architectural/uncertainty rule
  without runtime or test edits: runtime LOC delta 0, concepts delta 0, no new
  behavior lock. The requested net-negative simplification remains unmet;
  cooling-period files and the protected harness are unchanged. Test execution
  stays on the testing VM/CI; documentation received diff review only.
  The 2026-12-28 mode-3 recheck ranked tracked operator/customer PHP sizes
  beyond recent commits and inspected CLI parsing, service drop-ins, diagnostic
  catalogs, statistics processing, rTorrent recovery and guide provisioning.
  The [WireGuard guide contract](contracts.md#wireguard-provisioning--scriptslibwireguardphp)
  still requires credential-transport review before guide decomposition; both
  recovery and address synchronization call `wgDerivePublicKey()`.
  The follow-up inspected the guide's publication boundaries: a failed public-key
  write removes a newly generated guide or restores its previous contents,
  whereas recovery from an existing managed guide leaves that guide intact.
  These rollback policies must survive any common publication controller.
  The architectural stop applies: runtime LOC delta 0, concepts delta 0, no behavior
  lock added; the net-negative objective remains unmet. Only this backlog record
  changed; diff/whitespace review applies, with tests left to the testing VM/CI.
  The 2027-01-01 mode-3 devbox recheck surveyed operator libraries, cron/util
  entrypoints and customer PHP sizes, then inspected proxy routing, traffic
  reports, account resource parsing, AI installers and guide provisioning.
  Treat `wireguard.php` and `wireguard/guides.php` as one deferred selection:
  extracting guide rendering does not isolate bootstrap recovery or address
  synchronization from private-key derivation through command capture. Resolve
  the transport prerequisite above before selecting either file for decomposition.
  The architectural stop applies; cumulative runtime LOC delta 0, concepts delta
  0, no behavior lock added, and the requested simplification remains unmet.
  Only this audit changed; diff/whitespace review applies. Test execution stays
  on the testing VM/CI; cooling-period files and the protected harness are untouched.
  A further whole-tree size survey and source review covered host/account stats,
  status reports, Deluge patch dispatch, rTorrent configuration/watchdog state,
  cgroup CLI planning and torrent-client store convergence. The latter already
  shares binary names and versioned paths, but `torrentClients/store.php` verifies
  static checksums while `torrentClients/projection.php` checks availability only.
  `storeInstall.php` stages archived environments with a process-ID suffix;
  `transmissionWeb.php` separately stages web assets, prepares their marker before
  publication and preserves the previous tree when rollback fails. Their layouts,
  cleanup and publication policies must remain distinct in any shared controller.
  No complete net-negative arc was established within 20 files/2,000 changed lines;
  the uncertainty stop leaves runtime LOC and concepts deltas at 0, without a new
  behavior lock. This records an unsuccessful selection, not a completed refactor.
  The 2026-12-13 recheck also inspected SCGI transport and codecs, host statistics,
  storage benchmarks, MOTD and provisioning runtime. In `rtorrent/scgi/transport.php`,
  `rtorrentScgiSend()` returns accumulated response bytes after `fread()` returns
  false, whereas timeout metadata returns false for the entire call. Preserve
  that distinction before sharing read-failure handling. The guide candidate
  again reached the documented credential-transport prerequisite, triggering the
  architectural stop. Runtime LOC delta 0; concepts delta 0; no behavior lock
  added. The net-negative objective remains unmet; tests stay on the testing VM/CI.
  A further mode-3 review found distinct watchdog age policies:
  `rtorrentProcessCheckStaleState()` retains signed ages and records missing state;
  `rtorrentProcessEscalationRetryState()` clamps age and retry interval, accepts
  JSON/legacy markers and reports missing state without writing it;
  `rtorrentProcessUnresponsiveGraceState()` applies two bounded restart-age bands.
  `rtorrentWatchdogDecisionTest.php` already characterizes escalation formats and
  restart-grace boundaries. Preserve these differences and the existing shared
  transition effects in [ADR 0212](adr/0212-rtorrent-watchdog-transition-boundaries.md).
  No safe, substantial net-negative arc was established; the uncertainty stop
  applies. Cumulative runtime LOC delta 0; concepts delta 0; no new behavior lock;
  the simplification objective remains unmet. Documentation diff review only;
  no runtime, cooling-period or harness changes; tests remain on the testing VM/CI.
  The subsequent 2026-12-15 whole-tree size/branch survey also reviewed transfer
  restart/category helpers and scheduled config backups. Transfer rTorrent
  restart creates a marker, executes the account restart script and verifies
  reload; native qBittorrent instead requests a graceful stop and leaves reload
  to its watchdog. Scheduled backups already separate queue orchestration,
  account policy/archive verification and the customer command/JSON protocol;
  pruning follows successful creation and archive verification. These are
  distinct lifecycles, not redundant implementations. No safe, substantial
  net-negative arc was established within 20 files/2,000 changed lines, so the
  uncertainty stop applies: runtime LOC delta 0; concepts delta 0; no new behavior
  lock. Simplification remains unmet. Only this audit changed; runtime, tests,
  cooling-period files and protected harness paths remain untouched. Documentation
  diff/whitespace review applies; test execution stays on the testing VM/CI.
- [ ] Establish a complete termination-flow reduction before extracting its
  repeated port-release entries. `scripts/terminateUser.php` still owns account
  preflight, resume proof, confirmation, bounded cleanup, synchronous purge and
  completion. `TerminateUserContractTest` reads that launcher directly to lock
  confirmation EOF handling, toggle-app cleanup and route retirement before
  port release and purge; `TerminateUserUsageHistoryTest` pins history archival
  between budget-state cleanup and completion. Preserve those assertions when
  changing source ownership, without editing the protected common harness.
  The 2026-12-15 mode-3 recheck confirmed that the supplied cooling list freezes
  `TerminateUserUsageHistoryTest`, `TerminationCleanupCharacterizationTest`,
  `UserNameStateInventoryTest` and `GpuEnabledLifecycleTest`. These tests pin
  cleanup calls or their order directly in `scripts/terminateUser.php`; moving
  those phases would require changing frozen assertions. The launcher was skipped.
  The broader runtime review also inspected quota maintenance, service-port
  transactions, resource counters, skeleton delivery and durable account settings;
  no complete, safe net-negative arc was established within 20 files/2,000 changed
  lines. The uncertainty stop leaves runtime LOC delta 0 and concepts delta 0,
  with no new behavior lock: the simplification objective remains unmet. Only
  this audit changed; documentation diff review applies, and tests remain on the
  testing VM/CI. Cooling-period and protected harness files remain untouched.
  The 2026-12-10 broader survey also checked tracker cleanup, media-stack
  observation, AI-tool installation and rTorrent configuration; these already
  have shared helpers or distinct policies. No complete net-negative arc was
  established within 20 files/2,000 changed lines. Selection stopped under the
  uncertainty rule: runtime LOC delta 0, concepts delta 0, no new behavior lock.
  The simplification remains unmet; runtime, tests and frozen paths are unchanged.
- [ ] Exclude frozen pipeline helpers from architectural target selection.
  The 2026-12-10 whole-tree size survey selected the 904-line
  `development/lib/codex-common.sh`, whose `codex_scan_frozen_paths()` explicitly
  protects `development/` against pipeline self-modification. Its existing
  command-transport and runner modules do not authorize another extraction:
  [ADR 0056](adr/0056-development-runner-preserves-protected-work.md) explicitly
  prohibits autonomous edits even though the runner preserves protected work.
  Host-statistics PSI parsing and Deluge patch dispatch already have shared
  owners; splitting them alone did not establish fewer concepts. Selection
  stopped under the uncertainty rule: runtime LOC delta 0, concepts delta 0,
  no behavior lock added; the requested simplification remains unmet.
  The 2026-12-14 devbox recheck also inspected FireQOS, rTorrent configuration,
  resource payload/aggregation, MOTD and agent diagnostics beyond recent commits.
  FireQOS already separates acquisition, projection, activation and reconciliation;
  diagnostics already collect nested specifications through one recursive path.
  The automation recheck reached the same ADR 0056 frozen-path boundary in
  `codex-common.sh`; its size does not authorize pipeline self-modification.
  No substantial safe reduction was established within 20 files/2,000 changed
  lines. The uncertainty stop leaves runtime LOC delta 0, concepts delta 0 and
  no new behavior lock. Only this audit record changed; protected and cooling-period
  files remain untouched. Tests remain on the testing VM/CI; documentation received
  diff/whitespace review only. The simplification goal remains unmet.
  The 2026-12-21 recheck ranked tracked runtime sizes beyond recent candidates
  and reviewed reporting, network rules, account configuration and diagnostics.
  It then inspected `index.php` and the launcher helper: panel extraction
  still requires the external delivery closure in
  [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md),
  while ADR 0056 prohibits the launcher extraction. The architectural stop
  applies before implementation. Runtime LOC delta 0; concepts delta 0;
  no behavior lock added; the requested simplification remains unmet.
  Only this audit changed; documentation diff/whitespace review applies, and
  execution stays on the testing VM/CI. Cooling and protected paths are unchanged.
- [ ] Establish a complete reduction before another statistics/reporting split.
  The 2026-12-13 mode-3 counter-reader review compared
  `pmssLiveStatsNodeCountersParse()` with `pmssSystemStatsCpuCountersFromRaw()`.
  Live statistics accept four CPU counters, pad missing counted fields, ignore
  guest fields when summing, and reject NUL bytes anywhere in each observation.
  The system-statistics reader requires five counters on the first row and
  converts every supplied counter; it does not apply the live reader's whole-text
  NUL policy. `LiveStatsObservationInputSafetyTest` and `SystemStatsCollectTest`
  already characterize these boundaries. Sharing either decoder directly would
  change accepted input. Customer-command extraction also needs dependency
  delivery while preserving ADR 0098's root refusal and section-local failures.
  No safe, substantial reduction was established within 20 files/2,000 changed
  lines, so selection stopped under the uncertainty rule. Cumulative runtime LOC
  delta 0; concepts delta 0; no new behavior lock; the objective remains unmet.
  Runtime, tests, cooling-period files and protected harness paths are unchanged;
  only documentation whitespace review applies, with tests left to the testing VM/CI.
  The 2026-12-09 bounded source survey covered older account-integrity,
  service-port allocation, config-backup, transfer-category, traffic-report,
  storage-report, installer and customer-statistics code beyond the recent-file
  list. Account-integrity ranking already shares `pmssAccountIntegrityLimitFindings()`;
  port allocation shares locked assignment and reservation traversal. Customer
  resource projection and Chart.js normalization already have single owners under
  [ADR 0156](adr/0156-customer-statistics-helper-boundaries.md), with existing
  shape/conversion/chart-byte locks in `StatsResourceContractTest`.
  These inspections did not establish a safe, substantial net-negative arc within
  20 files/2,000 changed lines. The uncertainty stop rule ended selection:
  runtime LOC delta 0; concepts delta 0; no new behavior lock. The simplification
  objective remains unmet. Runtime, tests, cooling-period files and protected
  harness paths are unchanged; test execution stays on the testing VM/CI.
  The 2026-12-10 source recheck also covered root-cleanup discovery/execution,
  MOTD collection, resource codecs/accumulation and storage-health tables.
  Root cleanup already shares canonical-command measurement and rotated/atop
  unlink accounting; scratch removal and last-resort security-log removal retain
  distinct gates. Storage-health tables already share section traversal, while
  resource accumulation shares rolling-window/day totals. Another file split
  alone would not remove these concepts. No complete reduction was established;
  the uncertainty stop leaves runtime LOC and concepts deltas at 0, without a
  new behavior lock. This records an unsuccessful selection, not completion.
  The 2026-12-13 mode-3 devbox survey also inspected system-status probes,
  sysctl preparation, rTorrent SCGI, customer statistics and client-store
  helpers beyond the recent-file list. System status already shares catalog
  evaluation and row projection ([ADR 0155](adr/0155-system-status-report-boundaries.md));
  component-only calls deliberately skip version probes. Root security-log
  cleanup rechecks free space before each candidate, unlike ordinary cleanup.
  No safe net-negative arc was established: uncertainty stop, runtime LOC delta
  0, concepts delta 0, no new behavior lock; simplification remains unmet.
  Only this record changed; documentation whitespace review applies, and tests
  remain on the testing VM/CI. No cooling-period or harness file changed.
  The port allocator recheck also found a transaction boundary that a future
  dispatch consolidation must preserve: `portManager/cli.php` reports allocation
  after `pmssPortManagerAssignServicePort()` releases its lock, but release
  reports and audits inside `pmssPortManagerAssignmentWithLock()`'s callback.
  A shared result-emission path must retain that ordering, including failures.
  The 2026-12-11 resource-schema recheck confirmed that
  [ADR 0248](adr/0248-resource-record-codec-boundary.md) already centralizes
  delta/current fields, historical record layouts and memory-breakdown names.
  `resources/payload.php` keeps finite required-window validation separate from
  optional current-value float casts; sharing those policies would change the
  persisted-report contract. No complete net-negative arc was established in
  this bounded survey. The uncertainty stop leaves runtime LOC delta 0 and
  concepts delta 0, with no new behavior lock; simplification remains unmet.
  The 2027-01-01 devbox follow-up ranked tracked runtime PHP sizes and inspected
  traffic reports, MOTD, CLI parsing, resource schemas/acquisition and the account
  config store beyond recent candidates. Resource v1 acquisition already shares
  source traversal; billing retains complete IO groups and hierarchical memory,
  while telemetry retains partial IO and local memory. No safe, substantial
  net-negative arc was established within 20 files/2,000 changed lines. Selection
  stopped under the uncertainty rule: runtime LOC delta 0; concepts delta 0;
  no new behavior lock; the objective remains unmet. This backlog record alone
  changes; documentation diff/whitespace review applies, with tests left to CI.
  The 2026-12-20 devbox recheck inventoried tracked operator-library sizes and
  inspected older statistics, diagnostic, proxy, storage-report and rTorrent
  owners beyond the recent candidates. Resource v1 memory-stat acquisition
  claims the first numeric occurrence even when it overflows, rejecting the
  sentinel; the alternate memory-breakdown reader overwrites duplicate fields
  after digit validation and integer conversion. A shared reader must preserve
  these distinct policies. Accumulator window/day arithmetic and storage-table
  section traversal already have single owners. No safe, substantial arc was
  established within 20 files/2,000 changed lines; the uncertainty stop applies.
  Runtime LOC delta 0; concepts delta 0; no new behavior lock; the objective
  remains unmet. Only this audit changed; documentation whitespace review applies.
  Tests remain on the testing VM/CI; cooling-period and protected files are unchanged.
  The 2026-12-12 quota recheck found another result-policy boundary:
  `quota/snapshotUsage.php` accepts primary quota report statuses 0 and 1,
  but requires status 0 from supplemental repquota reports; timeout stops
  aggregation, while accounts without subordinate ranges retain the original
  report without a supplemental probe. `quota/commands.php` separately permits
  nonzero verification-query statuses without warning. Preserve these policies
  before sharing result handling. No complete net-negative arc was established;
  the uncertainty stop leaves runtime LOC and concepts deltas at 0, without a
  new behavior lock. Only this audit changed; tests remain on the testing VM/CI.
- [ ] Preserve storage-device probe policies when seeking further parser reduction.
  The 2026-12-11 broader source survey found that
  `storageHealth/deviceParse.php` already shares ordered metric parsing,
  first-reached thresholds and integer-counter growth detection. Acquisition in
  `deviceProbe.php` deliberately differs: SMART combines stdout/stderr, retains
  timeout findings and migrates historical CRC counters; NVMe requires a zero
  status and nonempty stdout, returning null when unavailable. A shared probe
  controller must characterize those differences before replacing either flow.
  Statistics dispatch also retains [its inherited compatibility contract](contracts.md).
  No safe, substantial arc was established within 20 files/2,000 changed lines;
  selection stopped under the uncertainty rule. Runtime LOC delta 0; concepts
  delta 0; no new behavior lock; simplification remains unmet. Only this record
  changed; documentation diff review applies, with tests left to the testing VM/CI.
- [ ] Preserve health-warning history policies before sharing MOTD and storage
  report acquisition. `scripts/lib/motd/health.php` retains the last non-OK RAID
  warning, the last rebuild observation and every critical NVMe device, while
  only SMART findings use the latest record per device. In contrast,
  `scripts/lib/storageHealth/common.php::pmssStorageHealthReadLastEntries()`
  replaces every `(kind, device/array)` history key before report selection.
  `MotdHealthWarningsTest::testHealthProjectionRetainsOrderingDefaultsAndLatestSmartState()`
  locks the MOTD projection through real JSONL input and expected warning text.
  A shared latest-record reader would change that policy. The 2026-12-21 mode-3
  survey stopped at this architectural/uncertainty boundary: runtime LOC delta 0;
  concepts delta 0; no new behavior lock; simplification remains unmet. Only this
  backlog record changed; runtime, cooling-period and protected harness files
  are untouched. Documentation whitespace review applies; tests stay with CI.
- [ ] Establish a complete benchmark presentation simplification arc before
  sharing saved-report and live-summary metric projections. In
  `scripts/lib/storageBenchmark/report.php`, saved metrics normalize malformed
  and nonfinite values to zero; `file.php` and `device.php` consume runner
  results directly. `storageBenchmarkShowLastTest` locks saved-value fallbacks
  and mixed-run output. Execution already shares the fio and dd sequences in
  `jobs.php` ([ADR 0178](adr/0178-storage-benchmark-job-execution-boundary.md));
  a further split alone does not establish fewer concepts. The 2026-12-09
  survey stopped under the uncertainty rule without runtime or test edits.
  Runtime LOC delta 0; concepts delta 0; no new behavior lock. The requested
  net-negative outcome remains unmet; execution stays with the testing VM/CI.
  The 2026-12-22 whole-tree runtime size survey also reviewed configuration,
  installers, network rules and resource/customer statistics. Saved benchmark
  reporting retains all rows for the latest timestamp's run, prints its first
  preflight, and preserves device encounter order, including headings for
  unknown test types. No safe, substantial net-negative arc was established;
  the uncertainty stop applies. Runtime LOC delta 0; concepts delta 0; no
  behavior lock added; simplification remains unmet. Only this backlog record
  changed; whitespace review applies, with tests left to the testing VM/CI.
- [ ] Before decomposing `scripts/util/update-step2.php`, account for its
  source-location locks: `updateCompressionCharacterizationTest` requires inline
  web-stack ownership; `UpdateStep2FinalPermissionsTest` pins command bytes,
  transition markers and final ownership-check placement;
  `UpdateStep2ProfilingCoverageTest::phaseSource()` expands only the existing
  package-phase module for its batch count/order snapshot. Relocating blocks
  requires preserving those behavioral assertions and updating source lookups
  together, without changing the protected harness. The 2026-12-08 survey did
  not establish a safe, complete net-negative arc within 20 files/2,000 lines;
  the uncertainty stop rule ended selection. Runtime LOC delta 0, concepts
  delta 0, no new behavior lock; the simplification objective remains unmet.
- [ ] Establish a complete process-diagnostic simplification arc before extracting
  the repeated stderr cleanup in `scripts/lib/lighttpd/accountPath.php` and
  `scripts/lib/lighttpd/rootStagePublish.php`. `StderrCaptureSafetyTest` already
  covers both callers' diagnostic failures and descriptor closure; preserve the
  separate stdin, timeout and failure-stage contracts in [contracts.md](contracts.md).
  The operator-library survey found this shared fragment but did not establish a
  substantial subsystem reduction. The uncertainty stop rule ended selection:
  runtime LOC delta 0, concepts delta 0, no new behavior lock. The net-negative
  objective remains unmet; runtime, tests and protected harness paths are unchanged.
- [ ] Preserve report-selection policies before sharing the two parsers in
  `scripts/lib/diskIostat/sample.php`. Disk fields select the first `grp1` row
  after the last Device header and throw on a missing header/row; CPU fields
  select the first nonblank row after the last avg-cpu header and return nullable
  fields when the report is incomplete. Both reject NUL-containing captures.
  A shared header scanner must retain these distinctions and demonstrate a
  complete net-negative arc; merely parameterizing both loops does not prove
  fewer concepts. The bounded decomposition survey stopped without runtime
  changes or a new behavior lock: runtime LOC delta 0, concepts delta 0.
- [ ] Resolve the FireQOS security-ratchet baseline under operator direction.
  CI run 47737414980 confirms the failure from run 47724426389:
  `AccountPathOperationStaticTest` rejects
  `scripts/lib/network/fireqos.php:24`. The legacy baseline still fingerprints
  the old line 25; commits c8fcb9fc4 and da64729fb hardened raw UID acquisition
  and parsing without refreshing that entry. All five acquisition input-safety
  and observation-type tests passed. The strict CI task forbids changing
  security assertions; retain the runtime guards documented in
  [ADR 0366](adr/0366-fireqos-shaping-pipeline-boundaries.md). The latest build
  reports 7613 tests, 1 failure and 41 skips; PHP 7.3 lint and smoke passed.
  The build stopped before the LOC snapshot, so no category totals or complexity
  hotspots are available from this run. Baseline review still needs an operator
  ruling under the strict CI security-assertion restriction.
- [ ] Establish customer-helper delivery before sharing atomic private-file
  publication across `etc/skel/www/configureFileWrite.php::pmssConfigureFileWrite()`,
  `etc/skel/www/toggleAppRuntime.php::pmssToggleAppPrivateWrite()` and
  `etc/skel/bin/pikkumiesHermesAuth.php::pmssPikkumiesHermesWrite()`.
  All three create a temporary file, require mode 0600 and a complete write,
  rename it into place and unlink it on ordinary failure. Their surrounding
  policies differ: Configure requires an existing parent, uses `LOCK_EX` and
  rechecks the target symlink before rename; toggle apps create missing parents
  and check parent/target links before creating the temporary file; Hermes
  checks the base link before mkdir and the credential target before rename.
  Preserve those checks and their order. The skeleton inventory lists all three
  files but cannot prove a shared helper reaches both bin and panel consumers
  before their callers. Resolve [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md)
  delivery ordering; an operator include cannot serve the panel under
  [ADR 0016](adr/0016-customer-php-tree-separation-from-operator-scripts.md).
  The 2026-12-06 whole-tree DRY audit identified this pattern through normalized
  function comparisons and stopped at that prerequisite without changing runtime
  code. Runtime LOC and concepts deltas remain 0.
- [ ] Establish customer-helper delivery before sharing qBittorrent PBKDF2
  generation across `scripts/lib/user/qbittorrent.php`,
  `etc/skel/www/qbittorrent.php` and `etc/skel/bin/dockerInstallLsioTorrent.php`.
  All three generate a 16-byte salt, derive 64 raw bytes with SHA-512 and
  100000 iterations, and encode the salt/hash as `@ByteArray(...)`. The panel
  casts its password input to string; the other two accept typed strings.
  The endpoint explicitly retains local password helpers during mixed delivery,
  and `PanelHealCompatibilityTest` locks their presence. A shared operator
  include violates [ADR 0016](adr/0016-customer-php-tree-separation-from-operator-scripts.md);
  a customer-local extraction needs the delivery proof required by
  [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
  `DockerTorrentInstallSafetyTest` locks independent salts and hash verification.
  The 2026-12-04 repository-wide line/function scans identified this third-copy
  pattern and stopped at its architectural prerequisite without changing code.
- [ ] Preserve deployment boundaries when considering shared argv quoting.
  `scripts/lib/runtime/commandShell.php::pmssCommandArgvShellQuote()`,
  `etc/skel/bin/pmssSupport/localProcess.php::pmssSupportLocalCommandArgvShellQuote()`
  and `scripts/lib/tests/common/TestCase.php::pmssBuildArgvCommand()` share
  string-cast, per-argument escaping and space joining. The support copy
  explicitly avoids the operator bootstrap, and the third implementation is
  in the protected test harness. These are not three eligible runtime callers.
  Establish customer-local delivery before extracting across that boundary;
  retain empty arguments and embedded newlines. See
  [ADR 0260](adr/0260-support-request-observation-and-transport-boundaries.md).
- [ ] Preserve the standalone bootstrap boundary before sharing recursive tree
  traversal. The `SKIP_DOTS` / `SELF_FIRST` iterator construction repeats in
  `scripts/update.php::pmssValidateSnapshotTreeLinks()`,
  `scripts/lib/update/rootOwnedTree.php::pmssRootOwnedTreeNeedsRefresh()`,
  `scripts/lib/update/apps/pikkumiesAgentboard.php::pmssPikkumiesAgentboardTreeManifest()`
  and `scripts/lib/testing/filesystem.php::pmssTestingCopyTree()`.
  Only construction is common: callers respectively inspect snapshot links,
  check ownership, validate/hash/normalize a release, and copy fixture entries.
  Their symlink handling, mutations and exception results must remain local.
  The bootstrap cannot depend on the fetched runtime tree (see
  [the phase-1 contract](update.md#phase-1--scriptsupdatephp)); sharing only the
  two runtime consumers does not establish three interchangeable implementations.
  The 2026-12-03 scan of 3,479 tracked source files stopped at this architectural
  boundary without changing runtime code.
- [ ] Decide ownership and delivery before sharing the path-prefix walk in
  `scripts/lib/pathSafety.php::pmssPathSegmentsAreSafe()`,
  `etc/skel/bin/pmssSupport/localPath.php::pmssSupportLocalPathSegmentsAreSafe()`
  and `scripts/lib/user/directoryManaged.php::pmssDirectoryManagedEnsure()`.
  The first two validate paths and permit narrowly defined FHS symlinks; the
  managed-directory writer rejects every symlink, checks root ownership and
  writable mode bits, and creates missing segments with parent/leaf modes.
  A common traversal must retain these distinct policies and operation order.
  The customer-local support copy cannot load the operator library: see
  [ADR 0260](adr/0260-support-request-observation-and-transport-boundaries.md) and
  [ADR 0016](adr/0016-customer-php-tree-separation-from-operator-scripts.md).
  The 2026-12-03 DRY scan stopped at this architectural prerequisite.
- [ ] Before extracting the `cgroupIopsLimitApply.php` controller, establish its
  characterization fixture dependency closure. `DynamicIopsEnforceFixture.php`
  exports a fixed library list into an interception namespace before evaluating
  the cron; an ordinary include of a new controller does not preserve those
  intercepted operations. Coordinate the fixture update with the testing lane's
  shared-helper scope rules. Preserve the set/clear distinctions in
  [ADR 0249](adr/0249-direct-cgroup-enforcement-boundaries.md), and demonstrate
  negative runtime LOC and concepts deltas for the complete replacement flow.
  `CgroupApplyAuditCronTest.php` also extracts the throttle implementation from
  the literal `function pmssIopsWriteThrottle` position in `directApply.php`;
  retaining the public include alone does not preserve this interception seam.
  The 2026-12-07 audit rechecked both dependencies without moving runtime code.
  The 2026-12-08 recheck confirmed that `DynamicIopsEnforceCycleTest` and
  `DynamicIopsProbeTest` both use the shared fixture; its helper evaluates only
  explicitly listed modules in the interception namespace. The devbox lane
  excludes shared test-helper edits, so extraction remains blocked on that
  prerequisite. Runtime LOC delta 0, concepts delta 0, no new behavior lock;
  the simplification objective remains unmet. Tests remain on the testing VM/CI.
  The 2026-12-12 full-tree size survey and IOPS source review also checked the
  observation/allocation boundary before considering another split. Contention
  rates require 60–900 seconds, held detection accepts longer intervals, pressure
  windows require contiguous buckets, and HDD probe work rejects a reset in any
  comparable counter. ADRs 0194 and 0280 already separate acquisition and pool
  steering and share proposed/counterfactual projection paths. No complete
  reduction preserving those policies was established within 20 files/2,000
  changed lines. Selection stopped under the uncertainty rule, with runtime LOC
  delta 0, concepts delta 0 and no new behavior lock; the objective remains unmet.
  The 2026-12-30 mode-3 recheck found that the controller extraction is now
  present in `directIopsCycle.php`, with the reporting boundary documented in
  [ADR 0374](adr/0374-direct-iops-cycle-and-throttle-outcome-boundaries.md).
  The older extraction prerequisite above is historical, not evidence that the
  controller still lives in the cron. Further consolidation must preserve the
  full/demand pass distinction: demand passes reuse the logged pool and do not
  advance steering. In `dynamicIopsShadow.php`, the first allocation supplies
  read-cap eligibility to the HDD probe; the second uses the probe's returned
  multiplier. Removing the first call needs an equivalent eligibility decision,
  not merely reuse of the second result. The broader runtime-size survey also
  reviewed diagnostics, host/iostat observations, backup retention, FireQOS and
  RAID-check selection. No safe, substantial net-negative arc was established
  within 20 files/2,000 changed lines; the uncertainty stop applies. Runtime LOC
  delta 0; concepts delta 0; no behavior lock added; simplification remains unmet.
  Only this audit changed; diff/whitespace review applies, with test execution
  left to the testing VM/CI. Cooling and protected harness files are untouched.
- [ ] Preserve the direct bandwidth/IOPS writer contracts when assessing a shared
  apply-result dispatcher. `directBandwidth.php` requires a successful text read,
  compares the first parsed device record, honors the environment dry-run flag
  and requires a complete write. `directApply.php` retains different set/clear
  probe ordering, exact-line set matching and non-false write acceptance under
  ADR 0249. Similar audit/counter branches do not establish interchangeable
  lifecycles. The 2026-12-09 bounded subsystem survey did not establish a complete
  net-negative arc and stopped under the uncertainty rule: runtime LOC delta 0,
  concepts delta 0, no new behavior lock. The simplification goal remains unmet.
- [ ] Resolve storage-benchmark result classification before unifying live and
  saved report flows. `storageBenchmarkRunFileTests()` in
  `scripts/lib/storageBenchmark/file.php` persists the mount device in `device`,
  but `storageBenchmarkShowLast()` in `storageBenchmark/report.php` excludes
  every row with a printable nonzero `device` from its file table. Its device
  table prints only dd, device-ioping and dev-randread tests, so those file
  metrics disappear there too. Existing file-report fixtures omit the device;
  `StorageBenchmarkShowLastTest::testShowLastCharacterizesFileRowsWithMountDeviceMetadata()`
  now locks both shapes, including empty and literal-zero compatibility.
  Correcting the discriminator changes stdout and requires a separate behavior
  change under ADRs 0178/0189; this is a prerequisite, not a refactor to conceal.
  The 2026-12-18 mode-3 recheck also traced mounted-device output:
  `storageBenchmarkHomeDeviceRunTests()` publishes `home-device-randread-4k`,
  `home-device-seqread-1M` and the unavailable-fio `home-device-seqread-dd`
  fallback, while the saved device table recognizes none of those names.
  Include these rows in the presentation decision before sharing live and saved
  dispatch. The architectural stop applies: no runtime or test edits, runtime
  LOC delta 0, concepts delta 0, no new behavior lock; simplification remains
  unmet. Only this backlog record changed; tests remain on the testing VM/CI.
- [ ] Establish the compatibility scope of `PmssUserStatsProcessor::spawnWorkers()`
  before removing detached processing. `ResourceStatsProcessor` and
  `TrafficStatsProcessor` select inline processing, while their shared base still
  defaults to detached workers and exposes worker spawning publicly.
  `resourceStatsCliCharacterizationTest::testStatsProcessorCliKeepsUserAndSpawnContracts()`
  already locks inherited dispatch through a direct base-class subclass, including
  passing discovered accounts to `spawnWorkers()` without inline validation.
  Its direct spawn tests also lock quoting, startup failures and NUL rejection.
  Review that characterized contract before retiring the branch; two inline
  production subclasses do not establish that the inherited contract is unused.
  The 2026-12-08 broader subsystem survey also found distinct aggregation policies:
  `resources/accumulator.php` excludes the first observed calendar day from daily
  totals, whereas `traffic/processor.php` includes every sample at or after the
  month threshold. Resource RAM-hours additionally depend on the preceding sample
  interval. `ResourceStatsAccumulatorTest::testPersistedPayloadByteSnapshots()`
  and `testDailyResultsSkipFirstDaySamples()` already lock the resource policy.
  Sharing traversal alone does not remove these concepts. The uncertainty stop
  rule ended this survey without runtime edits or a new behavior lock: runtime
  LOC delta 0, concepts delta 0; the net-negative objective remains unmet.
  The 2026-12-10 recheck confirmed that keeping direct `spawnWorkers()` calls
  available would still lose the inherited dispatch required by
  [the statistics dispatch contract](contracts.md). The architectural stop
  applies before retiring that mode: runtime LOC delta 0, concepts delta 0,
  no new behavior lock; simplification remains unmet.
  The 2026-12-14 recheck additionally found a `spawnWorkers()` override in
  `scripts/lib/tests/common/TrafficTestCase.php`, which is protected by the
  devbox harness freeze. Preserve that fixture and the inherited dispatch
  assertions when evaluating another target. The broader installer, runtime,
  provisioning and web-configuration review established no safe substantial
  arc within 20 files/2,000 changed lines. The uncertainty stop leaves runtime
  LOC delta 0 and concepts delta 0, without a new behavior lock; the requested
  simplification remains unmet. Tests stay on the testing machine/CI.
- [ ] Audit string matching patterns across codebase for truncation bugs and typos. Found `.rtorrentexecut` typo (missing 'e') in process.php; similar issues may exist in other `strpos()`, `preg_match()`, or filename pattern checks. Check process name matching, config file patterns, and path validations.
- [ ] Before extracting new required helpers from `etc/skel/www/welcome.php` or
  `userMediaStackPanel.php`, establish delivery closure against the external
  retrieval allowlist and coordinate dependency ordering under
  [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
  The local skeleton manifest alone cannot verify that external prerequisite.
  For the media-stack panel, `pmssUserMediaStackPanelDeliveryCheck()` in
  `scripts/lib/update/users/panelCompatibility.php` checks only `mediaStack.php`
  and `userMediaStackPanel.php`. A coordinated extraction must extend readback
  to every required sibling, deliver dependencies before their facade, and
  extend `UserMediaStackPanelDeliveryTest` to refuse missing, stale, linked and
  malformed dependencies. Passing the current two-file check cannot establish
  dependency closure for a decomposed panel.
  The 2027-01-01 mode-3 devbox recheck confirmed this two-file readback in
  `panelCompatibility.php` against the account-delivery contract. Its broader
  runtime survey covered resource/traffic acquisition and aggregation, cgroup
  CLI planning, config-store projections, storage-health reporting, termination
  ordering and nginx generation beyond the supplied recent-file candidates.
  No safe, substantial net-negative arc was established within 20 files/2,000
  changed lines before the architectural stop. Runtime LOC delta 0; concepts
  delta 0; no behavior lock added; the simplification objective remains unmet.
  Only this record changes; tests stay on the testing VM/CI, and cooling-period
  and protected harness files remain unchanged.
  Before scheduling an automated extraction, also check whether
  `SkeletonManifestContractTest` is in the run's cooling period. Its
  `testUpdaterKeepsTheCompleteDeliveryOrder()` executes the manifest projection
  and asserts the exact ordered paths; adding required siblings needs a matching
  expectation update. A frozen manifest test independently blocks that extraction.
  The 2026-12-04 decomposition audit rechecked the 767-line panel against this
  gate and stopped before extraction. `UserMediaStackPanelDeliveryTest` locks
  the existing pair, including its 262144-byte boundary; it does not prove that
  new required helpers can reach existing accounts through the external heal.
  The 2026-12-09 broader survey reconfirmed this prerequisite after inspecting
  operator installers, account configuration, systemd slices, diagnostics,
  transfers and WireGuard guides. The guide split also reaches the existing
  credential-transport prerequisite in `docs/refactoring.md`. No complete safe
  net-negative arc was established before the architectural stop: runtime LOC
  delta 0, concepts delta 0, no new behavior lock; the objective remains unmet.
  The 2026-12-13 mode-3 review revisited the panel after surveying statistics,
  diagnostics, installers and web-config owners outside the recent-file list.
  The two-file readback and external delivery prerequisite remain unchanged;
  splitting the panel alone would add dependencies without proving delivery.
  The architectural stop applies: runtime LOC delta 0, concepts delta 0, no
  new behavior lock; the net-negative objective remains unmet. No runtime or
  test files changed; test execution stays on the testing VM/CI.
  This also blocks splitting `scriptsIncActionJs.php`: [ADR 0099](adr/0099-scriptsinc-split-into-guiv-delivered-parts.md)
  requires new part names in both the external allowlist and sync list before
  loader dependencies change. `pmssUserPanelHelperFiles()` cannot prove either.
  `CustomerActionScriptCharacterizationTest` freezes the generated browser body
  for a future coordinated extraction; request maps remain covered separately.
  The 2026-12-11 whole-tree size recheck also inspected phase-2 orchestration,
  resource aggregation, account limits and the LSIO catalog before
  selecting the action renderer. `PanelHealCompatibilityTest` independently
  inventories the healed include set and rejects unguarded nightly dependencies;
  adding a local manifest entry cannot satisfy ADR 0099's external sync gate.
  Selection stopped at that architectural prerequisite without runtime or test
  edits. Runtime LOC delta 0; concepts delta 0; no new behavior lock. The
  net-negative objective remains unmet; tests stay with the testing VM/CI.
- [ ] Establish delivery closure before sharing the proc-status UID check in
  `etc/skel/www/configureTorrentClientsProcess.php`, `qbittorrentAccountProcess.php`
  and `transmissionLaunch.php`. The native launch scans also require the current
  mount namespace and selected executable; the config-writer scan deliberately
  counts same-UID processes in other namespaces when they may mount its config,
  and excludes isolated `--version` probes. Do not unify those policies.
  `console.php` additionally checks both real and effective UIDs, and
  `BrowserConsoleArtifactsTest::testLauncherKeepsCustomerTreeSeparation()` requires it to
  remain include-free. A shared parser needs the helper-version delivery proof
  required by [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md);
  the operator-side qBittorrent copy cannot supply customer PHP (ADR 0016).
  The 2026-12-03 tracked-source DRY scan stopped at this prerequisite.
  The 2026-12-13 mode-4 recheck inventoried 5,499 tracked paths, selecting
  3,797 sources by extension, PHP prefix or shebang, including bundled code.
  Eight-significant-line variable-normalized windows (200-byte minimum) found
  827 overlapping three-file fingerprints. A separate 40-token comparison across
  1,028 non-bundled, non-test PHP paths normalized variables and literals;
  its 44 fingerprints spanned three file sets: these process selectors, legacy
  panel-loader fallbacks and customer terminate/reap cleanup. Fingerprints do
  not establish equivalence or exclude other duplication. Source review retained
  the selector policies above and ADRs 0022/0322's delivery prerequisites.
  Architectural/uncertainty stop: consolidation remains unmet; cumulative runtime
  LOC delta 0, concepts delta 0. Only this record changed; documentation diff and
  whitespace review apply. No symbols were deleted or PHP/shell files changed;
  tests remain on the testing VM/CI, with cooling-period and harness paths intact.
- [ ] Before sharing child-process cleanup across `etc/skel/bin/dockerLsioSeedHttp.php`,
  `etc/skel/bin/pmssAccountAgent.php` and `etc/skel/www/toggleAppRuntime.php`,
  verify a common helper's delivery to both account trees. Preserve each caller's
  pipe count, still-owned-child check, termination/reaping order and throwable
  precedence. The candidates are `pmssDockerLsioSeedCapture()` and `pmssAgentRun()`
  (two pipes), plus `pmssToggleAppQuiAccountCommand()` (three pipes).
  `pmssHermesStart()` in `etc/skel/bin/pmssHermesRuntime.php` also closes three
  pipes but reaps without termination; a common helper must not add that step.
  The skeleton manifest lists the bin files but cannot prove the external
  panel retrieval allowlist or dependency ordering. See
  [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
  The mode-4 recheck at `6383ab096` compared normalized ten-line windows across
  2,377 non-bundled source paths selected from 3,681 tracked PHP/shell/JavaScript
  paths; process cleanup and panel-loader fallbacks supplied the nine overlapping
  three-file matches. Source review reconfirmed this delivery prerequisite, so
  the architectural stop applied without extraction. Runtime LOC and concepts
  deltas remain zero; test execution stays on the testing VM/CI.
- [ ] Establish helper-version delivery ordering before sharing customer
  torrent-client lock release. The 2026-11-17 tracked-tree duplication scan also
  found the same resource guard and unlock-in-try/close-in-finally sequence in
  `pmssConfigureTorrentClientSwitchApply()`, `pmssConfigureTorrentClientOtherSwitch()`,
  `pmssTorrentClientResolverLaunch()` and `pmssCustomerTorrentClientToggleStart()`.
  Their files are respectively `configureTorrentClients.php`,
  `configureTorrentClientsSwitch.php`, `qbittorrentResolverLaunch.php` and
  `scriptsIncAppProcess.php` under `etc/skel/www/`. The last explicitly supports
  mixed deliveries; `scriptsInc.php` also tolerates absent parts. An existing
  helper filename alone does not prove that a new release symbol arrives before
  its callers. Preserve held-lock ownership and close-after-unlock-fault behavior;
  resolve the [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md)
  delivery prerequisite before replacing these four copies.
  The 2026-12-13 mode-3 review also considered splitting the complete native
  stop/toggle-start state machine out of `scriptsIncAppProcess.php`.
  [ADR 0182](adr/0182-qbittorrent-webui-migration-version.md) explicitly retains
  those functions in the independently healed file and documents removal of
  abandoned AppStop/TorrentClientStart parts. This is an intentional size
  exception, not an unowned extraction opportunity. The architectural stop
  applies: runtime LOC delta 0; concepts delta 0; no new behavior lock, so the
  simplification objective remains unmet. No runtime, cooling-period or harness
  files changed; documentation diff review only, with tests left to the testing VM/CI.
  The devbox recheck at `392c3d81d` inventoried 5,457 tracked paths and 3,738
  source candidates by extension, PHP prefix or shell/PHP shebang. Outside named
  bundled, development and protected harness paths, variable-normalized four/seven
  significant-line windows (120-byte minimum) across 2,304 sources found 26
  overlapping three-file groups; three/five-line literal normalization found 148.
  A runtime/support pass across 1,069 sources also counted within-file copies:
  three/five-line windows (80-byte minimum) found 48 groups with three occurrences.
  These thresholds do not establish equivalence or exclude other duplication.
  Review reconfirmed this lock-release delivery prerequisite and ADR 0322's
  legacy-loader contract. Path-walking matches also retain distinct validation
  and directory-creation policies. Architectural stop: consolidation remains
  unmet; runtime LOC delta 0 and concepts delta 0. Only documentation changed;
  execution tests remain on the testing VM/CI, with harness and cooling files intact.
- [ ] Establish customer-helper delivery closure before sharing detached-launch
  PID decoding in `pmssPikkumiesHermesStart()`
  (`etc/skel/bin/pikkumiesHermesRuntime.php`), `pmssHermesRelayStart()`
  (`etc/skel/bin/pmssHermesRelay.php`) and `pmssHermesAgentboardStart()`
  (`etc/skel/www/pikkumiesOpen.php`). All three execute a prepared command,
  trim its first output row and require a zero exit status and positive decimal
  PID. Command construction, PID-file writes, readiness polling and failure
  cleanup remain distinct; only the relay checks its PID-file write and signals
  the child on failure. The panel opener is self-contained and cannot acquire a
  bin-library dependency through guiv under
  [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
  The 2026-12-04 whole-tree scan included 2,421 PHP paths, non-test PHP/shell/JS
  line windows and 40-token windows over 1,012 non-test PHP paths. It stopped at
  this architectural prerequisite without changing runtime code.
- [ ] Establish helper-version delivery ordering before consolidating the legacy
  group-loader fallback in `etc/skel/www/statsHelpers.php`,
  `storageHealthNotice.php` and `webCgroupMemoryStatus.php`. All three already use
  `pmssWelcomeRequireLocalHelpers()` when available; the repeated branch supports
  an older `scriptsIncFiles.php` that exposes only the single-file API. Moving
  that branch into a shared helper requires proof that its version arrives before
  every caller, under [ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
  `PanelFacadeLoaderCompatibilityTest` locks legacy/current loading order,
  complete-group preflight, missing/linked/directory sibling refusals, absent
  APIs and batch refusal without legacy retry. Retain those contracts; the
  2026-12-03 DRY audits stopped at this delivery prerequisite without changing code.
  The 2026-12-04 token/function-similarity and six-line-block recheck confirmed
  that the three facades still require this fallback. The mixed-delivery fixture
  explicitly expects the batch API to remain absent with a legacy loader;
  defining that API in a facade is therefore not a behavior-preserving shortcut.
  The 2026-12-05 scans also covered extensionless PHP/shebang commands, runtime
  token windows and development fixture blocks. Confirmed runtime copies include
  this fallback, proc-status UID checks and child-process cleanup tracked above.
  Literal normalization also matches data tables and help-text assembly; source
  similarity alone neither proves equivalent behavior nor establishes delivery order.
  A subsequent extension-based pass scanned 3,587 tracked PHP, shell, JavaScript,
  CSS, Python, Perl, Ruby and C/C++ source files, including bundled code. After
  excluding bundled/test paths from runtime candidates, ten-line exact windows
  of at least 250 bytes found no three-file group. Six-line windows of at least
  180 bytes, normalizing variables and function declaration names, matched only
  these three facades (six overlapping windows). A separate PHP token pass
  examined 15,688 function declarations, normalizing variables, identifiers and
  literals; its three candidate groups outside bundled/protected harness paths
  were test methods, not a confirmed runtime extraction arc. These heuristics
  are not an exhaustive equivalence proof. Check extensions separately from
  content prefixes and compare every window offset; extension-only selection
  omits extensionless commands. The architectural stop remains: no runtime
  extraction, with runtime LOC and concepts deltas both 0.
  The latest 2026-12-05 pass scanned 3,621 tracked source paths using extension,
  PHP-prefix and shebang checks. Six-significant-line windows (170-byte minimum,
  variable/declaration-name normalization) yielded five overlapping groups across
  three first-party files, all in these facades. Complete-body comparisons scanned
  15,877 PHP function declarations; three-copy cross-file matches of at least 120
  normalized bytes were bundled code. A 45-token pass over 2,190 non-bundled paths
  examined embedded function-bearing fixture programs; literal normalization
  matched imports, scenario adapters and the known customer delivery boundaries.
  The five stderr/exit-status/JSON callers documented in `testing.md` need the
  frozen common harness: `pmssRunInlinePhpJson()` drops their separate diagnostic
  and explicit exit-status assertion. No extraction was made; runtime LOC and
  concepts deltas remain 0. ADR 0022's delivery prerequisite remains unresolved.
  The 2026-12-10 tracked-tree recheck selected 3,718 source paths by extension,
  PHP prefix or shebang, including bundled and extensionless files. Five-line windows
  across 1,100 non-test paths outside excluded bundled trees (140-byte minimum,
  variable/declaration-name normalization) found eight three-file groups: these
  fallbacks and iterator setup with distinct ownership, manifest, fixture-copy and
  standalone snapshot policies. Whole-function comparisons across 1,024 runtime PHP
  paths examined 4,011 declarations, balancing interpolation braces and normalizing
  variables, identifiers and literals: no three-copy group reached 25 tokens, even
  within one file. Facade, statistics-contract and compatibility-fixture review
  reconfirmed [ADR 0322](adr/0322-panel-facade-legacy-loader-compatibility.md)'s delivery
  prerequisite. These thresholds do not exclude other duplication. Architectural
  stop: runtime LOC delta 0; concepts delta 0; consolidation remains unmet. Only this
  audit changed; diff/whitespace review applies. Tests stay on CI/the testing VM.
  A further devbox pass inventoried 3,650 tracked PHP/shell/JavaScript or
  PHP-prefix/shebang sources. Three-significant-line windows across 1,090
  first-party non-test/support paths (65-byte minimum, variable normalization)
  yielded 17 three-file groups, including the already tracked cleanup, iterator
  and loader boundaries. Five-token-shingle comparisons of 2,618 named runtime
  functions (35–700 tokens, variable/identifier/literal normalization, Jaccard
  similarity at least 0.55) also matched unrelated data catalogs and two watchdog
  marker builders against the updater refresh marker. Their root-selection and
  path-validation policies differ; similarity is not an equivalence proof.
  Reviewing these facades and the legacy-loader test retained ADR 0322's
  prerequisite, triggering the architectural stop. Runtime LOC delta 0;
  concepts delta 0; consolidation remains unmet. No runtime or harness edits;
  documentation diff review only, with tests left to CI/the testing VM.
  The devbox recheck at `40c726cb6` inventoried 5,447 tracked paths and 3,650
  source candidates. Variable-normalized five-line windows (100-byte minimum)
  found 39 three-file groups outside selected bundled/protected harness paths;
  variable/literal-normalized PHP bodies of at least 20 tokens found 16 groups
  among 12,752 bodies. Imports and literal-normalized fixture programs are not
  equivalence evidence. Facade and legacy-loader fixture review reconfirmed
  ADR 0322's prerequisite, triggering the architectural stop: consolidation
  remains unmet, runtime LOC delta 0, concepts delta 0. Documentation review only;
  no runtime, cooling-period or harness edits; tests remain on the testing VM/CI.
  The devbox recheck at `f58f1f084` inventoried 5,452 tracked paths and 3,751
  source paths by extension, PHP prefix or shebang, including bundled and
  extensionless sources. Six-line variable-normalized windows (140-byte minimum)
  across 1,090 paths outside named bundled/test/testing trees found six overlapping
  three-file groups, all in these facade preflights. Complete-function comparisons
  covered 3,993 declarations in 1,016 eligible PHP-bearing paths; variable,
  identifier and literal normalization found no three-file group of at least
  35 tokens. These thresholds do not exclude other duplication. Reading the
  facades and compatibility fixture retained ADR 0322's delivery prerequisite:
  architectural stop, consolidation unmet, runtime LOC delta 0, concepts delta 0.
  Documentation whitespace review applies; no PHP/shell files or symbols changed.
  Tests remain on CI/the testing VM; cooling-period and harness files stay untouched.

  The 2026-12-11 devbox survey at `4cda7c9ed` selected 3,668 source candidates
  from 5,461 tracked paths by extension, PHP marker or shebang, including bundled
  and extensionless sources. Four-line comparisons across 1,091 paths outside
  named bundled/test/testing trees (100-byte minimum, variable normalization)
  found 16 overlapping three-file groups. PHP comparisons across 1,034 such paths
  found 63 overlapping 65-token groups after variable/identifier/literal
  normalization; matches included data catalogs and these facade fallbacks.
  Complete-body comparisons across 2,603 PHP-bearing paths found 27 three-file
  groups of at least 20 tokens, none spanning three eligible runtime files.
  Interpolated-string opening tokens counted toward brace balancing. These
  thresholds do not exclude other duplication or establish equivalent policies.
  Facade and compatibility-test review retained ADR 0322's unresolved delivery
  prerequisite and absent-batch-API contract. Architectural stop: consolidation
  unmet, runtime LOC delta 0, concepts delta 0. No PHP/shell files or symbols
  changed; harness and cooling files stay intact. Tests remain on CI/the testing VM.

  The devbox recheck at `195b41109` scanned 2,311 non-bundled PHP files and
  compared ten-significant-line windows across 1,095 runtime/support code paths
  (250-byte minimum, variable/declaration-name normalization). The four overlapping
  three-file windows all selected these facade preflights. Shorter four-line
  comparisons (85-byte minimum) found 20 windows, including known iterator,
  lock-release and path-walk boundaries. Reading all three facades and
  `PanelFacadeLoaderCompatibilityTest` reconfirmed ADR 0322's unresolved delivery
  prerequisite. Architectural stop: consolidation remains unmet; runtime LOC delta
  0, concepts delta 0. No runtime, cooling-period or harness edits; documentation
  diff/whitespace review only, with tests left to CI/the testing VM.

  The devbox recheck at `dda2e8aaf` inventoried 5,472 tracked paths and selected
  3,755 source candidates by extension, PHP marker or shebang. Six-significant-line
  variable-normalized windows (140-byte minimum) across 1,091 runtime/support paths
  outside named bundled/test/testing trees found seven overlapping three-file
  windows, all in these facade preflights. Complete-body comparisons across 1,031
  eligible PHP-bearing paths examined 3,949 declarations with interpolation-aware
  brace balancing; no variable-normalized three-file body group reached 35 tokens.
  These thresholds do not exclude other duplication. Reviewing the facades,
  ADRs 0022/0322 and `PanelFacadeLoaderCompatibilityTest` retained the unresolved
  delivery prerequisite and absent-batch-API contract, triggering the architectural
  stop. Consolidation remains unmet; runtime LOC delta 0, concepts delta 0.
  Documentation review only; tests remain on the testing VM/CI.

  The mode-4 devbox recheck at `8f2ed39ba` inventoried 5,487 tracked paths and
  selected 3,770 sources by extension, PHP prefix or shebang. Four-significant-line
  windows (120-byte minimum, variable normalization) across 1,095 runtime/support
  candidates outside named bundled/test/testing trees found six overlapping
  three-file groups: four in these fallbacks and two in iterator construction.
  Three-line fixture windows (180-byte minimum, imports/comments excluded) also
  matched the five stderr/exit-status/JSON wrappers owned by the protected common
  harness. These fingerprints neither prove equivalence nor exclude other copies.
  Reading the facades, ADR 0322 and the legacy-loader compatibility assertion
  retained the unresolved delivery prerequisite, triggering the architectural stop.
  No extraction: cumulative runtime LOC delta 0; concepts delta 0; consolidation
  remains unmet. Documentation diff/whitespace review only; no PHP/shell files or
  symbols changed. Tests remain on CI/the testing VM; cooling and harness files
  remain untouched.

  The mode-4 devbox recheck at `903f4f180` inventoried 5,489 tracked paths and
  selected 3,785 source candidates by extension, PHP prefix or shebang, including
  bundled and extensionless files. Outside selected bundled trees, comparisons
  covered 2,335 PHP-bearing paths and 13,400 named function bodies. No
  variable-normalized three-file body group reached 70 tokens; ten-significant-line
  windows (220-byte minimum, variable normalization) found five overlapping
  three-file groups, all in these facade fallbacks. These thresholds do not
  exclude other duplication or establish interchangeable behavior. Source and
  compatibility-test review retained ADR 0322's delivery prerequisite and absent
  batch API. Fixture review also found 255 development test files directly naming
  `processFixture.php` and 154 naming `inputFixture.php`, each exceeding this
  lane's 100-test selection limit before transitive users. The architectural stop
  applies: no extraction, cumulative runtime LOC delta 0 and concepts delta 0;
  consolidation remains unmet. Only this audit record changed; documentation
  whitespace review applies, no PHP/shell files or symbols changed, and execution
  tests remain on the testing VM/CI. Cooling-period and harness files stay intact.

  The 2026-12-12 mode-4 devbox inventory covered 5,499 tracked paths and
  selected 3,703 PHP, shell, JavaScript, Lua or prefix-detected sources, including
  bundled code. Eight-significant-line variable-normalized windows (200-byte
  minimum) found 439 overlapping three-file fingerprints across that inventory.
  The runtime-only pass across 1,094 paths outside named bundled/test trees
  found five overlapping groups, all in these facade fallbacks. Fingerprints
  do not prove equivalence or exclude shorter duplication. Source, contract and
  compatibility-test review retained ADR 0322's unresolved delivery prerequisite;
  the architectural stop applies. Consolidation remains unmet: cumulative runtime
  LOC delta 0; concepts delta 0. No runtime, cooling-period or harness edits;
  documentation diff review only, with test execution left to the testing VM/CI.

  The 2026-12-13 mode-4 devbox recheck scanned 3,696 tracked PHP, shell and
  JavaScript files. Variable-normalized nine-line comparisons outside named
  bundled trees selected the three facade fallbacks. Runtime token windows
  (35 and 65 tokens, variables/literals normalized) also selected catalogs,
  imports and shorter caller-specific setup. A separate four-line comparison
  across 63 non-bundled shell/JavaScript/C/Lua/Perl or extensionless sources
  found no three-file group at 100 normalized bytes. These thresholds do not
  prove equivalence or exclude other duplication. Reading all three facades,
  ADR 0322 and `PanelFacadeLoaderCompatibilityTest` reconfirmed the unresolved
  delivery prerequisite and absent-batch-API contract. The architectural stop
  applies: consolidation remains unmet, cumulative runtime LOC delta 0 and
  concepts delta 0. No runtime, cooling-period or harness changes; documentation
  whitespace review only, with test execution left to the testing VM/CI.

  The mode-4 recheck at `872b4d64e` inventoried 5,516 tracked paths and
  selected 3,814 sources by extension, PHP prefix or shebang. Complete-body
  comparisons across all 2,644 PHP files found two variable-normalized groups
  of at least 35 tokens with three or more copies, both in bundled login adapters.
  Additional literal normalization outside selected bundled trees matched test
  shapes. Eight-significant-line comparisons across 1,129 non-test, non-bundled
  PHP/shell/JavaScript/CSS files found seven overlapping three-file groups, all
  in these facade fallbacks. These thresholds do not exclude other duplication.
  Source and legacy-loader assertion review reconfirmed ADR 0322's delivery
  prerequisite. The architectural stop applies: consolidation remains unmet;
  cumulative runtime LOC delta 0; concepts delta 0. Only this record changed;
  documentation whitespace review applies, with tests left to the testing VM/CI.

  The 2026-12-22 mode-4 devbox recheck compared 2,568 tracked PHP/shell/JavaScript
  files outside selected bundled trees. Variable-normalized twelve-line windows
  (280-byte minimum) found three overlapping three-file groups, all in these
  facades. Shorter line windows, literal-normalized token windows and embedded
  fixture-function comparisons also selected test scaffolding and local adapters;
  these fingerprints do not prove equivalence or exclude other duplication.
  Source, contract and legacy-loader fixture review retained ADR 0322's delivery
  prerequisite, triggering the architectural stop. Consolidation remains unmet:
  cumulative runtime LOC delta 0; concepts delta 0. Only this record changed;
  documentation whitespace review applies, with tests left to the testing VM/CI.

  The 2026-12-29 mode-4 devbox recheck at `3b25a89a2` compared significant-line
  windows across 2,655 tracked source files, including extensionless PHP/shebang
  commands, outside selected bundled and protected harness trees. A ten-line
  variable-normalized pass over 2,645 PHP/shell/JavaScript files found three overlapping three-file groups in
  these facades; shorter windows and advisory function fingerprints also found
  test scaffolding. Fixture review found existing shared assemblers and distinct
  namespace-encoding and report-before-cleanup requirements. These comparisons
  do not prove equivalence or exclude other duplication. ADR 0322 and
  `PanelFacadeLoaderCompatibilityTest` retain the delivery prerequisite and
  absent-batch-API contract, triggering the architectural stop. Consolidation
  remains unmet: cumulative runtime LOC delta 0; concepts delta 0. Only this
  record changed; whitespace review applies, and tests stay on the testing VM/CI.

## Recently Completed

- Single-run locking for updates is implemented (lock + JSON events) in `ab31f8b`.
- Atomic staging swaps for `/scripts` and `/etc/seedbox` are implemented in `ab31f8b`.
- Phase 2 preflight checks are implemented in `scripts/lib/update/filesystem.php` (expanded as of `ab31f8b`).
- Per-user action logs via `pmssUserLog()` are implemented and used in cron/util flows (see `2923d6c`).
- #117 strict error handling policy is codified via ADR 0014 and classified update-step2 wrappers.
