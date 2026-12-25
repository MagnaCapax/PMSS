# ADR 0359: Scan account homes for foreign-owned and privileged entries

Date: 2026-12-02
Category: security

## Status
Accepted

## Context
An account owns its home. PMSS keeps a short, known list of root-owned files inside it (ADR 0046).
Anything else in a home that root or another account owns, a setgid file with a foreign group, a
file capability on an executable, a home with no account, or a non-root account with uid 0 is either
a PMSS defect or someone with root acting inside an account's home. Nothing watched for it:

- `userPermissions.php` re-owns every foreign-owned entry in a home to the account on each update
  (`permissionsOwnership.php`), so it removes the evidence and only runs at update time.
- No cron walks account files. `quotaSnapshot.php` reads `repquota`; `checkDirectories.php` checks
  directories. Storage health and log-policy snapshots (ADR 0293) do not describe ownership.
- A finding written only to a local log is not detection: nobody reads a host's log until after the fact.

## Options Considered
- Report from `userPermissions.php` alone: it repairs, runs only at update time and under a 900 s
  per-account budget. Rejected as the only mechanism, kept as a hook (below).
- Fold the walk into an existing cron: none walks account files. Rejected as not available.
- Repair or delete findings: rejected. A finding is evidence, and removing account data is not a
  scanner's call. Repair stays in `userPermissions.php`.
- Local log only: rejected, see Context.
- A new cron with root-only results, the lowest I/O class and a bounded run: chosen.

## Decision
`scripts/cron/homeOwnerScan.php` (default on, daily, `etc/seedbox/config/root.cron`) walks every
account home and reports what is new, changed or resolved. Logic lives in `scripts/lib/user/homeOwnerScan*.php`;
`scripts/util/homeOwnerScan.php` is the CLI (`--dry-run`, `--home NAME`).

What is a finding, per home, from metadata only (owner, group, mode, type; file contents are never read):

- `setuid`: a regular file with the setuid bit whose owner is not the account and not in the account's
  subordinate uid ranges, so it is owned by root or by another account and running it takes that owner's
  identity. It is decided before the allowlist, so a setuid file at a listed name is a finding too, and
  it is filed only as `setuid`, never also as `root-owned` or `foreign-owned`. No PMSS writer gives the
  bit: the root stage refuses modes above 0777 (#1362). The class is first in the summary's seriousness
  order, so it survives every cut of the list.
- `root-owned` / `foreign-owned`: an entry whose owner is not the account and not in the account's
  subordinate uid ranges (`/etc/subuid`; rootless containers own files there), unless it is a regular
  file at one of the exact root-owned paths in the allowlist. A root-owned directory or symlink at a
  listed name, or the listed name owned by another account, is still a finding, and so is a listed
  file with a setgid bit (the same refusal of modes above 0777 applies); a setuid file is the `setuid`
  class above.
- `home-owner`: the home directory itself is not owned by its account.
- `setgid`: a regular file with the setgid bit whose group is not the account's group or a subordinate gid.
- `filecap`: an executable file the account owns that carries a file capability (`getcap`). A capability
  needs no foreign owner to give an account's process privileges, so the owner test cannot find it.
- `orphan-home`: a directory or symlink in `/home` with no account (not walked); `uid0-account`: a
  non-root account with uid 0 (its home is walked with uid 0 as its own owner, so only what is not root-owned stands out).

The allowlist is derived, not hand-kept: the owner phase of `permissionsPolicy.php`, the home marker
registry, the root-artifact writers and a short residual list, each with its source
(`homeOwnerScanPolicy.php`). Tests fail when the owner walk skips a name the allowlist lacks and when
a new call that gives a managed file the literal owner root appears that is not classified.

Cost and schedule. Measured read-only on one busy bare-metal host (48 accounts, 8-disk RAID5 `/home`,
67 TB used, 3,174,428 inodes, bfq on the member disks): `ionice -c3 nice -n19 find /home -xdev -printf '%U\n'`
reached 2,833,985 entries in a 900 s timeout (about 3,100 per second, 89%), so one owner pass takes
about 17 minutes (extrapolated; the run did not finish). Over those 906 s the member disks served
497.7 reads/s against 221.7 reads/s in a 60 s sample before, average read latency 8.8 ms against
10.6 ms, and PSI io `full` was 11.4% against 6.7%; the load average rose from 2.4 to 48 over the same
period, so the PSI rise is not attributable to the walk alone. The capability pass walks the tree again
(not measured separately). Hence: daily; every find and `getcap` runs under `ionice -c3 nice -n19`; a
per-host start offset of up to 3 hours (crc32 of the hostname, so guests on one hypervisor do not walk
together); a 4 hour run budget and a 1 hour limit per home; at most 500 entries per pass and home
(a home that fills it is flagged truncated). Homes the budget does not reach keep their old scan time and
go first next run, so `oldest_scan_age_seconds` shows the gap instead of a clean result.

The load average rose from 2.4 to 48 during that walk and the cause is not established, so the walk is
not assumed harmless. Before every home the scan reads host io PSI `full avg60` and starts no walk at
15 or above: 15 is the level PMSS already calls busy (`busyPressure` in `dynamicIopsPolicy.php`, where
per-account read caps shrink), and ADR 0225 records 50-60 on avg60 as a saturated host. While the host is
above it the scan looks again every 5 minutes until the run budget ends, then defers the remaining homes
(`last_run.skipped_reason: io-pressure`, status `partial`). A host that never drops below 15 inside the
budget is therefore not scanned that day, and the summary says so. The pre-repair record below is exempt:
the repair it precedes runs regardless and the record has its own 120 s limit. Every full run records
its own cost in `last_run`: `runtime_seconds`, `walk_seconds`, `waited_seconds`,
`entries_per_second_estimate` (inodes in use on `/home` times the share of directory homes walked,
divided by walk time; an estimate, not a count), `psi_full_avg60_start` and `_end`, and
`psi_full_pct_over_run` (the change of the kernel's `full` stall total over the run, as a percentage of
the run's duration), so the cost on each host can be read from the fleet data.

Results, all in `/var/lib/pmss/ownership-scan/` (directory 0700, files 0600, root-only: the detection
rules and the findings are not readable by accounts):

- `summary.json`: `generated_at`, `last_full_scan_epoch` and `last_full_scan_at` (when the last full
  daily run finished), `scanned_accounts`, `findings_count` and `findings_by_class` (whole totals),
  `findings[{account, path_rel, owner_uid, kind, first_seen}]` (at most 200 and 25 per account; most
  serious kind first: `setuid`, `filecap`, `setgid`, `uid0-account`, `home-owner`, `orphan-home`,
  `root-owned`, `foreign-owned`; newest first within a kind), `status` (`ok` or `partial`, the latter also while a home is incomplete or cut at the entry
  limit; `unknown` with a `reason` when `/home` is not mounted), `oldest_scan_age_seconds`,
  `homes_incomplete`, `homes_truncated`, `caps_probe`, `resolved_recent` (findings that disappeared in
  the last 14 days, up to 50) and `last_run`. The nightly account-integrity read of the fleet collects
  it. A missing file, or a `last_full_scan_epoch` that is null or older than the schedule allows, is
  "not looked", never clean: `generated_at` and `oldest_scan_age_seconds` are also refreshed by the
  pre-repair record below, so they do not show whether the daily run still happens. The file is kept
  under 30000 bytes, because that reader replaces a summary above 32768 bytes with a `too_large` error;
  resolved rows go first, then listed findings from the end of the list (least serious, oldest), and
  `findings_truncated` says so.
- `state.json`: per-home scan time, completeness and the known findings with `first_seen`; only new,
  changed and resolved findings are reported. A path is stored as printable ASCII, at most 160 bytes:
  other bytes become `\xNN`, and a longer path is cut and ends in a hash of the whole name, so a file
  name cannot break the files, carry text into a report, or turn into a new finding on every run. A name
  below `data/`, the customer's own download tree, is the customer's content and is never stored or
  reported: such an entry appears as `data/~` and a hash of its path, one stable finding per entry.
- `events.jsonl`: one row per new, changed or resolved finding, rotated at 5 MiB.

A full run saves each home as soon as it is done and compares it with what is saved at that moment, so a
record taken meanwhile is neither lost nor reported twice. A class whose pass did not run is never
reported as resolved: the pre-repair record skips the capability pass, and a missing `getcap` leaves it
unlooked, so a file capability stays known until a capability pass that ran no longer finds it.

The owner repair erases evidence, so `userPermissions.php` first calls `pmssHomeOwnerScanBeforeRepair()`:
one owner pass of that account at the repair's own I/O class, bounded to 120 s, merged into the same
state under the state lock. It is best effort and never a reason to skip the repair. A finding the repair
then re-owns shows up as resolved in `resolved_recent` instead of vanishing.

The scan is a metadata check of the account homes that finds mistakes and unsophisticated intruders. It
is not a defense against an attacker who already controls root and adapts to it.

## Consequences
- The first run on a host reports its whole existing population as new (`last_run.first_run`). Legacy
  residue is expected, for example root-owned entries under `~/data` after a same-username migration (#973).
  Those are real findings; the scan neither hides nor repairs them.
- Every update adds one bounded owner pass per account inside `userPermissions.php`; its 120 s limit
  comes out of the 900 s per-account update budget. Not measured as net cost: the pass also warms the
  caches for the repair walk that follows.
- The capability pass reads extended attributes of executable files through `getcap` (`libcap2-bin` is in
  the dpkg baseline). When it is missing the summary says `caps_probe: unavailable`, status `partial`.
- Only the fleet-side reader can turn a finding into an alert; the PMSS side publishes the summary.
- The set of finding kinds is part of the contract with that reader (ADR 0356 passes the summary
  through unchanged). A reader that keeps a fixed list of kinds drops a row of a kind it does not
  know, so its list must contain a kind before PMSS emits it. A file already recorded as `root-owned`
  that carries the setuid bit is reported once as a new `setuid` finding while its old row resolves.
- The cron's own output (one line of run counts) goes to `/var/log/pmss/homeOwnerScan.log`, rotated with the other
  cron logs; a run that cannot save its result exits 1 and says so there.
- Hermetic tests cover commands, parsing, diffing, merging, the summary shape and the run loop; a root
  run on a QA VM covers the root-only files. Production tests are unchanged.

## References
- ADR 0046 (in-home ownership classes), ADR 0293 (observation without remediation), ADR 0035 (command
  timeouts), ADR 0049 (in-script cron lock).
- #893, #946, #973, #1166, #680, #1096: issues about root-owned entries in homes, all open when this
  ADR was written (state read 2026-12-02). The allowlist follows the code, not the issues: a path the
  code still gives to root is allowed until the code stops (for example `.notifyEmail`, #1166), and
  leftovers the code no longer creates are reported (for example under `~/data`, #973).
- `scripts/lib/user/homeOwnerScan.php`, `homeOwnerScanPolicy.php`, `homeOwnerScanWalk.php`,
  `homeOwnerScanState.php`, `homeOwnerScanSummary.php`, `homeOwnerScanCost.php`, `homeOwnerScanHomes.php`,
  `scripts/cron/homeOwnerScan.php`, `scripts/util/homeOwnerScan.php`.
- ADR 0356 (account integrity report): its reader takes `summary.json` as the optional ownership scan
  summary, skips it above 32768 bytes and passes its content through unchanged.
