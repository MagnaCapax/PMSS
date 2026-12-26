# ADR 0408: The home walk leaves OpenClaw's private cache alone and restores its SQLite staging folders to 0700

Date: 2026-12-26
Category: security

## Status
Accepted. Follows the pruning of `~/.local` and the strip-only `~/.config` of
[ADR 0208](0208-config-tree-modes-are-strip-only.md); the walk's command, filesystem bound and account execution stay as
[ADR 0281](0281-account-permission-convergence-boundaries.md) and
[ADR 0282](0282-account-permission-walk-filesystem-boundaries.md) record them.

## Context

Every account permission pass sets each folder of the home to `0750`, except `~/.local`, `~/.config` and folders the account
does not own. OpenClaw keeps SQLite staging folders at `~/.cache/openclaw/sqlite-<hash>`, creates them `0700` and refuses to use
one that has any group or other bit: in OpenClaw 2026.11.10, `dist/infra/sqlite-readonly-sqlite-private-directory-*.mjs` takes
the `lstat` of the staging (namespace) folder and throws `SQLite snapshot namespace must be a private user-owned directory`
when it is not a directory, is not owned by the process user, or has `mode & 0o77` set. That file does not test the parent
folders. (Read from the published package on 2026-12-26; how deep the staging folders sit below the cache folder and how
long they live was not read from the package, only observed at `~/.cache/openclaw/sqlite-<hash>` on one install.) After five
failed checks its watchdog writes `gave_up` and nothing retries. Seen on one install after the 2026-12-23 update: the staging folder read `750`, four starts a
minute apart each logged the error, and OpenClaw started once the folder was moved aside and recreated at `700`. How many
accounts carry the folder at `750` is not counted. Because the pass runs on every update, boot sweep, rebuild and new account, a
folder repaired by hand is set back to `0750` by the next pass.

## Options Considered

- Prune `~/.cache/openclaw` only: new passes stop breaking the folder, but every account that already holds a `0750` staging
  folder stays broken until someone repairs it by hand.
- Repair the staging folders only: the walk would still set them to `0750` first and the repair would undo it on every pass,
  with a window in between in which OpenClaw can start and fail.
- Make the whole of `~/.cache` strip-only like `~/.config`: widens a fix for one application into every cache.
- A row `~/.cache/openclaw/sqlite-*` in the mode policy of `permissionsPolicy.php`, applied by `pmssUserPermissionsModeApply()`:
  it reuses the existing applier, but that applier changes whatever the glob matches whatever its type (a regular file named
  `sqlite-*` would gain the owner execute bit) and a glob reaches one level only. The repair command here selects directories.
- Prune `~/.cache/openclaw` and restore its `sqlite-*` folders to `0700` in the same pass (chosen).

## Decision

The home directory walk prunes `~/.cache/openclaw` as it prunes `~/.local` and `~/.config`: nothing under it is changed by the
walk, and the folder keeps the mode OpenClaw gave it. Right after the walk, `pmssUserPermissionsConverge()` runs one more
command for the account: when `~/.cache/openclaw` is a directory, every directory below it that the account owns and whose name
starts with `sqlite-` and whose mode is not exactly `0700` is set to `0700`. Files, links, folders with any other name and
folders the account does not own are left alone. A home without OpenClaw has no such directory and the command ends at its first
test without output. Both commands run as the account through `pmssUserPermissionsAccountRun()`, and the cache path is built
from the validated account name, never read from an account-owned file.

## Consequences

- A pass leaves `~/.cache/openclaw/sqlite-*` at `0700`, so a start after an update no longer fails on it. Accounts already at
  `0750` are repaired by their next pass; an account whose OpenClaw has already given up needs its own restart as before.
- Folders under `~/.cache/openclaw` that are not `sqlite-*` keep whatever mode OpenClaw or the account gave them, including a
  mode wider than `0750`. That is the price of leaving the application's own state to the application (CWE-732, low): the
  account's group is its own private group (ADR 0208) and the home itself is not world-searchable.
- The staging folders are matched by name at any depth below the cache folder, because the application's layout is not
  documented to us. A folder named `sqlite-*` that is not OpenClaw's gets `0700` too, which only narrows access.
- The walk costs one more `find` that starts at the cache folder, bounded to the home filesystem like the others.
- Follow-up: if OpenClaw needs another private folder, add it here as a prune with its own repair, not as a wider pattern.

## Security review

The repair is a chmod inside an account-controlled tree, so it runs as the account (ADR 0121), never as root: a link the account
puts at `~/.cache/openclaw` or at a staging name grants nothing (CWE-59, CWE-367). `find` does not follow links, `-type d` skips a
link that names a staging folder, and the account's own chmod can only change objects it owns. The tests run both commands in
disposable homes with a link at the cache folder and at a staging name, and the targets keep their mode. No credential, secret
mode, owner, listener or public name changes (ADR 0150). References for the weakness classes involved:
[CWE-59](https://cwe.mitre.org/data/definitions/59.html), [CWE-367](https://cwe.mitre.org/data/definitions/367.html),
[CWE-732](https://cwe.mitre.org/data/definitions/732.html).

## References
- [PMSS#1473](https://github.com/MagnaCapax/PMSS/issues/1473) (the report and the suggested fix)
- [ADR 0121](0121-root-operations-and-account-controlled-objects.md) (root acts on root-owned objects only)
- [ADR 0344](0344-sticky-account-home-permission-policy.md) (the earlier OpenClaw permission mismatch, #1322)
