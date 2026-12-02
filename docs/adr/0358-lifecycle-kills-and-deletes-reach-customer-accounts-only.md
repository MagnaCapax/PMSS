# ADR 0358: Lifecycle kills and deletes reach customer accounts only

Date: 2026-12-02
Category: security

## Status

Accepted

## Context

`terminateUser.php`, `suspend.php`, `recreateUser.php` and the failed-provision cleanup reach an
account through `killall -u <name>`, `pkill -u <name>`, `userdel` and `usermod`. These tools take
any passwd name and resolve it to a uid themselves. The callers checked the shape of the name, and
`terminateUser.php` also its membership in the managed list, but nobody checked what the name
resolves to. The managed list takes every passwd user whose home starts with `/home/`, whatever
its uid (`listHomeDirectories()` skips root-owned homes, the passwd route did not). A second uid-0
passwd entry with a `/home/` home therefore passed every check, and `killall -9 -u` on it signals
each process of uid 0: root daemons and the calling script. The uid checks that did exist
(`commands.php`, uid below 1) ran while the step arrays were built, after the first kills.
`recreateUser.php` accepted any lowercase name with a passwd entry and ran `pkill -9 -u` right away.

## Options Considered

- Check the uid in each caller. Rejected: four spellings of one decision drift apart.
- Resolve the uid first and signal by uid (`pkill -U <uid>`). Rejected: uid 0 is signalled the same.
- Ask the per-account store or users database whether the name is a customer. Rejected: old accounts
  predate the store (`userFilesystem::listHomeUsers()` already carries that case), so it would
  refuse real customers.
- One shared decision from the passwd record the tools themselves use, asked before the first
  `usermod`, signal or `userdel`. Chosen.

## Decision

`scripts/lib/user/lifecycleSignalGuard.php`, loaded by `userLifecycle.php`, owns the decision.
`pmssUserLifecycleSignalRefusal($name, $allowMissing)` looks the name up with
`pmssUserAccountLookup()`, the lookup `killall` and `userdel` resolve through (and, when that does
not answer, the local passwd file, because an unanswered lookup is not proof of absence), and
refuses with a reason code unless the account has a uid at or above `PMSS_ACCOUNT_UID_FLOOR` (1000,
`UID_MIN` in `/etc/login.defs`, where `useradd` starts), a passwd home of `/home/<name>`, and a uid
that belongs to this name alone (`posix_getpwuid()` names it; `killall -u` signals every process of
the uid, so a second entry sharing it would take its owner's processes too). PM's own service
accounts under `/home` (the tenant listing's filter list, `userFilesystem::homeFilterList()`) are
refused by name. Reasons: `no_account`, `service_account`, `uid_out_of_range`, `home_mismatch` or
`uid_not_exclusive`. `pmssUserLifecycleRequireSignalSafe()` logs the refusal as `signal_guard`,
writes it to stderr and exits 1.

- `terminateUser.php` asks after its managed-list and passwd checks, before the confirmation prompt
  and the first `usermod`. A resume run (no passwd entry, uid proven from the leftover paths) passes
  `$allowMissing`; a name that does resolve must still pass.
- `suspend.php` asks right after it resolves the name, ahead of `usermod -L`, `usermod --expiredate`
  and both kills. `recreateUser.php` asks right after its passwd lookup, ahead of the runtime lock,
  the backup moves and `pkill -u`.
- The failed-provision cleanup passes `$allowMissing`: it also runs for an account `useradd` never
  finished, and a name that resolves to nothing signals nothing. A name that resolves must pass.
- `listPasswdUsers()` skips uid below the floor, and the `commands.php` step builders use the same
  constant instead of `uid < 1`.

The floor is not new. `userTransfer` (`localUserSafety.php`, `receiverNamespace.php`), `quotaApplyCli.php`,
the terminate resume proof, `cgroup/directFiles.php`, `userConfigRuntime.php`, `oomImmunity.php`
and `ioPriorityAccountDemote.php` already treat a uid below 1000 as no customer. This ADR names the
constant once and uses it where a kill or delete was missing it.

## Consequences

- Positive: a uid-0 alias or system uid is refused before any signal, `usermod` or `userdel`, and the
  refusal is one log line with a reason. One place holds the decision.
- Negative: an account with a uid below 1000, a passwd home other than `/home/<name>`, or a uid
  another passwd entry shares, can no longer be terminated, suspended or recreated by these scripts
  (and with a uid below 1000, `listPasswdUsers()` no longer lists it). Both are fail-safe and match what the other floor users above already do to such a name.
- Follow-ups: `PMSS_IO_PRIORITY_ACCOUNT_UID_FLOOR` is a second spelling of the floor and can move to
  the shared constant when that file is next touched, and `pmssUserQuotaApplyAccount()` spells the same
  uid and home test and can call the guard's decision. `watchdogProcess.php` signals by process name
  for managed-list users; it is covered by the narrower list. Names from `listHomeDirectories()` are
  still checked only for a passwd entry. `unsuspend.php` (`usermod -U`, `usermod --expiredate`) and
  `changePw.php` (`passwd`, `chpasswd`) also act on any passwd name; they do not signal or delete, so
  they are outside this decision.

## References

- GitHub issue #1347
- ADR 0187 (user lifecycle audit and service boundaries), ADR 0191 (termination cleanup helpers),
  ADR 0206 (termination resume)
