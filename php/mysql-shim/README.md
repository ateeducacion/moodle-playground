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
   `GET_LOCK`/`RELEASE_LOCK`/`IS_FREE_LOCK`, `SHOW VARIABLES LIKE`, `@@name`.
3. `Rewriter` changes what neither SQLite nor the translator accepts:
   `GROUP_CONCAT(… SEPARATOR …)`, `GROUP_CONCAT(DISTINCT …)`, `POSITION(a IN b)`,
   `^`, binary `LIKE` and `REGEXP`, custom `ESCAPE`, `MATCH … AGAINST`, the
   unsigned 64-bit `LIMIT`, and an expression compared with a number in a string.
4. `PassthroughPolicy` decides whether it may run directly. It is deliberately
   narrow: a short allow-list of functions, no MySQL-only operator, and writes
   only in strict mode into tables whose column types need no conversion.
5. Otherwise, or if SQLite rejects the direct attempt, the translator runs it.

`Collations` and `Functions` register on the PDO connection what the direct
path needs (`utf8mb4_*` collations, Unicode `LOWER`/`UPPER`, and the helpers the
rewriter calls).

## Known differences from MySQL

- One connection: named locks are always granted; nothing ever blocks.
- Text comparison is case-insensitive for ASCII only, and never
  accent-insensitive. Columns declared with a `_bin` collation are
  case-sensitive.
- `VARCHAR` lengths are not enforced.
- Numbers follow SQLite: 64-bit signed integers, no unsigned types.
- A number in a string (`'5'`) is compared as a number with a column, as in
  MySQL. With a computed value (a call, `CASE`, arithmetic, a name in `HAVING`,
  a column of a subquery in `FROM`) that holds for `=`, `<>`, `<`, `>`, `<=` and
  `>=` when the string is on the right; in `IN`, `BETWEEN` or with the string on
  the left SQLite's rule applies, and every number sorts below every string.
- `RENAME TABLE` copies the table and re-points the foreign keys that reference
  it. Run it outside a transaction: inside one SQLite cannot suspend foreign
  keys, and the translator rebuilds each referencing table to re-point it.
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
`autoload.php` before the first query.

## Development

```sh
composer install          # also patches the translator in vendor/
composer test             # PHPUnit
composer mutation         # Infection; needs pcov or Xdebug
```

Every change to what a statement does needs a test that runs it on both paths
(`passthrough` on and off) and expects the same rows: see the equivalence
corpus in `tests/EngineTest.php`.

## Licence

GPL-3.0-or-later. The translator it installs is GPL-2.0-or-later and stays
under its own licence.
