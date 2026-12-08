# ADR 0370: FORWARD policy defaults to DROP; VPN overlays reach only the uplink

Date: 2026-12-08
Category: architecture

## Status
Accepted

## Context
The filter table declared `FORWARD ACCEPT`. The rule list dropped only `tun+` to
`tun+` and `wg0` to `wg0`, and its OpenVPN accept (`-A FORWARD -i tun+ -j ACCEPT`)
named no output interface. OpenVPN-to-WireGuard and WireGuard-to-OpenVPN matched
no rule, so the ACCEPT policy forwarded them. The comment above the list says an
overlay peer reaches the uplink and nothing else; the rules were broader than that
sentence (#1099).

## Options Considered
- Keep `FORWARD ACCEPT` and add drops: every unlisted path stays open.
- Default-deny `INPUT` as well: needs a full allowlist (SSH, panel, inbound
  torrent ports); a wrong default locks hosts out. Out of scope; `INPUT` is unchanged.
- `FORWARD DROP`, scope the OpenVPN accept to the uplink, drop every overlay
  pairing explicitly (chosen).

## Decision
- The atomic restore declares `:FORWARD DROP` (`networkIptablesRuleSetsApply()`
  in `restoreRules.php`); the fallback path sets `-P FORWARD DROP` after its rules.
  The OUTPUT-only `--noflush` transaction declares no policy and is unchanged.
- `-i tun+ -o <uplink>` replaces the unscoped `tun+` accept; the `RELATED,ESTABLISHED`
  twin of that accept is removed as redundant. The return rules and the `wg+` accept
  are unchanged.
- `tun+`/`wg+` pairings in both directions are dropped before any accept, so a
  later policy revert cannot reopen the path.

## Consequences
The accepts for VPN egress and return traffic stay for both overlay types. Overlay
traffic to anything but the uplink, and between overlays, is refused. The change
applies on each host's next network setup run, so it ships through the paced update.
Rollback: revert this change. Not decided here: dropping overlay traffic toward
private ranges reachable through the uplink; that needs a check against real host
profiles first.
