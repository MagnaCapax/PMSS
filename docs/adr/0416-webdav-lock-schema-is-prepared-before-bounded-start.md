# ADR 0416: WebDAV lock schema is prepared before bounded start

Date: 2026-12-29
Category: architecture

## Status
Accepted. Related ADR 0121. Refs #1481.

## Context
Creating an empty `~/.lighttpd/webdav.lock.db` leaves mod_webdav to create its
SQLite tables during lighttpd's first start. On storage with very slow synchronous
writes, the 30-second start deadline repeatedly interrupts that commit and the
account panel remains unavailable with 502 responses.

## Options Considered
- Extend service start retries or their deadlines. Rejected: schema preparation
  belongs before the bounded start.
- Run `lighttpd -tt` once as the account before the first start. Rejected: it
  loads the whole account configuration and every module to reach one schema, and
  the table text would come from a second place that can drift from the first.
- Initialize through PHP SQLite extensions. Rejected: they are not present in
  every supported dpkg baseline; the sqlite3 CLI is.
- Prepare the schema as the account with sqlite3. Chosen under ADR 0121.

## Decision
Keep the existing directory/link refusals, empty-file creation and mode steps.
Only initialize a file owned by the account UID from `pmssAccountPathIdentity()`.
One `pmssAccountPathRun()` command checks that it is not a symlink, is a regular
file and has a stat link count of one, then execs sqlite3 as the account with
`-batch -bail -init /dev/null -cmd '.timeout 10000'`. Root never opens the database.

Pass the schema constant over stdin: one `BEGIN;`/`COMMIT;` transaction contains
the two `CREATE TABLE IF NOT EXISTS` statements from lighttpd 1.4.69's
`MOD_WEBDAV_SQLITE_CREATE_TABLE_PROPERTIES` and `MOD_WEBDAV_SQLITE_CREATE_TABLE_LOCKS`
macros in `src/mod_webdav.c`, with their joined text, except one default:
`ownerinfo` is `TEXT NOT NULL DEFAULT ''`. The lock INSERT of lighttpd 1.4.53, the
version Debian 10 ships, names no `ownerinfo`, so a column without a default
would refuse every lock there; lighttpd 1.4.59 and later name the column, and the
migration they run on older databases adds the same default.

A named 300-second deadline allows synchronous writes that take seconds each,
beyond the account runner's default 120 seconds. It is a judgement of ten times the
30-second start bound that failed in #1481; the transaction's own latency was not
measured. The watchdog bounds its own config refresh at 60 seconds
(`pmssLighttpdWatchdogConfigRefresh`), shorter than this deadline, and a refresh
that stalls past it arms the watchdog's 15-minute backoff, as a start deadline
does. Service start and retry behavior remain unchanged.

## Consequences
Existing tables and rows stay intact; a properties-only database gains locks.
An account whose database lacks the tables gets them at its next lighttpd config
render (provisioning, a PMSS update, or a watchdog config refresh); the start
path itself does not build them.
SQLite handles empty files and leftover hot journals itself. Bootstrap failures
are logged with `error_log()` and return without throwing, replacing the file,
altering existing tables or attempting an independent repair.

`WebdavLockBootstrapTest` reads the schema with sqlite3, checks the exact stored
table text, inserts a lock with and without `ownerinfo`, preserves an existing property row, verifies repeat-call byte
identity, and covers invalid databases and hard links. Missing sqlite3 skips
the cases that require it.
