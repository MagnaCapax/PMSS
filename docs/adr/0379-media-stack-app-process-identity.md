# ADR 0379: Stop media-stack app processes by identity, not by command-line text

Date: 2026-12-14
Category: security

## Status
Proposed

## Context

Before an install, rerun, Secure action or uninstall, `install-media-stack.sh`
stops the account's old app processes so it can replace their directories. It
chose them with `pgrep -f -u <account> -- <name>`, a substring test on the whole
command line, and sent `SIGKILL` to every match except the tmux server and its
own ancestors. An editor on `~/.config/autobrr/config.toml`, a `tail` of an app
log or a separately installed copy of an app was killed too (issue #1324). The
two earlier over-matches (the tmux server, the installer's own argv) were closed
by exclusions, not by narrowing the match. ADR 0094 settled the same question
for tmux sessions and has no clause for processes.

## Options Considered

- Keep the substring test with entry-file names (`Radarr.dll`, `SABnzbd.py`):
  still text; a copy in another directory and an editor on the entry file match.
- Match `/proc/<pid>/exe` alone: the .NET apps share one `dotnet` binary and
  SABnzbd and Cloudplow run the system `python3`, so the executable cannot tell
  the apps apart.
- Stop only processes in verified tmux sessions: misses alias starts and
  processes whose session is gone.
- Identity from `/proc`: selected.

## Decision

A process of the account, in the installer's mount namespace, is the
installer's copy of an app when either:

- its resolved executable is inside that app's managed directory under
  `~/.bin`, or
- its executable is the app's interpreter (`dotnet`, `python3`) and its first
  argument, resolved against the process's own working directory, is the app's
  managed entry file.

A trailing ` (deleted)` is ignored on both links, because a rerun removes the
directory before it stops the old process. Anything else is left running.

## Consequences

- An editor, a log tail, a launcher shell, the tmux server and a copy installed
  elsewhere are no longer stopped; the tmux and ancestor exclusions are gone
  because the identity test cannot select them.
- A copy the customer started separately keeps running through uninstall, so
  the uninstall notice tells them to stop it before removing its data folder.
- An app started with an interpreter option before the entry file (for example
  `python3 -u SABnzbd.py`) is not recognised; the installer and its aliases
  never start apps that way.

## References

- Issue #1324
- ADR 0094: media-stack tmux session identity
- `etc/skel/www/scriptsIncAppProcess.php` (`pmssCustomerNativePidsRead`): the
  same mount-namespace and deleted-link handling for native client binaries
