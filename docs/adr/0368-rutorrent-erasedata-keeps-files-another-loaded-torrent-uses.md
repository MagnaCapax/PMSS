# ADR 0368: ruTorrent erasedata keeps files another loaded torrent still uses

Date: 2026-12-06
Category: data

## Status
Accepted

## Context
rTorrent accepts two torrents that point at the same save path, which is how a
cross-seed is usually added. "Remove and delete data" queues a list of the
erased torrent's files, and the account's cleanup worker
(`etc/skel/www/rutorrent/plugins/erasedata/update.php`) unlinks every verified
line of it without asking whether another loaded torrent still reads those
files. The other torrent then fails its next hash check and the data is gone
(#1265). The list reader added for #1262 decides whether a list may be acted on
at all; it cannot know about other torrents.

## Options Considered
- Compare the listed paths with the other torrents' frozen paths as strings, as
  the issue body suggested: misses a symlinked twin, and a stopped or closed
  twin has no readable path to compare. Rejected in the #1265 verdict.
- Port upstream ruTorrent's queue and collector: the collector takes only the
  list format upstream's writer produces, not the `.list` files this plugin's
  writer produces. Rejected; only upstream's matching semantics are reused.
- A guard in this tree's own worker that asks rTorrent which loaded downloads
  use the listed files, claims files by inode, and keeps on every doubt; chosen.

## Decision
After the list reader has verified a list, the worker asks rTorrent once per pass
for every loaded download (hash, directory, file count, size), including stopped
and closed ones. It compares file sizes first, asks for paths only for files
whose size equals a listed file's (256 per request), and keeps a listed file
when another download reaches the same inode. A separately named hard link can
still be removed; the other torrent keeps its own name.

Every doubt keeps the list in place and ends the pass: an unanswered, faulted or
malformed reply, a size inventory that does not match the loaded downloads, a
name rTorrent's answer cannot round-trip, and a relative or empty download
directory for a download whose files must be read.
Nothing in the plugin expires a list into deletion. A list the reader refuses is
still retired as before and needs no answer from rTorrent. A file that cannot be
unlinked is counted on the list's outcome line and does not keep the list, as
before. A list whose hash is loaded again is withdrawn and its data is kept.

A forced directory delete (server setting `enableForceDeletion`, off by default)
falls back to the listed files when anything was kept or a loaded download's
directory lies at or below the base, and the recursive delete never follows a
symlink.

The matcher is a separate plugin file, `shared.php`, delivered between
`listGuard.php` and `update.php` through the skeleton manifest (ADR 0244, ADR
0207 for accounts that cannot take the update directly). One outcome line per
list goes to the account's own `~/.rutorrent.errors.log`; a list that stays
queued is reported when its state first appears or changes, not on every
15-second pass.

## Consequences
- A cross-seed on the same save path keeps its files when its twin is removed
  with data; plain Remove is unchanged.
- While rTorrent does not answer, removal with data waits: files and list stay,
  and the next pass tries again. A list that stays undecidable (for example a
  loaded torrent that has a file with a quote or ampersand in its name and a
  matching size but is missing on disk) holds back the later lists of that
  account until it resolves. The direction is deliberate: deleting on doubt is
  the loss this ADR exists to prevent.
- A kept file stays after the other torrent is later removed; the list is
  already retired.
- The size prefilter compares a listed file's size on disk with the other
  download's declared size, so a twin that is still downloading into a file that
  is not fully allocated is not recognised. An rTorrent that answers with an
  empty library while it is still loading its session is indistinguishable from
  an empty one. Both leave today's behaviour in place for that case, no worse.
- Delivery order matters: `update.php` requires `shared.php`. An account that
  received the worker but not the matcher runs nothing and deletes nothing.
- Hermetic fixtures cover the matcher and the worker journeys against a scripted
  rTorrent. Live runs on rTorrent 0.9.8 and 0.16 belong on the testing machine.

## Security review
The worker runs as the account and exits when started as root. Its only new
external calls are fixed read-only metadata requests to the account's own
rTorrent socket; no credential, listener or public name is added. Torrent file
names reach the worker only through the verified list and rTorrent's answer; they
are used to read metadata, never to build a command. Log lines carry the list's
basename and counts, not paths. The log path is pinned to the account's home.

## References
- [ADR 0016](0016-customer-php-tree-separation-from-operator-scripts.md).
- [ADR 0041](0041-user-web-root-managed-vs-customer-owned-boundary-and-recovery-convergence.md).
- [ADR 0207](0207-accounts-that-cannot-take-a-managed-file-update-receive-it-through-the-root-stage.md).
- [ADR 0244](0244-skeleton-delivery-maintenance-boundaries.md).
- [ADR 0363](0363-rutorrent-fixed-trusted-delete-action.md).
