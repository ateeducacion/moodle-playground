# Known Issues

This file lists the currently known open issues in the SQLite + @php-wasm/web prototype.

It is intentionally short:

- what is still broken or fragile
- current impact
- current workaround
- where to continue

For historical context, see:

- [`sqlite-wasm-migration-notes.md`](./sqlite-wasm-migration-notes.md)
- [`TROUBLESHOOTING.md`](./TROUBLESHOOTING.md)
- [Resolved issues log](https://github.com/ateeducacion/moodle-playground/blob/main/.agents/references/resolved-issues.md)

## 1. sodium extension is NOT available in the WASM binary

Status:

- open (upstream limitation)

Impact:

- low — fully mitigated by the OpenSSL fallback patch

The `@php-wasm/web` PHP WASM binary does not include the `sodium` extension.
The OpenSSL fallback patch in `patches/shared/lib/classes/encryption.php` handles
all encryption needs. The runtime also downgrades the `admin/environment.xml` sodium
check from `required` to `optional`, so plugin upgrades are not blocked.

**OPcache** is configured in file-cache-only mode but does not start under the
`wasm` SAPI on PHP 8.3/8.4 (php-src rejects the SAPI name before reading the
configuration). **PHP 8.5 removed that whitelist**, so with Moodle `main` + PHP 8.5
the file cache is live. `opcache_reset()`/`opcache_invalidate()` are no-ops in this
mode; the runtime therefore validates timestamps (`opcache.validate_timestamps=1`,
whole-second mtimes, default 2 s `file_update_protection`) and blacklists
`/internal/eval.php`, the path every `php.run({ code })` reuses
([ADR-0038](architecture/adr/ADR-0038-opcache-file-cache-timestamp-validation.md)).
Includes compiled while `CLI_SCRIPT` is defined are not covered by that
blacklist. The next web request deletes the on-disk cache first and recompiles
them
([ADR-0043](architecture/adr/ADR-0043-discard-opcache-file-cache-after-cli.md)).
While the file cache is live, `memory_limit` is 512M. At the 256M base a large
site reloaded with the cache on exits 255 from `admin/index.php`, with empty
stdout and stderr
([ADR-0044](architecture/adr/ADR-0044-opcache-file-cache-memory-limit.md)).
The base stays 256M when the cache is inert.
A rewrite that preserves the original mtime is the remaining blind spot; blueprint
plugin/overlay restores additionally delete the on-disk cache. On PHP 8.3/8.4 the
cache starts because the runtime reports the whitelisted `uwsgi` SAPI name to PHP
([ADR-0039](architecture/adr/ADR-0039-experimental-opcache-via-sapi-name.md)).
This is on by default (`"opcache": true` in `playground.config.json`,
[ADR-0046](architecture/adr/ADR-0046-opcache-on-by-default.md)); `?opcache=0`
turns it off. The info panel's "OPcache file cache"
checkbox sets the same parameter and reloads the same runtime and scope, so the
journaled data is kept ("Apply & Reload", not a reset;
[ADR-0040](architecture/adr/ADR-0040-opcache-panel-toggle.md)). Before that
reload the shell asks the worker to flush the debounced `/persist` journal and
waits for the reply (up to 60 s), so the last writes are not lost. A manual
browser reload or Reset does not flush first. phpinfo keeps
showing the SAPI's pretty name (`PHP WASM SAPI (JSPI)`) either way; the row that
proves the cache is live is `Opcode Caching: Up and Running`.

### JavaScript seeds after upgrades and purges

Moodle now retains its own `jsrev`. New seeds publish `snapshot.jsrev`; old sha1(1)
seeds or a changed DB revision use the existing per-module fallback rather than
serving old code under a new revision. Purging localcache can make navigation
slower. Rebuild assets to get a matching seed; never relabel the old combine.
See [ADR-0033](architecture/adr/ADR-0033-moodle-owned-javascript-revisions.md).

`cachejs` stays enabled after a purge when the seed is advertised. Without a
matching combine, the patched `requirejs.php` serves AMD modules individually
under the valid revision, and ESM stays public/immutable. The first page after a
purge is still slower (per-module AMD, theme CSS compiled in WASM).

### Persisted blueprint replay

New instances checkpoint successful provisioning in SQLite. Reload skips durable
mutations and arbitrary PHP/POST, restores declared volatile files and saved
overlay artifacts, downloads plugin/theme ZIPs again, and recreates login. Legacy instances without checkpoints
and incomplete provisioning are not automatically replayed. Their unknown volatile
artifacts may require an explicit rebuild (back up retained data first). Arbitrary
runtime code/plugin edits in `/www` are still volatile; this is not a general core
persistence layer. The checkpoint stores the SHA-256 of each installed plugin/theme
archive; on reload a changed archive is extracted only when its `version.php` is
newer than the persisted version (the log warns and Moodle asks the admin to
upgrade). After a manual plugin upgrade the downloaded ZIP is older than the
database and is skipped with a warning; Reset Playground installs the current
archive. Failed downloads are retried and reported with the archive URL. See
[ADR-0035](architecture/adr/ADR-0035-blueprint-reload-checkpoints.md) and
[ADR-0037](architecture/adr/ADR-0037-blueprint-archive-hash-verification-on-reload.md).

An unfinished plugin can restore its saved code without rerunning registration;
the incomplete step remains a warning/error. Completed plugins removed through
Moodle are not resurrected if their installed-version record is absent. Legacy
sites without an exact saved artifact still need explicit recovery, not an
automatic download from a potentially changed URL.

Plugin/overlay restores clear MUC and both on-disk hook registries without
bumping JS/theme revisions. `applyPrOverlay` with `purgeCaches:false` opts out:
callbacks or strings warmed before restoration can then remain stale.

Live crash recovery clears MUC after restoring the database and before re-login,
without changing JS/theme revisions, so bootstrap's old cached configuration is
not served against the recovered DB. This does not guarantee recovery from every
real memory-corruption or out-of-memory failure.

## 2. PHP CLI / proc_open is not available in the WASM runtime

Status:

- open (upstream limitation, solution identified)

Impact:

- medium — prevents background job dispatch, CLI-based module operations, and any
  Moodle functionality that relies on `exec()` or `proc_open()`

Moodle uses PHP CLI execution for plugin management operations and various admin
tools. Scheduled and ad hoc tasks do not need it: `?cron=1` runs them in the PHP
worker ([ADR-0054](architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md)),
while the tab is visible and idle. In the WASM runtime, `proc_open()`
and `exec()` are not functional because there is no native process spawning. The
runtime registers a spawn handler that rejects every command, so these functions
return a non-zero exit code instead of blocking the site.

WordPress Playground solved this in `@php-wasm/universal` v3.x with the **spawn
handler** API (`php.setSpawnHandler()`), which intercepts `proc_open()` calls at
the WASM level and runs PHP scripts in-process via `php.run()`. We do not run
commands that way yet.

To run commands yourself, use the [console](console.md): it runs moosh and the
checked scripts of `admin/cli` directly with `php.run()`, without `proc_open()`
([ADR-0057](architecture/adr/ADR-0057-moosh-console.md)). This section is about
commands that Moodle's own pages start.

The Omeka S Playground tracks the same limitation:
[ateeducacion/omeka-s-playground#30](https://github.com/ateeducacion/omeka-s-playground/issues/30)

Where to continue:

- Extend `rejectCommand` in `src/runtime/php-loader.js`
- Intercept `php` commands and run them in the same WASM instance via `php.run()`
- Add an allowlist for permitted commands (security)

## 3. Runtime still relies on both build-time and boot-time patching

Status:

- open, but expected for now

Impact:

- medium
- increases maintenance cost

Current state:

- some patches are copied into the Moodle source tree during bundle preparation
- other patches are applied at boot into MEMFS

Where to continue:

- decide whether each patch should live permanently in:
  - `patches/shared/...`
  - or in runtime-only overrides in `src/runtime/bootstrap.js`

Main files involved:

- `scripts/patch-moodle-source.sh`
- `src/runtime/bootstrap.js`

## 4. Asset routing issues may still recur after changes to SW/CGI logic

Status:

- fragile area

Typical symptom:

- `styles_debug.php`
- `javascript.php`
- `yui_combo.php`
- 404 with `No input file specified.`

Impact:

- high when it happens, because pages look unstyled and JS boot breaks

Where to continue:

- `sw.js`
- `src/runtime/php-compat.js`
- `src/runtime/php-loader.js`

Notes:

- current good sessions in Chrome showed these endpoints returning `200`
- this area should still be treated as sensitive whenever routing code changes

## 5. The prototype does not yet claim full Moodle parity

Status:

- expected limitation

Meaning:

- install path works much better than at the start of the migration
- navigation works further than before
- but this is still a prototype, not a drop-in replacement for a normal Moodle PHP environment

Examples:

- brittle plugin settings pages during install had to be guarded
- some config values must be seeded manually
- extension assumptions from Moodle core still need local accommodation

## 6. Production code that require_once()s files under tests/

Status:

- mlbackend_python case: resolved (patched)
- other references: latent (open, low impact)

Impact:

- low — the active case is fixed; the remaining references are unreachable in
  the playground

Background:

- the core bundle excludes every `*/tests/*` directory (ADR 0011) to halve the
  download. A few Moodle 5.0+ production files violate the "runtime never reads
  test code" assumption by `require_once()`-ing files under `tests/`.

Current state:

- **Fixed:** `lib/mlbackend/python/classes/processor.php` required the analytics
  test trait `core_analytics\tests\mlbackend_helper_trait`, which made
  `/admin/plugins.php` (and analytics admin pages) fatal. Patched in
  `scripts/patch-moodle-source.sh` (drop the require, inline the one method used).
  See ADR 0014.
- **Latent (not patched):** `cache/classes/factory.php` →
  `cache/tests/fixtures/lib.php` (test-mode only) and the `tool_generator` /
  `tool_behat` Behat data generators →
  `lib/tests/behat/…`, `admin/tests/behat/…`, `course/tests/behat/…`. These code
  paths are only reached under Behat/PHPUnit, never in the playground.

Where to continue:

- if a new Moodle branch fatals on a different `…/tests/…` require, add a
  build-time detector in `scripts/build-moodle-bundle.sh` (grep production PHP
  for `require/include` of `tests/…\.php`, assert each is present in the zip via
  a suffix match). See ADR 0014 Review Criteria.

Main files involved:

- `scripts/patch-moodle-source.sh`
- `scripts/build-moodle-bundle.sh`
- `docs/architecture/adr/ADR-0014-production-require-of-tests-files-patch.md`

## 7. `mod_hvp` activities may stay empty in Chromium

Status:

- open

Impact:

- low — it affects only the third-party `mod_hvp` plugin. Moodle's own H5P
  activities work in Chromium and Firefox

Chromium does not let the Service Worker control an `about:blank` iframe, so the
files that H5P requests from its iframe return 404. The Service Worker patches the
H5P library included in Moodle to avoid this
([ADR-0055](architecture/adr/ADR-0055-controlled-h5p-iframes.md)). `mod_hvp` ships
its own copy under another path, which is not patched. Any other plugin that writes
assets into an `about:blank` iframe has the same problem.

Workaround:

- use Moodle's own H5P activity, or open the site in Firefox

Where to continue:

- `src/shared/sw-h5p-iframe.js`

## 8. Cron runs only in an open, visible tab

Status:

- expected limitation

Impact:

- low — cron is off by default (`?cron=1` or `"runtime": { "cron": true }`)

There is one PHP instance, so a long task blocks navigation until it finishes, and a
task that never ends needs a page reload. A task that crashes PHP restarts the
runtime and stops cron until reload; in Firefox and Safari a failed network call can
cause this. `build_installed_themes_task` is removed from the queue instead of run,
because it blocks PHP for close to a minute. See
[ADR-0054](architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md).

## 9. The MySQL dialect mode (`?db=mysql`) is experimental

Status:

- expected limitation

Impact:

- low — the mode is opt-in; the default SQLite driver is not affected

Moodle uses its own MySQL driver and SQL generator, but the engine underneath is
still SQLite ([ADR-0056](architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md)), so
some behaviour differs from a MySQL server:

- named locks belong to one connection and never block another connection
- on Moodle's usual text columns, `LIKE`, sorting, ranges, `GROUP BY` and `DISTINCT`
  ignore case and accents. Plain `=`, `IN` and unique keys ignore case only for ASCII letters
- a `DATE` can match a `DATETIME` at midnight in a direct comparison. The same
  values can still count as two in a `UNION`
- new and rebuilt tables check integer and decimal ranges since version 0.4.1 of
  the library. Older tables can still hold 300 in a signed `TINYINT`. SQLite's
  signed 64-bit limit also applies to `BIGINT UNSIGNED`
- a site saved with a version of the library before 0.4.0 still takes texts longer than
  their `VARCHAR` column, until something makes the table again, such as an upgrade that
  changes its columns
- in a `SELECT`, `code = 5` can match both `'05'` and `'5x'` in a text column.
  Quote the value (`code = '5'`) to compare text and allow an index lookup.
  Writes and comparisons between columns of different types can still follow SQLite's rules
- `GROUP BY … WITH ROLLUP`, generated columns and some spatial functions fail
  with an error
- there are no views, triggers or routines
- `MATCH … AGAINST` supports proximity and `WITH QUERY EXPANSION`. Expansion
  reads the table twice and can see uncommitted changes on the same connection.
  Rankings can differ from InnoDB

Changing between `?db=mysql` and the default starts a clean site. A bundle built
with `MYSQL_SNAPSHOT=0` has no snapshot for this mode, so its first boot runs the
full installer in the browser.

Where to continue:

- [MySQL SQLite Bridge](https://github.com/erseco/mysql-sqlite-bridge), the npm package `@erseco/mysql-sqlite-bridge`
- `patches/shared/lib/dml/mysqli_sqlite_moodle_database.php`
- `src/shared/db-dialect.js`
- `scripts/generate-mysql-snapshot.sh`

## Shared scopes

Only one active tab may own a scope. A second tab using the same `?scope=`
is rejected before PHP starts or storage is reset. Close the owner and reload
the rejected tab, or use a different scope. Web Locks are required; unsupported
or denied access fails closed. See [ADR-0041](architecture/adr/ADR-0041-exclusive-scope-ownership.md).

## Where work is tracked

Planned work and open bugs are in the
[issue tracker](https://github.com/ateeducacion/moodle-playground/issues). Related to
this page: PHP CLI support
([#469](https://github.com/ateeducacion/moodle-playground/issues/469)), MariaDB as an
alternative to SQLite
([#466](https://github.com/ateeducacion/moodle-playground/issues/466)), and PHP
exiting 255 on the ESM route with a theme installed at runtime
([#405](https://github.com/ateeducacion/moodle-playground/issues/405)).
