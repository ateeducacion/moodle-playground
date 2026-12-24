# mysql-shim

The MySQL dialect on a SQLite file, for PHP applications that run in PHP-WASM
playgrounds where there is no MySQL server and no `mysqli` or `pdo_mysql`
extension.

The application keeps its MySQL driver and its MySQL SQL. This library sits
where the connection to the server would be:

- statements SQLite reads the same way as MySQL run **directly** on PDO SQLite;
- everything else — DDL, `information_schema`, MySQL-only syntax, and any direct
  statement SQLite rejects — goes through the
  [WordPress MySQL-on-SQLite translator](https://github.com/WordPress/sqlite-database-integration),
  on the same connection.

It is meant for one user and one connection. It is not a MySQL server.

Background and measurements:
[ADR-0056](../../docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md).

## Entry points

| Class | For |
|---|---|
| `MysqlShim\Engine` | `Engine::open($file, $options)->query($sql)` returns a `Result`; throws `QueryException` with MySQL's `errno` and `SQLSTATE`. |
| `MysqlShim\Mysqli\Connection` | The part of `mysqli` that Moodle's `mysqli_native_moodle_database` uses. |
| `MysqlShim\Doctrine\Dbal2\Driver` | A Doctrine DBAL 2.13 driver (`driverClass`), used by Omeka S. Needs the `path` connection parameter. |

`Engine::open()` options: `translator` (path to the translator's `load.php`;
defaults to `translator/load.php` next to `src/`), `database`, `mysql_version`
(integer, e.g. `80400`), `pragmas`, `passthrough` (`false` sends every statement
through the translator), `sql_mode`, `variables` (answers for `SHOW VARIABLES`
and `@@name`).

## How a statement is handled

1. `SqlScanner` reads it once: string literals, comments, quoted identifiers.
2. `CannedAnswers` replies to what needs no database: `SET … TRANSACTION`,
   `GET_LOCK`/`RELEASE_LOCK`/`IS_FREE_LOCK`, `SHOW VARIABLES LIKE`, `@@name`, and
   the lists that are always empty here (`SHOW TRIGGERS`, `SHOW EVENTS`,
   `SHOW STATUS`, `SHOW WARNINGS`, …).
3. `Rewriter` changes what neither SQLite nor the translator accepts:
   `GROUP_CONCAT(… SEPARATOR …)`, `GROUP_CONCAT(DISTINCT …)`, `POSITION(a IN b)`,
   `^`, binary `LIKE` and `REGEXP`, custom `ESCAPE`, `MATCH … AGAINST` and the
   unsigned 64-bit `LIMIT`. `Expressions` then makes SQLite evaluate the rest as
   MySQL does, with the column types that `Schema` gives it: numbers compared
   with strings, dates written in other ways, the collation of a text that is
   computed, `/`, `DIV`, `MOD`, `<=>`, `!`, `||` as OR, the precedence of the bit
   operators, `CAST`, names in `HAVING`, the parentheses of a `UNION`,
   `COUNT(DISTINCT a, b)`, and the rounding of what is stored in integer and
   decimal columns. A column without an alias keeps the name that MySQL gives it.
4. `PassthroughPolicy` decides whether it may run directly. It is deliberately
   narrow: a short allow-list of functions, no MySQL-only operator, and writes
   only in strict mode into tables whose column types need no conversion.
5. Otherwise, or if SQLite rejects the direct attempt, the translator runs it.
   It asks `Calls` first for the functions that it lacks or gets wrong.
6. `SchemaChanges` stands in front of the translator for the statements that
   change tables. Like MySQL, they commit the open transaction. That also lets it
   suspend the foreign keys while a table is rebuilt: SQLite deletes the rows of
   a table that it drops, and with the foreign keys on that reaches the rows of
   other tables. It refuses to drop or empty a table that another one
   references, and it runs `RENAME TABLE`, `CREATE TABLE … LIKE` and
   `CREATE TABLE … SELECT`.
7. `InsertIds` keeps what `LAST_INSERT_ID()` and the connection answer after an
   `INSERT`.

`Collations` and `Functions` register on the PDO connection what the direct
path needs (`utf8mb4_*` collations, Unicode `LOWER`/`UPPER`, and the helpers the
rewriter calls).

## Known differences from MySQL

- One connection: named locks are always granted; nothing ever blocks.
- Text comparison is case-insensitive for ASCII only, and never
  accent-insensitive. Columns declared with a `_bin` collation, and what is
  computed from them, are case-sensitive. When such a column is compared with an
  ordinary one with `=` or `IN`, and nothing is computed, the one on the left
  decides. Rows, as in `(a, b) = (1, 'x')`, are compared byte by byte.
- `=` between a `DATE` column and a `DATETIME` column is never true, not even at
  midnight. A function that chooses between the two, such as `COALESCE()`, gives
  the `DATE` without a time.
- `VARCHAR` lengths are not enforced.
- Numbers follow SQLite: 64-bit signed integers, no unsigned types. Decimals
  are stored with the digits of their column but shown without the final zeros
  (`2.5`, not `2.50000`), a division shows all its digits, and `%` works on
  whole numbers. `ROUND()` and `CAST(… AS SIGNED)` of a `DOUBLE` round a tie away
  from zero: 2.5 gives 3, and MySQL gives 2.
- JSON is written without white space, and `->` compares its result as JSON text.
- `UNION` may keep the last of two texts that are equal except for the case.
- A string is a number for a comparison only when all of it is one. MySQL also
  reads `'12abc'` as 12 and `'abc'` as 0.
- Two columns of different types, and a text column with `=` or `IN` and a
  number (`code = 5` does not find `'05'`), are compared by SQLite's rules, so
  that indexes can be used.
- `GROUP BY … WITH ROLLUP` is refused. So is a function that is in neither
  SQLite, the translator nor `Calls`.
- `SET foreign_key_checks` inside a transaction takes effect when it ends.
- Affected rows count what the statement matched: an `UPDATE` that changes
  nothing gives 1 and not 0, and `REPLACE` or `ON DUPLICATE KEY UPDATE` give 1
  and not 2.
- `UPDATE t SET a = 1, b = a` stores the old `a` in `b`, as standard SQL says.
  MySQL stores 1.
- `ADD COLUMN … AFTER` and `FIRST` put the column at the end, which shows in
  `SELECT *` and in an `INSERT` without a list of columns. Dropping a column, an
  index or a foreign key that does not exist is not an error.
- These fail with an error: an `UPDATE` that writes to two tables, `INSERT
  IGNORE` with a row that breaks a foreign key, `RENAME COLUMN`, `RENAME TO`
  among other changes, `= ANY (…)`, `> ALL (…)`, `DEFAULT` in a list of values,
  `@variable := value` inside a query, `EXTRACT()` of two parts
  (`YEAR_MONTH`), generated columns, the date `0000-00-00`,
  and the spatial functions (`ST_GeomFromText()` and the rest).
- There are no views, triggers, routines or events. `information_schema` has
  their tables, empty.
- `MATCH … AGAINST` matches whole words and word prefixes, with `+`, `-` and
  quoted phrases in boolean mode. There is no relevance weighting, stop-word
  list or minimum word length.

## Installing it into an application

```sh
bin/build-dist.sh <target-directory>
```

writes `autoload.php`, `src/` and `translator/` into the target. The translator
is downloaded from its GitHub release, checked against a pinned SHA-256 and
patched by `bin/patch-translator.php`; each patch replaces one exact piece of
upstream source and fails if that source has changed. `require` the target's
`autoload.php` before the first query. The script exits with 3 when the download
fails, so that a build can go on without the library; any other failure is an
error.

## Development

```sh
composer install          # also patches the translator in vendor/
composer test             # PHPUnit
composer mutation         # Infection; needs pcov or Xdebug
```

Every change to what a statement does needs a test that runs it on both paths
(`passthrough` on and off) and expects the same rows: see the equivalence
corpus in `tests/EngineTest.php`.

`tests/reference/` holds what a real server answers to the statements of
`cases.php` and to the lists of `scripts.php`, each of which runs on a database
of its own. After adding one, record the answers again:

```sh
docker run --rm -d --name shim-reference -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=shim \
  -p 127.0.0.1:33999:3306 mariadb:11.8
php tests/reference/record.php 'mysql:host=127.0.0.1;port=33999;dbname=shim' root x
```

## Licence

GPL-3.0-or-later. The translator it installs is GPL-2.0-or-later and stays
under its own licence.
