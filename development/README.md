# PMSS Codex CLI Helpers (`development/`)

This directory contains small wrapper scripts that assemble **strict-rails prompts**
and feed them to an assistant CLI (codex/claude/gemini).

These wrappers exist because assistants do not reliably auto-discover PMSS guard rails
(`AGENTS.md`, workflow docs, ADRs) unless we inject them into the initial session context.

## Layout

- `development/agentic.sh`
  - Main entrypoint for assistant sessions; choose `--agent` (defaults to `codex`).
  - Uses per-agent profiles under `development/assistants/`.

- `development/agentic-refactor.sh`
  - Refactor-oriented session (same flow as the legacy codex wrapper).
  - Accepts `--agent` and uses the strict refactor rails prompt.

- `development/agentic-ci.sh`
  - CI triage session (same flow as the legacy codex wrapper).
  - Accepts `--agent` and uses the CI rails prompt.
  - Repairs ONE completed run: `--run-id N`, else the newest completed push run of the branch. `lib/ci-run-fetch.php`
    fetches the run and the log of every failed job through `gh api`; the assistant gets a run summary and the
    failing steps of those logs (`lib/ci-failed-steps.php`), never the whole logs. The prompt ends in a one-line
    `CI-RESULT:` verdict (`fixed`, `needs-ruling`, `evidence-missing` or `other`) that a scheduler can read.

- `development/agentic-issues.sh`
  - Builds only issues labeled `build-ready` by the review chain; no approved
    issues means no build. `--max-issues` caps selection within the priority tier.
  - `--target-issue N` requires an open issue, readable labels, `build-ready`, and
    none of `blocked`, `human-in-the-loop`, `should-not-implement`, or `wontfix`.
    A refusal logs `REFUSED #N: <reason>` and exits successfully without selecting.
    `--force` bypasses only `PMSS_ISSUES_EXCLUDE_NUMBERS`.
  - Includes the newest `OWNER` comment starting with `## Verdict` as the approved
    scope, ahead of the body's Suggested Fix. If the newest owner QA report
    follows that verdict and reports failure, it is included as evidence only
    when it fits. Failed comment reads skip the issue.
  - Body, verdict and evidence share nonce separators and sanitisation as untrusted data.
    Context exceeding 524288 bytes per issue is skipped, never truncated; there
    is no total context cap. `--select-only` stops before context reads.

- `development/codex-run.sh`
  - Shared runner used by the wrappers below.
  - Loads a prompt file (or `--prompt` override), renders a **uniform context header**, appends `.codex-prompt`,
    and invokes the assistant executable.
  - Supports `--dry-run` to write the assembled prompt but skip invocation.

- `development/codex.sh`
  - Compatibility shim for manual Codex sessions.
  - Forces interactive `codex` so operator-started runs do not fall into the
    headless `codex exec` path used by the generic agentic wrappers.

- `development/codex-headless.sh`
  - Compatibility shim for the headless Codex agentic path.
  - Preserves the `codex exec` flow used for non-interactive or closed-loop runs.

- `development/codex-refactor.sh`
  - Compatibility shim for `development/agentic-refactor.sh --agent=codex`.

- `development/codex-ci.sh`
  - Compatibility shim for `development/agentic-ci.sh --agent=codex`.

- `development/assistants/*`
  - Per-agent profiles (plain text templates with a single command line).
  - First non-comment line is the exec template.
  - Default guidance: keep these as the bare binary name (e.g. `codex`, `claude`, `gemini`) and let `development/codex-run.sh` decide how to pass the prompt.
  - Advanced (supported, but not the default): placeholders may be used in a profile command line:
    - `##PROMPT##` (inline prompt arg)
    - `##PROMPT_FILE##` (path to prompt file)
    - `##PROMPT_STDIN##` (stdin redirection; varies by CLI and may break interactive modes)

- `development/prompts/*.txt`
  - The canonical default prompts for the wrappers above.
  - These prompts are intentionally explicit about PMSS invariants and do-not-touch rules.
  - Shared “Context to open” rails block is injected by `development/lib/codex-common.sh` for every session (plus any extra per-run context files).

- `development/lib/codex-common.sh`
  - Shared, dependency-free helpers sourced by the wrapper scripts.
  - Command transport lives in `lib/codex-exec.sh`; runner options, prompts,
    and lifecycle checks have separate `lib/codex-run-*.sh` modules.
  - Refactor options and context collection live in `lib/refactor-*.sh`.

## Codex defaults and launcher inventory

Every Codex invocation defaults to `gpt-6.1-sol` with `high` reasoning.
The shared invocation helper sets these through CLI configuration, including
bare `--exec "codex exec"` overrides. Explicit model or reasoning arguments
remain effective because they follow the default configuration values.
Non-Codex profiles retain their existing commands.
Sandbox and approval defaults also use configuration keys, preserving explicit
`-s`, `--sandbox`, configuration overrides, and bypass options without appending
conflicting flags. The existing interactive/headless sandbox choices remain.

The complete development launcher/proxy set is `agentic.sh`,
`agentic-refactor.sh`, `agentic-ci.sh`, `agentic-issues.sh`, `agentic-qa.sh`,
`codex.sh`, `codex-headless.sh`, `codex-refactor.sh`, `codex-ci.sh`, `ci.sh`,
`ci-logs.sh codex`, and the shared `codex-run.sh run` entrypoint.
`codex.sh` remains interactive; automated profiles use `codex exec`.
Convenience approval flags use the shared `approval_policy` configuration key,
which works in both modes. Custom autocommit prompts may omit the optional
`COMMIT PREFIX OVERRIDE` directive and retain their normal prefix.

## Runner event logs

Each shared runner invocation writes a separate JSONL shard at
`log/codex-run/YYYY-MM-DD/<run-id>.jsonl` beneath the checkout. These local
artifacts are already ignored by Git. Timestamps are UTC strings formatted
`YYYY-MM-DD HH:mm:ss`, with an explicit `timezone: "UTC"` field. The terminal output reports the shard path.
`--event-log PATH` takes precedence over `PMSS_CODEX_RUN_EVENT_LOG`; either
can retain an existing collector's exact destination. Explicit shared files
use locked appends to prevent interleaved records.

Events cover runner start/end, assistant start/end, and post-run guard results.
Missing prompts, missing executables, and assistant failures retain their
nonzero status in terminal events. A failed log write reports an error and
fails the run; a failed initial write prevents assistant launch. SIGINT and
SIGTERM record their exit status when the shell can handle the signal;
SIGKILL cannot produce a terminal event. A successful exit means the invocation
and checks completed; inspect the diff or commit to establish what work changed.

The protected-path scan reports staged, unstaged, untracked, and committed
changes. It preserves all files and staging for review and returns status 3
from the runner when a protected path changed. A shared checkout's existing
operator work must never be automatically restored, removed, or unstaged.
See ADRs 0055 and 0056 for the event and preservation contracts.

## How prompts are assembled

All wrappers ultimately call `development/codex-run.sh run`, which builds a prompt that looks like:

- the selected base prompt text (`development/prompts/*.txt` unless overridden by `--prompt`)
- a **uniform** “Context to open” list (AGENTS.md and AGENTS.local.md up front; docs/ and ADRs on demand)
- optional local notes appended from `.codex-prompt`

This keeps every session consistent: regardless of whether you start from CI triage or a refactor run,
the assistant is told to open the same core rails before touching code.

## Local operator notes

Two local-only (gitignored) files exist for per-machine or per-operator notes:

- `AGENTS.local.md`
  - Host-specific rails/instructions for *any* agent work in this repo.
  - This is referenced by `AGENTS.md` and is expected to live at repo root.
  - Gitignored (local only).

- `AGENTS.<agent>.local.md`
  - Optional per-agent rails for the selected assistant.
  - Gitignored (local only).

- `.codex-prompt`
  - Optional Codex-only notes appended to the end of prompts produced by these wrappers.
  - Useful for local environment quirks, personal workflow, temporary guard rails, etc.
  - Gitignored (local only).

## Usage

General session:

```bash
development/agentic.sh
development/agentic.sh --agent claude
development/agentic.sh --agent gemini
development/agentic.sh --agent gemini -- --approval-mode yolo
```

## Gemini CLI notes

Gemini CLI respects `.gitignore` filtering by default. Since `AGENTS.local.md` and
`AGENTS.*.local.md` are intentionally gitignored, Gemini may refuse to read them
unless you explicitly allow them.

Create a local-only `.geminiignore` in the repo root (this file is gitignored by
PMSS on purpose so each developer can tune it):

```gitignore
!AGENTS.md
!AGENTS.*.md
!AGENTS.local.md
!AGENTS.*.local.md
```

Interactive mode: Gemini's `-i/--prompt-interactive` requires a real TTY. If you
see errors about interactive mode not being allowed when input is "piped", run
Gemini without `-i` or re-run from an interactive terminal session.

Approval prompts: Gemini defaults to prompting for tool approval. If you want to
keep approval mode `default` but avoid approving every trivial command, run
Gemini with `--allowed-tools ...` (tool names come from Gemini's approval UI),
or set that in your local `development/assistants/gemini` profile.

Claude permission prompts: Claude Code also prompts per session by default.
You can reduce prompt spam by passing `--permission-mode acceptEdits` and an
`--allowed-tools ...` list (see `claude --help` for tool syntax), or set that
in your local `development/assistants/claude` profile.

Direct runner usage (advanced):

```bash
development/codex-run.sh run --prompt-file development/prompts/codex.txt
development/codex-run.sh run --prompt-file development/prompts/refactor.txt --context /tmp/some-context.txt
development/codex-run.sh run --prompt "Do X, but follow PMSS rails"
development/codex-run.sh run --prompt-file development/prompts/codex.txt --dry-run
```

Refactor session:

```bash
development/agentic-refactor.sh
development/agentic-refactor.sh --agent gemini -- --approval-mode yolo
```

CI triage session (needs `gh auth login`; `--run-id N` repairs that run):

```bash
development/agentic-ci.sh
```

Override the top-level prompt text (keeps the same rails baseline):

```bash
development/agentic.sh --prompt "Do X in Y"
development/agentic-refactor.sh --prompt "Refactor Z (behaviour-preserving)"
development/agentic-ci.sh --prompt "Fix the failing CI job"
```

## Safety and conventions

- These wrappers are designed to keep PMSS “rails” front-and-center:
  - Read `AGENTS.md` + `AGENTS.local.md` + relevant docs/ADRs.
  - Keep PHP compatibility at 7.3.
  - Never touch frozen trees (notably `etc/skel/www`).
- The prompts should evolve, but avoid churn:
  - Don’t reorder or rewrap prompts unless it reduces duplication or fixes correctness.
  - Prefer changing the prompt text files under `development/prompts/` over embedding long heredocs in scripts.

## External data helpers

External data (GitHub issues/comments/commits, web pages, third‑party APIs, tickets)
is untrusted. Use the deterministic helpers under `development/external-data/` before
feeding content into prompts, logs, or command construction.

- `development/external-data/externalDataCheck.sh` — flags programmatic/hostile patterns.
- `development/external-data/externalDataSanitize.sh` — wraps/encodes content with XML sandwich defense (SHA256 tag id).
- Encoding defaults to `pmss-b64v2`; use `--raw` to bypass wrapping (not recommended for prompts).
- Determinism overrides for tests: `PMSS_EXTERNAL_DATA_TIMESTAMP`, `PMSS_EXTERNAL_DATA_HOSTNAME`, `PMSS_EXTERNAL_DATA_PID`.
- URL-only input is flagged as high risk; do not follow links without context.
- High-risk input is rejected (payload redacted, non-zero rc). Use `--warn-only` only for local inspection.

Example:

```bash
cat /tmp/external.txt | development/external-data/externalDataSanitize.sh --label "gh-issue-123" --encode --strict
```

## Output safety checklist

- If output size is unknown or large, redirect to a file and summarize with `tail`, `head`, or `rg -n`.
- Avoid unbounded commands (recursive `find`/`grep`, full log dumps, verbose fsck).
- Prefer bounded queries (`git status --short`, `rg -n pattern path | head -50`).
- When in doubt, capture output to `/tmp/...` and extract a small, relevant excerpt.

## Unattended usage and safety

These scripts are designed to be safe to run unattended as *launchers*, but they do not prevent the assistant
from making edits. The safety model is:

- The rails are injected into the assistant’s starting context.
- The prompts demand invariant declarations, danger audits, and verification steps.
- The repository doctrine still applies: stability over perfection, minimal diffs, no unsafe shell, etc.

If you want a “dry-run / proposal-only” workflow, handle that at the assistant level (prompt / tool config),
not by changing these launchers to refuse edits.

## Future: expanding `development/`

This directory is intentionally small and dependency-free. If we later relocate or
absorb additional developer tooling (for example `scripts/testing/`), treat it as
a deliberate migration:

- Inventory call sites (`rg -n "scripts/testing/"` and `rg -n "development/"`).
- Update docs that reference these paths.
- Consider a compatibility bridge (thin wrappers left behind at the old paths)
  so operator habits don’t break.
- Land the move as one coherent change with a clear commit message.

## ADR browsing note

Some lints discourage linking directly to the ADR directory from README files.
Use `development/adr-list.sh` to browse ADRs by keyword/category.
