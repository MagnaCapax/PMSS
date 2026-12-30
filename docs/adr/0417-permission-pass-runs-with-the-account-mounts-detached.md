# ADR 0417: The permission pass runs with the account's own mounts detached in a private namespace

Date: 2026-12-30
Category: security

## Status
Accepted. Closes the case [ADR 0282](0282-account-permission-walk-filesystem-boundaries.md) left open; its walks,
flags, predicates and error rules are unchanged.

## Context
FUSE lets only the mounting account in unless the mount has `allow_other`, so root's `find` in `userPermissions.php`
exits 1 on such a mount below a home. After a web-root restore that status skips the account's whole environment
refresh. A mount whose daemon stopped answering makes the same stat wait without end (issue #1268).

ADR 0282 rejected pruning mountinfo paths for lack of evidence. Tested on 2026-12-30 with a real `fuse.rclone` mount
without `allow_other` (findutils 4.9.0, kernel 6.1.0-50): `find HOME -xdev -ignore_readdir_race -path MOUNT -prune -o ...`
as root still prints `Permission denied` and exits 1. `find` stats the entry before any test runs. The same walk in a
mount namespace where the mount is detached exits 0, and the account still reads its mount outside.

## Options Considered
- Prune the mount points by path: does not work, see above.
- Prune the parent folder of each mount: works, but skips ordinary account files beside the mount.
- Ignore exit 1, or filter the error text: hides real repair failures; ADR 0282 rules it out.
- Detach the mounts on the host for the pass: takes the account's service down.
- Run the pass in its own mount namespace with the mounts detached there (chosen).

## Decision
When mountinfo lists a mount strictly below the home, `userPermissions.php` runs itself again under
`unshare --mount --propagation slave`, after `pathSafety/mountsDetach.sh` (ADR 0320) has lazily detached those mounts in
that namespace without a stat. This happens before the per-account lock, which the inner pass takes. The inner pass
does everything: the ownership record of ADR 0359, the root walks and the walks run as the account.

Propagation is slave, not private: an unmount on the host still reaches the namespace, so a long pass never keeps a
mount alive that its owner took down. Nothing done inside reaches the host.

If the namespace cannot be prepared, the pass runs in place as before and the account log says so. A home without
mounts takes the old path unchanged.

## Consequences
- An account with its own mounts gets a complete pass, and its environment refresh is no longer skipped for them.
- The walks no longer wait on a dead FUSE daemon that was mounted before the pass started.
- The folder under a mount point is repaired like any other folder of the home.
- Any mount below the home is detached for the pass, a same-device bind mount included; `-xdev` alone walked that one.
- A mount made while the pass runs propagates in and can still fail the walk, as today.
- Entries that vanish during a walk (the third failure in #1268) are not addressed here.

## Security review
The mount names are chosen by the account. The helper takes them from mountinfo as literal arguments and selects strict
descendants of the home. An account that swaps a parent folder for a link during the detach can only detach something
inside the pass's own namespace. That could still matter there: `/run` holds the per-account lock and `/proc` the
opened-file checks. So the launcher compares the mounts outside the home before and after the detach, and on any
difference falls back to the pass in place. An unrelated mount or unmount on the host in that moment causes the same
fallback, which is logged and harmless. No credentials, ports, web endpoints or modes change, and no
new privilege is used: the pass already ran as root.
