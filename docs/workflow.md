# Workflow & PR Expectations

## Before You Start
- Read `docs/architecture.md`, `docs/update.md`, and relevant ADRs.
- Review the source you plan to touch.

## While Implementing
- Keep changes small and focused; prefer additive evolution.
- Maintain idempotence and fail-soft behavior.
- Update comments and docs to match behavior.

## Validation
- Run local tests:
  - `php -l` on changed PHP files
  - `php scripts/lib/tests/development/Runner.php`
  - `scripts/testing/test-bash.sh` when touching shell scripts
- Capture dry-run rehearsals for updater changes.

## External Communications (Agents)
- Follow `soul.md` for all outbound communications (issues, PRs, discussions, releases, emails).
- Always append the signature `— Sampsa Pellervoinen 🌱` to external comments/messages.
- Commits must include `Co-Authored-By: Sampsa Pellervoinen <noreply@pulsedmedia.com>`.

## PR Checklist
- [ ] Code + tests + docs included
- [ ] ADR added/updated when decisions changed
- [ ] CI passes (see `.github/workflows/ci.yml`)
- [ ] No changes to vendor/third-party trees without approval

## Architectural simplification review (2027-01-01)

The mode-3 survey ranked tracked runtime files across operator and customer
trees, then inspected older RAID, diagnostic, configuration, statistics,
installer and report modules alongside the supplied candidates. RAID checks
already separate planning, execution and state publication; iostat shares
latest-report selection while retaining distinct CPU/disk value policies;
storage reports share section traversal. These observations did not establish
a safe, substantial net-negative arc within 20 files/2,000 changed lines.
The 904-line development helper is protected from autonomous changes by
[ADR 0056](adr/0056-development-runner-preserves-protected-work.md).

The architectural stop applies. Runtime LOC delta: 0; concepts delta: 0;
no behavior lock added; the simplification objective remains unmet. This
review record changes documentation only. Diff/whitespace review applies;
no PHP/shell files or symbols changed. Test execution stays on the testing
VM/CI; cooling-period files and the protected harness remain unchanged.

A subsequent survey inspected direct cgroup enforcement, allocation settings,
resource/traffic processing, sysctl rendering, managed installers and WireGuard
provisioning beyond the recent-file candidates. The IOPS setter accepts any
exact matching device line; the bandwidth writer uses the first device record
and refuses unreadable or NUL-containing state. Sharing their lifecycle would
need to retain those distinct policies. Dynamic-allocation settings also retain
cross-field bounds, beyond independent numeric ranges. Sysctl text projection
and archive installation already have shared traversal and execution paths.
WireGuard guide recovery and address synchronization both call
`wgDerivePublicKey()`, reaching the credential-transport prerequisite in
[the provisioning contract](contracts.md#wireguard-provisioning--scriptslibwireguardphp).
The architectural stop applies before implementation: runtime LOC delta 0;
concepts delta 0; no behavior lock added; the simplification objective remains
unmet. This follow-up changes only this record; verification is diff/whitespace
review, with test execution left to the testing VM/CI.
