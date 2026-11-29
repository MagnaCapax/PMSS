# ADR 0348: Public-host listing labels hide the account prefix

Date: 2026-11-29
Category: security

## Status
Proposed

## Context
The public subdomain vhost also answers username-free service and cluster
permalinks. Both listeners proxy to `/public-<user>/`, which lighttpd prints
in its directory-listing title and heading. This links an account name to a
shared permalink, contrary to ADRs 0118 and 0150 (Refs #1325).

The prefix also keeps root-level panel and application mounts out of the
public-host route. Managed Invidious routing and customer configuration can
match it, so changing the upstream path would change existing behavior.

## Options Considered
- Remove or replace the upstream prefix: changes mount reachability or
  prefix-dependent application routing.
- Disable listings: removes the public-folder behavior preserved by ADR 0025.
- Replace only the listing-label literal in HTML: retains upstream routing
  and listing availability, using nginx's built-in substitution module.

## Decision
Both public proxy locations replace `Index of /public-<user>/` with
`Index of /`. nginx's default `text/html` scope applies; `sub_filter_once off`
replaces both title and heading, including their nested-directory suffixes.
Clear upstream `Accept-Encoding` so compression cannot hide the matched text.
The shared public-proxy fragment owns all three directives.

Debian's package rules enable `http_sub_module` in the nginx-full build used
on Debian 10, the core build on Debian 11 (nginx-full depends on it), and the
nginx binary on Debian 12. No package or module installation is introduced.
Custom nginx builds must include it; the existing `nginx -t` gate still
refuses activation of an invalid generated configuration.

## Consequences
Listings stay enabled, and their labels omit the internal account prefix after
normal configuration regeneration. Upstream paths, authentication, WebDAV,
application routes and listing links retain their existing configuration.
Non-HTML bodies are not filtered. Customer HTML containing the exact listing
label is also substituted; other occurrences of the account prefix remain.
Public locations request uncompressed upstream responses, and nginx removes
Last-Modified from filtered HTML by default. Redirect handling is unchanged; the unmeasured
redirect concern in #1325 is outside this listing-label correction.

`NginxPublicListingPrivacyTest` checks both rendered locations and provides an
optional real-nginx fixture over private UNIX sockets. It covers root and nested
labels, both location bodies, preserved upstream paths and links, HTML without
the matching label, plain text, and clearing upstream compression negotiation.
TLS transport is replaced only in the fixture. Execute it on a testing machine;
devbox verification is changed-file PHP syntax only.

## Security Review
The exposed value is an account identifier, not an authentication credential.
The relevant risks are overly broad body rewriting and accidental exposure of
root-level mounts. Retaining the proxy prefix and a literal HTML-only match
bounds those risks. Primary/service credential separation, secret permissions,
logging, listeners, certificate selection and public names are unchanged.
nginx's advisory history includes client-certificate authentication bypass
through TLS session reuse (CVE-2025-23419) and HTTP/3 memory disclosure
(CVE-2024-34161); this template correction changes neither TLS configuration
nor nginx binaries and makes no claim to remediate those defects.

## References
- [nginx substitution module](https://nginx.org/en/docs/http/ngx_http_sub_module.html)
- [nginx security advisories](https://nginx.org/en/security_advisories.html)
- [Debian 10 build rules](https://sources.debian.org/src/nginx/1.14.2-2%2Bdeb10u4/debian/rules/)
- [Debian 11 build rules](https://sources.debian.org/src/nginx/1.18.0-6.1%2Bdeb11u3/debian/rules/)
- [Debian 12 build rules](https://sources.debian.org/src/nginx/1.22.1-9%2Bdeb12u9/debian/rules/)
- [lighttpd 1.4.53 listing markup](https://github.com/lighttpd/lighttpd1.4/blob/lighttpd-1.4.53/src/mod_dirlisting.c)
- ADRs 0025, 0038, 0039, 0040, 0118 and 0150.
