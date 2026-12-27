# ADR 0410: Lifecycle audit rows mask the credential words of the command line

Date: 2026-12-27
Category: architecture

## Status
Accepted. Extends ADR 0187, which keeps the audit field set, field order and text bytes.

## Context
The `argv` field of a user lifecycle audit row is the command line of the process that wrote it (ADR 0187). It
exists so a reader can see which script ran on which account with which options. Three account scripts take a
credential as a command-line word: `addUser.php` as its second positional word or `--password`, `changePw.php` as
its second word (`--password-stdin` carries none) and `recreateUser.php` as its fourth argument. The audit needs
the shape of the call, not the value of such a word.

## Options Considered
- Drop the `argv` field: ADR 0187 fixes the field set and `UserLifecycleAuditCharacterizationTest` pins it; the
  options and resource values it carries stay useful.
- Mask in each script: the lifecycle fixtures stub the audit functions, and a script that forgets stays unmasked.
- Mask where the row is built (chosen): every audit row passes through `pmssUserBaseContext()`.

## Decision
`pmssUserBaseContext()` passes `argv` through `pmssUserAuditArgvRedact()` (`user/lifecycleLog.php`), which replaces
these words by `[REDACTED]` and keeps every other word, the field set and the field order as they were:
- the value of `--password`, `--passwd`, `--secret` and `--token`, inline (`--password=VALUE`) or as the next word.
  The name must match exactly up to `=` or the end of the word, so a trailing newline makes it a different option;
- the second positional word of `addUser.php`, counted the way `pmssParseCliTokens()` counts it: a declared option
  takes the next non-empty word as its value, even a dashed one, while unknown options, `--` and empty words take
  none. The declared options are `pmssAddUserCliLongOptions()` in `user/add/cli.php`, the list the parser itself
  reads, so the two cannot drift. Both the named password value and the legacy second slot are masked when a
  named option overrides that slot;
- the second word of `changePw.php`, read the way that script reads its own arguments (only `--`, `--jsonl` and
  `--password-stdin` are options there);
- the fourth argument of `recreateUser.php`, which reads raw positions.

A script that takes a credential as a command-line word is added to that function in the commit that adds the word.

## Consequences
No state migration or deployment action is required. `addUser.php` loads its parser before it writes a row, which
is where the shared option list comes from; a process that has not loaded it counts no option as taking a value.
`UserLifecycleAuditCharacterizationTest` checks hand-computed argv shapes for each script and the encoded row for
the test credential, and runs generated `addUser` command lines through the real parser: the password it reads
must be masked and no other word may change.
