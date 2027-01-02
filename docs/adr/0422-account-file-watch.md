# ADR 0422: Account file watch counts opens per account and home owner

Date: 2027-01-02
Category: security

## Status

Accepted; ships switched off.

## Context

The nightly account-integrity report needs a bounded record of accounts opening
or holding files in home folders owned by another account. The kernel object
collects account IDs, home-folder inode numbers and owner IDs, counts, boot-relative times, PIDs and
process-name words. The node reader resolves current account names and maps
process words to the existing fixed diagnostic labels.

## Options Considered

- Read `/proc` every minute: repeated userspace traversal and account lookup.
- fanotify: a separate event reader and filesystem registration lifecycle.
- Audit rules: rule and log lifecycle alongside the existing report sources.
- Pinned BPF maps and a file iterator: one bounded reader using the committed
  object and existing loader, lock and managed-file writer (chosen).

## Decision

Ship a root command with two passes 30 seconds apart. Each pass refreshes the
home-root inode and device, reads the iterator, then reads pairs and counters.
Names are resolved when the pass runs, including subordinate IDs from subuid.
Rows merge by account name, home name, open/held and kind. A row is
`home-owner` when the folder is the account's own home under another owner ID,
by the folder's inode number. The newest 100 rows are retained, with a further byte bound of 32 KiB for the report reader.

Publish `/var/lib/pmss/file-watch/summary.json` as root:root, mode 0600, in a
0700 directory before deleting any collected map keys. Failed reads publish
`unavailable` and retain saved rows; failed publication leaves map rows for
the next pass. `--stop` holds the same lock, removes the pins and publishes
`off` while retaining rows. The nightly report carries the optional summary
as `file_watch` under schema 1.

No cron line and no updater call starts it, so it is off on every host. What
runs on a host is decided by the shipped cron table, not by a file on that
host (ADR 0272).

## Consequences

- Requires a kernel with BPF LSM and bpftool with autoattach support.
- About 0.1 to 0.2 microseconds per open was measured on one test machine;
  this measurement is specific to that machine.
- Root-only summaries and fixed program labels keep the output bounded.
- Names retained in history distinguish a reused ID after an account rename.
- A failed publish leaves counts available for retry. A subsequent failed key
  deletion fails the pass and can count those rows again on the next one.

## References

- [ADR 0272](0272-pmss-changes-reach-a-server-only-through-update.md)
- [Summary and report contracts](../contracts.md#account-integrity--scriptsutilaccountintegrityphp)
