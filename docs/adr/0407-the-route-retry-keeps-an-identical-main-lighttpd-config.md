# ADR 0407: The watchdog's route retry keeps an identical main lighttpd config

Date: 2026-12-25
Category: architecture

## Status
Accepted. Refines the route convergence of `checkLighttpdInstances.php` (`proxyRouteConverge.php`) and the rendering of
[ADR 0032](0032-system-managed-per-user-lighttpd-config-belongs-in-template.md). Leaves the restart-after-update behaviour that
[ADR 0314](0314-lighttpd-watchdog-php-cgi-binary-drift.md) records as it is.

## Context

The lighttpd watchdog compares each account's managed route fragments with the targets the route decision gives now. When one
differs it renders the account's config once (`userConfigLighttpd.php`, 60 s bound), and a drift that render did not resolve is
tried again at most every 600 s. Rendering writes the fragments as the account and then publishes `~/.lighttpd.conf` as root
through the root stage (`pmssRootStageFileWrite()`), which always stages a new inode. Nothing compares the content, so the
file's mtime moves on every render. The restart check of the same watchdog restarts lighttpd when the newest config mtime is
later than the process start.

A render that cannot resolve the drift therefore still restarts the account's lighttpd. The fragment writer is the part that can
fail: it writes as the account, and a write the account is refused (disk quota, inode quota, a read-only mount, a refused path)
leaves the drift in place, while the root-written main config is published every time. The loop was seen in production on
2026-12-25 as restarts about ten minutes apart with the reason "config newer than process", the config's mtime 0.6 s before the
retry stamp. That a refused fragment write was behind it there is an inference. The mechanism, a render that changes nothing
and still restarts, was read from the source above and does not depend on it: any refused fragment write has the same effect.

The update runs `userConfigLighttpd.php --strict` for every account (`update/users/http.php`), and ADR 0314 records that an
account is restarted after an update only because the update rewrites its config. The unconditional publish is therefore part of
that restart path and cannot change for every caller. `proxyFragments.php` already keeps an identical fragment's mtime so that an
unchanged route never restarts lighttpd; the main config had no such rule.

## Options Considered

- Skip an identical publish for every caller: ends the restart after each update that ADR 0314 relies on.
- Retry less often, or only when the set of drifted routes changed: still one restart per interval that changes nothing, and a
  route is corrected late once the space is freed.
- A restart guard that measures the account's quota: `pmssAccountRestartSpaceAllows()` reads the filesystem's free space, and the
  restarts seen did start lighttpd again. The guard would hide the loop and leave the render.
- Skip an identical publish only in the watchdog's route retry (chosen).

## Decision

`userConfigLighttpd.php` takes `--keep-identical`. With it, `pmssUserConfigLighttpdConfigureUser()` does not publish
`~/.lighttpd.conf` when `pmssLighttpdConfigPublished()` finds that the file already is a single regular file of root, group
root, mode 0644, holding exactly the rendered bytes. The read goes through the verified reader, so owner, group, mode and link
count come from the opened inode; a link, a hard link, a file the account made, another mode or group, or any other byte
publishes as before. The rest of the refresh (fragments, `php.ini`, the result) runs unchanged.
`pmssLighttpdWatchdogConfigRefresh($user, $strict, $keepIdentical)` adds the flag to the command, and
`pmssLighttpdProxyRouteConverge()` is the only caller that sets it. Every other invocation keeps the unconditional publish.

## Consequences

- An unresolved drift is rendered again every 600 s as before and restarts nothing while the rendered config is unchanged. A
  render that changes a port or writes a fragment still restarts the account: the config bytes or a fragment's mtime change.
- The refused fragment write stays visible in the render's output; the drift is not hidden.
- The Hermes, Transmission, Docker-proxy and nginx-502 refreshes of the same watchdog are not changed here; each may pass the flag
  if it shows the same loop. A change that makes the publish conditional for the update needs its own decision on ADR 0314.
- Tested by `LighttpdKeepIdenticalConfigTest`, `LighttpdConfigRefreshResultTest` and `ProxyRouteConvergeTest`.
