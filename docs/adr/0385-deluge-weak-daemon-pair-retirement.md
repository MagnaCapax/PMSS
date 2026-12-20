# ADR 0385: Retire weak Deluge daemon pairs under the account identity

Date: 2026-12-20
Category: security

## Status
Proposed

## Context
Refs #1331. An existing RSA-1024 daemon certificate prevents Deluge starting
when the host TLS security level rejects it. Deluge regenerates its pair only
when a file is absent. The approved review confines repair to a stopped daemon,
retaining both old files and leaving authentication and torrent state intact.

## Options Considered
- Manual repair: reaches only accounts whose failure an operator notices.
- Lower the TLS security level: retains the rejected key and weakens policy.
- Copy or remove the pair as root: violates ADR 0121's account authority rule.
- Rename the pair as the account before the watchdog starts Deluge: chosen.

## Decision
The existing stopped-daemon applier gate (ADR 0288) invokes
`pmssDelugeApplyDaemonKeys()`. Root first checks the independent `deluge-ssl`
backoff and skips absent certificates unless the SSL directory or key is a
symlink. Other states reach one bounded account PHP process via
`pmssAccountPathRun()`. A Bash wrapper closes inherited lock descriptors,
including two-digit descriptors, before executing PHP with code on stdin.

The account process refuses a substituted SSL directory and non-regular,
symlinked or foreign-owned pair entries before handling missing files. It reads
at most 64 KiB of certificate data, checking the opened inode, and inspects the
public key with PHP's OpenSSL extension. Only RSA keys below 2048 bits trigger
retirement: rename the private key first, then the certificate, in place with a
shared `.weak-YYYYmmddHHMMSS` suffix. Both backup targets must be absent.
Root parses no child output. A failed repair warns; a timeout records only
`deluge-ssl`; successful certificate removal logs one account event.

## Consequences
Current RSA and EC pairs remain unchanged. Backups preserve ownership and
modes, with no root-held key copy or private-key parsing. Account and service
passwords remain separate and untouched; this adds no endpoint, port or bind.
A leaked private key exposes the service TLS identity, making preservation of
its permissions necessary; it grants no primary credential through this change.
Deluge's historical WebUI directory traversal and CSRF vulnerabilities
(CVE-2017-7178 and CVE-2017-9031), and the later WebUI file disclosure, SSRF
and limited file writes (CVE-2025-46561 through CVE-2025-46564), reinforce the
need to keep parsing and file mutation under account authority and exclude key
material from logs. The latter advisory also covers client update spoofing.

The two renames are not a transaction. If the second fails, the first backup
remains and the warning exposes the failure; the now-missing private key permits
Deluge to regenerate. The existing watchdog start path remains unchanged.
Operators can restore the retained pair as the account while Deluge is stopped.

`DelugeDaemonKeysTest` covers algorithms, missing pairs, repeat convergence,
unsafe entries, backup collisions, lock-descriptor closure and timeout state.
The devbox runs changed-file PHP syntax checks only. Hermetic test execution
and the one-time store-version daemon check against an old pair remain for
the testing machine; no live daemon or dry-run execution occurred here.

## References
- [ADR 0121](0121-root-operations-and-account-controlled-objects.md)
- [ADR 0288](0288-deluge-upload-cap-ownership-and-stopped-writes.md)
- [Debian DSA-3856-1](https://www.debian.org/security/2017/dsa-3856)
- [GitHub Security Lab's Deluge advisory](https://securitylab.github.com/advisories/GHSL-2024-188_GHSL-2024-191_Deluge/)
- [OpenSSL security levels](https://docs.openssl.org/3.0/man3/SSL_CTX_set_security_level/)
