# ADR 0375: Deluge credential lifecycle boundaries

Date: 2026-12-10
Category: architecture
Status: Proposed

## Context

The operator-side `user/delugePasswords.php` combined auth-file editing, retired
credential recognition, WebUI hashing, synchronized writes and lifecycle policy.
Ensure and rotate independently generated, applied and reported a new credential.
Auth replacement tracked a found flag and maintained a separate append branch;
the start gate repeated its success check after each preparation attempt.

ADRs 0134 and 0199 require separate service credentials, bounded reads, guarded
account writes and preservation of existing configuration. The customer-side
credential helper has its own delivery contract and stays in the customer tree.

## Options Considered

- Keep the mixed module and its independent generated-credential paths.
- Share operator and customer credential implementations, requiring a new
  delivery dependency across the ADR 0016 boundary.
- Preserve the operator facade and signatures, separate existing responsibilities
  and consolidate only their repeated internal control paths: selected.

## Decision

Keep the existing include and every existing function signature. Move bounded
auth-file operations to `delugeCredentialAuth.php`, retired-value recognition to
`delugeCredentialLegacy.php`, and WebUI hashing and web-before-auth publication
with rollback to `delugeCredentialWeb.php`. Lifecycle policy remains in the facade.
The sibling modules are implementation parts loaded through that facade.

Use one generated-credential outcome helper with caller-selected diagnostics and
failure values: ensure retains its old credential on failure, while rotate returns
the empty string. Preserve existing-password WebUI synchronization as a separate
path. Iterate ensure then rotate through one credential-readiness gate, retaining
the final refusal event. Select the first matching auth slot or the append slot
before one assignment, and return the selected guarded writer's boolean directly.

## Consequences

- Runtime physical lines decrease from 268 to 243; nonblank lines after removing
  PHP comments decrease from 186 to 179. All four runtime modules are below 150 lines.
- Control-path concept ledger: remove the separate auth append branch, the
  writer-result wrapper, the second generated-credential outcome flow and the
  second readiness gate; introduce the shared outcome helper and ordered retry
  list. This ledger's net concepts delta is -2. Responsibility boundaries do not
  introduce alternate policies or implementations.
- Auth regexes, first-match precedence, CRLF handling, the 65536-byte read bound,
  refused-existing-file behavior, writer selection and mode 0600 remain unchanged.
- Web-before-auth order, original metadata/config rollback, ignored rollback
  failures, salt policy, existing-password returns, exception propagation and
  diagnostics retain their contracts. No credential validation is relaxed.
- Three reflection-based characterization tests lock these behaviors with
  intercepted operations and no host filesystem changes. They also support the
  unsplit include, exporting the shared helper only when it exists. Existing
  provisioning and credential tests continue through the public facade.
- Devbox verification is changed-file PHP syntax and source/symbol inspection.
  Test execution and dry-run fault scenarios belong on the testing machine/CI.

## Security Review

The reviewed [GitHub Security Lab advisory](https://securitylab.github.com/advisories/GHSL-2024-188_GHSL-2024-191_Deluge/)
describes WebUI file disclosure, SSRF, limited file writes and update spoofing
(CVE-2025-46561 through CVE-2025-46564), fixed upstream in 2.2.0. Disclosed
configuration can expose service credentials, hashes or sessions; authenticated
plugin execution can compromise the affected account. A separate service
credential prevents that disclosure from revealing the primary account password.
The refactor retains that separation and adds no credential logging, listener,
bind change, web endpoint, file-read route or customer-to-operator include.
Existing file guards, ownership selection, modes and generic diagnostics remain
at their original operation boundaries. This is a structural review; runtime
security and rollback fixtures have not been executed on the devbox.

## References

- [ADR 0134](0134-deluge-account-credential-rendering.md)
- [ADR 0199](0199-deluge-configuration-transformation-boundary.md)
- [ADR 0016](0016-customer-php-tree-separation-from-operator-scripts.md)
