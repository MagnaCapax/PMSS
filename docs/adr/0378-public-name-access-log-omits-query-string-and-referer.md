# ADR 0378: Account public names log no query string and no Referer

Date: 2026-12-14
Category: data

## Status
Accepted

## Context
An account's public names (its username subdomain and mcx.fi names, rendered from
`pmssNginxUserSubdomainTemplates()`) set no `access_log`, so their requests went to
`/var/log/nginx/access.log` in `pmss_combined`. That format writes `"$request"`
(path and query string) and `"$http_referer"`. An application that carries a
secret in a query value, such as `?api_key=`, had it stored in the host log for
the Debian rotation window (daily, 14 generations), and every Referer sent to
these names was stored with it. The account cannot change the front log. ADR 0125
and ADR 0128 already keep query strings out of the logs of their own routes.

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
`template.nginx-conf` defines `$pmss_request_path` (the raw path before `?`) and
`pmss_public_noargs`: the `pmss_combined` fields in the same order, with
`"$request_method $pmss_request_path $server_protocol"` in place of `"$request"`
and a literal `"-"` in place of the Referer. The request-time field and the
watchdog suffix are byte-identical to `pmss_combined`. Every server block of the
public, suspended and moved public-name templates sets
`access_log /var/log/nginx/access.log pmss_public_noargs;`. The main host keeps
`pmss_combined`.

## Consequences
- Query values and Referers sent to public names are no longer written. A secret
  carried in the path itself is still logged (out of scope; see #1369).
- Watchdog classification and whitespace field positions are unchanged, so old and
  new lines parse alike. An empty variable logs `-`, so the request field always
  holds three tokens.
- The format and the server-block reference ship in the same update, and global
  setup rewrites `nginx.conf` on every `createNginxConfig.php` run, single-user runs
  included. If the two ever diverged, `nginx -t` fails and the running config stays.

## References
- #1368, #1369, #1288; ADR 0125, ADR 0128, ADR 0337.
