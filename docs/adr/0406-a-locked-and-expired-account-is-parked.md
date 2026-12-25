# ADR 0406: A locked and expired account is parked

Date: 2026-12-25
Category: architecture

## Status
Accepted. Adds a third condition to the parked predicate of [ADR 0131](0131-moved-state-for-a-migrated-accounts-old-copy.md)
(`pmssUserServicesParked()`, shared by the watchdogs). `userMoved.php`, `suspend.php` and `unsuspend.php` are not changed.

## Context

`pmssUserServicesParked()` answered true for an unavailable web root (`www-disabled` present or `www` missing) and for a stored
`movedUntil`. An account whose login is locked and whose expiry has passed was not parked unless one of those held.

`suspend.php` locks the account (`usermod -L`), expires it (`usermod --expiredate 1`) and kills its processes before it swaps
the web root, and it exits 1 without the swap when the archive step is refused. The same state is left by a suspended account
whose `www` was restored by hand and by an old copy of a completed move that earlier tooling suspended. A search of `scripts/`,
`etc/` and `install.sh` finds four writers of lock or expiry: `suspend.php` (lock, expiry 1), `unsuspend.php` (unlock first,
then expiry ten years out), `systemUserCreate.php` (unlock, then 2100-01-01) and `terminateUser.php` (expiry 1, no lock). No
path leaves an account that should run locked and expired.

Every watchdog start is made as the account through `su`, and PAM refuses an expired account ("Your account has expired")
whatever the lock says. The start of such an account therefore fails on every pass. `checkRtorrent.php` counts the failures and,
from the third, sets `~/session` aside (`session.broken-*`) through its persistent-failure session reset (PMSS#1223);
`checkLighttpdInstances.php` starts and restarts the account's lighttpd; auth.log collects a failed `su` line per try. The
preflight of that reset runs file work through `runuser`, which skips the PAM account check (as `suspend.php` notes), so it does
not see the expiry.

## Options Considered

- The move tooling writes `movedUntil` for such an old copy: it would cover old copies only, leave suspended and
  half-suspended accounts uncovered, and add a marker for a state the account already shows.
- Classify the "account has expired" refusal in the start-failure path and stop counting it (the first option of PMSS#1223): it
  would stop the session reset only. The start attempts, failed `su` lines and web restarts would go on.
- Leave expired accounts out of `listUsers.php` (the wider option of PMSS#1376): about 30 scripts read that list, among them
  the quota, traffic-limit, cgroup, I/O limit, nginx configuration and terminate scripts, and each would lose the account.
- Treat an expired account as parked on the expiry alone: `terminateUser.php` sets the expiry first and the account is then
  being removed; the pair is the state `suspend.php` writes, and it is the narrower condition.

## Decision

`pmssUserShadowLockedAndExpired()` (`scripts/lib/user/shadow.php`) reads the account's record in `/etc/shadow` and answers true
when the hash field starts with `!` and the expiry field is a day number of one to seven digits that is before today (days since
1970-01-01, UTC). A missing, unreadable or short record, a linked shadow file, or an expiry that is empty or not a plain number
answers false, so the account is treated as active as before. It returns a bool only: the hash is neither returned nor logged.
`pmssUserServicesParked()` takes it as a third condition. Every consumer of the predicate follows (the rTorrent, lighttpd,
Transmission, rootless Docker and media-stack watchdogs, the tracker cleaner and the per-user media-stack path convergence).

## Consequences

- Such an account no longer costs a refused start, a failed `su` line and a session reset every few minutes, and its session
  folder is no longer set aside.
- The watchdogs treat it as they treat a suspended account: managed rTorrent and its executor are signalled, lighttpd and
  php-cgi are ended, rootless Docker is stopped, once per pass. An account that an operator locks and expires by hand gets the
  same treatment. `unsuspend.php` (unlock, then a far expiry) ends it.
- The state means only that no service of the account can be started. It does not make an old copy a kept state, and it does
  not change when an old copy is removed.
- One more read of `/etc/shadow` per call of the predicate, which each watchdog pass makes once or twice per account. Tested by
  `UserLockedExpiredParkedTest`.
