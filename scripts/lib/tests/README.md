# Test Layout

- `development/` – fast, hermetic tests (run with `php scripts/lib/tests/development/Runner.php`).
- `production/` – post-provision probes intended for live hosts (run manually via
  `php scripts/lib/tests/production/Runner.php`).
- `integration/` – end-to-end tests on live servers (create/destroy real resources,
  run manually as root).
- `common/` – shared utilities such as `TestCase`.

Torrent-client resolver, catalog, proxy, and launch fixtures stage their account
and build files through `TestCase::pmssTorrentClientStoreFixture()`. Callers keep
selection links, projection contents, executable modes, and service settings
explicit so missing capabilities and unavailable selections remain observable.

Keep development tests free of network/system side-effects; production tests may
rely on real services but should remain read-only. Integration tests are
destructive — see `integration/README.md` for safety and requirements.

Fixture trees use `TestCase::pmssWriteFiles($baseDir, $files, $dirMode)` for
ordered relative-path/content maps. It reuses the checked single-file writer,
preserves payload bytes and existing directory modes, and leaves empty maps
untouched. Each caller retains its temporary-root and data-generation policy.
Use the same writers for synthetic proc/sysfs and installed-config trees; remove
parent-directory creation that the writer already supplies. Keep empty directories
explicit when they represent an absent counter, and pass the original directory
mode. Single-use fixture/assertion wrappers can stay inline with their case table.

File-only fixture adapters use `pmssWriteFile()`, `pmssWriteRelativeFile()`,
`pmssWriteTempFile()` or `pmssWriteSerializedFixture()` directly. Keep JSON
encoding flags, deliberate trailing newlines and non-default directory modes at
the caller; the shared writer owns parent creation and write-failure assertions.

Torrent-client store, launch, stopped-settings and throttle fixtures use
`TestCase::pmssMakeCallbacks()` for fixed operation results, including empty
arrays and null. Pass an event array only when calls must be recorded. Keep
stateful, argument-dependent and throwing callbacks explicit; scalar options
such as build versions and attempt budgets remain ordinary values.

Command-step fixtures use `TestCase::pmssMakeStepRunner($steps, $exitCode)` to
record ordered `[description, command]` pairs and return a fixed status without
executing commands. Log capture uses `pmssMakeArrayLogger($messages)`. Both
retain the caller's array by reference, including when it is reset between
calls. Callbacks with additional side effects or changing results stay explicit.

CLI fixtures use `TestCase::pmssExecArgvCommand()` for literal argument vectors
with environment overrides and captured results. Compound or asynchronous shell
fixtures use `pmssBuildArgvCommand()` for their literal portions; environment
prefixes share `pmssBuildCommandEnvironmentPrefix()`. Keep redirections, working
directories and environment removal at the caller. Run fixtures only on testing
machines, never on the control host.

PHP script and sudo/env fixtures use the same argv helpers; keep sudo's `env`
assignments in its argument vector so they apply to the elevated child. Use
`pmssBuildArgvCommand()` for asynchronous launches that own their process and pipes.

Use `pmssExecShellCommand()` for shell fixtures that need an exit status, joined
output, or output lines; use `pmssRunShellCommand()` when raw stdout bytes suffice.
Pass an empty stderr redirect to preserve inherited stderr, or the original
redirect when it is suppressed or saved separately. Keep asynchronous process
ownership and pipe handling explicit in fixtures that exercise those lifetimes.

Decode expected array payloads with `pmssDecodeJsonArray()` or read JSON fixture
files with `pmssReadJsonArrayFile()`. These helpers retain the array assertion;
keep payload checks and specific failure messages at the caller.

## Root-run account-path operation ratchet

`AccountPathOperationStaticTest` retains its existing source contracts and adds
the shared scanner in `development/accountPathRatchet/`. It scans operator PHP
under `scripts/`, including top-level entrypoints and untracked new files.
Customer trees, bundled vendor code, test tooling and inert fixtures are excluded.
The older PHP/shell scan and its line/SHA1 reviews remain enforced separately.

The scanner covers direct ownership/mode changes, creation, copying, renaming,
deletion, symlinks, writes, archive `extractTo()` and mutation commands launched
through PHP shell APIs or updater wrappers. It tokenizes whole files, propagates
home/account-writable path sources through assignments, foreach, same-file
arguments and returns, then examines every call independently. Safe account
commands must wrap the entire executed expression. A neighboring helper call,
path predicate or shell quoting does not exempt a raw operation. Existing safe
boundaries are documented in ADRs 0092 and 0121 and named in the test.

`development/accountPathOperations.baseline.tsv` has one tab-separated row per
existing operation: file, lexical function, operation, token fingerprint,
occurrence number, and reason. Identical duplicate calls get separate occurrence
numbers. Comments, indentation and shifted lines do not grant new exceptions.
The `legacy` rows retain the original line numbers and SHA1 fingerprints.
Deleting operations or their baseline rows is permitted; adding debt requires a
nonempty reason on the new row and review. Baseline entries do not certify safety.

This is a conservative lexical ratchet, not a PHP interpreter or a whole-program
security proof. File-wide variable unions can over-report branch/variable reuse
or root-only staging. Dynamic function dispatch, cross-file argument/return
flow, runtime ownership and opaque external command builders still require
review. A zero-finding history replay is not evidence that the whole tree is safe.

On the **testing machine**, run the repository runner for these tests:

```bash
php scripts/lib/tests/development/Runner.php AccountPathOperationStatic AccountPathRatchet AccountPathReplay AccountPathSymlinkProof
php development/accountPathScan.php
php development/accountPathScan.php --negative-control
```

The ordinary standalone scan should exit 0. The explicit negative-control scan
adds `fixtures/accountPathBareChown.php` as source text and must exit 1 with one
unreviewed chown. Never include or execute that fixture. The suite also asserts
both scan-set outcomes without executing it. `AccountPathSymlinkProofTest` uses
only private temporary fake homes, refuses final and ancestor symlinks through
the real inode-safe writer, and tests a valid regular write. Its negative control
uses Linux's clearing of setuid on chown to the current UID to prove that bare
chown follows the link. It needs no foreign UID, root access or real `/home` tree.
Execution belongs on the testing VM; devbox verification is changed-file PHP lint.

The read-only historical analysis is separate from the test suite:

```bash
php development/accountPathReplay.php --revision=<full-starting-SHA>
php development/accountPathReplay.php --revision=<full-starting-SHA> --json
```

It reads postimage blobs for changed operator PHP in the last 104 reachable
commits with local Git, scans complete file context, then reports only calls
intersecting added lines. Merge comparisons use the first parent. It never
checks out a working tree or executes historical PHP and makes no network calls.
It ignores today's grandfather baseline. Counts include commits with no relevant
PHP changes; `Changed PHP files scanned` counts file postimages, including repeat
files. Pin the starting SHA for reproducibility after adding local commits.

Candidates require manual authority/path review. `--json` exposes each
`reviewKey`; `--reviews-stdin` accepts a JSON object mapping that key to
`{"classification":"true finding","reason":"review evidence"}` or
`{"classification":"false positive","reason":"review evidence"}` and prints
those classifications beside file:line. Unreviewed candidates produce exit 1;
invalid input or Git failure produces exit 2. Reviewed or empty reports exit 0.
Keep discoveries and review input out of repository files and commit messages.
