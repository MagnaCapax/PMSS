# ADR 0357: Security logs are kept longer and cleaned last

Date: 2026-12-02
Category: architecture

## Status
Accepted. Extends ADR 0355 (the retention numbers for `auth.log`, `wtmp` and
`btmp`); that ADR stays the record of those three numbers.

## Context
ADR 0355 raised the retention of login records to three months. To a reader of
the logrotate templates that looks like waste: every other OS log keeps 7 days,
and `auth.log` keeps 92. This ADR states the reason once, so the templates can
point here, and settles two questions ADR 0355 left open: which other logs are
security records, and in what order emergency cleanup removes logs.

The operator's direction (2026-12-02): security-related logs are the last ones
to be cleaned in an emergency cleanup, and the reasoning for logging more than
looks needed has to be written down for the people who read the code, with the
other security-relevant logs considered.

Why history matters: a security investigation asks when something began and who
was involved. An intrusion can stay unnoticed for longer than an operational
debugging window, so a log that holds one week answers "what happened this week"
and cannot answer "when did this start". The window to keep is the time an
intrusion can stay unnoticed, which is unknown; three months is the operator's
floor for login records.

The counterweight: more history costs disk (a full root filesystem is an
outage) and, for logs that hold customer request data, more personal data kept
(ADR 0337 limits the per-user web log to 30 days for that reason).

## Decision

### What counts as a security log
A log is a security log under this policy when it records who authenticated to a
host, who failed to, or who changed accounts on it, and keeping it longer does
not expose customer content (request paths, file names, browsing). A log that
fails the second condition is not decided here: it needs its own privacy
decision.

### The security logs, and what they keep
| Log | Records | Retention |
|---|---|---|
| `auth.log` | sshd and other `auth`/`authpriv` messages (`template.sshd_config` sets `SyslogFacility AUTH`; rsyslog's `auth,authpriv.*` rule writes it) | 92 daily generations (ADR 0355) |
| `wtmp` | successful logins | 4 monthly generations (ADR 0355) |
| `btmp` | failed logins | 4 monthly generations (ADR 0355) |
| `lastlog`, `faillog` | last and failed login per account | not rotated by any template in this repository; nothing to retain |
| `users.log`, `users.jsonl` | account lifecycle audit (ADR 0187): action, account, operator and SSH client | unchanged: the stanza reads `daily` then `size 100M`, and logrotate lets `size` override `daily` (logrotate 3.18.0 prints "'size' overrides previously specified 'daily'" on the dev sandbox), so they rotate past 100M and keep 7 generations. Retention follows volume, not days. |

### Emergency cleanup removes security logs last
`scripts/util/safeRootCleanup.php --apply` works in two tiers.

1. Everything it removed before: apt cache, journald vacuum, rotated logs that
   are not security logs, atop logs, dist-upgrade scratch.
2. Only if root use is still at or above the floor after tier 1: rotated
   security logs (the files discovery already finds: rotated, older than
   `--log-days`, so the newest rotation stays), oldest first by modification
   time, stopping as soon as root use falls below the floor. The floor is `max(--min-pct, 90)`: a low `--min-pct` cannot turn the
   last tier into the first. Each removal passes the same realpath and
   whitelist gate as any other unlink, prints a `WARNING` line on stderr (also
   with `--quiet`) and is recorded in the JSONL audit (`security_logs_removed` as path to
   [bytes, mtime], plus `security_logs` under `freed_bytes`; both keys exist only
   when something was removed). The dry run names the security logs as "last resort only" and
   leaves them out of the table and the TOTAL.

Live logs (`auth.log`, `wtmp`, `btmp`, `lastlog`, `faillog`) are never removed in
either tier. A security log is recognised by basename prefix (`auth.log`, `wtmp`,
`btmp`, `lastlog`, `faillog`, `users.log`, `users.jsonl`), so an unfamiliar
rotation suffix lands in the last tier, never the first.

### Considered, and not changed here
| Log | Current retention (source) | Why unchanged |
|---|---|---|
| `kern.log`, `syslog`, `daemon.log`, `cron.log`, `mail.log` | daily, 7 generations, `maxsize 500M` (`template.logrotate.rsyslog`) | Kernel and general messages serve operations first; exploit traces in `kern.log` are one possible use, but the content was not inspected in this change, and its volume is why ADR 0047 rate-limits kernel input. Not clearly a security record. A longer `kern.log` is a decision for the operator. |
| journald | size caps only, no time cap (`template.journald.conf.d-pmss-limits.conf`, `journald.php`) | A size-capped copy; the authentication messages are also written to `auth.log`. Tier 1 still vacuums it to its size target. |
| `proftpd.log`, `xferlog` | Debian's own stanzas: `proftpd.log` weekly, 7 generations; `xferlog` monthly, 7 (Debian `proftpd-core.logrotate` for bullseye, bookworm and trixie, `proftpd-basic.logrotate` for buster) | `proftpd.log` is the likeliest next candidate (FTP logins), but its content was not checked on a live host here. `xferlog` names transferred files, so it fails the privacy condition. Raising `proftpd.log` means replacing a Debian file whose name and `ftpstats` hook differ by release (`/etc/logrotate.d/proftpd-basic` on buster, `proftpd-core` on 11 to 13; `xferlog.0` against `xferlog.1` on trixie), so it needs a release-aware install target: a separate change. |
| nginx `access.log`, `error.log` | Debian's `nginx-common` stanza: daily, 14 generations | Request lines and user agents: fails the privacy condition (ADR 0337 limited the per-user equivalent to 30 days). A longer window is an operator decision weighing security history against stored visitor data. |
| per-user lighttpd `access.log` | 30-day age cap (ADR 0337) | Privacy, as above. |
| `sudo`, `su` | not inspected | Their messages reach `auth.log` only when they log with the `auth` or `authpriv` facility; not checked in this change. |
| `auditd` | no reference in the PMSS scripts, templates or docs | Not used by PMSS as far as the repository shows. |
| apt and dpkg history, OpenVPN `server.log` | Debian packaging stanzas, not inspected | Package history is a possible forensic aid, and a VPN log typically records client addresses (privacy); both need their own look. |
| PMSS update, resource and observability logs under `/var/log/pmss/` | their own stanzas (ADR 0044) | Operational, not authentication or account records. |

## Consequences
- Positive: a reader of any of the four templates is pointed here by a comment
  and learns that the long retention is deliberate. Emergency cleanup no longer
  deletes the history that the three-month retention exists to keep, except as
  the last resort on a host that nothing else rescues, and then loudly.
- Negative: on a root-full host the first tier may free less than before, so
  tier 2 is more likely to be reached on a host with large other logs; the
  stderr warning and audit key make that visible. A host whose live login logs
  alone fill root is still not fixed by this tool (live logs are never touched).
- Negative: tier 2 is a last resort, not a rescue. If root is full for a reason
  other than logs, it can remove every rotated security log and still leave root
  at the floor. Each removal is announced and the audit records the use percent
  after; the dry run shows beforehand how much the security logs hold.
- Negative: `safeRootCleanup.php` gains a second apply stage and one additive
  audit key. The default invocation's stdout shape, option set and exit codes do
  not change; the dry run adds one line only when security logs are present;
  `--help` gains three lines.
- Follow-ups for the operator: whether `kern.log` and `proftpd.log` should join
  the table, and whether nginx's central access log should be kept longer than
  14 days despite the visitor data it holds. This ADR supplies the test: a log
  joins when it records authentication or account changes and keeping it longer
  exposes no customer content.

## References
- #1346; ADR 0355 (login retention), 0187 (account lifecycle audit), 0224 (root
  cleanup boundaries), 0044 (observability retention), 0047 (kernel log rate
  limit), 0337 (per-user web log age cap).
- Debian packaging: `rsyslog` 8.2302.0-1+deb12u1 `debian/rsyslog.conf`;
  `proftpd-dfsg` 1.3.6-4+deb10u6, 1.3.7a+dfsg-12+deb11u2, 1.3.8+dfsg-4+deb12u5 and
  1.3.8.c+dfsg-4+deb13u5 logrotate files; `nginx` 1.18.0-6.1+deb11u3
  `nginx-common.nginx.logrotate`.
