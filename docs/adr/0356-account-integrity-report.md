# ADR 0356: A read-only account integrity report

Date: 2026-12-02
Category: architecture

## Status
Accepted

## Context
Two account defects were found only by hand: a second `/etc/passwd` entry with
uid 0 beside `root`, and an account that existed in `/etc/passwd` but had no
database entry and no usable home. Each left traces that PMSS already
produced and nobody read: the per-account service logs record a restart that
stays down every cycle, the shared service logs record `Unable to resolve uid`,
and `auth.log` records every `FAILED SU` to an account root cannot enter.
`util/checkUsers.php` compares the user database, `/home` and `/etc/passwd`,
but it reads no uid, and `agentDiagnostics.php` carries only that comparison.

## Options Considered
- Extend `checkUsers.php` with the new findings - rejected: its stdout is an
  automation contract and a human table, and a log scan does not belong in a
  comparison of three name lists.
- A new probe inside `agentDiagnostics.php` only - rejected: fleet checks read
  one account list per host over one SSH session and call the util directly.
- A new util with one JSON document, reused by `agentDiagnostics.php` -
  accepted.

## Decision
- `scripts/util/accountIntegrity.php --json` prints one line of JSON, schema 1
  (`docs/contracts.md`), and `agentDiagnostics.php` reports it as
  `users.integrity`.
- It reports: passwd entries with uid 0 other than `root`; system uids (1..999)
  whose home is under `/home`; the `passwd_only` and `home_only` lists of
  `checkUsers.php` (one shared function, `pmssUserConsistencyCompare()`);
  per-account counts over 24 hours of repeated restart failures, unresolved
  uids and unsafe-home skips; `FAILED SU` counts per target; and the summary of
  an optional home ownership scan when its file exists.
- Read-only and bounded: no `/etc/shadow`, no home contents, no writes. Every
  file is read from its end up to a cap (per-account logs 256 KiB, shared logs
  512 KiB, `auth.log` 4 MiB), links are not followed, compressed rotations are
  skipped, the summary file is capped at 32 KiB, and the whole run stops reading
  after 25 seconds and names the unread sources in `partial`.
- Names in the output pass `^[A-Za-z0-9._-]{1,64}$`. A dropped name is counted
  in `rejected_names`; an unnamable uid 0 or system-uid entry is kept as
  `invalid-name-N`, so the finding itself is never lost.
- A source that cannot be read gives `null` (passwd) or an entry in `partial`;
  an unreadable source never reads as a clean one.

## Consequences
- Positive: a uid 0 alias, a half-provisioned account and an account whose
  services never start are visible in the data every diagnostics run and every
  fleet check already collects.
- Negative: a log scan on a host with many accounts reads up to a few hundred
  small files per run; the time budget bounds it and `partial` shows when it was
  hit. Untimed `Unable to resolve uid` lines are counted from a log written in
  the last 24 hours, so on a quiet log they can be older than 24 hours.
- Any local user can write a forged line into `auth.log` through syslog, so
  `failed_su` is a signal to look at, not proof of an attempt on that account.
- Follow-up: the format of the home ownership scan summary is owned by the scan
  that writes it; this report passes its decoded content through unchanged.
