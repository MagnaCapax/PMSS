# ADR 0360: Recognize an uninitialized Autobrr database before retrying first start

Date: 2026-12-02
Category: security

## Status
Proposed

## Context
An interrupted Autobrr first start can leave a non-empty SQLite file without a
users table. ADR 0144 stops on unknown user counts, so file size alone cannot
distinguish this state from an unreadable or damaged configured database.
Upstream v1.91.1 applies its base schema only with no recorded migrations,
writing the schema and migration records in one transaction.

## Options Considered
- Keep stopping on all failed user queries: prevents retry of an uninitialized database.
- Remove the database or accept any missing users table: risks destroying or changing existing state.
- Classify the uninitialized state with read-only schema and migration queries: selected.

## Decision
When the initial user-count query fails, require a successful read-only
`sqlite_master` query proving there is no `users` table. Also require either
no `schema_migrations` table or a successful count of exactly zero migration
rows. Only that state re-enters the existing private first-start migration
branch. This narrows ADR 0144's unknown-count rule by positively identifying
an empty schema; failed queries, recorded migrations and other unknown counts
still stop. The post-creation count must still be exactly one.

## Consequences
No database, WAL or SHM file is deleted. Namespace isolation, generated service
passwords and existing-user preservation remain unchanged. The installer saves
the service login before create-user, so an uncertain client result cannot
lose a committed login. App-secret exposure can compromise the app and data
accessible to its account; the saved value is not an SSH/account password.
Hermetic recovery tests cover both empty states, recorded migrations, query
failures, an existing users table, multiple users and failed credential saves.
They run on the testing VM; devbox checks are syntax-only.

## References
- [Issue #858](https://github.com/MagnaCapax/PMSS/issues/858)
- [ADR 0144](0144-media-stack-login-setup-in-a-private-network.md)
- [Autobrr v1.91.1 migrator](https://github.com/autobrr/autobrr/blob/v1.91.1/pkg/migrator/migrator.go)
