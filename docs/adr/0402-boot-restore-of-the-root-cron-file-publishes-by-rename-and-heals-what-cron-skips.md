# ADR 0402: Boot restore of the root cron file publishes by rename and heals what cron skips

Date: 2026-12-25
Category: architecture

## Status
Proposed

## Context
`/etc/cron.d/pmss` carries every root job, including the `@reboot` network setup
(firewall rules and traffic shaping). An interrupted update can leave the file
missing or half written. Debian cron reads `/etc/cron.d` once at start for its
`@reboot` pass, so a file unlinked and recreated while cron starts can be skipped
(`LSTAT FAILED`) and none of those jobs run for that boot (#1180). The old
`rc.local` line unlinked and recreated the file on every boot, and the cron
drop-in only restored a missing one. Debian cron also ignores a file that is not owned
by root, is group or other writable, or has a second hard link (`database.c`
in cron 3.0pl1 for Debian 10, 11 and 12), so a file with the right content can
still be dead.

## Options Considered
- Keep the direct `install` at boot: it leaves the race open.
- Always publish by rename: no race, but every boot and every cron start replaces
  a file that is already good.
- Compare content only before publishing: leaves a good-looking file that cron
  skips in place, which the old unconditional install used to repair at boot.
- Publish by rename only when the content differs or cron would skip the file:
  chosen.

## Decision
`template.rc.local` and the `cron.service` drop-in (`ExecStartPre`) install the
template to a hidden temporary name in `/etc/cron.d` and `mv -f` it over
`pmss`. They do nothing when the update hold marker exists (#1185), when the
template is missing, or when the installed file equals the template, is owned
by the running user (root), is a regular file with one link and has mode 0644.
Debian cron ignores names that start with a dot, so the temporary file is never
read, and each writer uses its own temporary name. A failed copy leaves the
installed file as it was. The drop-in command carries no dollar or percent sign,
because systemd expands both in `ExecStartPre`.

## Consequences
A cron start now also replaces an installed crontab that differs from the
template, where it used to restore only a missing one. A rename gives the new file
its own inode, so a second link to the old file is left with the old content.
A failed publish is silent in `rc.local` and visible in the unit status for the
drop-in. `/etc/cron.d` is root-owned, so the fixed temporary names add no link
or temporary-file exposure for accounts.

## References
- [Issue #1180](https://github.com/MagnaCapax/PMSS/issues/1180) and [#1185](https://github.com/MagnaCapax/PMSS/issues/1185).
- [Debian cron database.c, 3.0pl1-162](https://sources.debian.org/data/main/c/cron/3.0pl1-162/database.c).
- `docs/cron.md`, root cron startup behaviour.
