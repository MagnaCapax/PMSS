# ADR 0418: agentDiagnostics --support, a names-free view for one account

Date: 2026-12-30
Category: security

## Status
Accepted

## Context
`agentDiagnostics.php --user` is what a support investigation reads for one account. It carried every account name
on the server (`users`, `resources`, `traffic`), the account's full process command lines (`user_processes`, which
name the customer's files), and probes that name a sampled account. A support investigation needs none of that: it
needs states, sizes, counts and versions. It also lacked facts the common cases turn on (locked or expired login,
listening ports, a running account transfer, descriptor use against the limit, a silent control socket).

## Options Considered
- Change what `--user` returns - rejected: the default output is a contract that existing automation parses.
- Filter only on the consumer side - rejected on its own: the names would still be collected and sent for every
  support read, and every consumer would have to repeat the filter. Consumers still filter, for older hosts.
- A `--support` view plus two additive sections - accepted.

## Decision
- `--support` drops `motd`, `storage.fstab`, `users.consistency`, `users.integrity`, `user_processes`, `user_disk`
  (the quota already gives the size) and `user_identity`; limits `df` to PMSS mounts; reduces `users` to a count and
  `resources`/`traffic` to the asked account's own row; removes the sampled account and the biggest-process names;
  keeps only numbers and booleans of `user_settings`.
- `host_support` (both views): /home mounted and read-only, listeners on 21/22/80/443, whether `nginx -t` passes (exit status only), failed unit count, reboot
  required, running transfers and update, VPN unit states.
- `account_support` (with `--user`, both views): login state, home and panel files (presence only), failed SSH/FTP
  login counts over 24 h, running transfer, processes per fixed program label, rtorrent descriptor use and whether
  its control socket answers, whether its lighttpd config passes `lighttpd -t` run as the account, user manager
  state, ruTorrent HTTP code.
- A tenant-owned path is only connected to as the tenant (`su`), never as root.

## Consequences
- Positive: a support read cannot learn another account's name or a file name from this view.
- Negative: the default view runs a few more bounded probes.
- A host without this version ignores `--support` and returns the full payload, so a consumer must keep filtering.

## References
ADR 0193 (diagnostics layout), ADR 0356 (account integrity).
