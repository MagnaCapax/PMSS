# ADR 0409: The OpenVPN server log is rotated, 35 daily generations

Date: 2026-12-27
Category: architecture

## Status
Accepted. Extends ADR 0390 (OS log retention) and settles the OpenVPN row that
ADR 0357 left open ("not inspected").

## Context
`template.openvpn.server.config` sets `log-append /var/log/openvpn/server.log`.
Nothing rotated that file. No PMSS template names the path, and Debian's
`openvpn` packaging ships no logrotate file: the `debian/` directory of the
buster, bullseye, bookworm and trixie sources holds none (the bookworm, bullseye
and trixie binary file lists agree), and its `debian/dirs` creates the empty
`/var/log/openvpn` directory. Two production hosts read on 2026-12-27 held 146 MiB
and 3.36 GiB in that one file; the larger one came from a single OpenVPN restart
loop that wrote millions of error lines. A log with no bound sits on the root
filesystem, and a full root is an outage (ADR 0357).

How OpenVPN writes the file matters for the choice of rotation. In 2.6.14,
`redirect_stdout_stderr()` (`src/openvpn/error.c`) opens it with
`O_CREAT | O_WRONLY | O_APPEND` and mode `S_IRUSR | S_IWUSR`, and the daemon keeps
that descriptor for its lifetime.

## Options Considered
- Rename, then signal the daemon: rejected. `SIGHUP` closes all TUN/TAP and
  network connections and restarts the daemon (`doc/man-sections/signals.rst`),
  which would drop every VPN session once a day, and the page does not say that
  either signal reopens the log file.
- `weekly`, `rotate 4`: rejected. With the live file that is 28 to 35 days of
  history, under the 30 days ADR 0390 sets for logs of this kind.
- Keep it as long as the security logs (ADR 0357): rejected. ADR 0357 says a VPN
  log typically records client addresses, and a log joins its long-retention class
  only when keeping it longer exposes no customer content. This change does not
  measure what the file holds; it treats it as personal data and bounds it.
- A stanza inside `template.logrotate.pmss` instead of a new file: rejected. That
  file is installed as `pmss-update` and holds the logs PMSS code writes; the
  OpenVPN log is written by the daemon, and one file per log owner is how the
  wtmp, btmp and rsyslog policies already stand, so each policy and its test stay
  apart.
- `copytruncate` with the same history as the OS logs: chosen.

## Decision
`etc/seedbox/config/template.logrotate.openvpn` is installed to
`/etc/logrotate.d/openvpn` and verified with `cmp` by
`pmssLogrotatePoliciesInstall()`, like the other PMSS-owned policies, so it
reaches hosts through the normal update (ADR 0272). Its one stanza covers
`/var/log/openvpn/*.log`:

- `daily`, `rotate 35`: 35 daily generations, 30 days plus five days of slack, the
  shape ADR 0390 gives the OS logs. `notifempty` lets a quiet log keep its history.
- `maxsize 100M`: rotates a log over that size at the next logrotate run even when
  its interval has not passed. Under a daily timer it only matters if logrotate runs
  more often; it is kept as the splitter the sibling stanzas carry (ADR 0044).
- `copytruncate`: no signal to the daemon, no dropped sessions. OpenVPN appends, so
  after the truncation its writes land at the start of the same file. The rotated
  copy takes the live log's mode, which OpenVPN sets to 0600.
- `compress`, `delaycompress`: as the sibling stanzas; the newest rotation stays
  readable as plain text.
- `missingok`: a host that never ran OpenVPN has no `/var/log/openvpn` content and
  gets no logrotate error.

The stanza has no user-switch line: the package ships the directory empty and no
PMSS code but the server template names the path, so nothing here makes the
directory writable by a group. Emergency cleanup (`safeRootCleanup.php`) is
unchanged.

## Consequences
- Positive: the log is bounded at 35 daily generations and gzip'd after the newest;
  the rotated copies are no more readable than the live log; the daemon is never
  restarted by rotation. The retention is shorter than today's, which has no end.
- Negative: `copytruncate` copies the live file before truncating it, so the first
  rotation of an already large log needs free space about equal to that file, and
  lines written between the copy and the truncation are lost (the same trade the
  `/var/log/pmss` stanzas take). With `delaycompress` generation 1 stays plain for a
  day. A restart loop still writes what it writes: rotation bounds the history, not
  the rate.
- A host's existing log is not trimmed in place: its first rotation after the update
  moves it whole into generation 1. A host that already carries its own
  `/etc/logrotate.d/openvpn` has that file replaced at the update, like the wtmp
  and btmp files.
- If a shorter window is judged enough for the personal data the log may hold,
  `rotate` is the one number to lower.

## References
- ADR 0044 (observability retention, `maxsize` as splitter), 0272 (changes reach a
  server only through update), 0357 (security logs, the open OpenVPN row), 0390 (OS
  logs kept 35 days).
- OpenVPN 2.6.14 `src/openvpn/error.c` (`redirect_stdout_stderr`) and
  `doc/man-sections/signals.rst`; Debian `openvpn` packaging `debian/dirs`.
- Tests: `OpenvpnLogRotationTest` (runs logrotate on the shipped template),
  `PmssLogrotatePolicyTest` (the update installs and verifies the policy).
