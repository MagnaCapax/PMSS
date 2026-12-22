# ADR 0386: A package install that failed on a MediaArea fetch is tried once more without that source

Date: 2026-12-21
Category: architecture

## Status
Accepted. The outcome of a run that left a source out (not converged, no stamps, exit 1) is superseded by ADR 0388.

## Context
The package phase installs the distro dpkg baseline with one `apt-get dselect-upgrade -y`. apt fetches every package of
that transaction before it installs any, so one bad download stops the whole step. Since 2026-12-17 the MediaArea
repository (line 15 of the bullseye, bookworm and trixie apt templates) has served `libzen0v5_0.4.42-1_amd64.deb` at 122624
bytes while its index says 123056. Every update in that window failed its package step: the identical retry fetches the
same file and fails the same way, so no Debian upgrade of the run was installed, security point releases included
(issue #1429). ADR 0383 already makes such a run end as failed instead of completed; it does not get the Debian upgrades in.

## Options Considered
- Wait for the mirror: the fault lasted four days and counting, and each affected run lost all of its Debian upgrades.
- Drop the MediaArea line from the templates: changes which `mediainfo` and `mediaconch` customers get and touches the
  repository definition that `AGENTS.md` freezes. Rejected.
- `apt-get --fix-missing`: measured in a local apt setup to still pass a package that depends on the failed one to dpkg.
  Rejected.
- Replace the identical retry with a filtered one: a short mirror hiccup that the identical retry clears today would then
  cost the run its convergence. Rejected.
- Keep the identical retry; only when it also fails on a MediaArea fetch, run the install once with that source left out:
  chosen.

## Decision
In `pmssApplyDpkgSelections()`, when the identical retry after recovery fails and its own stderr has an apt error line
(starting `E: `) for a URL on `mediaarea.net`, the install runs once more with
`-o Dir::Etc::sourcelist=<private copy>`. The copy is the live `sources.list` (`PMSS_APT_SOURCES_PATH`) without the
non-comment lines naming that host; every other line is kept byte for byte. It is staged with `pmssCreatePrivateTempFile()`
and removed after the attempt. No other apt option changes, no `apt-get update` runs against the copy (the lists on disk are
reused) and `sources.list.d` is still read. There is no attempt when recovery refused the retry (package locks never
cleared), when the failure does not name the host, when no line would be dropped, when no `deb` line would be left or when
the copy cannot be written completely: the result is then exactly today's.

When the filtered attempt succeeds, the Debian upgrades of the run are installed, MediaArea packages stay at their installed
versions, one `[WARN]` line says so, and `$GLOBALS['PMSS_PACKAGES_EXCLUDED_SOURCE']` holds the host. The function returns
true, so the package phase does not repeat the whole baseline. The phase stays not converged: ADR 0383's outcome is
unchanged (no completion stamps, exit 1), and the closing `package_phase` row is `status: error`, `reason: dpkg_baseline`,
with `excluded_source: mediaarea.net`.

## The MediaArea freeze
`AGENTS.md` says "Do not change MediaArea repository handling right now (it works; avoid churn)", and
`docs/dpkg-baseline.md` says "Do not change MediaArea repository handling during Debian 13 validation". This ADR reads
"repository handling" as the repository definition: the template line, the key and the prune step. None of them changes
here. The live `sources.list` is not written, and only one failed install attempt reads a temporary copy. Both lines stay
as written.

## Consequences
- During a MediaArea fault, the Debian and security upgrades land on the first run instead of waiting for the mirror.
- Such a run still ends failed and keeps `version.completed` behind `version` until a run converges with MediaArea too.
- A matched failure costs one more apt transaction; a healthy run, or a failure from any other cause, runs nothing extra.
- The host literal must follow the template line if MediaArea's address changes. Sources under `sources.list.d` (Docker)
  can fail the same way; that is outside this decision.

## References
- Issues #1429 (this failure) and #1428 (ADR 0383)
- ADR 0383, ADR 0295 (MediaArea repository definition), ADR 0292 (package phase ownership)
- `scripts/lib/update/dpkgBaselineApply.php`, `scripts/lib/update/aptSources.php`, `scripts/lib/update/packagePhase.php`
- Tests: `DpkgBaselineRecoveryTest` (the filtered attempt and its gates), `AptSourcesHostFilterTest` (the copy),
  `UpdatePackagePhaseCharacterizationTest::testExcludedSourceKeepsPhaseNotConvergedAndNamesTheSource`
