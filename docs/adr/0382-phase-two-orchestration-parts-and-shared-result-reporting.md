# ADR 0382: Phase-two orchestration parts and shared result reporting

Date: 2026-12-17
Category: architecture
Status: Proposed

## Context

The 552-line phase-two entrypoint combined lock acquisition, web-stack setup,
package recovery, host policy, installers, account maintenance and completion.
Three completion checks separately dispatched the same soft-failure policy.
Distribution data and the shutdown callback's cron-restored reference span phases;
wrapping each phase in a function would introduce a new state-passing interface.

## Options Considered

- Keep the combined entrypoint and its repeated result handling.
- Introduce phase objects or functions with an explicit execution-context record.
- Include bounded phase parts in the entrypoint scope and share result reporting.

## Decision

Keep the public command, dependency loading, recovery registration and lock
ownership in the entrypoint. Extract lock definitions, then the ordered
preflight, system, service, application, account and finalization bodies into
`scripts/lib/update/step2*.php`. These parts execute only through the existing
entrypoint, with its scope, command bytes and profiling order preserved.
Keep the two inventoried account-path operations in their existing lexical
owners in the entrypoint, including the web-stack helper. The inventory is unchanged.

Report nonzero completion statuses through `pmssUpdateStep2HandleSoftResult()`
in the existing classification module. Callers retain the ownership result's
strict `true` requirement, benchmark integer conversion, diagnostic reasons and
permission-event ordering. Combine cron recovery's short-circuit guards without
changing their order. Inline the installer basename used only for filtering.

## Consequences

The entrypoint is under 150 lines; each extracted part is under 100 lines. Runtime
physical LOC decreases by four. Independent completion-result dispatches fall
from three to one, and one derived installer binding disappears. No alternate
entrypoint, execution mode, credential mechanism or policy is introduced.

Include scope remains an intentional coupling: changing phase parts to function
calls would require preserving cross-phase state and shutdown references.
The flow fixture expands these includes for execution, runs the real package
phase and classifier, and intercepts host operations. Behavior locks check exact
failure payloads and continuation, installer selection, cron recovery, quota and
service ordering, BFQ restoration and actual modes on private fixture trees.
Execution and mutation checks belong on the testing VM; devbox checks PHP syntax.

Security review retains the existing lighttpd permission actions and system-account
process boundary. Credential generation, hash storage, logging/redaction and
bind/port exposure paths are unchanged. Existing authentication-log injection
(CVE-2015-3200) and alias traversal (CVE-2018-19052) illustrate why those boundaries
matter; see [Ubuntu USN-4775-1](https://ubuntu.com/security/notices/USN-4775-1).
Disclosure of an authentication hash could permit offline guessing; the existing
root-owned, mode-0640 legacy password file policy is preserved verbatim.

## References

- [Update workflow](../update.md)
- [Step classification policy](0014-update-step2-step-error-classification-policy.md)
- [Tests execute the affected code](0381-tests-run-the-code-and-fail-when-it-is-broken.md)
