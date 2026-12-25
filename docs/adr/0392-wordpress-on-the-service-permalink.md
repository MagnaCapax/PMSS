# ADR 0392: Publish an account-owned WordPress blog on the service permalink

Date: 2026-12-25
Category: architecture

## Status

Accepted

## Context

A customer wants a blog at the permanent service name without managing SQL grants,
a new hostname, public ports or a stack of hand-written proxy rules. The existing
MariaDB preset shares the media network. Its credentials and lifecycle belong to
other applications. Public nginx forwards `/blog/` as `/public-USER/blog/`.

## Options Considered

- Reuse a customer's SQL service. This couples deletion, credentials and capacity
  to unrelated databases and fails on accounts without one.
- Publish the WordPress Apache image on loopback. Other tenants can reach that
  port and another process can acquire it after a stop.
- Use Docker Official Images for WordPress FPM, MariaDB and nginx. One extra
  nginx worker provides a private HTTP socket and preserves public paths for
  static files, redirects, PHP, cookies and pretty links. No image build or WP-CLI.

## Decision

Configure reuses its POST/XHR and password gate. The publish action names the
exact service permalink. It creates no DNS, certificate or port. HTTPS must
already verify locally. This uses the existing public-folder feature (ADRs
0025, 0039, 0040, 0150), never the shared panel origin or cluster name.
The new exposure-lint pin only permits Configure to compute that existing name.
Missing helper delivery leaves other controls available (ADRs 0016 and 0022).

The customer worker serializes installation under `~/.pmss-wordpress`. It uses
the account socket, a private Compose project, separate database and site volumes,
and three independent random passwords. The account password stays in Configure.
Only the database receives its root credential. WordPress gets its own SQL user.
Its initial administrator password goes to the container on stdin. The two private
files are mode 0600. Installation status and panel logs never contain credentials.

The worker verifies database readiness, the administrator and its password before
starting the web container. The opt-in lighttpd fragment is customer-owned (ADR
0032). It matches only the service host and blog path and uses the trusted nginx
scheme (ADR 0153). The internal prefix is removed on the request side. Lighttpd
path mapping would also rewrite response cookies. A local TLS login-form check
must succeed before Configure offers the admin link.

## Consequences

- Installation requires Docker Compose and space in the customer's quota. Existing
  installations retain their project configuration across skeleton updates.
- A compromised plugin or administrator can control the site, uploads and blog
  database. They receive neither a Docker socket nor the customer's home. Keep
  core, plugins and images patched. The public setup endpoints stay blocked.
- No automatic deletion after a partial install. A retry reuses its project.
  For an interrupted database bootstrap, preserve the project and volumes for
  inspection before starting over. See [operations and rollback](../docker-help.md#host-a-wordpress-blog).

## References

- [WordPress official image](https://github.com/docker-library/docs/tree/master/wordpress)
  and [core installer](https://developer.wordpress.org/reference/functions/wp_install/)
- [MariaDB image health checks](https://mariadb.com/docs/server/server-management/automated-mariadb-deployment-and-administration/docker-and-mariadb/using-healthcheck-sh)
- [WordPress security releases](https://wordpress.org/news/category/security/)
  and [MariaDB security fixes](https://mariadb.com/docs/server/security/cve/community-server)

## VM verification

Use a disposable offline PMSS fixture with rootless Docker, Compose and the three
images cached. Provision `fixtur01` with billing service ID `49382617` and a locally
trusted test certificate for `1995441b97134134.mcx.fi` on the loopback public vhost.
Never request a public certificate for a test fixture. Check that an occupied
`~/www/public/blog` blocks publication. Move the fixture directory aside and use
**Configure → WordPress → Install WordPress and publish**. Confirm the login
requires reauthentication and the page source and logs omit the password.

As `fixtur01` run `bash development/wordpressVm.sh --publish-test-post` from a
readable copy before rotating the initial password. This tests static assets,
setup denial, cookies, dashboard login, REST nonce, post creation, canonical
URL and anonymous access. Save the printed slug. Run `docker compose down` and
`docker compose up -d` in `~/.pmss-wordpress`. Once the database is ready, rerun
the script with `VERIFY_SLUG` set to that slug to test persistence without a write.
