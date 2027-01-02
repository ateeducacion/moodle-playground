export const TEMP_ROOT = "/tmp/moodle";
export const MOODLEDATA_ROOT = "/persist/moodledata";
export const MOODLE_ROOT = "/www/moodle";
export const ADMIN_DIRECTORY = "admin";
export const COMPONENT_CACHE_PATH = `${MOODLE_ROOT}/.playground/core_component.php`;

import { escapePhp as escapePhpSingleQuoted } from "../blueprint/php/helpers.js";

// PHP constant names allowed in a blueprint's `phpConstants` map. Anything that
// does not match this pattern is silently skipped so a blueprint can never emit
// invalid PHP into config.php.
const PHP_CONSTANT_NAME = /^[A-Z_][A-Z0-9_]*$/;

// Encode a JS value as a PHP literal for use inside define(): booleans become
// the bare keywords true/false, numbers become numeric literals and everything
// else is treated as a single-quoted PHP string.
function encodePhpConstantValue(value) {
  if (typeof value === "boolean") {
    return value ? "true" : "false";
  }
  if (typeof value === "number") {
    return String(value);
  }
  return `'${escapePhpSingleQuoted(value)}'`;
}

// Render a blueprint's `phpConstants` map as guarded define() blocks. Each entry
// is emitted as `if (!defined('NAME')) { define('NAME', <value>); }` so the
// engine never overrides a constant Moodle (or another runtime hook) already set.
// Returns "" when there is nothing to emit so the caller can interpolate it
// directly without producing stray whitespace.
function renderPhpConstantDefines(phpConstants) {
  if (!phpConstants || typeof phpConstants !== "object") {
    return "";
  }
  const blocks = [];
  for (const [name, value] of Object.entries(phpConstants)) {
    if (!PHP_CONSTANT_NAME.test(name)) {
      continue;
    }
    blocks.push(
      `if (!defined('${name}')) {\n    define('${name}', ${encodePhpConstantValue(value)});\n}`,
    );
  }
  return blocks.length ? `${blocks.join("\n")}\n\n` : "";
}

export function buildComponentCachePath(moodleRoot) {
  return `${moodleRoot}/.playground/core_component.php`;
}

export function createMoodleConfigPhp({
  adminDirectory = ADMIN_DIRECTORY,
  componentCachePath,
  moodleRoot = MOODLE_ROOT,
  dbFile,
  dbDialect = "sqlite",
  dbHost,
  dbName,
  dbPassword,
  dbUser,
  prefix,
  wwwroot,
  playgroundProxyUrl = "",
  debugdisplay = 0,
  requirejsSeeded = false,
  phpConstants = {},
}) {
  const resolvedComponentCachePath =
    componentCachePath || buildComponentCachePath(moodleRoot);
  // Blueprint-driven PHP constants are defined before lib/setup.php loads so a
  // plugin blueprint can enable plugin-specific behaviour without the engine
  // knowing which constants exist.
  const phpConstantDefines = renderPhpConstantDefines(phpConstants);
  // "mysql" selects Moodle's own MySQL driver on a mysqli lookalike that stores
  // the data in the same SQLite file. Experimental, opt-in with ?db=mysql.
  // See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
  const mysqlDialect = dbDialect === "mysql";
  const dbType = mysqlDialect ? "mysqli" : "sqlite3";
  const dbLibrary = mysqlDialect ? "sqlite" : "pdo";
  return `<?php
unset($CFG);
global $CFG;
$CFG = new stdClass();

$CFG->dbtype = '${dbType}';
$CFG->dblibrary = '${dbLibrary}';
$CFG->dbhost = '${escapePhpSingleQuoted(dbHost)}';
$CFG->dbname = '${escapePhpSingleQuoted(dbName)}';
$CFG->dbuser = '${escapePhpSingleQuoted(dbUser)}';
$CFG->dbpass = '${escapePhpSingleQuoted(dbPassword)}';
$CFG->prefix = '${escapePhpSingleQuoted(prefix)}';
$CFG->dboptions = [
    'dbpersist' => 0,
    'dbport' => '',
    'dbsocket' => '',
    'dbhandlesoptions' => false,
    'file' => '${escapePhpSingleQuoted(dbFile)}',
];

$CFG->wwwroot = '${escapePhpSingleQuoted(wwwroot)}';
$CFG->dataroot = '${escapePhpSingleQuoted(MOODLEDATA_ROOT)}';
$CFG->cachedir = '${escapePhpSingleQuoted(MOODLEDATA_ROOT)}/cache';
$CFG->localcachedir = '${escapePhpSingleQuoted(MOODLEDATA_ROOT)}/localcache';
$CFG->tempdir = '${escapePhpSingleQuoted(MOODLEDATA_ROOT)}/temp';
$CFG->backuptempdir = '${escapePhpSingleQuoted(MOODLEDATA_ROOT)}/temp/backup';
$CFG->admin = '${escapePhpSingleQuoted(adminDirectory)}';
$CFG->alternative_component_cache = '${escapePhpSingleQuoted(resolvedComponentCachePath)}';
$CFG->directorypermissions = 0777;
// Moodle would send X-Frame-Options: sameorigin, which leaves a blank page when
// another site embeds the playground.
// See docs/architecture/adr/ADR-0058-embed-events.md.
$CFG->allowframembedding = true;
$CFG->sslproxy = false;
$CFG->reverseproxy = false;
$CFG->disableupdatenotifications = true;
$CFG->updateautocheck = false;
// Display debug messages on page when explicitly enabled for this runtime.
$CFG->debugdisplay = ${Number(debugdisplay) ? 1 : 0};
$CFG->showcrondebugging = false;
// Enable all caching layers — the filesystem is MEMFS (pure memory) so file-backed
// caches are fast and persist for the lifetime of the worker session.
${
  requirejsSeeded
    ? `// The combine is seeded at build time using Moodle's database revision.
// Do not override jsrev: ESM, plugins and purges need normal invalidation.
// See docs/architecture/adr/ADR-0033-moodle-owned-javascript-revisions.md.
// - The runtime NEVER builds the combine (lib/requirejs.php is patched at build
//   time; find_all_amd_modules is unreliable on the Emscripten VFS).
// - Keep cachejs on after a purge or revision change: with no matching combine,
//   the patched requirejs.php serves modules one by one under the positive
//   revision, so ESM stays public/immutable and per-module AMD stays cacheable.
//   Falling back to jsrev=-1 would make every page uncacheable.
$CFG->cachejs = true;`
    : `// cachejs stays false: without the build-time RequireJS seed, enabling it makes
// the runtime build the combine itself, which fails silently in the WASM
// environment ("No define call for core/first" RequireJS errors). See ADR 0013.
$CFG->cachejs = false;`
}
$CFG->cachetemplates = true;
$CFG->langstringcache = true;
$CFG->themedesignermode = false;
$CFG->slasharguments = 1;
$CFG->yuicomboloading = false;
$CFG->yui3version = '3.18.1';
$CFG->yui2version = '2.9.0';
if (!property_exists($CFG, 'navcourselimit')) {
    $CFG->navcourselimit = 10;
}
if (!property_exists($CFG, 'enablecompletion')) {
    $CFG->enablecompletion = 1;
}
if (!property_exists($CFG, 'frontpage')) {
    $CFG->frontpage = '6';
}
if (!property_exists($CFG, 'frontpageloggedin')) {
    $CFG->frontpageloggedin = '6';
}
if (!property_exists($CFG, 'frontpagecourselimit')) {
    $CFG->frontpagecourselimit = 200;
}
if (!property_exists($CFG, 'guestloginbutton')) {
    $CFG->guestloginbutton = 0;
}
if (!property_exists($CFG, 'rememberusername')) {
    $CFG->rememberusername = 0;
}
if (!property_exists($CFG, 'auth_instructions')) {
    $CFG->auth_instructions = '';
}
if (!property_exists($CFG, 'maintenance_enabled')) {
    $CFG->maintenance_enabled = 0;
}
if (!property_exists($CFG, 'maxbytes')) {
    $CFG->maxbytes = 0;
}
if (!property_exists($CFG, 'registerauth')) {
    $CFG->registerauth = '';
}
if (!property_exists($CFG, 'langmenu')) {
    $CFG->langmenu = 0;
}
// Extend session timeout to 8 hours and disable the JS timeout warning.
// The runtime is ephemeral (tab close = full reset) so session expiry is
// irrelevant. The default config makes Moodle's network.js initialize a
// session-timeout watcher on every page load, logging "Starting Moodle
// session timeout warning" to the console — noise with no value here.
if (!property_exists($CFG, 'sessiontimeout')) {
    $CFG->sessiontimeout = 28800;
}
if (!property_exists($CFG, 'sessiontimeoutwarning')) {
    $CFG->sessiontimeoutwarning = 0;
}

if (!defined('NO_DEBUG_DISPLAY')) {
    define('NO_DEBUG_DISPLAY', ${Number(debugdisplay) ? "false" : "true"});
}
if (!defined('MOODLE_INTERNAL')) {
    define('MOODLE_INTERNAL', true);
}
if (!defined('MOODLE_PLAYGROUND')) {
    define('MOODLE_PLAYGROUND', true);
}
if (!defined('MOODLE_PLAYGROUND_PROXY_URL')) {
    define('MOODLE_PLAYGROUND_PROXY_URL', '${escapePhpSingleQuoted(playgroundProxyUrl)}');
}
if (!defined('PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE')) {
    define('PLAYGROUND_ALLOW_OUTDATED_COMPONENT_CACHE', true);
}
if (!defined('PLAYGROUND_SKIP_NAV_UPGRADE_REDIRECTS')) {
    define('PLAYGROUND_SKIP_NAV_UPGRADE_REDIRECTS', true);
}
// MUC caching is enabled — the filesystem is MEMFS (pure memory) so file-backed
// cache stores are fast and persist for the lifetime of the worker session.
// Cache store admin settings are seeded in the install snapshot and config normalizer
// to prevent admin/index.php from redirecting to upgradesettings.php.
if (!defined('CACHE_DISABLE_ALL')) {
    define('CACHE_DISABLE_ALL', false);
}
if (!defined('CACHE_DISABLE_STORES')) {
    define('CACHE_DISABLE_STORES', false);
}

if (!isset($_SERVER['REMOTE_ADDR'])) {
    if (!defined('CLI_SCRIPT') || !CLI_SCRIPT) {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }
}

if (!isset($_SERVER['SERVER_NAME'])) {
    $_SERVER['SERVER_NAME'] = 'localhost';
}

// Fallback autoloader: when Moodle's core_component classmap is wiped (e.g. during
// "Purge all caches" which defines IGNORE_COMPONENT_CACHE), the filesystem scan in
// WASM's VFS can produce an incomplete classmap. This fallback re-reads the prebuilt
// alternative_component_cache to resolve any class that Moodle's autoloader misses.
spl_autoload_register(function ($class) {
    global $CFG;
    static $fallbackMap = null;
    if ($fallbackMap === null) {
        $cachefile = '${escapePhpSingleQuoted(resolvedComponentCachePath)}';
        if (file_exists($cachefile)) {
            $cache = [];
            include($cachefile);
            $fallbackMap = $cache['classmap'] ?? [];
        } else {
            $fallbackMap = [];
        }
    }
    if (isset($fallbackMap[$class]) && file_exists($fallbackMap[$class])) {
        require_once($fallbackMap[$class]);
    }
});

${phpConstantDefines}require_once('${escapePhpSingleQuoted(moodleRoot)}/lib/setup.php');
`;
}

export const CHDIR_FIX_PRELOAD_PATH =
  "/internal/shared/preload/moodle_chdir.php";

export function createChdirFixPhp() {
  return `<?php
// Set cwd to the script's directory so relative paths (e.g.,
// admin/index.php's file_exists('../config.php')) resolve correctly,
// matching what a real web server does for CGI scripts.
if (!empty($_SERVER['SCRIPT_FILENAME'])) {
    $dir = dirname($_SERVER['SCRIPT_FILENAME']);
    if ($dir && is_dir($dir)) {
        chdir($dir);
    }
}

// php-wasm's SAPI has no getallheaders(). Moodle's router calls it (Guzzle's
// ServerRequest::fromGlobals()), and 4.5 never loads the polyfill it bundles:
// core\\component lists it under a mistyped path (#405).
if (!function_exists('getallheaders')) {
    function getallheaders(): array {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $key = substr($key, 5);
            } else if ($key !== 'CONTENT_TYPE' && $key !== 'CONTENT_LENGTH') {
                continue;
            }
            $headers[ucwords(strtolower(strtr($key, '_', '-')), '-')] = $value;
        }
        return $headers;
    }
}

// Moodle calls error_reporting(0) unless debugging is on (always, for
// ABORT_AFTER_CONFIG scripts such as r.php), so an engine fatal exits 255
// with nothing displayed and nothing logged (#405). error_get_last() still
// has it: log what PHP itself would not.
register_shutdown_function(static function (): void {
    $error = error_get_last();
    $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    if ($error !== null && ($error['type'] & $fatal) && !(error_reporting() & $error['type'])) {
        error_log(sprintf('PHP Fatal error (unreported): %s in %s:%d', $error['message'], $error['file'], $error['line']));
    }
});

// Polyfill: glob() returns [] on Emscripten's readonly WASM VFS because
// musl's libc glob implementation doesn't go through Emscripten's
// FS.readdir(). We override glob globally via this auto_prepend_file so
// every call site benefits without individual patches.
if (!function_exists('playground_glob_polyfill_installed')) {
    function playground_glob_polyfill_installed(): bool { return true; }

    // Rename the builtin so we can call it as fallback.
    // Since we cannot truly rename a builtin, we wrap it instead.
    function playground_glob(string $pattern, int $flags = 0): array {
        $result = @\\glob($pattern, $flags);
        if (!empty($result)) {
            return $result;
        }
        // Fallback: scandir + fnmatch (works on Emscripten VFS).
        $dir = dirname($pattern);
        $mask = basename($pattern);
        $entries = @scandir($dir);
        if ($entries === false) {
            return [];
        }
        $matched = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (fnmatch($mask, $entry)) {
                $matched[] = $dir . '/' . $entry;
            }
        }
        sort($matched);
        return ($flags & GLOB_ONLYDIR)
            ? array_filter($matched, 'is_dir')
            : $matched;
    }
}
`;
}

/**
 * Return php.ini entries as a Record<string, string> for use with
 * setPhpIniEntries() from @php-wasm/universal.  WP Playground hardcodes
 * /internal/shared/php.ini — writing a separate file has no effect.
 */
// Engine fatals that never reach the stderr stream captured by PHP.run().
// The worker appends this file to shell errors. Not journaled (/persist only).
export const PHP_ERROR_LOG_PATH = "/internal/shared/php-errors.log";

export function createPhpIniEntries({
  timezone = "UTC",
  debugdisplay = 0,
} = {}) {
  const showErrors = Number(debugdisplay) ? "1" : "0";
  return {
    "date.timezone": timezone,
    display_errors: showErrors,
    display_startup_errors: showErrors,
    error_reporting: "32759", // E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT
    html_errors: "0",
    log_errors: "1",
    // PHP.run() only surfaces the stderr stream. Engine fatals have arrived
    // with an empty stream (exit 255), so also append them to a MEMFS file
    // the worker can read back. Not under /persist: it is not site data.
    error_log: PHP_ERROR_LOG_PATH,
    // max_execution_time stays at 0 (WP Playground default) — no timeout in WASM
    max_input_vars: "5000",
    // memory_limit: 256M + modest opcache is a good balance for Moodle Playground.
    // Official Moodle recommendation (docs.moodle.org) is at least 96-128M.
    // 256M gives headroom for normal operation while greatly reducing WASM
    // heap usage vs the previous 512M. opcache values reduced similarly.
    // Heavy operations (course restore, large plugin installs) call
    // raise_memory_limit(MEMORY_EXTRA) which temporarily increases it further.
    // buildPhpIniEntries raises this to 512M while the file cache is live
    // (ADR-0044). The base stays 256M when the cache is inert.
    memory_limit: "256M",
    post_max_size: "64M",
    upload_max_filesize: "64M",
    sys_temp_dir: TEMP_ROOT,
    upload_tmp_dir: TEMP_ROOT,
    "session.save_handler": "files",
    "session.save_path": `${TEMP_ROOT}/sessions`,
    // Realpath cache — every include resolves each path component via lstat
    // through Emscripten's JS FS (cheap individually, but tens of thousands
    // of JS calls per Moodle request at path depth ~6). The bundle tree is
    // immutable within a session and there is exactly ONE PHP process, so
    // every mid-session unlink/rename happens inside PHP, which invalidates
    // its own realpath-cache entries; JS-side FS writes (journal hydration,
    // boot patches) all happen before the first request, and PHP does not
    // cache negative lookups, so files created later are never masked.
    // If a future feature ever deletes MEMFS files from the JS side between
    // requests, revisit this TTL.
    realpath_cache_size: "8M",
    realpath_cache_ttl: "86400",
    // OPcache tuning — compiled bytecode is kept in /internal/shared/opcache.
    // Timestamps ARE validated: PHP <= 8.4 never starts OPcache under the
    // `wasm` SAPI, but PHP 8.5 dropped the SAPI whitelist and runs this file
    // cache for real, and files do change within a session (plugin install/
    // upgrade, blueprint writes). In file-cache-only mode opcache_reset() and
    // opcache_invalidate() are no-ops, so the mtime check (whole seconds, with
    // the default 2 s file_update_protection) is the only invalidation.
    // /internal/eval.php is blacklisted because every php.run({ code }) reuses
    // that one path. Includes compiled under CLI_SCRIPT are discarded from the
    // file cache before the next web request (ADR-0043). See ADR-0038.
    // NOTE: with file_cache_only=1 OPcache allocates NO shared memory
    // segment, so max_accelerated_files / memory_consumption /
    // interned_strings_buffer are inert in this mode. They are kept (with
    // max_accelerated_files sized above Moodle's ~15k bundled PHP files)
    // only as future-proofing should file_cache_only ever be revisited.
    // See docs/architecture/adr/ADR-0011-bundle-trim-and-runtime-tuning.md (amends
    // ADR 0004).
    "opcache.enable": "1",
    "opcache.jit": "0",
    "opcache.file_cache": "/internal/shared/opcache",
    "opcache.file_cache_only": "1",
    "opcache.max_accelerated_files": "20000",
    "opcache.memory_consumption": "96",
    "opcache.interned_strings_buffer": "16",
    "opcache.validate_timestamps": "1",
    "opcache.revalidate_freq": "0",
    "opcache.blacklist_filename": OPCACHE_BLACKLIST_PATH,
    "opcache.file_cache_consistency_checks": "0",
  };
}

// Scripts OPcache must never cache. php.run({ code }) writes every snippet to
// the same /internal/eval.php, so a stored .bin would be served for a later,
// different snippet. The blacklist is honoured on store in file-cache-only mode.
export const OPCACHE_BLACKLIST_PATH = "/internal/shared/opcache-blacklist.txt";
export const OPCACHE_BLACKLIST = "/internal/eval.php\n";

// OPcache activation (ADR-0039, on by default since ADR-0046). php-src <= 8.4 only starts OPcache
// for whitelisted SAPI names; `uwsgi` is on that list and, unlike `cgi-fcgi` or
// `fpm-fcgi`, no Moodle or bundled third-party code branches on it (audit of
// Moodle main b7260e59: only `cgi*` substring checks and one `fpm-fcgi` check).
// Reported to PHP as php_sapi_name(); php-wasm itself ignores the value.
export const OPCACHE_SAPI_NAME = "uwsgi";

/**
 * Decide whether to switch the SAPI name so OPcache's file cache starts.
 * `?opcache=1|0` overrides `playground.config.json`'s `opcache` key (shipped as
 * true, ADR-0046; off when the key is missing). PHP 8.5 runs the cache
 * regardless; the flag only matters for <= 8.4.
 */
export function isOpcacheEnabled(param, config = {}) {
  if (param !== null && param !== undefined && param !== "") {
    return !["0", "false", "off", "no"].includes(String(param).toLowerCase());
  }
  return config.opcache === true;
}

/**
 * URL `opcache` value that makes isOpcacheEnabled() return `enabled` against
 * this config: null when the config default already does (keeps the URL clean).
 * Used by the info-panel toggle; see ADR-0040.
 */
export function opcacheUrlParam(enabled, config = {}) {
  if (enabled === (config.opcache === true)) {
    return null;
  }
  return enabled ? "1" : "0";
}
