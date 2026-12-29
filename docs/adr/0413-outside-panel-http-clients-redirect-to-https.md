# ADR 0413: Outside panel HTTP clients redirect to HTTPS

Date: 2026-12-29
Category: security
Status: Proposed

## Context

The account panel uses Basic authentication. Browser navigations already get a
301 to HTTPS, but other clients can continue sending panel logins and requests
over plain HTTP. Interception permits impersonating that account in its panel
and WebDAV area; any reuse of an exposed password broadens the impact.
Keeping the login on an encrypted connection is a credible security reason for
the compatibility exception in AGENTS.md. Matching sibling paths is not the reason.

## Options Considered

- Keep non-browser HTTP proxying: preserves clients but permits continued
  cleartext authentication.
- Measure scheme usage or add an account switch first: delays the protection
  and adds a second policy path without changing the exposure.
- Redirect outside HTTP clients with 308, preserving local probes: chosen.

## Decision

In `template.nginx-user`, `/user-<user>/` returns 308 to
`https://$host$request_uri` for HTTP peers outside `127.0.0.0/8` and `::1`.
The wrong-account Basic check and existing navigation 301 remain first.
The 308 preserves the method, path and query. Later origin/document checks run
on the HTTPS request before proxying. Local diagnostic requests keep their
existing behavior. `/deluge-`, `/webdav-`, UI sublocations and HSTS are unchanged;
no shared map or per-account switch is introduced.

## Consequences

- Client migration / release note: change panel addresses to HTTPS. Apps and
  scripts that do not follow redirects or lose their login when following one,
  extensions configured with HTTP, and certificate-verifying clients on
  self-signed hosts can stop working. Device compatibility is not established.
- A redirect cannot recall credentials already sent over HTTP or protect that
  first request from an active network attacker. Configure HTTPS directly.
- Redirect logs contain the client-supplied user name without proof of a login;
  login readers also need an upstream status other than `-`.
- Reverting the template change and re-rendering account configs restores the
  previous behavior. No public name, certificate or listener is added.

## Security Review and Verification

The nginx advisory history includes request parsing (CVE-2013-2028) and TLS
session reuse (CVE-2025-23419). This transport policy does not remediate those
package vulnerabilities. The relevant attack here is cleartext Basic credential
interception, described in RFC 7617. Credential storage, primary/service
credential separation, secret-file permissions, Authorization forwarding and
log redaction are unchanged; redirects add no credential or secret-file output.

`NginxAccountDocumentOriginTest` exercises the rendered template through a Unix
socket (outside peer) and loopback TCP: query-preserving GET, RPC POST, extension
POST and WebSocket redirects; wrong-account 403; navigation 301; loopback GET
and POST proxying; and outside `/deluge-` POST proxying. Removing the 308 should
fail the outside redirect cases. Execution and that mutation check belong on
the testing VM/CI; devbox verification is changed-file PHP syntax only.

## References

- Issue #1436 and its approved review scope.
- [Lightweight nginx boundary](0009-nginx-lightweight-reverse-proxy.md).
- [Behavioral test requirements](0381-tests-run-the-code-and-fail-when-it-is-broken.md).
- [Basic authentication security](https://www.rfc-editor.org/rfc/rfc7617.html#section-4).
- [nginx security advisories](https://nginx.org/en/security_advisories.html).
- [nginx return directive](https://nginx.org/en/docs/http/ngx_http_rewrite_module.html#return).
