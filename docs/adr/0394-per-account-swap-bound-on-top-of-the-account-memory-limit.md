# ADR 0394: Per-account swap bound on top of the account memory limit

Date: 2026-12-25
Category: architecture

## Status
Accepted. Extends [ADR 0373](0373-swap-headroom-on-top-of-the-user-slice-memory-bound.md), which built the
`user.slice` level and left the per-account level to PMSS#1137. The aggregate writer, its percentage file and its
tests are unchanged. The per-server override of four swap keys is a narrow exception to
[ADR 0233](0233-no-host-local-cgroup-policy.md), of the same kind as the one ADR 0373 records for
`userSliceSwapPercent`.

## Context

On a shared host PMSS bounds each account's RAM (`MemoryHigh`, `MemoryMax`) and bounds `user.slice` as a whole
(ADRs 0296, 0298, 0373), but each account's `memory.memsw.limit_in_bytes` is the kernel's "no limit". One account
that reaches its RAM limit pages the rest into the guest's swap without any bound of its own; on a guest whose swap is
a partition on a busy shared disk that stalls every tenant (PMSS#1137, with measurements from several guests in
October and November 2026). Swap-out is not weighted per account by the block I/O controller (PMSS#1137, comment of
2026-10-22), so a weight does not substitute for a bound.

The operator specified the default (2026-11-02): "The default swap limit is going to be floor of 500 megabytes and
ceiling of 12 gigabytes, adjusted by the actual swap installed on the system and based also on the RAM setting for the
user, a fraction of the RAM, so probably a divider of 4 or 8. That's the default, otherwise normal user config
argument for setting the performance settings, just like everything else." On 2026-11-20 he added that swap is on top
of the RAM, capped by the swap the system has, with room to burst, and that a single server can override the rule.
PMSS#1137 as filed said "optional, off by default"; the operator's words make the bound the default.

Kernel facts the rule rests on (Linux 6.1 `mm/memcontrol.c`, `mem_cgroup_resize_max`, `try_charge_memcg`): the
memory+swap limit may not be below the memory limit (EINVAL); a write below current usage reclaims page cache and then
fails (EBUSY); a charge that overflows the memory+swap limit reclaims without swap and goes on to the OOM kill, inside
that account's slice; a page that global reclaim swaps out moves its charge from memory to swap without changing the
memory+swap figure, so this bound limits an account's footprint, not below-limit swapping under global reclaim.

## Options Considered

- Leave accounts unbounded (today): one account's paging reaches every tenant. Rejected by the operator's spec.
- A fixed size for every account: a 1000 MiB account and a 16000 MiB account get the same swap. Rejected: the spec
  scales with the RAM setting.
- `MemorySwapMax=` in the v2 template (PMSS#1137 suggests it): v2 already excludes swap from `memory.max`, so swap
  is on top of the RAM bound there without a rule, and the fleet runs the v1 pin (ADR 0019). Not built.
- A second writer in the `user.slice` cron: the three tests that run that cron's body with faked host reads would
  run the account pass in their fixtures, and ADR 0373's aggregate behaviour stays exactly as it was when the account
  pass is its own script. Rejected for a separate script with its own lock, log and cron lines.
- Lowering `memory.swappiness` of the slices (PMSS#1137, comments of 2026-10-25 and 2026-10-26): a separate lever for
  below-limit swapping, to be measured before and after on one host. Not part of this decision.
- RAM divided by a divider, between a floor and a ceiling, capped by the swap installed (chosen).

## Decision

`scripts/cron/cgroupAccountMemswApply.php` (boot, every five minutes, once after the slice step of `update.php`, and
once after `userConfig.php` changes an account) writes for every managed account's `user-<uid>.slice`:

    memory.limit_in_bytes       = MemoryMax of the slice            (ADR 0192, unchanged)
    memory.memsw.limit_in_bytes = MemoryMax + headroom
    headroom                    = min(SwapTotal, clamp(swapFloorMiB, sold RAM / swapDivider, swapCeilMiB))

- Sold RAM is the account's stored `ramMiB` (the MemoryHigh basis; `UserConfigStore::resolveRamMiB` reads MemoryMax
  first, a larger figure, and is not used). Without `ramMiB` the live `MemoryHigh` is used, and an account with neither is skipped and
  counted as `no_ram`. An unlimited RAM limit keeps an unlimited memory+swap limit.
- `userConfig.php USER --swap-max-mib=MIB|infinity|auto` stores `swapMaxMiB`: a whole number is the headroom in MiB
  (capped by the installed swap, 0 is RAM only), `infinity` removes the account's bound, `auto` removes the stored value.
  An invalid stored value is logged and the default applies, never unlimited.
- Shipped values in `cgroup.policy.php`: `swapEnabled` true, `swapDivider` 8, `swapFloorMiB` 500, `swapCeilMiB` 12288.
  A server overrides a key with an optional root-owned file of the same name under `/etc/seedbox/config/` holding one
  value (the pattern of `logPolicyMaxAgeWeeks`, ADR 0293). Updates never ship or remove these files. A file that is not a
  small regular root-owned file, or whose value is out of range (`swapDivider` at least 1, ceiling not below floor), is
  refused and `memsw.policy_invalid` is logged with the key, the value and the value used; the shipped value applies.
  `swapEnabled` false lifts every account's bound on the next run.
- Order and usage: the memory+swap limit is the only value written, except when repairing a refused RAM raise. Its
  target is never below the account's live or configured RAM limit, so it is always written first and the kernel's
  rule (memory+swap not below memory) holds after every write. A value is never written below what the account held when
  it was read: an account over its target is held at its usage rounded up to a page plus 4 MiB, and the value only falls
  as usage falls (down-only ratchet), so the write does not itself ask the kernel to reclaim page cache. An allocation
  that outruns the 4 MiB slack between the read and the write makes the kernel refuse it (one reclaim, nothing killed),
  and the next run retries. A RAM raise the kernel refused (systemd's MemoryMax above the live limit, or
  `MemoryMax=infinity`) is repaired by raising the memory+swap limit first and then writing the RAM limit.
- Writes go through the timeout-bounded sysfs writer of ADR 0298 and are confirmed by reading the value back. A link,
  a UID below 1 or a file outside the three pinned names is refused.
- A run takes the cron lock `cgroupAccountMemswApply` (ADR 0049); `--user=NAME` waits up to 60 seconds for it, so
  `userConfig.php` is not skipped by a cron run. `--dry-run` plans without writing, `--unlimit` lifts one account's limit
  (every account's without `--user`).
- `user.slice` is not written by this script: its memory+swap limit stays `MemoryMax` plus the share of ADR 0373.

## Consequences

- An account that uses its RAM limit plus its headroom has processes killed inside its own slice instead of paging
  without a bound. Accounts that ran well above their RAM limit start losing processes at the bound (PMSS#1137,
  decision 1); the per-account override and the per-server `swapDivider` are the controls.
- Measured with the earlier draft of this rule on a QA guest (Debian 12, kernel 6.1, 7940 MiB RAM, 975 MiB swap, one
  account of 3600 MiB sold RAM with a hog of about 200 MiB/s, runs ended at the kill): divider 8 killed the runaway at
  16.3 to 16.8 s (5 runs, no failed root login of 84 probes) and divider 4 at 17.4 to 19.3 s (5 runs); an earlier,
  larger set gave medians of 17.6 s (divider 8) and 19.9 s (divider 4). That is why 8 is shipped. These are
  measurements of that guest size, not of the fleet. The two-accounts-at-once case (the aggregate bound) is ADR 0373's.
- Not measured: accounts on rotational swap, bare-metal hosts, kernel 7.3.4, and the effect on the stall class of
  PMSS#1384. A rollout reads `memory.memsw.failcnt` per account as a rate before and after, on a few hosts first.
- Accounts of a host with no swap have headroom 0: their memory+swap limit equals their RAM limit.
- Delivery is `update.php` only (ADR 0272). A re-created slice has no bound until the next run (at most five
  minutes).
- Rollback: write `false` to `/etc/seedbox/config/swapEnabled` for one server (the next run lifts every bound), or run
  `cgroupAccountMemswApply.php --unlimit` once; reverting the commit leaves the written limits in place until a
  slice is re-created or a run lifts them.

## References
- [ADR 0373](0373-swap-headroom-on-top-of-the-user-slice-memory-bound.md),
  [ADR 0298](0298-user-slice-memory-plus-swap-bound-on-cgroup-v1.md),
  [ADR 0296](0296-aggregate-memory-bound-on-the-user-slice.md),
  [ADR 0233](0233-no-host-local-cgroup-policy.md), [ADR 0293](0293-log-policy-drift-observation.md),
  [ADR 0272](0272-pmss-changes-reach-a-server-only-through-update.md),
  [ADR 0019](0019-production-cgroup-v1-pin.md), [ADR 0192](0192-systemd-slice-setup-policy-boundaries.md).
- Issues: PMSS#1137, PMSS#1384.
- docs/cgroup.md "Per-account swap bound (cgroup v1)"; docs/cron.md.

## Amendment 2026-12-28: the first hold is stored as the account's own override

What the first rollout showed. The down-only ratchet holds an account that is above its bound at its usage, but only while
that slice lives and only while the usage stays above the bound. Accounts that were above their bound when the pass first
ran on a host were held; a later reboot re-created their slices, the pass bounded the nearly empty slices at the default,
and when the clients came back and reloaded their saved state they grew past the RAM limit plus the default headroom. They
were killed inside their slice and started again by their watchdog (a torrent client every two minutes, an agent process
every ten) for hours. Within one night's kernel-update reboots, ten accounts on nine hosts had kills at the memory+swap
limit, at least four of them in such a loop. For the accounts read, the hold before the reboot was 0.9 to 1.7 GiB above the RAM limit
against the default headroom of 500 MiB. The rollout note above (read `memory.memsw.failcnt` per account on a few hosts
first) was not followed: the pass reached the hosts through the routine update, each host's reboot followed its update, and
nothing read the kill rate between them.

Decision. The first time a pass finds an account above its bound and the account has no stored `swapMaxMiB`, it stores the
hold as that account's `swapMaxMiB`: the hold above the RAM limit in MiB, rounded up, capped by the installed swap and at
150 percent of the account's sold RAM (`PMSS_MEMSW_PIN_MAX_PERCENT_OF_RAM`), and only when that is more than the default headroom. The write is `UserConfigStore::setSwapMaxMiBIfAbsent`, under the per-account
lock, and it never replaces a stored value (a number, `infinity` or `auto`). The pass logs it as `memsw.pin`
(`memsw.pin_failed` when the write failed; the hold is written either way). From then on the account is bounded at the
footprint it had when the bound found it, through reboots and dips in usage; an operator lowers it with
`userConfig.php USER --swap-max-mib=MIB`. Nothing changes for an account that is under its bound when the pass finds it, and
the shipped numbers (divider 8, floor 500 MiB, ceiling 12288 MiB) are unchanged.

Consequences.
- `--swap-max-mib=auto` returns an account to the host default only while its usage is under it; above it the next pass
  stores the hold again, and an explicit number is the way to lower it.
- The stored value is the account's usage at one moment, so it is capped: an account that fills swap in the minutes before
  the boot run bounds a fresh slice gets at most 150 percent of its sold RAM as headroom, never the size it filled, and
  never more than the installed swap. An account above the cap at that moment is still squeezed down to RAM plus the cap,
  as the hold-then-default rule did before this amendment. The cap holds the accounts read on the first night (0.9 to 1.7 GiB
  above 1250 and 2500 MiB of RAM) and is not a measured working-set limit.
- An account that is under its bound when the pass finds it and later needs more still loses processes at the bound
  (PMSS#1137, decision 1). The per-account override is its control.
- Accounts killed before the update that carries this amendment need `--swap-max-mib` by hand, sized from the hold the
  ratchet rows of `cgroupAccountMemswApply.log` show (`old` of the first `memsw.ratchet` row of the uid, above the RAM limit).
- Rollback: `swapEnabled` false as above; a stored `swapMaxMiB` is lowered or removed with `--swap-max-mib`.
