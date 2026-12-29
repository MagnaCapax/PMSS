# ADR 0412: userTransfer --update pulls again in place into an account in use

Date: 2026-12-29
Category: data

## Status
Accepted (maintainer decision, 2026-12-29). Amends ADR 0214 (a third opt-in past its two refusals) and ADR 0411 (the
refusal texts and the passes of a run that is not a resume). `--into` and `--force` keep their rules.
ADR 0414 removes `--into`; `--update` and `--force` retain their rules and remain mutually exclusive.

## Context
The maintainer's rule for a move is one direct copy: `scripts/util/userTransfer.php` run in screen or tmux on the
target, into the home itself. No side copies, no recovery folders, no hand-made steps.

ADR 0411 made the rerun of an unfinished move finish it in place. A move that completed but came up short (the target
filled during the copy, or files were missing when the account went live) still had no such route. Its rerun meets
ADR 0214's completed-transfer refusal, and both refusal texts, that one and the first-run newer-target refusal, said
"use --into for recovery or --force to overwrite". Operators and automation followed the text: `--into` put the
missing data into side folders beside the live home, the layout the maintainer rules out. `--force` is no in-place
answer either: it replaces every differing target file, including what the customer changed on the target since the
move.

A completed source is an account that already runs on the target. What the rerun must do is pull what the source has
and the target lacks into the home root, keep everything the target holds that is newer, delete nothing, and leave the
running services alone.

## Options considered
- Treat a rerun of a completed source as a resume, with no flag. A rerun weeks later would copy back every file the
  customer deleted on the target since the move; ADR 0214's refusal guards exactly that, and turning it off by default
  removes a guard. ADR 0411's resume also hands the source's volatile state over in its final pass, which would replace
  a live account's state with older copies. Rejected.
- Keep `--into` and `--force` as the only routes. They are the side folder and the overwrite. Rejected.
- An explicit flag for a pull into an account in use: rsync `--update` on every pass, nothing handed over. Chosen.

## Decision
- **`--update`** (a bare flag, like `--force`; named after the rsync option it adds, as `--bwlimit` is, ADR 0225) runs
  past the completed-transfer refusal and the newer-target check. Combined with `--force` or `--into` it is refused
  before network access.
- **Every pass keeps newer target files.** The main pass and the final pass both add rsync `--update`: a target file
  whose mtime is newer than the source's copy is kept, every other file is copied from the source into the home root,
  and no `--delete` is used. The final pass differs from ADR 0411's resume on purpose: here the target's service state
  is the customer's live state, not a freshly restarted empty one.
- **Nothing is handed over.** As with `--into`, the account already runs on this server: no Eternals hold on either
  side, no Docker stop or start, no source Eternals switch-off, and the Pikkumies checkout set-aside of #1400 does not
  run (the live checkout stays; its newer files are kept). Post-transfer setup runs as after a move, because the pulled
  files land in the live home (session path rewrites, permissions, client restarts, the advisory completeness check).
- **No start record.** An `--update` run never writes `userTransferStarted`. A later run without the flag would
  otherwise be a resume whose restore pass copies the source's version over every live file untouched since that start,
  newer or not. An `--update` run that dies is finished by running the same `--update` command again.
- **An unfinished move refuses `--update`.** For a source key with a start record and no completion record the source
  is still the live account (ADR 0411), so keeping the target's state would be wrong. The run is refused before network
  access, and the text names the in-place route: the same command without `--update` resumes the move. The flag is
  refused rather than silently dropped, so a run never does less than its flags say.
- **Completion** is recorded on success as for any in-place run, so a later plain rerun is refused as completed.
- **Refusal texts** name `--update` as the in-place route and never `--into`. The completed refusal: "rerun with
  --update (keeps newer target files, deletes nothing); --force overwrites them". The newer-target refusal names both
  in-place routes with the case each fits: `--update` for an account already in use on the target, `--force` for a new
  account that holds only its provisioning files.

## Consequences
- A completed move that came up short is finished by one `userTransfer.php ... --update` run in the home root.
- A file the customer deleted on the target is copied again when the source still has it, in every pass: data, and
  also an rTorrent session entry, which comes back as a torrent on the client's next start. Nothing is lost; the
  customer may delete it again.
- A target file older than the source's copy is replaced, also when the customer changed it on the target but kept an
  old mtime (a copy with preserved times). This is rsync `--update`'s rule, as on ADR 0411's resume.
- On a new account (a first move onto a freshly provisioned target), `--update` would keep the provisioning copies and
  the freshly started service state over the customer's, and would hand nothing over; `--force` remains the route
  there, as the newer-target refusal says.
- A target with no room still fails the pass; a failed `--update` run takes no hold and leaves the live account as it
  was, with the earlier completion record in place.
- Hermetic coverage: the flag's parsing and conflicts, both refusals and their texts, the skipped scans, real rsync
  between temp trees with both pass builders, the start-record rules, the refusal on an unfinished move, and the
  skipped hand-over and set-aside.

## References
- ADR 0214: user transfer refuses completed or newer targets.
- ADR 0411: userTransfer resumes an unfinished move in place.
- ADR 0225: optional rsync bandwidth cap. ADR 0092: inode-safe account data movers.
- Issue #1235 (newer-target check on fresh targets), #1400 (Pikkumies checkout set-aside).
