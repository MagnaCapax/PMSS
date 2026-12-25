# Cron Automation

PMSS schedules recurring maintenance work through lightweight scripts under
`/scripts/cron`. The repository ships with a canonical crontab template at
`etc/seedbox/config/root.cron`; apply it on a fresh host so monitoring and
recovery jobs start immediately:

```
crontab etc/seedbox/config/root.cron
```

Use the template as the base for any customisation. It already staggers
resource-intensive tasks to avoid I/O and CPU spikes, so only adjust the lines
that absolutely need changes for your deployment.

## High-Priority Watchdogs

The following entries must remain in the root crontab; they keep key services
healthy between full update runs:

- **Rootless Docker watchdog** – Restarts per-user Docker daemons when they
  exit unexpectedly. It also compares a responsive daemon's version with the
  installed `dockerd` and requests a checked restart on mismatch only when a
  successful `docker ps --quiet` reports no running containers. Each account-side
  probe has a five-second deadline; busy daemons and failed probes defer drift
  recovery and log the decision. A timed-out probe uses the shared 15-minute
  account/service backoff (ADR 0286). A launch only reports that `dockerd-rootless.sh`
  was started, so each enabled account keeps a launch marker in the private runtime
  directory: when the previous tick launched and no daemon process exists now, the
  watchdog logs `event=daemon_died_after_launch` (a `[WARN]` line, also in the
  account's own log) and relaunches as before. A running daemon clears the marker;
  the first launch after boot stays silent. Logs to `/var/log/pmss/rootlessDocker.log`.
  `*/5 * * * * root flock -xn -o /run/lock/pmss-checkRootlessDocker.lock /scripts/cron/checkRootlessDocker.php >> /var/log/pmss/rootlessDocker.log 2>&1`
- **WireGuard health check** – Ensures the WireGuard kernel module is loaded
  and `wg-quick@wg0` stays active. Logs to `/var/log/pmss/checkWireguard.log`
  when taking action (module load/restart) or when `--debug` is passed.
  `*/5 * * * * root /scripts/cron/checkWireguard.php >> /var/log/pmss/checkWireguard.log 2>&1`
- **System service hardening guard** – Reasserts that unwanted system-wide
  daemons stay stopped/disabled/masked (e.g. apache2/deluged/deluge-web/exim4/transmission-daemon/redis-server).
  Logs to `/var/log/pmss/systemdServicesGuard.log`. Runs do not overlap: a run
  that finds the previous one still going logs `already running; skipping` and
  exits (ADR 0049).
  `* * * * * root sleep 25; /scripts/cron/systemdServicesGuard.php >> /var/log/pmss/systemdServicesGuard.log 2>&1`
- **User database cleanup** – Prunes stale entries from
  `/etc/seedbox/config/users/*.json` to keep provisioning data accurate. Logs to
  `/var/log/pmss/userDbCleanup.log` when changes are made (or with `--debug`).
  `30 2 * * * root /scripts/cron/cleanupUserDb.php >> /var/log/pmss/userDbCleanup.log 2>&1`

Audit these lines whenever you review a host. Missing watchdogs usually signal
manual edits that need to be reconciled.

## Script Catalogue

All cron helpers follow the same pattern: lightweight shell or PHP scripts that
reuse the shared libraries under `scripts/lib`, produce idempotent changes, and
append logs to `/var/log/pmss/<script>.log`. Highlights include:

- `backupEtc.sh` – Snapshot `/etc` into timestamped archives.
- `cgroupBfqWeightApply.php` - Reapply per-user cgroup-v1 BFQ kernel
  weights directly from PMSS user configuration so systemd translation caps do
  not flatten higher IOWeight tiers on BFQ hosts. Users without explicit
  `IOWeight` use the shared RAM fallback curve with 300% bonus headroom.
- `cgroupBonusCpuWeightApply.php` - Raise each account's CPU priority
  (`CPUWeight` on its user slice) by the Free Bonus Disk percent
  (`bonusPercent` in the root user store), never below the plan weight
  (ADR 0218, ADR 0213). Runs do not overlap (ADR 0049), and each `systemctl`
  call has a deadline (15 s read, 45 s change); an unresponsive manager ends
  the call and the run, and the next cycle retries.
- `cgroupAccountMemswApply.php` - Bound each account's memory plus swap on cgroup v1:
  `memory.memsw.limit_in_bytes` of its user slice is its RAM limit plus
  `min(swap, clamp(500 MiB, sold RAM/8, 12 GiB))` (policy keys `swapEnabled`,
  `swapDivider`, `swapFloorMiB`, `swapCeilMiB` in `cgroup.policy.php`, per-server
  override files of the same names under `/etc/seedbox/config/`, per-account
  `userConfig.php USER --swap-max-mib=MIB|infinity|auto`; see cgroup.md, ADR 0394).
  Never writes below usage, repairs a RAM raise the kernel refused, and leaves
  `user.slice` to `cgroupUserSliceMemswApply.php`. Runs every five minutes, at boot,
  after the slice step of the updater and after `userConfig.php`; runs do not overlap
  (ADR 0049). `--dry-run` plans without writing, `--user=NAME` handles one account
  (waits up to 60 seconds for the lock), `--unlimit` lifts the bound for that account or,
  without `--user`, for every account. One JSON `memsw.run` summary plus account events
  go to `/var/log/pmss/cgroupAccountMemswApply.log` and syslog (`pmss-memsw`).
- `cgroup.php` – Apply cgroup limits for active users.
- `checkDelugeInstances.php` – Ensure Deluge daemons stay running when enabled.
- `checkDirectories.php` – Repair expected directory hierarchy if it drifts.
- `checkGui.php` – Restore missing `www/` + `data/` paths and GUI entrypoint.
- `checkRtorrent.php` – Monitor rTorrent instances, regenerate missing
  `~/.rtorrent.rc` from the canonical templates, and restart as needed. Its
  `startRtorrent` hand-off only reports success after rTorrent appears and
  survives a post-launch stability window, so brief crashes do not clear the
  failed-start counter. A live-but-unresponsive rTorrent is restarted only when
  the SCGI accept queue is saturated for consecutive watchdog runs and the
  process is not in uninterruptible I/O sleep.
- `checkLighttpdInstances.php` – Confirm each user’s lighttpd/php-cgi pair and probe the php-cgi sockets that should exist immediately after startup. An `ECONNREFUSED` probe does not count as a failure when strict `ss -xln` evidence shows enough live account socket listeners on different indices; other socket-probe failures must persist across consecutive watchdog runs before the stack is restarted. After a restart, the same bounded listener-coverage reader verifies that php-cgi returned and emits a distinct `restart_attempted_still_down` or `restart_attempted_unverified` signal without triggering another restart. The same three-cycle gate consumes newly appended nginx upstream evidence: a response header clears the state (including application-level 502s), while repeated no-header 502s restart lighttpd once and regenerate its managed config only if the transport failure continues.
  The nginx reader requires successful stream closure before advancing recovery
  state, saving its cursor or returning actions. A failed close leaves the prior
  state available for the next run and returns no actions. Successful reads,
  partial-line handling and first-run baselining retain their behavior (ADR 0009).
  Reads must supply nonempty text, EOF must be an explicit boolean true, and
  the final cursor must be a nonnegative integer. Malformed observations close
  the stream and return no actions without publishing state.
  `LighttpdNginxReaderCloseSafetyTest` covers stream results and fault precedence
  with memory streams; tests execute on the testing VM, with changed-file PHP
  syntax checks on the devbox.
- `lighttpdAccessLogTrim.php` – Truncate `~/.lighttpd/access.log` in place once
  it exceeds 100 MiB so long-lived reverse-proxied web UIs do not silently
  consume user quota, or once its oldest entry is older than 30 days so visitor
  addresses are not kept indefinitely (ADR 0337). The root cron template runs it
  hourly and logs trims to `/var/log/pmss/lighttpdAccessLogTrim.log`. Missing or
  invalid timestamps (including date-parser warnings), and NUL-containing first
  lines use the file mtime instead; normalized invalid dates cannot authorize a
  trim. Valid timestamps and size-cap precedence are unchanged.
- `checkQbittorrentInstances.php` – Restart qBittorrent if processes exit.
  Reconcile WebUI settings (ADR 0102) before the stopped-config and restart
  steps. A changed file causes one bounded native-daemon stop; the existing
  watchdog then follows its normal start path. Write failures leave the daemon
  running.

  Enabled native accounts also receive a metadata-only scan of `*.fastresume`
  in `BT_backup` under `~/.local/share/qBittorrent`, the legacy
  `~/.local/share/data/qBittorrent`, and `~/.config/qBittorrent`. Files above
  536,870,911 bytes produce a `qbittorrent_resume_oversized` warning carrying
  the size and limit, without a torrent name or path. Private mode-0600 state at
  `/run/pmss/qbittorrent-resume/<account>.json` stores only path digests and sizes
  to suppress repeat warnings until the file recovers or disappears. Incomplete
  scans retain prior state. Warnings recur after reboot. Linked paths are not
  followed. This detects a resume size risk; it does not repair files, change
  decode limits or restart the client.

  Before enabling a host, count configs lacking `WebUI\Password_PBKDF2` without
  printing account names or contents:

  ```sh
  php -r 'require "/scripts/lib/user/qbittorrent.php"; $total=0; $missing=0; $unreadable=0; $skippedUnsafe=0; foreach (glob("/home/*/.config/qBittorrent/qBittorrent.conf") ?: [] as $path) { if (!pmssUserFilePathIsSafe($path)) { $skippedUnsafe++; continue; } if (!is_file($path)) continue; $total++; $contents=@file_get_contents($path); if (!is_string($contents)) { $unreadable++; continue; } if (preg_match("/^WebUI\\\\Password_PBKDF2=/m", $contents) !== 1) $missing++; } printf("configs=%d password_missing=%d unreadable=%d skipped_unsafe=%d\n", $total, $missing, $unreadable, $skippedUnsafe);'
  ```

  Support response for an account prompted on its next panel start or restart:
  “Open the qBittorrent control in your panel, choose Start or Restart, and
  enter a separate WebUI password. The panel applies it and starts
  qBittorrent. If the prompt or start fails, contact support.”

  Enable on no more than 2.5% of hosts per batch. Before expanding, confirm
  that a prompted account recovers through one panel visit, the WebUI accepts
  the new password, and the cron log shows no repeated stops. Record the
  count-only census and support response before the first host is enabled.
- `checkRcloneInstances.php` – Maintain rclone mount processes.
- `cpuStat.php` – Periodically record CPU usage statistics.
- `processWatchdog.sh` – Applies the existing two-strike policy to long-running
  ffmpeg and HandBrakeCLI tasks. Process rows and stale-state filenames must
  carry a positive PID within the signed 32-bit range before any signal or
  liveness check; zero and overflowing values cannot select process groups.
- `diskIostat.php` – Collect disk I/O metrics for later analysis. The live
  snapshot stays under `/var/run/pmss/iostat`; append-only history is persisted
  under `/var/log/pmss/iostat-history*.log` for reboot-safe postmortems.
- `storageHealthSnapshot.php` – Append SMART/NVMe/mdadm health snapshots to
  `/var/log/pmss/storage-health.jsonl` without waking standby disks. The root
  cron template runs it twice daily (06:00 and 18:00), and the PMSS logrotate
  policy retains the JSONL plus the cron wrapper log. The wrapper registers the
  collector under its own CLI entrypoint identity; requiring the guarded util
  alone does not run collection. `StorageHealthCronTest` exercises the started
  wrapper with stubbed probes on the testing machine. Every snapshot also
  appends a `kind: fs` free-space record for `/home` and `/` (free bytes, free
  percent, inode free percent; `warn` below 10% free, `fail` below 3%, `/home`
  read only when it is its own mount). An hourly `--space-only` run records just
  those two entries, so a filling array shows up hours before accounts get
  ENOSPC; `storageHealth.php` lists them under "Filesystem space".
  Space captures with non-text or NUL-containing stderr produce the existing
  `space_unreadable` warning and leave later mounts eligible for collection.
  Ordinary diagnostic text and absent/null stderr retain successful metrics.
  `StorageHealthSpaceResultSafetyTest` covers these boundaries with injected
  captures on the testing machine; devbox verification checks changed-file PHP syntax.
- `homeOwnerScan.php` – Daily account-home ownership scan (ADR 0359). After a per-host start offset of up
  to 3 h it walks owner, mode and type metadata of every home at `ionice -c3 nice -n19` and reports entries
  owned by neither the account nor its subordinate ids (root included, except the exact root-owned paths
  PMSS keeps), setuid files with such an owner (a class of their own, also at a kept name), setgid files with a foreign group, file capabilities on the account's executables, homes with
  no account and non-root uid-0 accounts. It starts no home while host io PSI `full avg60` is 15 or above,
  stops after a 4 h budget, repairs nothing and reads no file contents. Results are root-only in
  `/var/lib/pmss/ownership-scan/` (`summary.json` for the fleet read, whose `last_full_scan_epoch` says when
  this daily run last finished; `state.json`, `events.jsonl`; output in `/var/log/pmss/homeOwnerScan.log`);
  `userPermissions.php` records the account there before its owner repair re-owns anything. Operator run:
  `/scripts/util/homeOwnerScan.php --dry-run` or `--home NAME` (dry run, prints the events).
- `processSnapshot.php` – Append process tree snapshots for postmortem analysis (root-only log at `/var/log/pmss/process-snapshot.log`).
- `systemStatsLog.php` – Record host PSI, ioping, load, memory, and disk-busy
  metrics every five minutes. It also atomically refreshes the narrow mode-0644
  `/var/log/pmss/host-pressure.json` snapshot consumed by customer-panel
  storage-pressure notices.
- `quotaSnapshot.php` – Append daily quota usage snapshots (machine-parseable; root-only log at `/var/log/pmss/quota-daily.log`). Failed `repquota` on a mount declared with journaled quotas emits `###PMSS_QUOTA_ALERT` and exits non-zero; cron captures the alert in `/var/log/pmss/quotaSnapshot.log`.
- `resourceLog.php` – Capture per-user CPU, memory, and I/O samples every five minutes into the resource metering pipeline.
  Shared cgroup-v1 acquisition and performance collection reject empty or NUL-containing
  injected roots before any counter or pressure reads, retaining unavailable samples.
  The null default, valid roots, source ordering and accounting projections stay unchanged.
  `ResourceV1RootInputSafetyTest` checks these boundaries with intercepted readers;
  execution stays on the testing machine, with changed-file PHP lint on the devbox.
- `liveStatsLog.php` – One minute after the five-minute collectors, append node totals and each user's latest sample to the 24 h live-stats rings (`/var/lib/pmss/public/node-live.json`, `/var/lib/pmss/live/<user>.json`); see ADR 0126.
  The shared cgroup-v1 blkio reader rejects a Read or Write total that reaches
  the existing counter sentinel (`PHP_INT_MAX`) before addition can overflow.
  That file follows the existing unavailable-counter fallback and sample guards.
- `resourceStats.php` – Fold raw resource samples into per-user aggregates twice per hour.
  Raw-log numbers that overflow a float follow the existing parse-error path.
  Finite values, historical line formats, and stored-report error handling
  remain unchanged.
  The shared decoder in `scripts/lib/resources/logCodec.php` also refuses
  non-scalar inputs before conversion and NUL-containing records before trimming,
  using its existing `false` parse-failure result. Ordinary whitespace, scalar
  conversion and NUL-free ignored extensions retain their behavior. `ResourceLogCodecInputSafetyTest`
  covers these boundaries without host I/O; execution stays on the testing machine.
- `resourceSnapshot.php` – Append a daily root-only snapshot of resource usage for long-term review.
- `trafficLimits.php` – Refresh per-user traffic throttling configuration (supports staged overage caps via `overageStages` and progressive post-cap reduction via `progressiveThrottleEnabled`, `progressiveThrottleFloorPercent`, and `progressiveThrottleGracePercent` in `/etc/seedbox/config/network`).
- `iopsLimits.php` – Refresh per-user monthly IOPS budgets by comparing the last 7 days of `/home` operations in `resourceStats`, scaled to 30 days, against the runtime `iopsLimits/<user>` file. An account over budget gets the `iopsLimitEnforced/<user>` marker; it is released only when back within budget and the marker is at least 3 days old. On cgroup v1 `cgroupIopsLimitApply.php` then holds a `/home` read cap of `max(30, budget / 30 days)` IOPS on kernels where read caps are safe (`pmssDynamicIopsKernelReady()`); elsewhere the overage is logged without a cap. On release the writer clears that cap when no other cap replaces it, if the kernel still holds the value it recorded in `iopsBudgetCap/<user>`; `terminateUser` removes all three runtime files. On cgroup v2 the job caps `/home` read/write IOPS via `userConfigCgroup.php` (#1307, ADR 0325).
- `mdadmCheckarray.php` – Runs the quarterly mdadm redundancy check for
  non-degraded md arrays only, logging degraded or unknown arrays that are
  deferred until redundancy is restored. Optionally set
  `/etc/seedbox/config/mdadmCheckarrayMinDays` to one non-negative integer to
  require that many days between successful checkarray starts on this host.
  Missing, empty, malformed, or `0` keeps the existing quarterly hostname-staggered
  schedule unchanged. The last start is stored in
  `/var/lib/pmss/mdadm-checkarray-last` after checkarray exits successfully.
  Checkarray command requests reject malformed array names and empty or
  NUL-containing executable names before launching. Invalid read paths retain
  the existing unreadable-mdstat or unset-integer result; an empty or NUL-containing
  sysfs root uses mdstat state without sysfs reads or an idle write. Empty roots
  cannot redirect those operations beneath `/`. `MdadmCheckarrayRootInputSafetyTest`
  covers these boundaries with intercepted I/O on the testing machine. Malformed state paths
  log the existing persistence warning without changing a successful command's
  exit code. Valid names, sysfs precedence, command arguments and fallback policy
  remain unchanged.
- `trafficLog.php` – Capture recent traffic counters for aggregation.
- `trafficStats.php` – Fold raw logs into long-term statistics.
  Traffic accounting accumulates directly in its returned counter map; storage
  owns home/runtime path normalization. Reports retain unitless rates and the
  extended layout's 1000 MiB/s threshold for switching to GiB/s.
- `systemdServicesGuard.php` – Enforce stop/disable/mask policy for system services.
- `updateQuotas.php` – Refresh user disk quota information.
- `userTrackerCleaner.php` – Remove obsolete trackers from torrents.

Many scripts depend on standard Debian utilities (`iptables`, `pgrep`, `quota`).
Validate the required packages are present when enabling the tasks on a new
release.

## Logging and Troubleshooting

Cron job output lands in `/var/log/pmss`. Quiet logs usually indicate healthy
operation; spikes or repeated errors warrant inspecting the referenced helper in
`/scripts/cron`. Use the template as a checklist when onboarding new hosts so no
monitoring hooks are missed.

## User crontabs

PMSS does not overwrite per-user crontabs. Users can manage their own schedules
with `crontab -e` / `crontab -l`.

At minute 23 each hour, after a 35-second offset, root runs
`scripts/cron/cronSpoolCleanup.php`. It removes only regular spool files whose
owning UID has no account, including stale files left before the addUser guard.
Files owned by any live account stay untouched, even if the filename differs.
Symlinks, directories and entries changed during inspection are refused.
Each removal records the username, path and old UID, never cron contents, in
`/var/log/pmss/cronSpoolCleanup.log`. Use `--dry-run` or `PMSS_DRY_RUN=1` to
report candidates without deleting them. See ADR 0235.

`scripts/util/setupRootCron.php` also keeps a PMSS-owned `cron.service` drop-in
under `/etc/systemd/system/cron.service.d/`. The drop-in restarts cron when it
exits and sets `TasksMax=8192` on the service as an aggregate guard: Debian cron
does not place per-user crontab jobs inside `user-UID.slice`, so this cap bounds
cron fork storms while PMSS continues to use the stable vixie-cron path.

Before each cron start, the drop-in restores `/etc/cron.d/pmss` from
`/etc/seedbox/config/root.cron` when it is missing, differs from the template, or
is a file Debian cron skips: one that is not owned by the user running the
command (root), is not a regular file, has a second hard link, or is not mode
0644 (cron itself only refuses group or other write access and a second link).
Both this command and the `rc.local` fallback leave a matching, acceptable file
untouched and publish replacements through separate hidden temporary files and
a rename (Debian cron ignores names that start with a dot), so cron cannot read
a partially copied file and a second link is never written through. Failed
copies preserve the installed file. Both respect
`/run/pmss-root-cron-disabled` during phase 2 (Refs #1185).

Universal PMSS watchdogs (rTorrent, lighttpd, rootless Docker, quotas, traffic
aggregation, etc.) are owned by root and deployed via `/etc/cron.d/pmss` from
`etc/seedbox/config/root.cron`.

Older accounts may still have legacy per-user rTorrent cron entries; they are no
longer required because `checkRtorrent.php` runs from the root cron schedule.

## Scheduling Tips

- Keep heavy jobs (quota refresh, traffic aggregation) staggered to avoid I/O
  contention.
- When adjusting cadence, copy the template to a staging file, edit there, and
  reload via `crontab` so you can diff customisations later.
- Document any deviations directly in `/etc/seedbox/config/root.cron` with
  inline comments, then sync the change back into the repository so the template
  remains authoritative.

With the canonical crontab applied, the background maintenance flow stays
predictable across Debian releases and the update scripts can focus on
idempotent provisioning work.
