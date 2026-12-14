# ADR 0117: Share one bcrypt hash between shadow and htpasswd

Date: 2026-10-18
Category: security
Status: Accepted

## Context

`changePw.php` generated separate shadow and htpasswd hashes. On Debian 11+, PAM commonly generated `$y$` in shadow, and unsuspend copied that hash into htpasswd. Measured on stock Debian and a production Debian 12.15 host, `$2y$` is the only format accepted by all four readers: pam_unix, lighttpd, the PHP panel session check, and rclone rcd. Debian 10 pam_unix rejects `$2y$`.

## Options Considered

- Keep separate hashes and change unsuspend's copy. This preserves drift between the two stores.
- Change readers to accept yescrypt. The PHP and rclone readers do not share one usable yescrypt implementation.
- Generate one bcrypt hash and write it to both stores where PAM supports it.

## Decision

On Debian major version 11 or newer, `changePw.php` generates one `$2y$` hash with `password_hash(PASSWORD_BCRYPT)`, feeds `username:hash` to `chpasswd -e` on stdin, and writes that same hash to the account-owned htpasswd file. Debian 10 and unreadable or nonnumeric versions retain `passwd` and `htpasswd -B`; `passwd` now receives plaintext only on stdin. Bcrypt uses at most the first 72 input bytes, the same limit already present in `htpasswd -B`.

## Consequences

- A successful reset on Debian 11+ leaves both stores with the same portable hash, and unsuspend can copy it without changing its behavior.
- A failed shadow update aborts before the htpasswd write. A later htpasswd failure is still reported as a partial credential sync.
- Debian 10 retains its established hashes and reader limitations.
- Shadow remains root protected; htpasswd retains the account-owned managed writer and mode. Neither plaintext nor hash is passed on the shadow updater command line. The per-user htpasswd is readable by the account and services using it, so a copied hash exposes offline guessing potential if that account is compromised; reusing the existing file does not widen access.
- Internal callers pass the account credential to changePw, qBittorrent, and htpasswd on stdin.

## Amendment (Proposed): preserve populated web-login entries on unsuspend (GH #1334)

Unsuspend replaces an existing non-empty account web-login hash only with a
`$2b$` or `$2y$` shadow hash. Other shadow formats can destroy the only entry
the PHP panel and rclone can check, and no plaintext is available to re-hash.
The writer's keep mode uses the account's own line from the verified read;
unrelated lines and empty hash fields do not count. Unsafe or unreadable files
remain failures, not successful keeps. Explicit password writes retain replacement.

Restore-if-missing can still write a non-portable shadow hash into an absent
file, which is better than no file. Missing or empty account lines likewise
receive the shadow hash. This guard repairs no existing yescrypt entry: the
password must be set again through the password tool, which writes both stores.
After a plain Unix-only `passwd`, unsuspend no longer replaces a populated web
login with a non-portable hash; replacing a known password uses `changePw.php`.

An unusable stored format still refuses authentication. Configure explains the
format problem, says nothing changed and asks for the account password to be
set again. Sign-in retains its generic refusal. Both log only the constant
`reason=unsupported-hash`, never a password or hash.

Security review: htpasswd exposure permits offline guessing and a recovered
account password can expose the panel, account files and SSH access. The account
credential remains hashed, separate service credentials remain separate, and
the managed writer retains mode `0640` and account ownership. No new listener,
public endpoint or shadow access from customer PHP is introduced. Lighttpd's
[CVE-2015-3200](https://security-tracker.debian.org/tracker/CVE-2015-3200)
(authentication log injection) and
[CVE-2011-4362](https://security-tracker.debian.org/tracker/CVE-2011-4362)
(authentication parser out-of-bounds read) reinforce constant diagnostics and
retaining the existing parser, CSRF, comparison and filesystem guards.

## References

- `docs/contracts.md`: changePw command contract.
- `docs/adr/0016-customer-php-tree-separation-from-operator-scripts.md`: panel helper placement.
- [PHP password_hash manual](https://www.php.net/manual/en/function.password-hash.php): `$2y$` and the 72-byte limit.
- [Debian shadow security tracker](https://security-tracker.debian.org/tracker/source-package/shadow): reviewed for the command's attack surface; the listed `chfn`/`chsh` field injection history does not change this stdin-only `chpasswd` use.
