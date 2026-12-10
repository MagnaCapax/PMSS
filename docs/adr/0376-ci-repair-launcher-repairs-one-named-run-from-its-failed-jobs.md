# ADR 0376: The CI repair launcher repairs one named run from the logs of its failed jobs

Date: 2026-12-10
Category: architecture

## Status
Proposed

## Context

`development/agentic-ci.sh` chose its own run, waited up to five minutes for it to finish, downloaded artifacts,
fetched job logs through three routes (`gh run view`, a REST fallback and a zip download with a scraped token) and
asked for the logs of the jobs named `build` and `smoke` only. Outages in which main stayed red for hours each broke a
different part of that chain, and three of the breaks were in this script: `gh run view --log` returns nothing for a run older
than about 90 minutes, the run was chosen while it was still in flight, and whole job logs over 1 MiB were handed to the
assistant next to the excerpt that was cut to fit. A failed job named `php73-lint` would also have reached the fix pass
without a log. The pass ended with exit 0 whether it had repaired the failure or stopped, so a scheduler could not tell the
two apart.

## Options Considered

- Patch each break as it appears: this is what happened several times, and the script is 578 lines.
- Rewrite everything in PHP: the agent profile and prompt assembly live in the bash launcher helpers; a second copy of them
  would break "One Flow, No Special Cases".
- Keep the bash launcher and move only the GitHub half (run, jobs, logs) into one PHP helper: chosen.

## Decision

- One pass repairs one completed run: `--run-id N`, and without it the newest completed push run of the branch, as before.
- `development/lib/ci-run-fetch.php` fetches through `gh api` only: the run, its job list and the log of every job whose
  conclusion is `failure`. A run still in flight is refused, a run that succeeded ends the pass without starting an
  assistant, and a failed job whose log comes back empty fails the pass by name.
- The assistant's context is the run summary plus the failing steps of every failed log (`development/lib/ci-failed-steps.php`);
  the whole logs stay on disk.
- `development/prompts/ci.txt` ends with one verdict line, `CI-RESULT: fixed`, `needs-ruling: <test> -- <ruling needed>`,
  `evidence-missing: <what>` or `other: <why>`. A scheduler may use it to classify a pass; a commit is the evidence of a repair,
  never the verdict.
- Removed: the completion wait, the artifact download, the retry loops, the `curl` fallback, the token scrape, the whole-run log
  fetch, the size caps, and the instruction to summarise a LOC snapshot (it read logs of jobs that no longer get fetched).

## Consequences

- The launcher is 120 lines and the helper 149, against 578.
- No unauthenticated path remains. GitHub's job-log endpoint needs authentication, so the `curl` route never reached logs
  without a token.
- `--job NAME` now selects among the failed jobs only.
- A log that is not yet available when the pass starts fails the pass instead of waiting; the next pass repeats it.
- `development/ci-logs.sh` (an interactive helper) still uses `gh run view --job --log`.

## References

- `development/agentic-ci.sh`, `development/lib/ci-run-fetch.php`, `development/lib/ci-failed-steps.php`
- `scripts/lib/tests/development/AgenticCiLogFetchTest.php`, `scripts/lib/tests/development/CiFailedStepsTest.php`
- ADR 0055 and ADR 0056, the other contracts of the development runner
