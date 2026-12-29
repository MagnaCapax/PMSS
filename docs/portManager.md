# Port Management Utility

The `portManager.php` script is used to manage HTTP server port assignments for user services.

```
Usage: portManager.php [view|assign|release] USER [SERVICE]
```

- **view** – show the assigned port
- **assign** – allocate a free port (if none assigned)
- **release** – free the port assignment

Port information is stored under `/etc/seedbox/runtime/ports` using files named `SERVICE-USER`.
New assignments choose from one shared namespace across all managed services, so
rclone, qBittorrent, Deluge Web, lighttpd, the native per-user media-stack apps,
and future services do not receive the same loopback port. The allocator also
treats legacy rTorrent reservation files under `/var/lib/pmss/ports` as used
slots and rejects candidates already bound on loopback or any IPv4 interface.
Assignments are guarded by a shared lock to avoid concurrent collisions and
mirrored to the shared user logs when available.

The shared kernel bind probe requires a live stream and native `true` from its
close operation for each address. Malformed or retired handles and failed close
acknowledgements return the existing unavailable `false` result before another
address is probed. Successful probes retain loopback-before-wildcard order,
port ranges and socket flags; operation exceptions still propagate unchanged.
`NetworkPortProbeTest` covers these boundaries with memory streams and intercepted
socket creation. Test execution stays on the testing machine; devbox verification
uses changed-file PHP syntax checks only.

Library allocation and preference reconciliation retain different transaction
sequences. `pmssPortManagerAssignServicePort()` returns a valid existing
assignment before scanning reservations, even if a different preferred port was
supplied. `pmssPortManagerRequestServicePort()` first calls that allocator, then
takes a second transaction for a different, in-range preference and re-reads the
assignment under that lock. A reserved or unavailable preferred port retains the
current assignment; an incomplete reservation scan or failed replacement write
returns null. The current assignment is never released before replacement.

CLI reporting also has distinct lock boundaries: assignment prints and audits
after its transaction returns, while release reports inside the locked callback.
Read-only view reports malformed stored ports without the mutation failure audit.
These are behavior boundaries for future consolidation, alongside the shared
transaction and reservation traversal described in [ADR 0183](adr/0183-service-port-assignment-transaction-boundary.md).

Assignment path guards, context resolution and persistence remain in `state.php`;
`assignment.php` owns the locked transaction and release. This restores their
placement before commit `391afb747`: combining them made the account-path scan's
file-wide dataflow confuse a reservation context's `dir` field with an account
home. Helper bodies, runtime behavior, scan rules and baseline remain unchanged.

The 2026-12-18 architectural simplification survey rechecked this subsystem
alongside older resource/traffic processing, cgroup CLI planning, host-statistics
parsing, storage reporting and diagnostic collection modules. The allocator
already shares its mutation lifetime and reservation traversal; folding preference
reconciliation into initial allocation would need to preserve the two transactions
and their intermediate persisted assignment. A single-lock replacement is not a
behavior-preserving internal simplification. No substantial safe net-negative arc
was established within 20 files/2,000 changed lines, so the safety-uncertainty stop
applied. Cumulative runtime LOC delta: 0; concepts delta: 0. No runtime change or
new behavior lock was added; the simplification objective remains unmet. This
record is documentation-only; test execution remains on the testing VM/CI.

The customer-run `install-media-stack.sh` cannot access this root-owned store.
Root-side lighttpd convergence therefore reserves SABnzbd, Radarr, Prowlarr,
Sonarr, Autobrr, Jellyfin, and OpenClaw ports and publishes user-readable
`~/.media-stack-port-APP` markers. Existing in-range app ports are adopted when
they are not listening or already reserved; otherwise the next media-stack
installer run converges its app and proxy to a fresh managed port.
OpenClaw has no lighttpd proxy. Its separate opt-in installer binds the reserved
port on loopback and requires a gateway token.
Pikkumies account UI origins use fixed HTTPS ports 844, 845 and 846 rather
than allocator slots. The enabled nginx route checks that its port is not
owned by another listener. Port A has a generated lighttpd Unix-socket proxy.
An opt-in vanilla Hermes account reserves a `media-stack-hermes` loopback
backend port, published to `~/.media-stack-port-hermes`; its generated port-C
route uses 846. On a host with the Pikkumies marker, port B separately reserves
`media-stack-pikkumies-hermes` and publishes
`~/.media-stack-port-pikkumies-hermes`. Its generated route uses 845 and opens
only through the account-owned Hermes login gate.
Invalid usernames and service names are rejected before any reservation path is built.
Persisted assignment files must contain a numeric TCP port; malformed existing
assignments are treated as errors for that user, while malformed sibling files
are ignored during free-port selection.
Tests may override the reservation directory with `PMSS_PORT_MANAGER_DIR` and the
legacy rTorrent reservation scan root with `PMSS_PORT_MANAGER_LEGACY_DIR`.

Example:

```
/scripts/util/portManager.php assign alice lighttpd
/scripts/util/portManager.php view alice lighttpd
/scripts/util/portManager.php release alice lighttpd
```
