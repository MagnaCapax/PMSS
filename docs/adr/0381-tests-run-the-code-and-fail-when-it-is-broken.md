# ADR 0381: Tests run the code and fail when it is broken

Date: 2026-12-17
Category: architecture

## Status
Proposed

## Context
Many development tests open a source file and check that certain text, names, call order, line numbers, hashes or file
locations are in it. Such a test never runs the code. It goes red when the code is edited and stays green when the code is
broken, so it protects nothing and costs a repair every time the code moves.

The tooling asked for it. A landing step held back root-run code only when no test named the changed file, and a test that
reads the file's text names it. A refactor prompt asked for "characterization or snapshot tests" without saying the test
must run the code, and the repair prompt treated a source-text test as a normal test to point at the new text.

## Options Considered
- Forbid source-text tests with a lint over the test tree: a lint cannot tell a test whose subject is shipped words (a page,
  a message) from a mirror, is evaded by reading the file through a helper, and leaves the demand on changed code as it was.
- Run a coverage tool on the selected tests: coverage shows that code ran, not that a test fails when it is wrong.
- Break the changed code and require a test to notice: chosen. The check is the property the rule names.

## Decision
A test runs the code and checks what came out (a return value, an exit code, printed text, a file's content, generated
configuration, a response). It never compares source code. A test is accepted when the changed code, broken, makes it fail;
the expected outcome comes from the requirement, not from what the new code printed.

For root-run PHP the automated landing step enforces this in place of the old demand that a test names the file: for each
changed file it puts an exit in front of every function and top-level statement the commit changed (the source text stays),
runs the commit's selected tests again, and holds the commit back unless a test that passed now fails. A comment, a deleted
file and a function the commit only moved are not changed code and ask for no test. A run the sandbox cannot judge holds
the commit; it never refuses it. Root-run files that are not PHP (templates, shell, install.sh) keep the demand that a test
names them.

Not a mirror: the words of something shipped (a page, a template, a message) when those words are the product, and one scan
by rule over a whole tree that an ADR sets, without line numbers, hashes or counts. One such scan is `DryRunCoverageTest`: every file under `scripts/`, `etc/` and `install.sh` that names `--dry-run` must have a
case that runs the real command in a mini machine (`scripts/lib/tests/fixtures/MiniMachine.php`) and lists what it changed, so a
dry run that changes something fails. An existing mirror is replaced by a test
that runs the code, or deleted when one already covers the behaviour; it is never pointed at the new text. Where it is the
only guard of a security or validation constraint, the running test lands first.

## Consequences
- A commit whose only test reads the source is held back with the file named and what to write: a test that runs it.
- One extra targeted test run per changed root-run PHP file, on the tests already selected for the commit; at most three
  runs per commit, any further files share the last one. A file the host PHP cannot parse keeps the old demand that a test
  names it.
- Limits: one test that reaches one of several changed pieces satisfies the file; a test that only loads a file whose changed
  top-level statement runs on load counts; a test that compares a whole file with a stored copy is red under any change and
  counts too. Stricter per-piece proof costs a run per piece and is left to the refactor job.
- Follow-ups: replace the existing mirrors with outcome tests, batch by batch.

## References
- AGENTS.md, Testing & Coverage Planning and Commit Verification.
- development/prompts/refactor.txt and development/prompts/ci.txt.
