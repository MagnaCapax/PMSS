# Cgroup & Resource Control Findings

## Current State
- **Cgroup Mode:** Debian 10/11 (legacy/hybrid v1), Debian 12 (v2). We currently default to legacy hierarchy (`systemd.unified_cgroup_hierarchy=0`) even on newer distros to support Rootless Docker.
- **Per-User Limits:** Implemented via `systemd` slices (`user-UID.slice`).
  - **Memory:** Enforced via `MemoryHigh` (throttle) and `MemoryMax` (kill).
  - **CPU/IO Weight:** Enforced via `CPUWeight` and `IOWeight` (mapped to `BlockIOWeight` on v1).
  - **Algorithm:** Weights are derived from allocated RAM (`8 * sqrt(RAM)`).
- **Intra-User Prioritization:** Currently handled by `cron` jobs (`/etc/seedbox/config/root.cron`) executing `ionice` and `renice` on specific process names (`rtorrent`, `deluged`, `php`, etc.).
  - `rtorrent`: ionice -c2 -n3
  - `deluged`: ionice -c2 -n3
  - `php` (web): ionice -c2 -n6 (lower priority than torrents? *Wait, higher number = lower priority*)
  - *Correction:* `ionice` class 2 (Best Effort), priority 0-7 (0=highest, 7=lowest). So `rtorrent` (n3) has higher I/O priority than `php` (n6). This seems inverted for a responsive GUI.

## Findings & Analysis
1.  **Process Model:**
    - `rtorrent` is launched inside a `screen` session via `scripts/startRtorrent`. It is NOT a systemd service.
    - `lighttpd` is launched via `scripts/startLighttpd` (direct execution, monitored by `checkLighttpdInstances.php`).
    - **Implication:** We cannot use per-service systemd resource controls (`CPUWeight` in `.service` files) because these are not systemd services. They run as simple processes inside the user's slice.

2.  **Intra-User Prioritization Strategy:**
    - Since processes share the `user-UID.slice`, they compete for the *slice's* total resources.
    - Prioritization *between* them must happen at the process level (nice/ionice).
    - The current `cron`-based approach is low-tech but effective for this architecture.
    - **Risk of change:** Converting to `systemd --user` services is a major architectural shift (High Complexity/High Risk) involving user session management, lingering, and changing how users interact with `screen` sessions.

3.  **Docker Rootless Compatibility:**
    - We force `systemd.unified_cgroup_hierarchy=0` (v1) to support Docker Rootless on current kernels.
    - This constraints us to v1 controllers (`blkio`, `memory`, `cpu`).
    - Our new `userConfigCgroup.php` correctly maps `IOWeight` to `BlockIOWeight` for v1, ensuring per-user fairness works.

## Recommendations (Future Work)
1.  **Tune `ionice` Priorities:**
    - Review `root.cron`. Currently `rtorrent` (n3) beats `php` (n6). If web UI responsiveness is sluggish, `php` should be n2 or n3, and `rtorrent` n4 or n5.
    - Verify `renice` values. `php` is not reniced in cron, but `ffmpeg` is (+18).

2.  **Migrate to Systemd User Services (Long Term):**
    - *Benefit:* Proper Cgroup v2 delegation, restart logic, logs.
    - *Path:*
        - Create `~/.config/systemd/user/rtorrent.service`.
        - Use `Type=forking` with `screen -dmS`.
        - Use `Slice=app.slice` (sub-slice) to separate apps from session/web.
        - *Blocker:* Requires robust testing of screen session persistence and user interactivity.

3.  **Storage I/O Failsafes:**
    - Continue with the plan to add optional arguments to `userConfig.php` for manual I/O throttling (IOPS/BPS) as a safety valve for "noisy neighbor" tenants on HDD raids.

## Decision
**Do not refactor `check*Instances.php` or `start*` scripts to systemd yet.** The risk/reward ratio is poor given the stability of the current cron+screen model. Focus on refining the *weights* (done) and potentially tweaking the `ionice` values in cron if specific performance issues arise.

## Planning ownership survey (2026-12-12)

The mode-3 survey at `84d818dfa` reviewed older runtime owners beyond the
recent-file candidates. Cgroup planning already carries one array through
input, profiles, IO planning and finalization in `scripts/lib/cgroup/Manager.php`
and `plan.php` ([ADR 0175](../adr/0175-cgroup-cli-plan-handoff.md)).
`ResourceSizing.php` already isolates the pure arithmetic from CLI dependencies
([ADR 0369](../adr/0369-cgroup-resource-sizing-without-cli-dependencies.md)).
Moving these stages again would not itself remove an execution concept.

`dynamicIopsAllocation.php` builds one cohort, then calculates both quota
exponents through the same loop. Its proposed and counterfactual projections
share the calculation path but retain different floor charges: explicit caps
are excluded from the proposed charge and included in the counterfactual one.
Fallback also preserves legacy proposed caps while leaving counterfactual caps
unavailable. The shared `dynamicIopsWorkConserving.php` allocator already serves
both charged pools. Similar projections alone do not establish another safe merge.

No complete, substantial reduction was established within 20 files and 2,000
changed lines; the uncertainty stop applies. This does not establish that no
further simplification exists. Runtime LOC delta 0; concepts delta 0; no new
behavior lock. The requested net-negative outcome remains unmet. Runtime,
tests, cooling-period files and protected harness paths are unchanged. Only
documentation diff/whitespace review applies; test execution stays on the
testing VM/CI.
