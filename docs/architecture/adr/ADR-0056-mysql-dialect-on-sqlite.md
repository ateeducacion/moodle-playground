---
id: ADR-0056
title: "Offer the MySQL dialect on the SQLite file as an opt-in database mode"
status: Accepted
date: 2026-12-23
deciders: [erseco]
reviewers: []
related:
  issues: [466]
  prs: [473]
  sdds: []
  adrs: [ADR-0013, ADR-0027, ADR-0033]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code, Codex"
  model: "Claude Fable 5.2, GPT-6"
---

# ADR-0056: Offer the MySQL dialect on the SQLite file as an opt-in database mode

## Status

Accepted.

## Context

The playground runs Moodle on a patched copy of the SQLite PDO driver that
Moodle removed from core (`patches/shared/lib/dml/sqlite3_pdo_moodle_database.php`
and `patches/shared/lib/ddl/sqlite_sql_generator.php`). No production Moodle
runs on SQLite, so the driver and its SQL generator are ours to maintain: every
Moodle release can add SQL that the generator has never seen, and plugins are
written and tested against MySQL/MariaDB and PostgreSQL only.

Issue #466 asked whether the playground could run on MySQL or MariaDB instead.
There is one user and one PHP instance, so what is needed is the MySQL
*dialect*, not a database server.

## Problem

Can Moodle use its own, upstream-maintained MySQL driver and SQL generator in
the browser without giving up the SQLite file in MEMFS that persistence and
crash recovery are built on?

## Decision drivers

- Boot time and page time must stay where they are.
- The storage model must not change: one SQLite file under `/persist`,
  journaled to IndexedDB, snapshotted for crash recovery (ADR-0027).
- The default mode must not change at all.
- As little code of our own as possible on the Moodle side.
- No new WebAssembly binary and no large download.

## Options considered

### Option 1: A real MySQL or MariaDB server compiled to WebAssembly

Rejected. The experiments that exist ship tens of megabytes, start in seconds
and need threads or an emulated network between PHP and the server. It would
also need a second storage and recovery path next to the SQLite file.

### Option 2: PGlite (PostgreSQL in WebAssembly)

Rejected. It is another dialect, not the MySQL one, and it was this project's
first runtime: `docs/sqlite-wasm-migration-notes.md` records why it was
replaced by SQLite, and `AGENTS.md` forbids bringing it back.

### Option 3: Send every statement through a MySQL-to-SQLite translator

The WordPress `sqlite-database-integration` driver parses MySQL and emits
SQLite. It is complete enough to install Moodle, but each statement is lexed,
parsed and rebuilt in PHP: measured in Chromium, 5000 inserts take 1.7–3 s
through it against about 30 ms straight on SQLite.

### Option 4: MySQL dialect with direct passthrough, translator as fallback (chosen)

A small PHP library (`php/mysql-shim`) presents the subset of `mysqli` that
Moodle's `mysqli_native_moodle_database` uses. For each statement it:

1. scans the SQL once (literals, comments, identifiers);
2. answers a few statements itself (`SET … TRANSACTION`, named locks,
   `SHOW VARIABLES`, `@@variables`, and the lists that are always empty here,
   such as `SHOW TRIGGERS`);
3. rewrites the MySQL constructs neither SQLite nor the translator accepts
   (`GROUP_CONCAT … SEPARATOR`, `POSITION(a IN b)`, `^`, binary `LIKE`/`REGEXP`,
   custom `ESCAPE`, `MATCH … AGAINST`), and the expressions that SQLite evaluates
   in another way: numbers compared with strings, dates, the collation of computed
   text, `/`, `DIV`, `MOD`, `<=>`, `!`, `CAST`, names in `HAVING`, parenthesised
   `UNION` operands, and what is rounded when it is stored;
4. runs plain `SELECT`/`INSERT`/`UPDATE`/`DELETE` directly on PDO SQLite when a
   conservative policy says SQLite reads them the same way, and
5. hands everything else — all DDL, `information_schema`, MySQL-only syntax,
   and any direct statement SQLite rejects — to the WordPress translator, which
   works on the same PDO connection. Statements that change tables pass through
   `SchemaChanges` first: they commit, as in MySQL, and run with SQLite's foreign
   keys suspended, because SQLite rebuilds a table by dropping it and that deletes
   the rows that reference it.

On the Moodle side there is one overlay file, a subclass of the upstream MySQL
driver that opens the library instead of a network connection.

## Evidence

- Library: `php/mysql-shim`, 2034 PHPUnit tests (4527 assertions). Infection
  mutation run: 6887 mutants, 100 % covered, mutation score 91.1 %
  (`composer mutation`; needs pcov or Xdebug).
- `tests/reference` holds what a MariaDB 11.8 server answers to 175 queries,
  29 writes and 32 scripts of 501 statements in total, with the names of the
  columns; both paths must give the same (`tests/MysqlReferenceTest.php`).
- Omeka S 4.3.0 with the 100 most downloaded modules of its catalogue that are
  hosted on GitHub and support version 4, one at a time: install, crawl of the
  admin, public and API pages, forms, API calls and uninstall, on native PHP
  8.4. Every statement was replayed on MariaDB 11.8 and the final tables
  compared, except sessions, jobs and logs: all the same. 99 modules install;
  the other needs the PHP `ldap` extension. Three of the 99 (Mapping,
  DataTypeGeometry and Cartography) install but need spatial functions and fail
  when they use them. The same run found the errors that led to `SchemaChanges`:
  before it, ten modules did not install and an `ALTER TABLE` deleted the rows
  that referenced the table.
- Direct and translated paths are compared statement by statement in
  `tests/EngineTest.php` (the same corpus must give the same rows with
  `passthrough` on and off).
- Moodle 4.5.17 on native PHP 8.3 through the new driver:
  - CLI install completes: 494 tables. 29.6 s with passthrough (31 174 direct,
    15 482 translated, 65 answered locally) against 39.5 s with every statement
    translated.
  - `lib/dml/tests/dml_test.php`: 128 tests, 3 not passing —
    `test_concurent_transactions` and `test_session_locks` need two
    connections, and the last assertion of `test_sql_equal` needs
    accent- and case-insensitive comparison of non-ASCII text.
  - `lib/ddl/tests/ddl_test.php`: 45 tests, 1 not passing
    (`test_change_field_precision`: SQLite does not enforce `VARCHAR` lengths).
  - Passing in full: accesslib (115), enrollib (52), cohort (21), statslib
    (23), grouplib (34), courselib (212), forum lib (85), taglib (52),
    badgeslib (69), message api (186), completionlib (59), userlib (24),
    backup moodle2 (17), quiz attempt (12), sessionlib (11), reportbuilder
    group concat (7), grade querylib (2).
- Browser, Moodle 4.5.17, Chromium, three fresh contexts per mode
  (`tests/e2e/mysql-dialect.spec.mjs` covers the behaviour; the timings came
  from a throw-away spec):

  | | SQLite driver | MySQL dialect |
  |---|---|---|
  | Clean boot to a rendered dashboard (median) | 5.3 s | 4.7 s |
  | `/my/` (warm, same-origin fetch) | 176–285 ms | 152–180 ms |
  | `/course/index.php` | 49–62 ms | 56–71 ms |
  | `/admin/search.php` | 133–140 ms | 138–148 ms |
  | 300 `insert_record` | 5–7 ms | 18–22 ms |
  | 300 `get_record` | 5 ms | 11–12 ms |
  | 100 `set_field` | 2 ms | 4 ms |

  Per statement the dialect costs two to three times the SQLite driver; at page
  level the difference is inside the noise.
- The same spec passes in Firefox.

## Decision

We will ship the MySQL dialect as an experimental, opt-in database mode,
selected with `?db=mysql`. The default stays the SQLite PDO driver.

- **Driver**: `patches/shared/lib/dml/mysqli_sqlite_moodle_database.php`,
  selected with `$CFG->dbtype = 'mysqli'` and `$CFG->dblibrary = 'sqlite'`.
  It reports MySQL 8.4 so every supported Moodle branch accepts it.
- **Library**: `php/mysql-shim`, which moved to its own repository on 2026-12-26
  and is now [MySQL SQLite Bridge](https://github.com/erseco/mysql-sqlite-bridge)
  (GPL-2.0-or-later). It is the npm package `@erseco/mysql-sqlite-bridge`, which
  already has the WordPress translator with our fixes, and `package-lock.json`
  pins it. `scripts/copy-mysql-sqlite-bridge.sh` copies it into
  `lib/dml/mysql_shim/` of the bundle, and stops the build if it is missing.
- **Storage**: unchanged. The data is a SQLite file in MEMFS. The mode has its
  own database name and file (`moodle_<scope>_<runtime>_mysql.sq3.php`), so the
  install marker of one mode never vouches for the other's file.
- **Switching mode** is a clean boot: the dialect is part of the blueprint
  source key the shell compares across reloads, exactly like loading another
  blueprint.
- **Install snapshot**: `scripts/generate-mysql-snapshot.sh` installs Moodle
  through the new driver (schema from Moodle's MySQL generator) and then
  replaces every row with the rows of the regular `install.sq3`. Both snapshots
  therefore hold the same site — same `themerev`, `jsrev` and version hashes —
  and share the localcache and RequireJS seeds (ADR-0013, ADR-0033). It ships
  gzip-compressed as `install.mysql.sq3.gz` (about 0.8 MB) and is advertised as
  `snapshot.mysql` in the manifest. Without it the runtime installs from
  scratch and does not use the seeds.
- **Sharing**: the library is application-neutral and also carries a Doctrine
  DBAL 2 driver, used by Omeka S Playground, which pins this repository by
  commit.

## Consequences

### Positive

- In this mode Moodle's SQL comes from the generator and driver that upstream
  tests on every release, and plugins see the dialect they were written for.
- No change to persistence, crash recovery, the Service Worker or the default
  mode.
- Boot and page times match the SQLite driver.

### Negative

- A second database mode to test, and about 1 MB more PHP in every bundle
  (library and translator) plus 0.8 MB per branch for the snapshot.
- We depend on a WordPress project for the translator, and carry fifteen patches
  on it: column and table collations (three), the constraint names of a dropped table,
  four hooks for the functions it lacks or gets wrong, `UPDATE` with outer joins (three),
  `DELETE` with table aliases, `HAVING` without `GROUP BY`, adding months to the
  last days of a month, and the tables of `information_schema` that it lacks.
- It is MySQL's dialect on SQLite's engine, so some behaviour differs:
  - Named locks are local to the connection and never wait.
  - Plain equality and unique keys ignore case for ASCII letters only. On Moodle's
    usual text columns, `LIKE`, sorting, ranges, [`GROUP BY` and `DISTINCT`][groups]
    also ignore accents. Within one character set, [a binary collation wins][binary]
    over a non-binary one at equal coercibility.
  - A `DATE` and a `DATETIME` at midnight can [compare equal][dates] but remain
    [distinct in a `UNION`][union].
  - There are no views, triggers, routines or generated columns.
  - Integer and decimal ranges are checked in tables created or rebuilt with
    version 0.4.1 or later. Even `BIGINT UNSIGNED` has SQLite's signed 64-bit limit.
  - Since 0.4.2 a [numeric lookup on a text column][numbers] in a `SELECT` uses
    each value's numeric prefix. This can require a scan. Use a string for an
    exact code lookup.
  - `WITH ROLLUP` and the less common functions fail with an error instead of
    giving another answer.

### Neutral

- Raw PDO access to the database file from the runtime (blueprint checkpoint,
  plugin registry lookup, diagnostics) keeps working: it is the same file
  format and the same table names.
- `make up-local` (native PHP) stays on the SQLite driver.

## Risks

- **A statement that SQLite accepts but reads differently from MySQL** runs
  directly and gives another answer. The policy only lets through statements
  made of a small allow-list of functions and no MySQL-specific operator;
  everything else is translated. Residual risk is in implicit type conversion.
  The rewriter handles numbers compared with strings, which is what emulated
  parameters produce, and is checked against the answers of a real server.
- **Translator upgrades** can change behaviour. The version and checksum are
  pinned and our patch refuses to apply to another version.
- **The MySQL snapshot drifts from the regular one** if a table or column
  differs between the two schemas: `scripts/copy-snapshot-data.php` stops the
  build instead of guessing.

## Validation

- `tests/e2e/mysql-dialect.spec.mjs`: boot with `?db=mysql`, provisioning
  through blueprint steps, reload keeps the data, changing dialect starts
  clean. Moodle 4.5 and 5.3.
- Unit tests for the flag, database naming, snapshot choice and config
  (`tests/shared/db-dialect.test.js` and neighbours).
- Revisit if the mode is to become the default: that needs the full Moodle
  PHPUnit and Behat suites on it, an upgrade path for existing journals, and a
  decision on retiring the patched SQLite driver.

## Follow-up work

- Run the complete Moodle PHPUnit suite on the driver and triage what is left.
- Unicode-aware collations if a real case needs them: the library has them since 0.4.0,
  behind its option `mysql_collations`. Four places here open the file with a `PDO` of
  their own and would have to take it from the library.
- Read table facts without loading the translator, to make cold requests that
  only write cheaper.
- Offer the mode in the settings panel once it has seen use.

## References

- Issue #466.
- [MySQL SQLite Bridge 0.4.2](https://github.com/erseco/mysql-sqlite-bridge/releases/tag/v0.4.2)
- WordPress `sqlite-database-integration`:
  <https://github.com/WordPress/sqlite-database-integration>
- ADR-0013, ADR-0027, ADR-0033.
- `docs/sqlite-wasm-migration-notes.md`.

[groups]: https://github.com/erseco/mysql-sqlite-bridge/blob/v0.4.2/tests/MysqlCollationsTest.php#L215-L245
[binary]: https://github.com/erseco/mysql-sqlite-bridge/blob/v0.4.2/src/Collations.php#L261-L272
[dates]: https://github.com/erseco/mysql-sqlite-bridge/blob/v0.4.2/tests/EngineTest.php#L2646-L2655
[union]: https://github.com/erseco/mysql-sqlite-bridge/blob/v0.4.2/docs/known-differences.md#L81-L82
[numbers]: https://github.com/erseco/mysql-sqlite-bridge/blob/v0.4.2/tests/EngineTest.php#L4537-L4555
