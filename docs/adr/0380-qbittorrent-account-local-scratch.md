# ADR 0380: qBittorrent uses account-local scratch space

Date: 2026-12-15
Category: architecture

## Status
Proposed

## Context
Without TMPDIR, qBittorrent uses the shared `/tmp/.qBittorrent` directory.
The first account to create that private directory prevents other accounts
from saving torrents through the WebUI. Removing it merely changes which
account owns the next instance. PMSS already provisions `~/.tmp` per account.

## Options Considered
- Clean the shared directory: the next creator reintroduces the conflict.
- Export TMPDIR for every service: changes unrelated application behavior.
- Set TMPDIR only at qBittorrent starts: chosen; covers system and selected builds.

## Decision
All PMSS qBittorrent starts use `TMPDIR=~/.tmp`. Before settings restoration,
the guarded launcher and the watchdog's stopped account preparation reject
symlinks, non-directories and unwritable paths, creating a missing directory
as the account with mode 0700. Failure writes a notice without a persistent
refusal marker. The watchdog also logs the preparation failure with `~/.tmp`
in its diagnostic, covering both launch branches retained by ADR 0182.
The operator watchdog creates missing scratch through `pmssAccountPathRun()`
using the already-dropped effective account, retaining ADR 0121's ownership and
path checks without adding account-path ratchet baseline debt.

The legacy watchdog shell prepares and exports TMPDIR in its fallback branch.
The legacy panel closure validates the directory and sets TMPDIR independently
so mixed delivery remains safe. PHP launches refuse a failed environment
assignment and restore the exact previous environment in `finally`.
The panel propagates an explicit false from its legacy start as HTTP 409.
No new customer helper dependency or operator-tree include is introduced.

## Consequences
Running clients adopt the directory at their next start. Scratch writes count
against the account quota; a bad path prevents startup until repaired.
Existing shared temporary files and unrelated services are untouched.
Delivery uses the normal PMSS update only (ADR 0272).

Changed-file PHP syntax checks run on the devbox. Hermetic regressions run on
the testing VM/CI. Acceptance there must exercise two accounts with another
account owning the shared directory, verify TMPDIR in the client environment,
and compare WebUI Create Torrent before/after on the system and a selected 5.x
build where the feature is available. That host acceptance has not run here.

## References
- Issue #1339 and its approved review verdict.
- [ADR 0182: qBittorrent guarded starts](0182-qbittorrent-webui-migration-version.md)
- [ADR 0272: Normal update delivery](0272-pmss-changes-reach-a-server-only-through-update.md)
- [Service contracts](../contracts.md)
