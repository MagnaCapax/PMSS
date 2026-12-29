# ADR 0414: userTransfer --into is removed

Date: 2026-12-29
Category: data

## Status
Accepted (maintainer decision, 2026-12-29). Removes `--into` and its receiver from ADR 0092, its guard exemptions in
ADR 0214 and its start-record removal in ADR 0411. ADR 0411's resume and ADR 0412's `--update` retain their rules.

## Context
`--into` copied source data into a side folder of the target home. Its `--ignore-existing` and `--compare-dest`
options avoided some duplicate files, but still left customer data split between the live home and a recovery
folder. It added a receiver, skipped post-transfer setup and hand-over, and removed unfinished-move evidence.
The maintainer's rulings (2026-12-28 and 2026-12-29), in substance:

- A move is one direct copy with `scripts/util/userTransfer.php`, run in screen or tmux: no copies, no recovered
  folders, no hand-made steps.
- Copying a recovered folder back into the home root afterwards is not a repair either; only `userTransfer.php`
  runs for this.
- The side-folder route is to stop completely, and its removal is to be documented.

ADR 0411 already finishes an unfinished move by rerunning the same command in place. ADR 0412 provides an explicit
`--update` pull into an account already in use on this server. Neither case needs a side folder.

## Options considered
- Keep or hide `--into`: preserves a route that splits the customer's data. Rejected.
- Silently treat `--into` as an in-place copy: changes where an old command writes without the caller's knowledge.
  Rejected.
- Remove the option and its code, refusing old invocations with the in-place routes. Chosen.
- Move, merge, rename or delete folders made by earlier runs: those folders are customer data. Rejected.

## Decision
- **Refuse before I/O.** `--into DIR`, `--into=DIR` and bare `--into`, also with `--update` or `--force`, fail with
  exit code 1 before other option or positional validation and before network access. The message is:
  "--into has been removed; rerun the same command without --into to resume an unfinished move in place (ADR 0411),
  or add --update for an account already in use on this server (ADR 0412)".
- **Remove the path.** Help and parsed configurations carry no `into` option or key. Remove its name validator,
  destination receiver, rsync destination/options and conditional branches in setup, hand-over and transfer records.
  Every pass targets the home root through the existing account-mapped namespace receiver.
- **Keep the in-place routes.** `--update`, `--force`, unfinished-move resumes, other options and the other refusal
  texts retain their behavior. The `--update` conflict message names only `--force`.
- **Leave customer data alone.** No cleanup, relocation or discovery of folders created by earlier `--into` runs is
  added. They stay exactly where they are.

## Consequences
- A caller passing the removed flag gets a failing exit and must choose the appropriate in-place command.
- Finish an unfinished move by rerunning the same `userTransfer.php` command without the removed option and its
  value (ADR 0411). For an account already in use on this server, run it with `--update` (ADR 0412). Run the single
  command in screen or tmux; no side copies or folder-recovery steps are part of the transfer.
- Existing recovery folders remain customer data; this removal neither consumes nor changes them.
- The receiver's account mappings, mount isolation, credential isolation and other safety checks remain intact.
- Hermetic coverage checks parser failures and messages, refusal before home/network work, configurations without
  `into`, and both pass builders and receiver without the removed options or wrapper. Fixture stubs follow the
  hand-over helper's move to `execution.php`. Execution stays on the testing machine; devbox checks PHP syntax only.

## References
- ADR 0092: inode-safe account data movers.
- ADR 0214: user transfer refuses completed or newer targets.
- ADR 0411: userTransfer resumes an unfinished move in place.
- ADR 0412: userTransfer --update pulls again in place into an account in use.
