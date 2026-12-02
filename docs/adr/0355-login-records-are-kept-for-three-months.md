# ADR 0355: Login records are kept for three months

Date: 2026-12-02
Category: architecture

## Status
Accepted. Extended by ADR 0357 (why security logs are kept longer, which logs
they are, and that emergency cleanup removes them last).

## Context
`/var/log/auth.log` was rotated daily with `rotate 7` (#695 and ADR 0047 cap OS
logs by size), and `/var/log/wtmp` and `/var/log/btmp` use Debian's own
`/etc/logrotate.d/wtmp` and `btmp` (`monthly`, `rotate 1`). The operator's
requirement, in his own words (Telegram, 2026-12-02 09:07Z): "We need to increase
the history cap for logins, nothing else but logins. ... We should retain three
months of login details." Tracked as #1346.

Constraints found in the source:
- Debian 10, 11, 12 and 13 all ship the wtmp and btmp stanzas as files in
  `/etc/logrotate.d/`, so a second definition of the same log elsewhere makes
  logrotate report a duplicate entry.
- PMSS removes other-read from wtmp (`sessionHistoryPermissions.php`,
  `template.rc.local`). Debian's stanza creates the new wtmp as `0664` at every
  rotation.
- wtmp keeps Debian's `minsize 1M`, so quiet hosts hold years of history today.
- Rotated generations are read by `last -f` and `lastb -f` only when plain.
- `scripts/util/safeRootCleanup.php` treats every rotated log as regenerable.

## Options Considered
- Count (`rotate N`) with calendar-month generations - proven, matches every
  other stanza in the templates (ADR 0036: generated from templates, not patched).
- `maxage` - time based, but it only runs at rotation and is a second rule next
  to the count in every other stanza.
- Put wtmp and btmp into `template.logrotate.pmss` - rejected: Debian's own files
  would still define the same logs.

## Decision
- `auth.log` moves to its own stanza in `template.logrotate.rsyslog` (`daily`,
  `rotate 92`, the same rsyslog rotation hook). 92 days is the longest run of
  three calendar months. The other OS logs keep `rotate 7`. It stays in the
  rsyslog template so `logPolicyHealth` keeps comparing the whole file.
- `template.logrotate.wtmp` and `template.logrotate.btmp` replace Debian's two
  files (`monthly`, `rotate 4`, `compress`, `delaycompress`). Four generations
  are three calendar months plus one of slack for a late rotation.
- wtmp keeps `minsize 1M` and is created `0640 root utmp`; btmp keeps Debian's
  `0660 root utmp`. Neither mode grants other-access.
- Compression after the newest rotation: a month of btmp or wtmp can reach hundreds
  of MB raw.

## Consequences
- Positive: login history of at least three months on every host that takes the
  update; the privacy boundary of wtmp holds across rotations.
- Negative: more disk under `/var/log` (the plain newest rotation plus gzip'd older
  ones); rotated generations older than the newest need `gunzip` before
  `last -f`.
- Follow-ups: `safeRootCleanup.php --apply` removed rotated login records on a
  root-full host; ADR 0357 makes them the last tier it removes. On Debian 13 the
  login history is in `wtmp.db` (wtmpdb); its rotation is not changed here. The
  drift observation (ADR 0293) compares only the rsyslog file; wtmp and btmp are
  verified by the update step's own compare.

## References
- #1346; #695; ADR 0036, 0047, 0224, 0293.
- Debian packaging: `debian/logrotate.install` of logrotate 3.14.0-4, 3.18.0-2+deb11u2,
  3.21.0-1 and 3.22.0-1 (buster to trixie) installs `examples/wtmp` and `examples/btmp`
  into `/etc/logrotate.d/`.
