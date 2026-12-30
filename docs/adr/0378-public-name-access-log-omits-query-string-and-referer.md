# ADR 0378: Host and account public names log no query string and no Referer

Date: 2026-12-14
Amended: 2026-12-30 (Refs #1451)
Category: data

## Status
Proposed

## Context
An account's public names (its username subdomain and mcx.fi names, rendered from
`pmssNginxUserSubdomainTemplates()`) set no `access_log`, so their requests went to
`/var/log/nginx/access.log` in `pmss_combined`. That format writes `"$request"`
(path and query string) and `"$http_referer"`. An application that carries a
secret in a query value, such as `?api_key=`, had it stored in the host log for
the Debian rotation window (daily, 14 generations), and every Referer sent to
these names was stored with it. The account cannot change the front log. ADR 0125
and ADR 0128 already keep query strings out of the logs of their own routes.

The main host retained this full format, including `/user-<user>/` panel routes.
slskd's browser hub can carry its session token in `access_token`, so the same
shared-log exposure applies there (ADR 0111, Refs #1451).

Readers of this log split on whitespace (path in field 7, status in field 9) or
parse the end-anchored `pmss_*` suffix of the lighttpd watchdog
(`scripts/lib/lighttpd/watchdogNginxLog.php`).

## Options Considered
- `access_log off` on public names: rejected here. It drops the watchdog's upstream
  evidence for the account's lighttpd; #1369 tracks an opt-in per account.
- `$uri` for the path: rejected. It is percent-decoded and normalized, so a path
  with an encoded space would log a literal space and shift every later field.
- The raw request path up to the first `?`, through a `map` on `$request_uri`:
  chosen.

## Decision
`template.nginx-conf` makes `pmss_public_noargs` the host default. It retains
the combined field order, request timing and watchdog suffix, with
`"$pmss_request_method $pmss_request_path $server_protocol"` for the request and
a literal `"-"` for the Referer. `$pmss_request_path` maps the raw path before
`?`, defaulting to `-` when unavailable. `$pmss_request_method` maps the method
from the original `$request` using `~^([A-Z_-]+) `, also defaulting to `-`.
URI error pages can rewrite `$request_method` to GET; the map preserves POST.

Every public, suspended and moved public-name server block retains its explicit
`access_log /var/log/nginx/access.log pmss_public_noargs;`. The full-request
`pmss_combined` definition is removed. Logging a full request line now requires
an explicitly defined format and an explicit `access_log` choosing it.

## Consequences
- Query values and Referers are omitted from the host's default access log,
  including panel routes and internal error-page redirects. A secret carried
  in an accepted path itself is still logged (out of scope; see #1369).
- Rejected requests retain address, time, status and size, without logging raw
  rejected bytes. The two map defaults preserve the request's three tokens.
- Watchdog classification and whitespace field positions are unchanged, so old and
  new lines parse alike. An unavailable variable logs `-`; a found but empty
  value writes nothing, which is why the maps need explicit defaults.
- Connections open across a reload log in the old format when they close.
  Lines already written remain until rotation; this change does not erase them.
- nginx `error.log` and the account's own lighttpd access log can still hold query
  values. Their logging, permissions and retention are unchanged (ADR 0337).
- The format and the server-block reference ship in the same update, and global
  setup rewrites `nginx.conf` on every `createNginxConfig.php` run, single-user runs
  included. A hand-added file naming `pmss_combined` must name
  `pmss_public_noargs` instead. A failed `nginx -t` names the offending file and
  line, stops the update, blocks account creation and the next nginx start,
  and leaves the running config in place (ADR 0234).

## References
- #1368, #1369, #1288, #1451; ADR 0111, ADR 0125, ADR 0128, ADR 0337.
