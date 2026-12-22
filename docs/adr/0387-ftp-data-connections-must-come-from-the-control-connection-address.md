# ADR 0387: FTP data connections must come from the control connection's address

Date: 2026-12-22
Category: architecture

## Status
Accepted

## Context
`etc/seedbox/config/template.proftpd` set `AllowForeignAddress on`, which lets
ProFTPD accept a PORT or EPRT command naming an address other than the client's
own, and a data connection from an address other than the control connection's.
That is what server-to-server (FXP) transfers need. The directive lives only in
the template: `scripts/util/ftpConfig.php` substitutes `%SERVERNAME%` and the TLS
block and adds no address directive. The operator decided on 2026-12-22 to
disable FXP.

## Options Considered
- Keep `on`: preserves FXP.
- `<Class>` rules that exclude the host's own addresses and loopback: keeps FXP
  for outside peers, but adds class syntax that the oldest ProFTPD build on the
  fleet (Debian 10) was not checked against.
- `AllowForeignAddress off`: one directive, ProFTPD's own default, no new syntax.
  Chosen.

## Decision
The template sets `AllowForeignAddress off`. `ProftpdTemplateTest` pins exactly
one uncommented directive with the value `off` and checks that `ftpConfig.php`
adds no competing one.

## Consequences
- FXP (a client directing two servers to transfer between themselves) is no
  longer available. Ordinary transfers, where the client itself opens the data
  connection, are unchanged.
- The setting reaches a host with its next `update.php` run, which renders the
  template, validates it with `proftpd -t` and restarts ProFTPD; an invalid
  render leaves the running daemon untouched.
- Public text that describes FXP as enabled needs correcting once hosts have the
  new template.

## References
- ADR 0036: PMSS-owned config files are generated from a template.
