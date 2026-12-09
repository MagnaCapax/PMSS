# ADR 0373: Swap headroom on top of the user.slice memory bound

Date: 2026-12-09
Category: architecture

## Status
Accepted. Supersedes the equal-limit decision of ADR 0298 (the memory+swap limit of
`user.slice` equal to its memory limit). The writer, the write ordering, the refusal to
lower below usage and the rollback of ADR 0298 stay. This ADR identifies
`/etc/seedbox/config/userSliceSwapPercent` as per-host configuration (ADR 0272).

## Context

Swap is not part of a server's RAM. The owner's design requirement for the swap limit (a
spoken instruction, 2026-11-20) is that swap sits on top of the RAM bound, capped by the swap
the system actually has, with room to burst, and that the rule is a setting under
`/etc/seedbox/config` that a single server can override. The same instruction says the swap is
divided up by allocated RAM. This ADR reads that as a per-account share of the swap (the
per-account default of the owner's 2026-11-02 ruling, PMSS#1137), which is not built here: at
the aggregate level one share covers all accounts. That reading is the author's.

ADR 0296 bounds the tenants' RAM with one `MemoryMax` on `user.slice`. ADR 0298 then set
`memory.memsw.limit_in_bytes` equal to that bound, so a runaway tenant is killed within
seconds. On cgroup v1 the memsw counter holds resident pages (page cache included) plus
swapped pages. With the limit equal to the bound, swapping a page out frees no room under
it: tenant demand above the bound can only be met by dropping page cache, however much
swap is free. The kernel's own documentation says it: when a cgroup hits
`memory.memsw.limit_in_bytes`, "it's useless to do swap-out in this cgroup", the cgroup's own
reclaim does not swap and "file caches are dropped" (cgroup-v1 memory documentation, 2.4.2). Reads of a sample of hosts on 2026-12-09 fit this. On a KVM guest whose
memory plus swap sat at the limit, `memory.memsw.failcnt` rose by 251,679 in a 10 s window
with `memory.failcnt` at 0, while the guest's swap was 54% free and its file refault rate
was 65 MB/s. ADR 0298 implemented "swap counts inside the bound", which is the opposite of
the requirement above: tenants had no swap to burst into.

## Options Considered

- Keep the equal limits (ADR 0298). Fastest kill, no usable swap for tenants; the harm
  above. Rejected.
- Memory plus swap limited to the bound plus all of the swap. Never binds: services outside
  `user.slice` keep part of the swap, so the tenants' memory plus swap tops out below the
  limit, the RAM limit binds with swap full and the guest thrashes before the kill. On a QA
  guest (2026-11-20) 2 of 7 runs at this value killed the runaway (after 104 and 135 s) and
  5 of 7 did not within 158 to 168 s.
- No memsw limit (unlimited). Kills only when swap runs out or reclaim gives up: 176, 218
  and 279 s on a QA guest (the ADR 0296-only control of ADR 0298). Rejected: "unlimited" is
  not a default.
- The bound plus a percentage of the system's swap, per-host configurable (chosen).
- A per-account memory+swap limit (PMSS#1137). A separate decision on a separate subject;
  not part of this ADR.
- cgroup v2 (`MemorySwapMax`). The fleet runs the v1 pin (ADR 0019) and v2 gets no new
  feature work. On v2 `memory.max` already excludes swap, so swap is on top of the RAM
  bound there without any rule.

## Decision

`scripts/cron/cgroupUserSliceMemswApply.php` (boot, every five minutes, once after the slice
step of `update.php`) writes

    memory.limit_in_bytes       = MemoryMax of user.slice          (ADR 0296, unchanged)
    memory.memsw.limit_in_bytes = MemoryMax + headroom
    headroom                    = floor_MiB(SwapTotal x percent / 100)

- `SwapTotal` is read from `/proc/meminfo`; no swap or an unreadable total means no headroom.
- `percent` is one whole number in `/etc/seedbox/config/userSliceSwapPercent`. A missing or
  blank file means **50**. `0` means no headroom (ADR 0298's equal limits). A value above
  100 means 100 and is logged. Anything else (sign, decimal, suffix, NUL, overflow, a file
  over 64 bytes, a link) means 50 and the log line says so without echoing the text.
- The limit is never above the bound plus the swap total and is never unlimited, except when
  `MemoryMax` itself is `infinity`, which is ADR 0298's rollback.
- The headroom is rounded down to whole MiB so the written value is page aligned and a
  rerun finds it unchanged. The existing ordering rule is generalised: memsw is written first
  when the current memory limit fits under the new memsw limit, memory first otherwise, so
  the kernel's rule (memory limit never above memsw limit) holds after every write. Moving
  a host from ADR 0298 to this rule is one raise of the memsw limit, which reclaims nothing.
- A lowering of the memsw limit below what the tenants hold as anonymous memory, shared
  memory and swap is still not written (ADR 0298).
- The percentage is read every run, so a changed file or swap size takes effect within five
  minutes without an update. Nothing writes the file; an update never creates or removes it.

**Why 50.** The requirement is that the cap is the swap the system has and that bursting is
allowed. A share of the swap, not all of it, because all of it never binds (above). The
default is a choice inside a measured band, not an optimum. On a QA guest (7940 MiB RAM,
975 MiB swap, cgroup v1, kernel 6.1; two tenants allocating about 350 MiB/s each, a third
holding 300 MiB, a root login probed every 2 s), with the share at 50% the later runaway was
killed within 17 to 112 s in all 9 runs (the 5 runs of the final design draft: 21, 23, 36, 66
and 112 s, with 17 of 105 root-login probes failed). Other shares: 47%, killed after 31, 51,
118 and 136 s (4 runs); 90%, killed after 17 and 31 s with one run not killed within 184 s;
100%, see above. Equal limits (ADR 0298) killed in 21 to 36 s on that guest with a different
harness (one leaking tenant, about 200 MiB/s), so the two sets are not directly comparable.
The 50% runs came from a build that also bounded each account's own memsw limit, which this
ADR does not ship. Shares below 47% were not measured. A later set of runs at the 50% share, with root
logins kept out of user.slice by a change that is not part of this ADR, killed the runaway after
16 to 79 s (10 runs, 7940 MiB guest) and 33 to 38 s (5 runs, 16 GiB guest), with 4 of 354 root
login probes failed.

**Per-host configuration (ADR 0272), and ADR 0233.** The file is a setting an administrator
chooses for one host, not a release switch: the code runs the default on every host that has
no file. ADR 0233 removed a host-local cgroup policy file so that no feature is switched on
or off host by host. This is a narrower thing, one integer whose right value depends on the
host's own swap (size and device), and the owner requires it to be overridable per server.
`cgroup.policy.php` stays shipped-only. ADR 0233's sentence "There is no per-host opt-out
from a cgroup default" does not hold for this one setting.

**Input handling.** The value written to sysfs is built from integers only: a percentage
parsed as unsigned decimal digits (0 to 100 after clamping), `SwapTotal` from a
regex-validated `/proc/meminfo` row, the bound from systemd. No text from the percentage
file reaches a path, a shell or a log. The write path is unchanged: a fixed file name and a
value matching `-1` or digits, through `timeout ... tee`.

## Consequences

- Tenants can hold the bound plus the headroom as memory plus swap. A working set above the
  bound no longer has to be met by evicting page cache while swap is free.
- A runaway tenant is killed after the bound plus the headroom, not the bound, so the kill
  comes later than under ADR 0298. The delay grows with the headroom and shrinks with the
  runaway's allocation rate. Hosts whose swap is large against their RAM have a large
  headroom at 50, and hosts whose swap is on rotational disks swap slowly. Neither was
  measured. The per-host value is the control: lower it, or write `0`.
- Hosts without swap, and hosts that write `0`, behave as under ADR 0298.
- Not measured: swap far larger than RAM (the tested headrooms were 7% to 15% of the RAM
  bound, on a guest with 975 MiB of swap; the swap size of the 16 GiB guest was not recorded;
  at 50% a host whose swap exceeds its RAM has a headroom close to the whole bound), swap on
  rotational disks, bare-metal hosts under tenant load, kernel 7.3.4, and whether the headroom
  removes the stall class discussed in #1384 (its cause is open). A rollout reads
  `memory.memsw.failcnt` as a rate over a window, with PSI and file refault, before and after,
  on hosts where memory plus swap sat at the limit.
- Delivery is `update.php` only (ADR 0272). The cron applies the new limit at its next tick
  after the update (at most five minutes).
- Rollback: write `0` to `/etc/seedbox/config/userSliceSwapPercent` for one host (the next
  tick returns it to ADR 0298's equal limits, or, while the tenants hold more than the bound
  in memory plus swap, the first tick after they fall below it: the lowering is refused and
  logged until then), or revert this change. The drop-in rollback of
  ADR 0298 (delete `15-pmss-aggregate.conf`, `daemon-reload`) still sets memsw to unlimited.
- Follow-up: the per-account memory+swap limit (#1137) and the stall question (#1384) stay
  separate.

## References
- [Aggregate memory bound on the shared user slice](0296-aggregate-memory-bound-on-the-user-slice.md)
- [Count swap inside the user.slice memory bound on cgroup v1](0298-user-slice-memory-plus-swap-bound-on-cgroup-v1.md)
- [PMSS changes reach a server only through update](0272-pmss-changes-reach-a-server-only-through-update.md)
- [No host-local cgroup policy](0233-no-host-local-cgroup-policy.md)
- [Production cgroup v1 pin](0019-production-cgroup-v1-pin.md)
- Issues: PMSS#1384, PMSS#1137
