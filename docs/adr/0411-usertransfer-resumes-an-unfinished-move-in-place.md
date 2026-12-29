# ADR 0411: userTransfer resumes an unfinished move in place

Date: 2026-12-28
Category: data

## Status
Accepted (maintainer decision, 2026-12-28). Amends ADR 0214 for one case: a rerun of a move that started and did
not finish. The completed-transfer refusal, the first-run newer-target check, `--force` and `--into` keep ADR 0214's
rules. ADR 0412 adds `--update` for a pull into an account in use, and its refusal texts replace the ones that
recommended `--into`.
ADR 0414 removes `--into` and the recovery branch that removed a start record; unfinished moves still resume in place.

## Context
A move is one direct copy: `scripts/util/userTransfer.php` run in screen or tmux on the target. When it dies part way
(the target reboots, the screen is killed), the maintainer's rule is that running the same command again finishes it.
No side copies, no recovery folders, no hand-made steps.

ADR 0214's newer-target check compares the newest regular-file time of the whole source and target homes. After a
started move dies, the target account's own services and PMSS rewrite files in the home (start-up and status files,
service state), so the target is always newer and the rerun is refused. The two ways past it were both wrong for an
unfinished move: `--force` replaces every differing target file, including what the customer changed on the target
after the move began, and also drops the completed-transfer refusal; `--into` leaves the customer's data split
between the home and a side folder. Issue #1235 reports the same check misfiring on files the transfer does not own;
its investigation names the resume of an interrupted copy as one of its cases.

ADR 0214 rejected rsync `--update` for every run because it "resurrects removed files and mixes two histories". That
still holds for a first run onto an account with its own history. On a resume there is one history (this move) and a
known start time, which makes a narrower use safe.

## Options considered
- Plain rerun (`--force` semantics): replaces target files the customer changed after the start. Rejected.
- `--update` on every pass: keeps the target's freshly restarted service state over the customer's real state in
  the final pass (below). Rejected.
- Narrow the newer-target scan to the paths the passes write (#1235): still refuses a resume, because the target's
  own services write inside carried paths. Not this decision; #1235 stays open for first migrations.
- Record the start of a move and resume it with `--update` on the main pass, restoring untouched provisioning files
  first. Chosen.

## Decision
- **Start record.** An in-place run (not `--into`, not a dry run) writes `userTransferStarted["<lowercase source
  host>/<source account>"]` in the canonical root-owned `UserConfigStore` payload of the local account, the store
  that already holds `userTransferCompleted`. The value is the target's wall-clock time as a decimal string with
  microseconds. It is written after the newer-target check passed and before the first write into the home (the
  Pikkumies set-aside and the first pass). A later run never moves it: the start of the move is the first run's start.
  A failed write, or a malformed map, refuses the transfer. Nothing under `/home` decides any of this.
- **Resume.** A run without `--into` or `--force` whose source key has a start record and no completion record is a
  resume. It skips the newer-target check (logging the start time), and its main pass adds rsync `--update`: a target
  file whose mtime is newer than the source's copy is kept, everything else is copied as on a first run.
- **The final pass is unchanged.** It carries `session`, `.local`, `www/public`, `www/rutorrent/share`,
  `.lighttpd/custom*`, `.mcxPikkumies/pikkumies/local` and `.hermes`: the source's volatile service state, which an
  uninterrupted first run also overwrites at its end. After a target reboot the target's own services rewrite exactly
  these paths (rootless Docker engine databases under `.local/share/docker`, the Pikkumies local runtime state and
  cache, qBittorrent state, rtorrent session caches). With `--update` there the target's freshly started, empty state
  would win over the customer's.
- **Untouched provisioning files take the source version.** When the first run died before it replaced the target's
  provisioning copies of files the main pass carries (`/etc/skel` copies such as `.profile` or `.rtorrent.rc.custom`,
  files written at account creation such as `.iopsLimit`), those copies can be newer than the customer's older,
  customised versions, and `--update` alone would keep the defaults. Before the first `--update` pass a resume runs one
  restore pass: as the account, through the same receiver as every pass, `find -P <home>/ -xdev -type f ! -newerct
  @<start>` lists the regular files whose inode change time is not later than the start. ctime is the discriminator on
  purpose: any write, rename, chmod or chown after the start (by the customer, a service, or the first run's own rsync,
  which writes a new inode) moves ctime past the start, and no unprivileged call can set it back. The list is written
  root-side in the private scratch directory and filtered in PHP: every path with an ancestor the main pass excludes
  (including the target-owned home files of #1350 and `*.pmss-tmp-*`) or under a final-pass tree is dropped. The
  remaining paths are copied without `--update`, with the main pass's options, excludes and receiver plus `--from0
  --files-from=- --ignore-missing-args`; the root launcher opens the list as the account rsync's standard input, so it
  never sits in a path the account can write or read. A path the source lacks is skipped, never deleted. A failed scan or
  a restore pass that does not complete refuses the run before the `--update` passes. Paths are never logged.
- **Completion** removes the source key's start record in the same store write that records the completion. A
  completed source still refuses a rerun without `--force`.
- **Another source.** A start record for a different source key does not make a run a resume: it is a first run and
  gets the newer-target check.
- **Recovery.** `--into` copies exactly as before. It also removes its source key's start record before its first
  pass: a recovery means the account went live on the target with the old data added beside it, and a later in-place
  rerun of the old command must be judged as a first run (and refused by the newer-target check), never resumed over
  the live account's final-pass state.
- **`--force`** copies exactly as before (no `--update`, no newer-target check, completion refusal bypassed) and records
  the start like any in-place run, so a later non-forced rerun after a failed forced run is a resume.
- Dry runs read the records, write nothing and log whether the run would resume.

## Consequences
- An unfinished move is finished by running the same command again; it no longer needs `--force` or `--into`.
- A file the customer deleted on the target after the start is copied again (no `--delete` is ever used). Nothing is
  lost; the customer may delete it again.
- A final-pass file the customer changed on the target before the move finished is replaced by the source's on a name
  collision, exactly as an uninterrupted first run does. Until the move completes the source is the customer's live
  account.
- A main-pass file a target service rewrote after the start (status files, port markers) keeps the target's version.
  A provisioning output written after the start by a background installer is kept when it is newer than the source's.
- A target symlink that differs from the source's is replaced on a resume; rsync `--update` does not apply to
  symlinks.
- The restore list is a snapshot: a listed file the customer edits on the target between the scan and the restore
  pass (seconds, usually) is replaced by the source's version.
- A resume adds one physical home walk on the target (the newer-target check's two walks are skipped) and one rsync
  over the restored paths, usually a handful of files.
- The first-migration refusal reported in #1235 is unchanged.
- Hermetic coverage: real rsync between temp trees with the pass options production builds, the real restore scan
  against files whose ctime falls before and after a recorded start, the filter's exclusions, the store record life
  cycle, the order of the start record against the newer-target check, and the restore pass's failure handling.

## References
- ADR 0214: user transfer refuses completed or newer targets.
- ADR 0041: managed vs customer-owned paths in the account web root.
- ADR 0092: inode-safe account data movers. ADR 0095: transfer rsync in account user namespaces.
- ADR 0127: user transfer recursion stays on one filesystem.
- Issue #1235 (newer-target check on fresh targets and resumes), #1350 (target-owned home files), #1400 (Pikkumies
  checkout set-aside).
