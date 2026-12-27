# Troubleshooting

This file is the fast path for debugging the current Moodle-on-wasm SQLite prototype.

For the full migration history and rationale, see [`sqlite-wasm-migration-notes.md`](./sqlite-wasm-migration-notes.md).

## Quick checks

Runtime debug mode in the browser:

```text
http://localhost:8080/?debug=true
```

Use this first when debugging runtime/bootstrap issues. It forces Moodle
developer debug mode and enables PHP `display_errors` for the booted session.
Accepted values include `true`, `developer`, `normal`, `minimal`, and `0`.

Syntax:

```bash
node --check sw.js
node --check php-worker.js
node --check src/runtime/bootstrap.js
node --check src/runtime/php-loader.js
node --check src/remote/main.js
node --check lib/moodle-loader.js
php -l patches/shared/lib/dml/sqlite3_pdo_moodle_database.php
php -l patches/shared/lib/ddl/sqlite_sql_generator.php
php -l patches/shared/lib/classes/encryption.php
```

Bundle and runtime:

```bash
npm ci
npm run build:version
npm run build-worker
npm run bundle
```

Keep the installed PHP-WASM packages and emitted assets aligned with the lockfile;
rebuild both workers after runtime/SW changes and clear old Service Worker caches.
Reset Playground clears site data, not worker code.

### Slow JavaScript navigation or a missing RequireJS combine

Moodle owns `jsrev`; generated config.php must not pin it to 1. New seeds announce
`snapshot.jsrev` and contain `requirejs/<sha1(revision)>` plus `requirejs/revision`.
An advertised mismatch fails during extraction. Legacy seeds and changed revisions
use the existing per-module fallback; rebuild the snapshot/seed to regain a matching
combine. Do not rename an old combine to a newer plugin/purge revision.
Only public immutable production ESM is cached by the SW; authenticated HTML,
protected files and development ESM still execute PHP. See
[ADR-0033](architecture/adr/ADR-0033-moodle-owned-javascript-revisions.md) and
[ADR-0034](architecture/adr/ADR-0034-public-immutable-esm-cache.md).

### Blueprint provisioning on persisted reload

New instances store completed steps in the SQLite checkpoint. Reload restores
declared volatile files and saved plugins/overlays, recreates login, and skips
persisted data mutations and arbitrary PHP/HTTP requests. A previously unfinished
step remains an error rather than being retried automatically. Legacy instances
without checkpoints log a warning; do not clear valuable data just to silence it.
If the blueprint behind the same URL changed, reload keeps the data, runs only
login/landing and warns; use Reset Playground to apply the new blueprint.
Back up before an explicit Reset/rebuild. Runtime code edits outside declared steps
are not persistent. Plugin/theme ZIPs are downloaded again on reload (no copy is
kept, ADR-0036). A failed download is retried twice; if it still fails the log names
the archive (`Failed to download plugin ZIP from …`) and the plugin stays missing
from disk until a reload with network access. The checkpoint keeps the SHA-256 of
each installed archive (ADR-0037): when the URL serves a newer version on reload,
the code is installed, the log warns and Moodle asks for the upgrade on the next
admin page; when it serves different content without a newer version — or an older
one than the retained DB, e.g. after a manual plugin upgrade — extraction is skipped
with a warning. Use Reset Playground to install the current archive. See
[ADR-0035](architecture/adr/ADR-0035-blueprint-reload-checkpoints.md) and
[ADR-0037](architecture/adr/ADR-0037-blueprint-archive-hash-verification-on-reload.md).

Restored plugins/overlays invalidate MUC, both `hookcallbacks.php` registries,
DI and bytecode without changing JS/theme revisions. An overlay with
`purgeCaches:false` skips this: remove that opt-out when restored callbacks or
strings remain stale. MUC alone does not invalidate Moodle's on-disk hook lists.

`Blueprint persistence flush` reports elapsed milliseconds, hydrated bytes and
operations. Quota failures or unavailable persistence warn that reload may lose
this session's changes; they do not block using the live instance. Back up before
reloading. Do not delete failed plugin artifacts: partially applied schema may
still require that code. Skipped arbitrary PHP warns about unrestored volatile files.

## First place to look

If the browser is failing during install or first load, inspect these in order:

1. browser console
2. network requests for `/playground/<scope>/<runtime>/...` (for example `/playground/tab-…/php83-moodle53/`)
3. shell progress log
4. **PHP** tab of the side panel
5. rerun with `?debug=true` if the page is hiding PHP/Moodle errors

The most useful files for runtime debugging are:

- `src/runtime/bootstrap.js`
- `src/remote/main.js`
- `sw.js`
- `src/runtime/php-compat.js`
- `lib/moodle-loader.js`

## Symptoms

### `TypeError: resolved is not a function`

Likely cause:

- malformed or unreadable `install.xml`
- a regression in the XML/runtime path outside the current common patch set

Notes:

- if this happens during schema load, inspect the `install.xml` file first and re-run the XMLDB load checks against the current unpatched Moodle sources

### Fatal in `sqlite_sql_generator`

Examples:

- signature mismatch with `sql_generator`
- missing `getCreateTempTableSQL`

Files:

- `patches/shared/lib/ddl/sqlite_sql_generator.php`

Notes:

- this is a Moodle-core compatibility problem, not a wasm routing problem

### Fatal in `sqlite3_pdo_moodle_database`

Examples:

- `is_temptable() on null`
- driver returns `false` when Moodle 5 expects `[]`
- deprecated `reset()` on object

Files:

- `patches/shared/lib/dml/sqlite3_pdo_moodle_database.php`
- runtime override in `src/runtime/bootstrap.js`

### Fatal in `admin/plugins.php`: `Failed opening required '…/analytics/tests/classes/mlbackend_helper_trait.php'`

Likely cause:

- the core bundle excludes every `*/tests/*` directory (ADR 0011), but some
  Moodle 5.0+ **production** code `require_once()`s a file that lives under
  `tests/`. `lib/mlbackend/python/classes/processor.php` requires the analytics
  test trait `core_analytics\tests\mlbackend_helper_trait`. Building the admin
  tree instantiates every `mlbackend` plugin
  (`core_analytics\manager::get_all_prediction_processors()`), so loading
  `/admin/plugins.php` (or any analytics admin page) fatals on the excluded file.

Files:

- `scripts/patch-moodle-source.sh` (drops the test-trait `require_once`/`use` and
  inlines the only method the class actually uses)
- `docs/architecture/adr/ADR-0014-production-require-of-tests-files-patch.md`

Notes:

- `make up-local` does NOT reproduce this — it serves the full checkout with
  `tests/` present. Reproduce/verify only against a real bundle (`make bundle`).
- If a different Moodle branch fatals on another `…/tests/…` require, generalize
  this into a build-time detector (see ADR 0014 Review Criteria).

### `Invalid cache store in config` warnings everywhere

Likely cause:

- Missing cache store/admin defaults or a stale cache configuration; normal
  web requests keep MUC enabled (`CACHE_DISABLE_ALL=false`).

Files:

- `src/runtime/config-template.js`
- runtime override in `src/runtime/bootstrap.js`

Notes:

- do not disable MUC globally to suppress them; verify seeded cache defaults
- if they become fatal again, inspect `cache/classes/config.php` and `cache/classes/cache.php`

### `Undefined constant "core\\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES"`

Likely cause:

- the current WASM runtime does not ship `sodium`
- some Moodle paths still assume sodium-first encryption unless the local fallback patch is active

Files:

- `patches/shared/lib/classes/encryption.php`
- runtime override in `src/runtime/bootstrap.js`
- `src/runtime/config-template.js`

Current workaround:

- `rememberusername` is disabled by default
- `core\\encryption` falls back to OpenSSL in this prototype
- `admin/environment.xml` is downgraded at runtime so upgrades are not blocked by the missing extension

### `Undefined array key "HTTP_USER_AGENT"`

Likely cause:

- PHP request handler did not expose request headers as standard `HTTP_*` variables

File:

- `src/runtime/php-compat.js`

### `PHP.run() failed with exit code 255` with empty stdout and stderr

Likely cause:

- an engine fatal while Moodle has `error_reporting(0)`: debugging is off by
  default, and `ABORT_AFTER_CONFIG` scripts such as `r.php` only honour a
  `$CFG->debug` set in `config.php`, so PHP neither displays nor logs the error

Where to look:

- the `=== PHP error_log ===` section of the error page (and of the Sentry
  event): the auto-prepend file logs these as `PHP Fatal error (unreported): …`

Known case: `Call to undefined function GuzzleHttp\Psr7\getallheaders()` on
`/r.php/api/rest/v2/user/current/preferences/…` (Moodle 4.5). php-wasm's SAPI has
no `getallheaders()`, and Moodle 4.4/4.5 never load their bundled polyfill
(mistyped path in `core\component::$composerautoloadfiles`), so the
auto-prepend file defines it.

File:

- `createChdirFixPhp()` in `src/runtime/config-template.js`

### `No input file specified.` for `styles_debug.php`, `javascript.php`, `yui_combo.php`

Likely cause:

- scoped URL/request rewriting mismatch between the Service Worker and PHP request handler

Files:

- `sw.js`
- `src/runtime/php-compat.js`
- `src/runtime/php-loader.js`

What to inspect:

- request URL seen by the Service Worker
- forwarded request URL sent to the php worker
- computed `SCRIPT_NAME` and `SCRIPT_FILENAME` in the PHP request handler

### `ERR_TOO_MANY_REDIRECTS` or "Incorrect access detected"

Likely cause:

- `$CFG->wwwroot` built from the wrong base URL
- or scoped redirects losing query parameters

Files:

- `src/runtime/bootstrap.js`
- `php-worker.js`
- `sw.js`
- `src/shared/storage.js`

### `Timed out while waiting for php-worker readiness`

Likely cause:

- bootstrap JS error before `worker-ready`
- stale service worker / stale scope
- bundle load failure

Files:

- `php-worker.js`
- `src/remote/main.js`
- `src/runtime/bootstrap.js`

Immediate actions:

1. hard reload
2. **Reset Playground**
3. check shell log for the last bootstrap step reached
4. retry with `?debug=true` to surface hidden PHP/bootstrap errors

### Outbound HTTPS from PHP behaves differently depending on the target

Likely cause:

- `tcpOverFetch` is active, but not every HTTPS destination behaves the same
- the configured `phpCorsProxyUrl` fallback does work for the non-TLS path;
  `tests/e2e/php-networking.spec.mjs` covers an HTTP request that fails direct
  and succeeds through the configured proxy
- direct HTTPS now works for the real eXeLearning GitHub releases feed and the
  real tested release ZIP asset (`v4.0.0-beta3`)
- direct HTTPS now works for a CORS-open external URL such as
  `raw.githubusercontent.com`
- direct HTTPS to a self-signed local HTTPS server still fails before fallback;
  the browser-side fetch performed by the runtime does not trust that local
  certificate
- the same-origin proxy path is still available if a plugin wants a stable,
  explicit playground-only contract

What the tests currently prove:

- `tests/e2e/php-networking.spec.mjs`
  - same-origin proxy path works
  - configured `phpCorsProxyUrl` fallback works for HTTP requests
  - direct HTTPS works for a CORS-open external URL
  - direct HTTPS works for the eXeLearning GitHub feed
  - direct HTTPS works for the eXeLearning GitHub release ZIP asset
  - direct HTTPS to a self-signed local HTTPS server still fails
- `tests/runtime/tcp-over-fetch-certificates.test.js`
  - the generated CA parses as a CA in OpenSSL
  - a runtime-style leaf signed by that CA verifies in OpenSSL
  - the upstream ASN.1 encoder still mis-encodes explicit `keyUsage` and SAN IP
    extensions (`IP Address:<invalid>`, unexpected key usage), so the runtime
    must avoid those extensions until upstream is fixed

What is supported:

- direct PHP requests to trusted external HTTPS origins, including the tested
  CORS-open `raw.githubusercontent.com` URL
- direct PHP requests to the tested eXeLearning GitHub feed and release ZIP URLs
- `phpCorsProxyUrl` as the browser-side fallback for PHP networking
- `MOODLE_PLAYGROUND_PROXY_URL` as an explicit same-origin PHP networking
  endpoint when a plugin prefers a stable playground-only proxy contract
- the same-origin proxy endpoint is validated by
  `tests/e2e/php-networking.spec.mjs`

Files:

- `src/runtime/php-loader.js`
- `sw.js`
- `src/runtime/config-template.js`
- `tests/e2e/php-networking.spec.mjs`

### Site is still in English after setting the language (or langimport fails with CORS)

Likely cause:

- Moodle bundles only English; other languages are separate packs that must be downloaded into
  `dataroot/lang/<code>`. Setting `lang`/`locale` alone only changes the preference.
- If `admin/tool/langimport` fails with a CORS error on
  `download.moodle.org/langpack/<v>/languages.md5`, the github-proxy is not authorizing the
  langpack index.

What works now:

- The github-proxy allowlists `/langpack/` paths (incl. `languages.md5`) on `download.moodle.org`
  and `packaging.moodle.org`, so the native **Site administration → Language → Language packs**
  UI installs directly. Downloads route through `phpCorsProxyUrl` via `tcpOverFetch`.
- Works in **Chromium, Firefox, and Safari** — language packs are GET requests, which avoid the
  `duplex: 'half'` streaming-request-body limit that breaks Firefox/Safari WASM outbound (POST
  uploads). That limit is why some other outbound PHP calls still fail on those browsers.
- Blueprints: use the `installLanguagePack` step, or just set the site language
  (`installMoodle` `options.locale`) — the pack auto-installs on boot
  (`runLanguageAutoInstall()` in `bootstrap.js`).

If it still fails: confirm the proxy is deployed with the langpack allowance
(`isMoodleLangpackUrl` in `scripts/github-proxy-worker.js`) and reachable, and that
`phpCorsProxyUrl` is set in `playground.config.json`.

Files:

- `scripts/github-proxy-worker.js`
- `src/blueprint/steps/moodle-language.js`
- `src/runtime/bootstrap.js` (`runLanguageAutoInstall`)
- `docs/architecture/adr/ADR-0006-moodle-langpack-proxy-allowance.md`

### Course restore (`restoreCourse`) fails or the course is missing

Likely cause:

- The `.mbz` is large/complex. Restore runs entirely in the WASM runtime, which has limited memory
  and a SQLite driver that crashes on nested savepoints (ADR-0003). Big backups (many activities,
  large files, completion/calendar data) can exceed memory or hit transaction limits and fail.
- The `url` is not reachable: the host must be CORS-accessible (e.g. `raw.githubusercontent.com`) or
  proxy-allowlisted, otherwise the in-PHP download fails.

What to expect / do:

- A failed restore is reported in the boot log and is **non-fatal** — the rest of the blueprint still
  runs (ADR-0005). The course simply won't be created.
- Prefer smaller course backups. Host large `.mbz` at a CORS URL so it **streams** into the runtime
  (the `url` source) instead of being buffered (the `data` source).
- The download is a GET over `tcpOverFetch`, so it works in Chromium, Firefox and Safari (unlike
  streaming-upload POSTs). If it fails only in one browser, check the URL's CORS headers.

Files:

- `src/blueprint/steps/moodle-restore.js`
- `src/blueprint/php/helpers.js` (`phpRestoreCourse`)
- `docs/architecture/adr/ADR-0007-course-restore-step.md`

### Scheduled or ad hoc tasks do not run

Likely cause:

- cron is off by default. Turn it on with `?cron=1` or `"runtime": { "cron": true }`;
  `?cron=0` overrides the blueprint.
- the tab is hidden, or pages are loading. Tasks run only while the tab is visible
  and PHP has been idle for a second.
- Moodle's own `cron_enabled` setting is off, or the site needs an upgrade.
- cron stopped after a crash or three failed runs in a row. The log says
  `Cron stopped until the playground is reloaded.`

Where to look:

- lines starting with `[cron]` in the **Logs** tab. A failed task then waits for
  Moodle's usual retry delay.

Notes:

- `/admin/cron.php` is not an alternative: Moodle blocks it over HTTP by default
  (`cronclionly`).
- after a plugin install, `build_installed_themes_task` is removed from the queue on
  purpose. Theme CSS is compiled on first use.

Files:

- `src/runtime/cron-scheduler.js`
- `php-worker.js`
- `docs/architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md`

### An H5P activity is empty and its assets return 404

Likely cause:

- the H5P iframe is not controlled by the Service Worker. Chromium never controls
  `about:blank` iframes, so the Service Worker patches Moodle's H5P scripts to load
  a real page first. A stale Service Worker, or an H5P script that changed upstream,
  leaves the iframe unpatched.
- the activity belongs to `mod_hvp`, which is not patched (see
  [Known issues](KNOWN-ISSUES.md#7-mod_hvp-activities-may-stay-empty-in-chromium)).

Files:

- `src/shared/sw-h5p-iframe.js`
- `sw.js`
- `tests/e2e/h5p.spec.mjs`
- `docs/architecture/adr/ADR-0055-controlled-h5p-iframes.md`

### `PHP worker bridge timed out`

Likely cause:

- the worker is alive but the request handler is blocked
- often follows a fatal in PHP or a very slow/stuck bootstrap

Files:

- `php-worker.js`
- `src/remote/main.js`
- `src/runtime/bootstrap.js`

### White iframe, but URL/title inside Moodle are correct — resolved

This was previously the most visible browser-side issue but has been resolved.
The recovery watchdog in `src/remote/main.js` is still present as a safety net.

If this symptom reappears after changes to routing or bootstrap:

- `src/remote/main.js` — inspect `isFrameDocumentStalled()`, `scheduleFrameRecovery()`
- `sw.js` — check HTML response rewriting
- `src/runtime/php-compat.js` — check `$_SERVER` variable construction

### `RangeError: Array buffer allocation failed` — resolved

This was caused by the bundle loader double-buffering (chunk buffers + full output buffer).
Fixed by preallocating a single destination buffer when `content-length` is known.

If this reappears after changes to the loader, inspect `lib/moodle-loader.js`.

### Warnings like `Undefined property: stdClass::$frontpage`

Likely cause:

- bootstrap path skipped normal config hydration
- missing defaults in generated `config.php` or persisted `config` table

Files:

- `src/runtime/config-template.js`
- `src/runtime/bootstrap.js`

Defaults currently seeded:

- `navcourselimit`
- `enablecompletion`
- `frontpage`
- `frontpageloggedin`
- `frontpagecourselimit`
- `guestloginbutton`
- `rememberusername`
- `auth_instructions`
- `maintenance_enabled`
- `maxbytes`

## SQLite driver bugs (upstream)

If the error originates from the DML/DDL layer (`sqlite3_pdo_moodle_database.php` or
`sqlite_sql_generator.php`), it is a driver bug that must be fixed in **two places**:

1. The upstream fork [ateeducacion/moodle](https://github.com/ateeducacion/moodle) (one branch and PR per supported Moodle version)
2. The **local patch copies** in this repository under `patches/shared/lib/dml/` and `patches/shared/lib/ddl/`

This repository maintains its own independent copies of the SQLite driver files.
The build pipeline clones official Moodle and overlays these local patches — it does
NOT pull from the `ateeducacion/moodle` fork. Fixing only the fork will NOT fix the playground.

**Workflow:**

1. Reproduce and fix on the `mdl-88218-workbench` branch of the fork using its own `make up` (local PHP + SQLite)
2. Replicate the fix to all maintained upstream branches
3. **Also** apply the fix to `patches/shared/lib/dml/` or `patches/shared/lib/ddl/` in this repo
4. Trigger a manual rebuild via [GitHub Actions](https://github.com/ateeducacion/moodle-playground/actions/workflows/ci.yml) (Run workflow → select `main`)

See [`.agents/references/sqlite-upstream-workflow.md`](https://github.com/ateeducacion/moodle-playground/blob/main/.agents/references/sqlite-upstream-workflow.md) for the full procedure.

### Errors that only appear with `?db=mysql`

In that mode Moodle runs its own MySQL driver on [mysql-shim](https://github.com/erseco/mysql-shim)
([ADR-0056](architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md)), so the patched SQLite driver
is not involved. A stack trace through `mysqli_sqlite_moodle_database` or `MysqlShim\…` is a
statement the library ran directly and should have translated, rewrote wrongly, or that the
translator does not support.

1. Take the SQL from the Moodle debug output (`?debug=true`).
2. Reproduce it in `tests/EngineTest.php` of that repository; the equivalence tests run a statement
   with `passthrough` on and off and expect the same rows.
3. Fix the library (policy, rewriter or a translator patch in `bin/patch-translator.php`), then
   rebuild the bundle with `MYSQL_SHIM_DIR=<checkout of mysql-shim>`: the library is copied into
   `lib/dml/mysql_shim/` at build time. `MYSQL_SHIM_REF=<full commit SHA>` downloads another
   commit instead. Once the fix is merged there, move the pin in `scripts/fetch-mysql-shim.sh`.

The same page working without `?db=mysql` confirms the problem is in this layer.

### Example: `ddltablenotexist` — Table "backup_ids_temp" does not exist

Root cause: `fetch_columns()` only queried `sqlite_master` but SQLite stores
temporary tables in `sqlite_temp_master`. Fixed by adding `UNION ALL` with
`sqlite_temp_master` ([#48](https://github.com/ateeducacion/moodle-playground/issues/48)).

## If install fails mid-way

Inspect the staged bootstrap messages from `src/runtime/bootstrap.js`:

- `core:start`
- `core:schema-load:start`
- `core:schema-load:done`
- `core:schema-sql:count=...`
- `plugins:start`
- `finalize:start`
- `themes:start`

If failure happens:

- before `core:schema-load:done`
  - inspect XMLDB patches
- during schema SQL execution
  - inspect SQLite DDL generator / DML driver
- during `finalize`
  - inspect config hydration and brittle plugin settings files
- after install, on first real navigation
  - inspect `wwwroot`, redirects, asset URLs, CGI env, and iframe recovery

## Extension reality in this repo

The `@php-wasm/web` PHP runtime (available for versions 8.1–8.5, default 8.3) includes all required extensions built into the WASM binary:

- `dom`, `iconv`, `intl`, `libxml`, `simplexml`, `xml`, `zip`, `mbstring`, `openssl`,
  `sqlite3`, `pdo_sqlite`, `phar`, `curl`, `gd`, `fileinfo`, `xmlreader`, `xmlwriter`

Note: `sodium` is not available in this runtime; the repository relies on the OpenSSL fallback
patches documented elsewhere. Also note that `curl` is available as an extension but actual
network requests from WASM are constrained (uses fetch-based transport, not real sockets). When
`playground.config.json` defines `phpCorsProxyUrl`, the runtime can use that proxy as the
browser-side fallback for outbound PHP HTTP(S) traffic through `@php-wasm/web` TCP-over-fetch.
This is separate from `addonProxyUrl`, which is used for browser-side ZIP/plugin downloads and
for the explicit same-origin Service Worker proxy endpoint. If outbound requests still fail,
verify the configured PHP CORS proxy supports general HTTP(S) proxying, not just ZIP downloads.

### Scope already open in another tab

Each scope permits one active owner, including when PHP versions differ. Close
the owning tab and reload the rejected tab, or open a new scope. A rejected tab
does not reset the journal. Web Locks must be available and permitted; there is
no concurrent-owner fallback. Reload and Reset release the old worker before
reacquiring ownership. See [ADR-0041](architecture/adr/ADR-0041-exclusive-scope-ownership.md).
