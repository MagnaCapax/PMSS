# ADR 0377: The rTorrent executor sets its own open-file soft limit

Date: 2026-12-13
Category: architecture

## Status
Proposed

## Context

Issue #1358 reports executor-launched clients inheriting a soft open-file limit
of 1024, while the shipped rc budgets 5000 files, 2000 sockets and 16 HTTP
handles. Raising the limit before startup to 65535 restored the observed clients.

The 0.9.8-family failure mechanism is proven from upstream source: libtorrent
0.13.8's `DhtServer::start()` catches a failed datagram `socket()` allocation
and calls `SocketFd::close()` on fd -1; that throws an internal error and
rTorrent 0.9.8 returns -1 (exit 255). This establishes a failure path, not an
EMFILE trace of the reported silent SCGI socket. The reported 0.16.25 startup
abort is observed, with its cause untraced; it is not attributed to that path.

The 0.9.8 poll manager sizes its table from `sysconf(_SC_OPEN_MAX)` at startup.
libtorrent 0.13.8 indexes that table by descriptor without bounds checks in
`event_mask()` and `set_event_mask()`. Raising a running client's limit could
therefore let descriptors exceed its allocated table.

## Options Considered

- Lower the rc budgets: would restrict existing workloads instead of supplying
  the process limit the shipped defaults need.
- Change host/PAM/systemd limits: broader scope; the executor can repair its
  inherited soft limit after every launcher layer has run.
- Raise the executor's own soft limit before launching children: chosen.

## Decision

One function in `etc/skel/.rtorrentExecute.php`, called once after acquiring the
executor lock, raises the soft limit to `min(hard, 65535)`. It preserves the hard
limit and already-higher or unlimited soft limits. There is no new config key or
opt-in marker. The reviewed target 65535 is the value observed working on both
client families. Each owning executor logs one outcome line with the resulting
soft and hard values; unavailable reads are marked unknown. Missing POSIX
functions, read failure or setter failure leave limits untouched and supervision
continues. Setter warnings are not suppressed; duplicate executors exit before
the call and retain their existing single log line.

The raise must precede child exec so the poll table and inherited limit agree.
A running client is never raised with `prlimit`. Existing accounts receive the
updated executor through normal skeleton delivery and handover after their
client exits; no restart is forced. The host layer, other launchers, diagnostics
fields and session-reset ordering remain outside this decision (see ADR 0146
for the existing launch/fallback behavior).

## Consequences

At 65535 the 0.9.8-family poll table costs about 1 MiB per client. Each account's
first client start under the raised limit loads its full saved session and
re-checks torrents with missing or resized files; rollout is per account.
The rc budgets still govern actual handle use. A lower inherited hard limit
remains authoritative and may still prevent the full shipped budget from fitting.

Hermetic tests cover native child inheritance from soft 1024, a lower hard limit,
higher/unlimited soft limits, unlimited hard limits, missing functions, setter
and read failures, unsuppressed warnings, placement after the lock, and the rc
budget premise. They run only on a testing machine. Acceptance on a test account
with more than 1000 open files checks the next client's limits, the outcome log
and SCGI responsiveness; that live check has not been run on the devbox.

## References

- [Issue #1358 and its owner review](https://github.com/MagnaCapax/PMSS/issues/1358)
- [rTorrent 0.9.8 poll sizing](https://github.com/rakshasa/rtorrent/blob/v0.9.8/src/core/poll_manager.cc)
- [libtorrent 0.13.8 epoll table](https://github.com/rakshasa/libtorrent/blob/v0.13.8/src/torrent/poll_epoll.cc)
- [libtorrent 0.13.8 DHT startup](https://github.com/rakshasa/libtorrent/blob/v0.13.8/src/dht/dht_server.cc)
- [libtorrent 0.13.8 socket close](https://github.com/rakshasa/libtorrent/blob/v0.13.8/src/net/socket_fd.cc)
- [rTorrent 0.9.8 exception exit](https://github.com/rakshasa/rtorrent/blob/v0.9.8/src/main.cc)
- [ADR 0146](0146-rtorrent-store-default-and-fast-exit-fallback.md)
