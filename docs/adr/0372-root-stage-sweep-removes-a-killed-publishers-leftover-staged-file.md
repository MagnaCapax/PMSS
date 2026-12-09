# ADR 0372: Root-stage sweep removes a killed publisher's leftover staged file

Date: 2026-12-09
Category: security

## Status

Accepted

## Context

`pmssRootStageFileWrite()` stages each managed file in `<home root>/.pmss-root-stage-<hex>`
(root, 0700, beside the account homes, never inside one) and publishes it with a pinned
`mv -T`; its `finally` removes the file and the directory. PHP runs no `finally` when the
process is killed (SIGTERM or SIGKILL at shutdown, an OOM kill, a power cut), so a writer
killed after it created `file` leaves the stage and the file behind.

`pmssRootStageSweep()` removed only empty stage directories, so such a stage was never
reclaimed. One production host held 17 of them, every one created one to seven minutes before
a recorded boot, each a root 0700 directory with one root-owned regular file of 0 to 1132 bytes.
The directories also show up as unowned home directories in the account-home ownership scan
(ADR 0359), which raises false orphan-home rows.

## Options Considered

- Prevent the leak in the writer (signal handlers, an anonymous temporary file): PHP has no
  `O_TMPFILE`, a handler cannot catch SIGKILL or a power cut, so a sweep is needed regardless.
- Remove every aged stage directory with a recursive delete: rejected, it deletes shapes the
  writer never creates and widens the root-run delete beyond what the defect needs.
- Remove an aged stage whose only entry is the writer's own file: chosen.

## Decision

The sweep also reclaims a stage directory that passes the existing guards (the home root is a
root-owned directory with no group or other write bit; the entry is a directory with lstat mode
exactly 040700 and uid 0; its mtime is older than 3600 s) and whose only entry is a file named
`file` that lstat shows is a regular file with one link, owned by uid 0, last modified more than
3600 s ago. It unlinks that one name and, only when the unlink succeeded, removes the directory.
Every other shape (an extra entry, another name, a symlink, a directory, a second hard link, a
non-root owner, a fresh file, a wrong directory mode or owner) is kept. Each removal writes one
`error_log` line with the stage name and the file size, so a recurring leak stays visible.

Trust boundary, stated against the rule that root acts only on root-owned objects: every
directory on the path is root-owned and not writable by any account (the home root is checked
by the sweep itself and kept at mode 0751 by `update-step2.php`; the stage is a private root
directory), so no account can create, rename, replace or link anything there, and the by-path
`unlink` has no replaceable component. The step is not recursive, reads nothing from the file,
and `unlink`/`rmdir` never follow a final symlink. PHP has no `unlinkat`, which is why the
boundary, not a descriptor, carries the guarantee; a change that makes the home root or a stage
writable by an account voids it.

A live writer is never older than the 3600 s threshold in practice (the publish step is a
single rename). A writer stalled past it would find its staged file gone and its publish would
fail with the destination untouched, the same outcome as any other failed publish.

## Consequences

- Positive: leaked stage directories are reclaimed by the next sweep (the first root-stage write
  of any root process, as the update and the cgroup cron perform) once they are an hour old; the false
  orphan-home rows disappear; the removed bytes are the failed attempt's staged copy, which the
  writer's own `finally` deletes on every other failure.
- Negative: one more root-run delete in `rootStage.php`; the account-path ratchet baseline
  carries one reviewed row for it.
- Follow-ups: a leak that survives this sweep means a stage shape this ADR keeps; the log line
  and the ownership scan make it visible.

## References

- ADR 0207 (root stage fallback), ADR 0142 (shared writer acts on the opened inode), ADR 0359
  (account-home ownership scan)
