# ADR 0415: userTransfer grants the target account the subordinate IDs the source holds

Date: 2026-12-29
Category: security

## Status
Accepted (implements issue 1502). Extends ADR 0095, which maps source subordinate ranges onto the target
account's own allocation, and ADR 0092, which keeps the receiver inside the target account's IDs.

## Context
`userTransfer` pairs every subordinate ID range of the source account with the target account's ranges
(`pmssUserTransferIdMap()`), so that rootless container files keep their relative owners. The target account is created
by the normal account creation, which gives it one range of `SUB_UID_COUNT` IDs (65536). A source account that holds
more than one range needs more IDs than that. The pairing then refuses with
`Target subordinate ID allocation is too small`, after the target account exists and before the first pass copies
anything. A relaunch repeats the refusal, because nothing in `scripts/` adds a range to an
existing account: `scripts/lib/user/subordinateIds.php` only reads them.

`usermod --add-subuids` and `--add-subgids` take an explicit span. This change does not rely on them to refuse a span
that another owner already holds: a shared range lets one account own another account's files, so PMSS makes that
check itself, before and after the write, and it is the part of this change that matters.

## Options considered
- Relax `pmssUserTransferIdMap()` so surplus source ranges map to nothing or to the primary ID. Files owned by those IDs
  would receive the wrong owner or none, and the contract says unmappable ownership fails the transfer. Rejected.
- Raise `SUB_UID_COUNT` for new accounts. It leaves existing targets unchanged, changes the allocation of every account,
  and does not fit a source with an arbitrary number of ranges. Rejected.
- Refuse earlier, on the source's ranges alone. It reports the problem sooner and moves nothing. Rejected as the fix, kept
  as a possible follow-up for tools that start a move.
- Give the target the shortfall before building the map, from a span no other owner holds. Chosen.

## Decision
- `pmssUserTransferReceiverConfig()` calls `pmssSubordinateIdsEnsureTotal()` for the UID and the GID kind before
  `pmssUserTransferIdMap()`, with the sum of the source's range counts. The function adds only the difference between
  that total and what the account already holds, so a rerun or a resume adds nothing.
- The span is the first free one at or above 100000 that overlaps no range of any owner in `/etc/subuid` or `/etc/subgid`
  (read through `pmssSubordinateIdEntries()`, owners by name or by numeric ID) and not the account's own primary ID, and
  that ends at or below 4294967295, the bound the source identity parser already uses. A file that cannot be read, or
  holds any line that does not parse, refuses the grant. No span that fits refuses it.
- The grant is written with `usermod --add-subuids` or `--add-subgids` through `runStep()` and logged with its span. The
  files are never edited by hand.
- The files are read again afterwards. If another owner's range overlaps the new span (another account created between the
  read and the write), the span is revoked with `usermod --del-subuids` or `--del-subgids` and the transfer fails before
  anything is copied. The same revoke follows a grant that cannot be seen in the file. A revoke that itself fails is
  said so in the error and the log, with the `usermod` call that removes the span, because the overlap then stays.
- `pmssUserTransferIdMap()` is unchanged: its too-small and overlap refusals remain the second fence behind the grant.
- The amount is bounded by the source parser: at most 16 ranges per kind of at most 1048576 IDs each.

## Consequences
- A source account with several subordinate ranges moves onto a fresh target account, and a relaunch converges.
- The receiver now writes `/etc/subuid` and `/etc/subgid` as root, through `usermod`. Its reach is one account and a
  span no other owner holds. The span is chosen from a read of the files and written afterwards; the re-read after the
  write covers an account created, or another grant made, in between: the grant that overlaps is revoked and its
  transfer stops, to be relaunched.
- A move that fails after the grant leaves the account with the larger allocation. Only that account owns it, and a
  resume finds it already in place.
- Follow-up: a check on the source's range count before a move is started, in the tools that start moves, would report a
  refusal earlier. It is not part of this change.

## References
- Issue 1502; ADR 0092 and ADR 0095.
- `usermod(8)` and `subuid(5)` of shadow.
- CWE-269 (improper privilege management) and CWE-284 (improper access control): the weakness classes a range shared
  between two accounts falls under.
