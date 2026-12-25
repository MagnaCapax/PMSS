# ADR 0395: nginx per-account switches use the root store and fixed literals

Date: 2026-12-25
Category: architecture

## Status

Proposed

## Context

Public web applications need request bodies forwarded before an upload finishes.
Disabling nginx request buffering for every account would remove its slow-client
shield fleet-wide. The setting controls a shared service, so an account home file
cannot supply it (ADR 0213). Issue #940 requests an account opt-in.

## Options Considered

- Disable request buffering globally: changes the default for every tenant.
- Read a home switch or interpolate a stored directive: lets account-controlled
  state affect shared configuration or admits arbitrary nginx syntax.
- Store a boolean in the root-owned per-user record and emit a fixed literal.

## Decision

nginx-layer per-account switches live in `/etc/seedbox/config/users/<user>.json`
and each emits a fixed literal, never a stored string. `publicRequestStreaming`
defaults to false. Only a recognized true value for an active account without
moved state emits `proxy_request_buffering off;` on `/public-<user>/`, `/~<user>/`
and the HTTP/HTTPS public subdomain proxy locations, including existing mcx.fi
names. Missing, malformed, false or unreadable state keeps buffering enabled.
The toggle reader passes false explicitly and guards against the legacy
normalizer's acceptance of arbitrary truthy values.

`userConfig.php <user> --public-request-streaming=true|false` persists the store
before running `/scripts/util/createNginxConfig.php --user <user> --reload`.
Used alone, it exits after this refresh instead of continuing into account
service reconfiguration. Full or combined resource/service invocations keep their
existing flow. A failed write never triggers the refresh; a failed refresh exits
non-zero with the saved setting available for retry. Reload still requires a
passing `nginx -t`. This makes ADR 0213's store-only intent concrete for this flag.

## Consequences

- Buffered renders preserve the previous bytes, including whitespace.
- Streaming accounts expose their upstream app to slow uploads for longer;
  operators enable it deliberately per account.
- Panel, Deluge and WebDAV behavior, timeouts, body-size and connection limits
  stay unchanged. No hostname, certificate, DNS record or port is added.
- Render and CLI tests cover defaults, route scope, invalid input, inactive states,
  persistence/reload failures and retries. Execution stays on the testing machine;
  this devbox only checks changed PHP syntax.
