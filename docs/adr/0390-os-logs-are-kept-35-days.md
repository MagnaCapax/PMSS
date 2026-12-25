# ADR 0390: OS logs are kept 35 days

Date: 2026-12-25
Category: architecture

## Status
Accepted. Extends ADR 0357: it answers the follow-up that ADR left open for `kern.log`
and the other OS logs. ADR 0355 and ADR 0357 stay the record for `auth.log`, `wtmp` and `btmp`.

## Context
The operator's requirement (Telegram, 2026-12-25 06:04Z): the logging "needs to be 30 plus days".
Tracked as #1457.

An investigation that begins a week after an event reads kernel, system and login logs. Measured on
three production Debian 12 hosts on 2026-12-25:

- The shared stanza of `template.logrotate.rsyslog` (syslog, kern.log, daemon.log, user.log, cron.log,
  mail.*, debug, messages) is `daily`, `rotate 7`: eight generations. The oldest syslog and kern.log
  generation began seven to eight days back on the three hosts.
- That is shorter than what Debian ships. Debian's own stanza (rsyslog 8.2302.0-1+deb12u1,
  `debian/rsyslog.logrotate`) rotates syslog, mail.log, kern.log, auth.log, user.log and cron.log weekly
  and keeps four: four to five weeks. The commit that added the managed template (7757976f0, #695,
  2026-07-03) moved them to `daily` with `rotate 7` to make `maxsize` bite sooner. The size ceiling was
  the goal; the same edit cut the history of these logs to eight days, and nothing in it says so.
- journald holds 13 to 19 hours of system journal on those hosts. The drop-in sets `SystemMaxUse`
  (20% of root below 50 GB, else 20 GB) and not `SystemMaxFiles`, whose default is 100
  (journald.conf(5)). The vacuum deletes archived files oldest first until the size, retention and
  file-count limits all hold, and active per-account journals count toward the file limit
  (systemd v252, `journal-vacuum.c`). Every journal rotation also archives one file per active account
  journal, so the file count binds first: the system journal directory held exactly 100 files on each host,
  while 0.6 to 0.7 GB was in use under caps of 5.6 to 20 GB.
- At the measured rate (0.87 to 1.2 GB a day for the journal directory) journald would need 26 to 36 GB
  for 30 days, more than the cap on each of the three hosts. Even with no file limit the cap would hold
  6 to 19 days.
- Compressed text logs are small: syslog 3.9 to 4.4 MB a day, cron.log 1.5 to 1.7 MB, kern.log under
  0.3 MB. Going from 8 to 36 generations adds 164 to 167 MB per host.
- The kernel lines in `kern.log` are not fewer than the ones journald holds: over one 12 hour window on one
  host `kern.log` had 10,316 lines and `journalctl -k` 8,196 (line counts; the sets were not compared).

## Decision
- The shared OS-log stanza in `template.logrotate.rsyslog` keeps `rotate 35` (30 days plus five days of
  slack for a missed rotation; the count is of daily generations, and `notifempty` only makes a quiet log
  last longer). The text logs are the long store for kernel and system history. 35 generations keep at
  least what Debian shipped (four to five weeks) while the daily rotation and `maxsize 500M` stay.
- `kern.log` (live and rotated, prefix `kern.log`) joins the security-log class of ADR 0357:
  `safeRootCleanup.php` removes it last. The kernel log carries exploit and crash traces and is a few KB a day.
  The tool's default `--log-days 3` would otherwise remove every rotated generation older than three days
  when it is run with defaults. syslog and cron.log stay in the first cleanup tier: they are the largest
  logs and the first space to reclaim on a full root, so their 35 generations are a retention target and
  not a guarantee on a host that runs the cleanup.
- journald is left as it is: a short structured buffer. Making it the long store would multiply the
  retention of per-account journals (customer service output) by about 40 to 55 and cost 26 to 36 GB per
  host. `SplitMode` stays: it keeps each account's journal readable by that account.
- Debian 13 hosts are served the Debian 12 dpkg baseline until a captured Debian 13 baseline is
  promoted, and that baseline installs rsyslog, so kern.log and syslog exist there. The test
  `dpkgBaselineSelectionTest` now pins rsyslog beside openvpn and easy-rsa for the promoted file.
- Not changed: nginx, ProFTPD, `xferlog` and per-account web logs (visitor addresses and request paths,
  ADR 0357 and 0337), `auth.log`, `wtmp`, `btmp`.

## Consequences
- Positive: kernel and system history of at least 30 days on every host that takes the update; the
  kernel log survives the emergency cleanup tool's default run.
- Negative: about 165 MB more under `/var/log` per host, more on a host whose logs are larger. A host with
  a nearly full root feels it first; the existing size cap (`maxsize 500M`) and the emergency cleanup
  stay.
- Privacy: syslog and cron.log hold cron `CMD` lines (about a quarter of syslog lines on the host
  measured), among them the commands of per-account crontabs. The data class is unchanged and so is
  its mode (`0640 root:adm`), but it is now kept 36 generations instead of 8. How much of it is
  authored by accounts, and not by PMSS-managed crontab entries, was not measured. If that retention is
  judged too long, the narrow fix is to keep CRON lines out of syslog (cron.log keeps them), not to
  shorten the kernel and auth history again.
- History that has already rotated away is gone: a host receives the longer retention at its next
  update (ADR 0272), and only logs written after that count toward it.
- Follow-ups for the operator, unchanged from ADR 0357: whether `proftpd.log` and the nginx access log
  should be kept longer despite the visitor data they hold.

## References
- #1457; ADR 0044, 0272, 0337, 0355, 0357.
- journald.conf(5) (Debian bookworm) `SystemMaxFiles`, `SystemMaxUse`, `SystemMaxFileSize`;
  systemd v252 `src/libsystemd/sd-journal/journal-vacuum.c`.
- Tests: `OsLogRetentionTest` (runs logrotate on a 35-generation fixture), `PmssSafeRootCleanupTest` and
  `RootCleanupCharacterizationTest` (kern.log in the last tier), `dpkgBaselineSelectionTest`.
