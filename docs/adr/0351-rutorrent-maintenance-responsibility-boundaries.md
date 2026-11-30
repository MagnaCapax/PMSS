# ADR 0351: ruTorrent maintenance responsibility boundaries

Date: 2026-11-30
Category: architecture

## Status
Proposed

## Context
The account-maintenance module combines account execution and skeleton staging,
plugin/theme repairs, whole-tree replacement and compatibility edits in 298 lines.
Three factories only supply fixed edits to one compatibility pass. Four temporary
patch fragments and two default-then-overwritten share-restore variables add state
without introducing independent policy. The RPC catalog already has its own
responsibility boundaries and snapshot (ADR 0196).

## Options Considered
- Move functions alone: improves file boundaries but retains the extra factories
  and temporary state.
- Introduce a generic migration engine: adds a second orchestration concept and
  risks changing per-patch write order and failure handling.
- Separate existing responsibilities and keep fixed edits at their sole consumer.

## Decision
Keep `users/rutorrent.php` as the existing include. Load four definition-only
modules: account execution/staging, plugin/theme assets, tree upgrades and
compatibility edits. Preserve the environment handler APIs and their order.
Place the three locally consumed fixed patch lists directly in the ordered pass;
retain the separately used JSON patch API and the unchanged RPC catalog.
Store patch fragments directly in their triples and select the share description
and command at dispatch instead of assigning and overwriting two variables.

## Consequences
Four responsibility modules replace the monolith. Three factories, four named
patch fragments and two overwritten share variables disappear: nine removed
concepts against four added module boundaries, net -5. Runtime files shrink from
298 to 269 lines, including headers and blank lines; all are below 150 lines.
There is one patch delivery path and one upgrade dispatch. No alternate engine
or implementation remains.

`RutorrentPatchDeliveryCharacterizationTest` locks complete writer requests,
per-patch boundaries and exception/error interruption. The RPC sentinel retains
the existing catalog snapshot as the authority for RPC bytes.
`RutorrentUpgradeCharacterizationTest` locks command/output bytes, both share
modes, all four skip conditions and mutation failure cutoffs. Existing source
assertions follow the relocated implementations; reviewed command fingerprints
remain unchanged. Tests run on the testing VM; devbox checks changed PHP syntax.

## Security review
The review consulted [upstream security releases](https://github.com/Novik/ruTorrent/releases)
and the [upstream symlink-containment repair](https://github.com/Novik/ruTorrent/commit/2059ff12464b2ce14fd0f53df8d6b19fb6b8a5eb)
associated with CVE-2026-121546. The relevant attack surfaces are account-controlled
paths and RPC commands that can act as the daemon account. Compromise can expose
that account's files and services; root-side path traversal would cross tenant
boundaries. Existing identity, resolved-root, staged-directory, ownership/mode,
no-follow read and durable-share checks remain in their original order.

This change stores no primary or service credentials, changes no secret modes or
redaction, and adds no endpoint, listener or public name. Configuration restoration
still copies the account's existing file through account execution. The existing
RPC catalog, trust arguments, command quoting and vendor trees remain unchanged.

## References
- ADR 0041: durable web-root state.
- ADR 0196: RPC compatibility catalog boundaries.
- `docs/contracts.md`: user environment handlers and ruTorrent maintenance.
