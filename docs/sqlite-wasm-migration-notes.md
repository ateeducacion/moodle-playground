# SQLite + php-wasm Migration Notes

This document records the repo-local changes made to run Moodle in WebAssembly PHP with an in-memory SQLite database (MEMFS-backed file) instead of the previous PGlite/PDO-PGlite path.

!!! info "Upstream SQLite support"
    Moodle is tracking native SQLite support in [MDL-88218](https://moodle.atlassian.net/browse/MDL-88218). This project uses an experimental PDO driver patch that restores and maintains SQLite compatibility independently.

!!! warning "Historical record"
    The sections below describe the original migration. Some files they name no longer
    exist: `scripts/sync-browser-deps.mjs`, `src/runtime/runtime-registry.js`,
    `vendor/php-cgi-wasm/PhpCgiBase.js` and the `php-wasm-sqlite` package were removed
    when the runtime moved to `@php-wasm/web`. For how things work today, start with
    [Architecture](architecture.md).

> **Runtime update (March 2025)**: The PHP runtime was migrated from `seanmorris/php-wasm` (v0.0.9-alpha-32) to WordPress Playground's `@php-wasm/web` + `@php-wasm/universal` (v3.1.11). This replaced 14 vendored packages and a manual extension-loading pipeline with two npm packages. The compatibility wrapper in `src/runtime/php-compat.js` maps the WP Playground API to the interface expected by the existing codebase. Extensions such as `curl`, `gd` and `fileinfo` are built in; `sodium` is unavailable and uses the existing OpenSSL fallback.

> **Current persistence model (October 2026)**: SQLite remains a MEMFS-backed file,
> not `:memory:`. Changes under `/persist` are journaled to IndexedDB per scope
> and restored on reload; closing a tab does not guarantee deletion. Derived
> cache/localcache/temp/muc directories are excluded and seeds are restored at boot.
> Existing in-memory SQLite pragmas and MUC remain enabled. Blueprint completion
> is checkpointed in SQLite; reload restores declared volatile artifacts and login
> without replaying persisted mutations. See [ADR-0035](architecture/adr/ADR-0035-blueprint-reload-checkpoints.md)
> for legacy/partial-instance and arbitrary runtime-edit limitations.

Restoring declared plugin/overlay code invalidates MUC, both cached
`hookcallbacks.php` registries, DI and bytecode without bumping JS/theme revisions.
MUC alone does not invalidate the hook manager's on-disk registrations.

JavaScript revision handling now follows Moodle's database value. Build-time
RequireJS seeds declare their revision in the manifest and are checked on restore;
purges and plugin changes may use the per-module fallback. Public immutable ESM
uses the existing scoped SW cache. See [ADR-0033](architecture/adr/ADR-0033-moodle-owned-javascript-revisions.md)
and [ADR-0034](architecture/adr/ADR-0034-public-immutable-esm-cache.md).

It is intentionally pragmatic: it lists what was changed, why it was changed, where the change lives, and which caveats still exist in the prototype.

## Goal

Keep the existing Moodle playground architecture and wasm persistence model, but replace the PGlite-backed database path with an experimental SQLite PDO driver based on the one Moodle used to ship.

Constraints followed during the migration:

- keep DB persistence in the writable wasm filesystem
- keep changes localized
- allow local Moodle core patching for the prototype
- avoid redesigning the app

## Resulting runtime model

- Moodle core is streamed from a prebuilt tar.zst bundle into writable MEMFS at `/www/moodle` (legacy archive fallbacks remain)
- mutable state lives under `/persist`
- `moodledata` lives at `/persist/moodledata`
- the SQLite database file lives at `/persist/moodledata/moodle_<scope>_<runtime>.sq3.php`
- `config.php`, bootstrap helpers, and a few patched PHP files are written into MEMFS at boot

## Main migration changes

### 1. Replaced the PGlite runtime path with SQLite

What changed:

- removed the active runtime dependency on `@electric-sql/pglite`
- added `php-wasm-sqlite`
- registered `sqlite` as a browser-side shared library

Files:

- `package.json`
- `package-lock.json`
- `scripts/sync-browser-deps.mjs`
- `src/runtime/runtime-registry.js`
- `playground.config.json`
- `src/runtime/php-loader.js`

Browser-side shared libraries at that time (all are now built into `@php-wasm/web`):

- `dom`
- `iconv`
- `intl`
- `libxml`
- `simplexml`
- `xml`
- `zlib`
- `zip`
- `mbstring`
- `openssl`
- `phar`
- `sqlite`

### 2. Switched generated Moodle config to SQLite PDO

What changed:

- `config.php` is generated with:
  - `$CFG->dbtype = 'sqlite3'`
  - `$CFG->dblibrary = 'pdo'`
  - `$CFG->dboptions['file'] = '/persist/moodledata/...sq3.php'`
- with `?db=mysql` (experimental, [ADR-0056](architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md)) it is generated with
  `$CFG->dbtype = 'mysqli'` and `$CFG->dblibrary = 'sqlite'` instead: Moodle's MySQL driver on the same
  SQLite file, named `moodle_<scope>_<runtime>_mysql.sq3.php`
- config defaults were added to reduce noise during early bootstrap and first render
- `rememberusername` is disabled by default to avoid cookie encryption paths during first boot

Files:

- `src/runtime/config-template.js`

Relevant defaults seeded during this work:

- `navcourselimit`
- `enablecompletion`
- `frontpage`
- `frontpageloggedin`
- `frontpagecourselimit`
- `guestloginbutton`
- `rememberusername`
- `auth_instructions`
- `maintenance_enabled`

### 3. Restored Moodle's SQLite PDO driver and missing historical files

Restored patch files:

- `patches/shared/lib/dml/sqlite3_pdo_moodle_database.php`
- `patches/shared/lib/ddl/sqlite_sql_generator.php`

Additional historical compatibility patches needed by Moodle 5.0 in this prototype:

- `patches/shared/lib/classes/encryption.php`

Patch copier:

- `scripts/patch-moodle-source.sh`

Patch layout:

- `patches/shared/` is the shared patch root
- `patches/<branch>/` contains optional branch-specific overrides copied relative to the source root

For shared patches, the copier handles legacy-root vs `public/` source trees automatically.
Branch-specific overrides should mirror the actual source-root path they target, including
`public/` when required.

Why these extra files were needed:

- `sqlite_sql_generator.php`
  - the old generator signature did not match current `sql_generator`
  - the current prototype needs a temp-table compatible implementation
- `encryption.php`
  - current Moodle assumes `sodium` is always present
  - this wasm runtime does not currently ship `sodium`
  - a local OpenSSL fallback was restored so login/session-related encryption can work in the prototype
  - runtime bootstrap also downgrades the `admin/environment.xml` sodium requirement to optional so upgrades can proceed

## Runtime bootstrap changes

The browser bootstrap now does more than just write `config.php`.

Main file:

- `src/runtime/bootstrap.js`

What it does now:

- streams the Moodle tar.zst bundle into writable MEMFS
- writes runtime files such as:
  - `/www/moodle/config.php`
  - `/www/moodle/__install_database.php`
  - `/www/moodle/__config_normalizer.php`
  - SQLite probe scripts
- patches a few Moodle PHP sources in-place at runtime
- loads a pre-built install snapshot (`assets/moodle/<branch>/snapshot/install.sq3`) to skip CLI install
- falls back to staged CLI-like provisioning if the snapshot is unavailable
- normalizes persisted config values after install

Important runtime-local overrides added during debugging:

- cache config warnings are suppressed when `CACHE_DISABLE_ALL` is active
- the SQLite driver is patched in-place to handle current PHP/Moodle behavior
- `lib/classes/encryption.php` is patched in-place to add the OpenSSL fallback
- `admin/environment.xml` is patched in-place to avoid blocking upgrades on the missing `sodium` extension
- plugin settings files with brittle `$ADMIN->locate(...)` assumptions are patched so install does not abort
- install/finalize logic hydrates `$CFG` from database-backed config during the special bootstrap path

## Service Worker and routing fixes

Main files:

- `sw.js`
- `src/remote/main.js`
- `src/shared/storage.js`
- `php-worker.js`

What changed:

- the scope was made stable (`main`) instead of random UUIDs by default (later replaced by one scope per tab, kept in `sessionStorage`)
- `$CFG->wwwroot` is built from the actual app base URL, not from the scoped runtime path
- scoped redirects preserve query strings
- shell/remote navigation was hardened to avoid cross-origin-style access errors on iframe location inspection
- the remote host now tries to recover from the first-render iframe stall that sometimes leaves the inner Moodle document in `loading` with an empty body

Known symptom this was addressing:

- the iframe would navigate to a valid Moodle URL such as `/login/index.php` or `/my/`
- the inner document title changed correctly
- but the body stayed empty and the user saw a white iframe

This area is improved but still the most fragile part of the prototype.

## php-cgi bridge fixes

This bridge was replaced by `src/runtime/php-compat.js`, which builds the same
server variables. Main file at that time:

- `vendor/php-cgi-wasm/PhpCgiBase.js`

What changed:

- incoming HTTP headers are now exported into CGI environment variables
- this includes `HTTP_USER_AGENT`, `HTTP_ACCEPT_LANGUAGE`, and similar headers
- `CONTENT_TYPE` and `CONTENT_LENGTH` are exported correctly too

This was needed because Moodle reads normal CGI server variables and emitted warnings when they were missing.

## Bundle loading fix

Main file:

- `lib/moodle-loader.js`

Problem:

- the Moodle bundle is large
- the old `fetchWithProgress()` implementation kept all chunks and then allocated a second full buffer
- that doubled peak memory and could fail with `RangeError: Array buffer allocation failed`

Fix:

- when `content-length` is known, the loader now preallocates a single `Uint8Array` and writes chunks into it directly

## Current patch inventory

These files contain the long-lived Moodle-side prototype patches:

- `patches/shared/lib/dml/sqlite3_pdo_moodle_database.php`
- `patches/shared/lib/ddl/sqlite_sql_generator.php`
- `patches/shared/lib/classes/encryption.php`

These files contain runtime-only overrides and bootstrap workarounds:

- `src/runtime/bootstrap.js`
- `src/runtime/config-template.js`
- `src/remote/main.js`
- `sw.js`
- `src/runtime/php-compat.js`
- `lib/moodle-loader.js`

## Required extension status

Built into PHP or already satisfied in the runtime path:

- `ctype`
- `dom`
- `iconv`
- `intl`
- `json`
- `mbstring`
- `pcre`
- `simplexml`
- `spl`
- `xml`
- `zip`
- `pdo`
- `pdo_sqlite`
- `sqlite3`
- `openssl`
- `curl`
- `gd`
- `fileinfo`

Not available in the `@php-wasm/web` build:

- `sodium`

Prototype workaround currently in place:

- `sodium`
  - worked around by patching `core\\encryption` to use OpenSSL fallback

## Known caveats

- first render inside the nested iframe can still be less reliable than a normal browser-backed PHP stack
- the project currently relies on both:
  - source-level Moodle patching at bundle build time
  - runtime patching during bootstrap
- some Moodle pages still assume extensions or environment details that are not present in `@php-wasm/web`
- full parity with a normal Moodle PHP environment is not yet claimed

## Practical verification checklist

Syntax checks:

```bash
node --check src/runtime/bootstrap.js
node --check src/runtime/config-template.js
node --check src/remote/main.js
node --check sw.js
node --check lib/moodle-loader.js
php -l patches/shared/lib/classes/encryption.php
php -l patches/shared/lib/dml/sqlite3_pdo_moodle_database.php
php -l patches/shared/lib/ddl/sqlite_sql_generator.php
```

Bundle patching:

```bash
./scripts/patch-moodle-source.sh /path/to/extracted/moodle
```

Manual browser checks:

- first boot install path
- reload with persisted DB
- login page render
- navigation to `/my/`
- theme CSS and JS asset loading
- no fatal on missing `HTTP_USER_AGENT`
- no fatal on missing `sodium`

## Shared scope ownership

A scope has one active owner, enforced before PHP startup or journal cleanup
with an exclusive Web Lock (ADR-0041). Reusing `?scope=` in another tab requires
closing the owner and explicitly reloading; this does not change journal names,
DB paths, or existing unflushed-write limits.

## Why this file exists

This repo accumulated several small but necessary prototype fixes while moving Moodle from PGlite to SQLite-on-wasm. They are easy to lose track of when only looking at the final code. This file is the maintained checklist of those changes and should be updated when any of the bootstrap patches, Moodle core patches, or runtime assumptions change.
