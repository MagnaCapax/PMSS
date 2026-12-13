# Metrics Baseline (Docs-Only)

Until exporters exist, treat this as guidance for future work:

- Counters: update runs, steps executed, errors by category.
- Timers: step duration (p50/p95) for key phases (repo refresh, dpkg baseline, user maintenance).
- Gauges: active users, services healthy, queued package count (transitional).

Derive basic trends from JSON logs where possible. Do not add new runtime dependencies without a proposal.

## Journal discovery input safety

The host-statistics journal selector in `scripts/lib/systemStats/jbd2.php`
requires string directory entries before regex matching. A malformed entry makes
discovery unavailable (`null`, reported as `jbd2_home:na`) without invoking
conversion hooks or reading a journal info file. Native `scandir()` results keep
their exact-match, unique-journal and missing-journal behavior from
[ADR 0253](../adr/0253-system-stats-log-jbd2-home-journal-field.md).
`SystemStatsJbd2EntrySafetyTest` covers mixed arrays, conversion faults, stream
non-consumption, unchanged string selection and observer read order. These tests
run on the testing machine; devbox verification checks changed-file PHP syntax.

Journal matching also checks the `preg_grep()` result before array normalization.
A failed matcher retains unavailable discovery (`null`, reported as `jbd2_home:na`)
and skips the journal info read. Successful matching retains key normalization,
device escaping and ambiguity rules; matcher throwables still propagate.
`SystemStatsJbd2MatchSafetyTest` intercepts matching and filesystem observations
on the testing machine; devbox verification checks changed-file PHP syntax only.

## Code Metrics (Advisory)

- LOC + Complexity Snapshot: `development/loc.sh`
  - Prints LOC by category and two advisory complexity sections:
    - Bash heuristic complexity (counts control-flow tokens)
    - PHP heuristic complexity (dependency‑free, per‑file density /100loc)
  - Use this to spot hotspots; add `#TODO(complexity-refactor)` to high‑density files when touching them.
  - The entrypoint delegates tracked-file accounting to `development/lib/locAccounting.sh`
    and both language reports to `development/lib/locComplexity.sh`. One ordered category
    catalog owns keys and labels; one scoring/ranking pipeline uses the existing language
    token patterns. Prefix exclusions, output order, density rounding, reverse tie order,
    top-eight/top-ten limits and the empty ranking row retain their existing behavior.
    `LocReportCharacterizationTest` locks complete reports in private fixture trees,
    including missing/untracked files, comment tokens and unterminated lines. Fixtures
    execute only on testing machines; devbox verification checks changed-file syntax.

- PHP Aggregate Metrics: `scripts/testing/phploc.sh`
  - Runs `phploc` over first‑party trees for fast, aggregate metrics: average complexity per class/method, counts (classes, methods, functions), and more.
  - Included in CI as an advisory step; review artifacts periodically to track trends and outliers (e.g., max class complexity).

These metrics are advisory. Keep changes Minimal and opportunistic: refactor when you are modifying adjacent code anyway; avoid broad churn.

### Architectural survey: resource projections

The 2026-12-12 review considered older updater, provisioning, configuration,
transfer and resource-metering code beyond the recent-commit candidates.
Resource accumulation already shares its window/day total calculations in
`resources/accumulator.php`. Stored payload projections retain different contracts:
finite required metrics, zero defaults for missing legacy operation counts, and
legacy casts for optional current readings. See the [resource contracts](../contracts.md).
The text codec also maps the collected `cpu_nsec` field to the parsed `cpu`
field and retains historical record layouts. Its standalone include must not
load either aggregation class, as asserted by
`ResourceLogCodecCharacterizationTest::testCodecAndLiveReaderLoadWithoutResourceAggregation()`.
`ResourceStatsAccumulatorTest::testPersistedPayloadByteSnapshots()` already
locks serialized aggregate payloads, including sample order and daily buckets.
These existing locks constrain a shared field model; this review adds no tests.
Moving these operations alone retains their concepts; unifying their conversions
must preserve those distinctions. No substantial, safe net-negative arc was
established, so the run stopped under its uncertainty condition.

Cumulative runtime LOC delta: 0; concepts delta: 0. No new behavior lock was
added; the simplification objective remains unmet. Runtime, cooling-period and
protected harness files are unchanged. Documentation diff/whitespace review
applies; PHP/shell syntax checks do not apply, and tests remain with the testing VM/CI.

### Architectural survey: memory-stat reader policies

The 2026-12-13 whole-tree survey also examined host-statistics, diagnostic,
configuration-backup and resource-counter modules beyond recent changes.
`pmssResourceLogReadMemoryStatFields()` in `resources/v1Counters.php` retains
the first numeric row for a requested field. Overflow consumes that field
without exporting a value, so a later duplicate cannot repair it. Its
`pmssObservedLineColumns()` traversal rejects NUL bytes before trimming.
`pmssResourceLogReadMemoryBreakdown()` in `resources/counters.php` instead
overwrites earlier accepted values, casts numeric text directly to integers,
and selects a candidate path only after collecting the complete field map.
It uses `pmssConfigTextRows()`, with different normalization behavior.

A shared traversal would still need these separate policies. Diagnostics already
uses one recursive collector ([ADR 0193](../adr/0193-diagnostic-snapshot-responsibility-boundaries.md));
critical-config retention already derives count expiry directly from sorted
positions, independently of age ([ADR 0201](../adr/0201-critical-config-backup-responsibility-boundaries.md)).
No safe, substantial net-negative arc was established within 20 files/2,000
changed lines; the uncertainty stop applies. Cumulative runtime LOC delta: 0;
concepts delta: 0. No new behavior lock was added, and the simplification objective
remains unmet. Runtime, cooling-period and protected harness files are unchanged.
Documentation whitespace review applies; no PHP/shell syntax checks apply.
Test execution remains with the testing VM/CI.

### Architectural survey: iostat projections

The 2026-12-13 mode-3 survey inspected older host statistics, resource and traffic
processing, application updates and provisioning helpers alongside the supplied
candidates. In `diskIostat/sample.php`, `pmssDiskIostatLatestReport()` already
shares final-header selection. Disk projection preserves cell strings and uses
`'0'` for missing columns; CPU projection validates percentages and returns
nullable floats. `DiskIostatReportCharacterizationTest::testDiskCellsRetainBytesRatherThanCpuNumericPolicy()`
explicitly distinguishes those policies for malformed, negative, exponential,
out-of-range and padded decimal cells. The test was read, not executed here.
Combining the projections under one numeric/default policy would change behavior.

[ADR 0162](../adr/0162-host-statistics-parsing-boundaries.md) already shares PSI
validation while preserving consumer formatting, and
[ADR 0226](../adr/0226-host-statistics-observation-and-publication.md) separates
acquisition from parsing and publication. Further file moves alone would not
remove a runtime concept. No safe, substantial net-negative arc was established
within 20 files/2,000 changed lines; the uncertainty stop applies. Cumulative
runtime LOC delta: 0; concepts delta: 0. No new behavior lock was added; the
simplification objective remains unmet. Runtime, cooling-period and protected
harness files are unchanged. Documentation whitespace review applies; no PHP or
shell file changed, so no syntax checks apply. Tests remain with the testing VM/CI.
