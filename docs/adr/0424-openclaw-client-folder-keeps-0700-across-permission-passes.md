# ADR 0424: Keep OpenClaw's client credential folder at 0700 across permission passes

Date: 2027-01-02
Category: security

## Status
Proposed

## Context

The home directory mode walk sets account-owned folders to `0750`. OpenClaw creates
`~/.openclaw/client` with `0700` and checks it before every command its agent runs: in
OpenClaw 2026.12.27 `openClientCredentialCustodySteps` takes the `lstat` of the folder
and throws `Client credential directory is unsafe.` when it is not a directory, has
another owner, or has `mode & 0o77` set. After a permission pass the folder is `0750`.
The agent still chats, but each command it tries fails. Seen on a test server on
2027-01-02: an account whose folder a PMSS update had set to `0750` logged the error
twelve times during one request. The pass runs on every update, boot sweep, rebuild
and new account.

## Options Considered

- Prune the folder alone: prevents new drift but leaves every updated account broken.
- Restore its mode alone: opens the folder during every walk until the restore, and a
  command started in that window fails.
- Prune all of `~/.openclaw`: exempts folders OpenClaw accepts at `0750` from the
  policy. Its other private folders (`state`, `agents/*/agent`) were `0700` again after
  a pass, set by OpenClaw itself.
- Prune the exact folder and restore it through the mode policy (chosen).

## Decision

The home mode walk prunes `~/.openclaw/client`. A literal, non-recursive `0700` mode row
in `permissionsPolicy.php` restores an existing folder, as
[ADR 0420](0420-rclone-socket-folder-keeps-0700-across-permission-passes-and-starts.md)
does for the rclone socket folder. This is the follow-up
[ADR 0408](0408-the-home-walk-leaves-openclaws-private-cache-and-restores-its-sqlite-staging-folders-to-0700.md)
names for another private OpenClaw folder.

## Consequences

Accounts at `0750` are repaired by their next permission pass. A missing folder is not
created. Folders inside it keep the mode OpenClaw gave them. A later OpenClaw release
that checks another folder needs its own row.

An account can hold a newer `install-openclaw` than its server's PMSS. So the installer
also keeps both paths right as the account: each call, its check every minute included,
sets `~/.openclaw/client` to `0700` and adds the sticky bit of
[ADR 0344](0344-sticky-account-home-permission-policy.md) to a group-writable home. On a
current server it finds nothing to do.

## Security review

The change narrows access. It runs as the account through the existing applier, which
rejects links in the path, so a link planted there grants nothing (CWE-59, CWE-367). No
credential is read, and no owner, listener or public name changes.

## References
- [PMSS#1378](https://github.com/MagnaCapax/PMSS/issues/1378) (the OpenClaw start failure whose test run showed this)
