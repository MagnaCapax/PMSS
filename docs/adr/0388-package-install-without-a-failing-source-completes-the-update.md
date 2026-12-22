# ADR 0388: A package install that succeeded without a failing third-party source completes the update

Date: 2026-12-22
Category: architecture

## Status
Accepted. It supersedes the outcome paragraph of ADR 0386 ("the phase stays not converged") and ADR 0383's treatment of a
run that left a source out; ADR 0383 stands for a baseline that still failed.

## Context
ADR 0383 ends a run whose package step failed after recovery as failed (no completion stamps, exit 1), so that Debian
security upgrades that were never installed are not reported as a converged update (#1428). ADR 0386 then made the install
succeed without a failing MediaArea source (#1429) and kept the ADR 0383 outcome for that run.

The MediaArea fault is theirs: since 2026-12-17 the `libzen0v5_0.4.42-1_amd64.deb` object in their pool is 122624 bytes
(last modified 2026-12-17 12:19 GMT) while their `Packages` index and the matching `Release` entry, regenerated at 18:33 GMT, both
say 123056. Read again on 2026-12-22: unchanged. apt refuses the file, correctly. Which of their files is wrong is theirs to fix.

Every update that ran since then applies all Debian and security upgrades (ADR 0386) and still ends as failed. What that costs:
- `update.php` prints `update-step2.php exited with status 1` and no `Update completed in` line;
- `version.completed` stays behind `version`, the MOTD update date stays old and the log-policy health read reports
  `update_incomplete`;
- everything that waits for the completion stamp or the completed line reports the run as unfinished: a customer's "Update
  PMSS" request cannot confirm, a reboot that the update made necessary is not done, and a rollout that records convergence
  per host never records it;
- a real failure and a third-party mirror fault give the same signal, so the signal stops meaning anything.

ADR 0386 kept the ADR 0383 outcome for this case without weighing these costs; this ADR weighs them.

The packages left behind are optional ones: the baseline selections list `mediainfo`, `libmediainfo0v5` and `libzen0v5` as
`install` with no version, so the versions already installed satisfy them.

## Options Considered
- Keep ADR 0386 as it stands: the fault is outside PMSS, the run did everything it can, and every consumer reads it as a failure.
  Rejected.
- Drop or replace the MediaArea line, or pin the package: changes the repository definition that `AGENTS.md` freezes, and the
  fault is upstream. Rejected in ADR 0386, unchanged.
- Teach each reader of the completion stamp about an excluded source: the same exception in every consumer and a new one for
  the next source. Rejected: One Flow.
- A new exit code or status for "completed with a warning": every consumer would need to learn it. Rejected.
- Count the run as converged when the install succeeded with the source left out, and say so in the log: chosen.

## Decision
`PMSS_PACKAGES_CONVERGED` is the result of the baseline install after recovery and nothing else. An install that succeeded
with a source left out (ADR 0386) therefore converges: the run writes `/var/run/pmss/updated` and
`/etc/seedbox/config/version.completed`, exits 0 and `update.php` prints `Update completed in`.

The exclusion stays visible:
- the closing `package_phase` row is `status: warn`, `reason: excluded_source`, `excluded_source: <host>`; it is `ok` only
  when no source was left out;
- the existing `[WARN]` line at the exclusion says the host's packages stay at their installed versions until a run can fetch
  them, and `update-step2.php` ends with one more `[WARN]` line naming the host after it writes the stamps.

This changes how a run is labelled, not a check that rejects input, and it is not a relaxation of one: no file that fails
a check is installed, and ADR 0383's own text covers "a package step that still failed after recovery", which a step that
succeeded without one source did not.

What does not change: apt still refuses the mismatching file, so it is never installed. The exclusion runs only after the
identical retry failed on an `E:` line for that host, and the install without it must exit 0, so every other package of the
baseline is applied. A baseline that still failed is not converged, whether or not a source was left out: the `error` row
keeps `excluded_source` when the host was left out.

## Consequences
- During a third-party mirror fault the run records the update it did. The excluded host's packages show as upgradable until the
  mirror is consistent and the next run installs them; nothing keys off the stamp, so that run is not blocked by it.
- A source that stays excluded for weeks is visible in each run's `[WARN]` lines and `package_phase` row, not in
  `version.completed`. That is the cost of one meaning for the stamp: the update finished.
- ADR 0383 is untouched for the failure it was written for: a package step that failed with no source to leave out still ends
  the run as failed.

## References
- Issues #1428 and #1429
- ADR 0383, ADR 0386
- `scripts/lib/update/packagePhase.php`, `scripts/lib/update/step2Finalize.php`, `scripts/lib/update/dpkgBaselineApply.php`
- Tests: `UpdateStep2PhaseBehaviorTest::testExcludedSourceStillCompletesTheRunWithStampsAndAWarning`,
  `UpdatePackagePhaseCharacterizationTest::testExcludedSourceKeepsPhaseConvergedWarnsAndNamesTheSource`,
  `UpdatePackagePhaseCharacterizationTest::testFailedBaselineWithAnExcludedSourceStaysNotConverged`
