# ADR 0420: Keep the rclone socket folder at 0700 across permission passes and starts

Date: 2027-01-01
Category: security

## Status
Proposed

## Context

The home directory mode walk sets account-owned folders to `0750`. The rclone web UI
uses `~/.lighttpd/rclone/rc.sock`, and its route requires the socket's directory to be
account-owned with exactly `0700`. A permission pass broadens that directory and the
route falls back to the idle socket, returning 503 while rclone continues running.
The start command's `mkdir -p -m 0700` leaves an existing directory's mode unchanged.

## Options Considered

- Prune the folder alone: prevents new drift but does not repair affected accounts.
- Restore its mode alone: opens the folder during every walk until the restore.
- Prune all of `~/.lighttpd`: exempts unrelated folders from their existing policy.
- Prune the exact folder, restore it through the mode policy, and repair it at start
  (chosen). The start repair covers accounts whose update skips the permission pass.

## Decision

The home mode walk prunes only `~/.lighttpd/rclone`. A literal, non-recursive `0700`
mode row follows the `upload` row in `permissionsPolicy.php`. The existing applier
runs the change as the account, skips missing paths and rejects symlinked paths.
Unlike the OpenClaw glob rejected in [ADR 0408](0408-the-home-walk-leaves-openclaws-private-cache-and-restores-its-sqlite-staging-folders-to-0700.md),
this is one fixed directory name, with no wildcard matching files or nested folders.
The rclone socket start prefix adds `chmod 0700 -- <directory>` between `mkdir` and
socket removal. Both the panel and cron use this prefix as the account.

The route retains its exact `0700` requirement. No version, owner, path or listener
validation changes. Older rclone versions retain their loopback fallback.

## Consequences

- A completed permission pass restores affected existing folders to `0700`; it
  creates no folder for accounts without one. A later pass keeps the folder private.
- The next rclone start repairs an existing `0750` folder even when an update skipped
  the account. A start already suppressed by a running rclone is still suppressed.
- The cron start appends `cd ~; nohup ...`, so a failed preparation step does not
  guarantee that rclone will not start. The route still refuses a non-private folder.
- A completed update checks lighttpd after account maintenance; a separate permission
  pass relies on a later lighttpd check to refresh the route.
- Regression tests execute rendered commands in disposable homes, check sibling
  traversal, policy repair, missing paths, links, non-recursion and repeat preparation.
  Local verification is changed-file PHP syntax only; execution stays on the testing VM/CI.

## Security review

The rclone advisory for [CVE-2026-41176](https://github.com/rclone/rclone/security/advisories/GHSA-25qr-6mpr-f7qx)
describes RC authorization bypass without global HTTP authentication, with possible
configuration disclosure and command execution. PMSS retains `--rc-htpasswd` and the
private socket route; this permission fix is not an upstream CVE fix. Unauthorized RC
access could expose the account's data and configured remote credentials or run code
as that account. The change narrows directory access without adding a listener,
public name, port, certificate or endpoint.

The policy applier leaves links alone. The start's literal chmod can follow a link,
as documented by [GNU chmod](https://github.com/coreutils/coreutils/blob/master/man/chmod.x),
but it runs as the account: a substituted path grants no new privilege. Root does
not chmod an account-controlled target. Credential storage and primary/service
credential separation are unchanged; no credential values are read or added to logs.
Password-file mode and ownership policies remain unchanged.

## References

- [PMSS #1504](https://github.com/MagnaCapax/PMSS/issues/1504)
- [ADR 0281: Account permission convergence boundaries](0281-account-permission-convergence-boundaries.md)
- [ADR 0121: Root operations and account-controlled objects](0121-root-operations-and-account-controlled-objects.md)
