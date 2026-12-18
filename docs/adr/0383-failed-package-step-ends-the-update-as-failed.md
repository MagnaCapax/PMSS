# ADR 0383: A package step that fails after recovery ends the update as failed

Date: 2026-12-18
Category: architecture

## Status
Accepted

## Context
The package phase of `update-step2.php` installs the distro dpkg baseline with `apt-get dselect-upgrade -y`. When that
step fails, the phase retries after an `apt-get --fix-broken install` and, if it still fails, logs `[ERROR] Dpkg baseline
still failing after recovery attempt; continuing with caution` and a `package_phase` row with status `warn`. It then ran to
the end like a healthy run: `package_phase` was logged again with status `ok`, `/var/run/pmss/updated` and
`/etc/seedbox/config/version.completed` were written, and `update.php` printed `Update completed in ...s`.

apt fetches every package of one `dselect-upgrade` before it installs any, so a single bad download stops the whole step:
no package of that run is upgraded, the Debian security upgrades included. On 2026-12-17 one Debian 12 server logged
`E: Failed to fetch https://mediaarea.net/.../libzen0v5_0.4.42-1_amd64.deb File has unexpected size (122624 != 123056).
Mirror sync in progress?`. The update ended as completed and `php8.2-cgi` stayed at 8.2.35, while the Debian archive held
8.2.37. Everything that reads the result of an update (the completed-version stamp, the MOTD update date, the log, the
exit status) said the update had converged. It had not (issue #1428).

## Options Considered
- Keep the run completed and add a louder log line: the stamps and the exit status would still say converged.
- Stop `update-step2.php` at the failed step: later steps would not run (services, per-account maintenance, root cron
  restore), which turns a package problem into a half-configured host. This conflicts with the fail-soft rule.
- Run every later step, then end the run as failed and withhold the completion stamps: chosen.

## Decision
The package phase records whether the baseline converged: `$GLOBALS['PMSS_PACKAGES_CONVERGED']` is the baseline result
after recovery, and the closing `package_phase` row is `status: ok` only when it converged (otherwise `status: error`,
`reason: dpkg_baseline`). The phase itself still counts as finished (`PMSS_PACKAGE_PHASE=complete`,
`PMSS_PACKAGES_READY`), so every later step runs as before.

At the end of `update-step2.php`, a run whose package step did not converge:
- does not write `/var/run/pmss/updated` or `/etc/seedbox/config/version.completed`, so `version` and `version.completed`
  differ and readers see an update that did not finish;
- logs the final `phase update-step2` event with `status: error`, `reason: package_phase_not_converged` instead of `end`,
  and an `[ERROR]` line instead of `update-step2.php completed`;
- exits 1 after all other work (and after the shutdown guard is satisfied), so `update.php` ends with its existing
  `update-step2.php exited with status 1` failure and prints no `Update completed in` line.

A run whose package step converged, or whose package phase never recorded a result, is unchanged. The next successful run
writes the stamps again.

## Consequences
- A server whose package step failed shows `update_incomplete` in the log-policy health read (`logPolicyHealth.php`), a
  `version.completed` older than `version`, an old MOTD update date and a failed `update.php` exit, until a later update
  converges.
- A reader that waits for `version.completed` to advance (an update request, fleet monitoring) sees the update as not
  finished instead of done.
- The upstream cause (a third-party repository serving a file that does not match its index) is not changed here; the
  repository handling stays as ADR 0295 froze it. This ADR only stops the failure from being reported as success.
- The exit is the one deliberate exception to "continue and recover": it comes last, after every recoverable step ran.

## References
- Issue #1428 (the failure and the requested test)
- ADR 0014 (step classification: `must_succeed` steps already abort after the package phase)
- ADR 0292 (package phase ownership), ADR 0295 (repository handling frozen), ADR 0293 (log policy health reads `version.completed`)
- `scripts/lib/update/packagePhase.php`, `scripts/lib/update/step2Finalize.php`
- Tests: `UpdateStep2PhaseBehaviorTest::testPackageStepFailingAfterRecoveryEndsTheRunFailedWithoutCompletionStamps`,
  `UpdatePackagePhaseCharacterizationTest`
