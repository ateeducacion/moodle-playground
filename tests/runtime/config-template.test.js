import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  createMoodleConfigPhp,
  createPhpIniEntries,
  isOpcacheEnabled,
  MOODLE_ROOT,
  MOODLEDATA_ROOT,
  OPCACHE_BLACKLIST,
  OPCACHE_BLACKLIST_PATH,
  OPCACHE_SAPI_NAME,
  opcacheUrlParam,
  TEMP_ROOT,
} from "../../src/runtime/config-template.js";

describe("createMoodleConfigPhp", () => {
  const baseParams = {
    adminDirectory: "admin",
    moodleRoot: MOODLE_ROOT,
    dbFile: "/persist/moodledata/moodle_main_php83.sq3.php",
    dbHost: "localhost",
    dbName: "moodle_main_php83",
    dbPassword: "",
    dbUser: "",
    prefix: "mdl_",
    wwwroot: "https://example.com/playground",
    playgroundProxyUrl:
      "https://example.com/playground/playground/main/php83-moodle50/__playground_proxy__",
  };

  it("generates valid PHP starting with <?php", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.startsWith("<?php"));
  });

  it("sets correct dbtype", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->dbtype = 'sqlite3'"));
  });

  it("lets a page on another origin embed Moodle", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->allowframembedding = true;\n"));
  });

  it("selects the patched SQLite driver by default", () => {
    for (const dbDialect of [undefined, "sqlite", "other"]) {
      const config = createMoodleConfigPhp({ ...baseParams, dbDialect });
      assert.ok(config.includes("$CFG->dbtype = 'sqlite3';\n"));
      assert.ok(config.includes("$CFG->dblibrary = 'pdo';\n"));
      assert.ok(!config.includes("mysqli"));
    }
  });

  it("selects Moodle's MySQL driver on SQLite for the MySQL dialect", () => {
    const config = createMoodleConfigPhp({ ...baseParams, dbDialect: "mysql" });
    assert.ok(config.includes("$CFG->dbtype = 'mysqli';\n"));
    assert.ok(config.includes("$CFG->dblibrary = 'sqlite';\n"));
    assert.ok(!config.includes("sqlite3"));
    // The data still lives in the file the runtime chose.
    assert.ok(
      config.includes(
        "'file' => '/persist/moodledata/moodle_main_php83.sq3.php'",
      ),
    );
  });

  it("sets correct wwwroot", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("https://example.com/playground"));
  });

  it("sets correct dataroot", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes(`$CFG->dataroot = '${MOODLEDATA_ROOT}'`));
  });

  it("sets correct admin directory", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->admin = 'admin'"));
  });

  it("escapes single quotes in wwwroot", () => {
    const config = createMoodleConfigPhp({
      ...baseParams,
      wwwroot: "http://it's-a-test.com",
    });
    assert.ok(config.includes("it\\'s-a-test.com"));
    assert.ok(!config.includes("it's-a-test.com"));
  });

  it("escapes backslashes", () => {
    const config = createMoodleConfigPhp({
      ...baseParams,
      dbFile: "C:\\path\\to\\db",
    });
    assert.ok(config.includes("C:\\\\path\\\\to\\\\db"));
  });

  it("sets CACHE_DISABLE_ALL to false", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("define('CACHE_DISABLE_ALL', false)"));
  });

  it("sets CACHE_DISABLE_STORES to false", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("define('CACHE_DISABLE_STORES', false)"));
  });

  it("defines MOODLE_PLAYGROUND for runtime-aware plugins", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("define('MOODLE_PLAYGROUND', true)"));
  });

  it("defines MOODLE_PLAYGROUND_PROXY_URL for same-origin proxy access", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(
      config.includes(
        "define('MOODLE_PLAYGROUND_PROXY_URL', 'https://example.com/playground/playground/main/php83-moodle50/__playground_proxy__')",
      ),
    );
  });

  it("disables remote update checks in Playground", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->disableupdatenotifications = true"));
    assert.ok(config.includes("$CFG->updateautocheck = false"));
  });

  it("enables slash arguments", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->slasharguments = 1"));
  });

  it("disables YUI combo loading", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->yuicomboloading = false"));
  });

  it("sets YUI version constants", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->yui3version = '3.18.1'"));
    assert.ok(config.includes("$CFG->yui2version = '2.9.0'"));
  });

  it("does not lock Moodle debug level in config.php", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(!config.includes("$CFG->debug ="));
    assert.ok(!config.includes("$CFG->debugdeveloper ="));
  });

  it("requires lib/setup.php", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("require_once"));
    assert.ok(config.includes("lib/setup.php"));
  });

  it("sets database file path in dboptions", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes(baseParams.dbFile));
  });

  it("includes fallback autoloader", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("spl_autoload_register"));
  });

  it("keeps cachejs disabled by default (no RequireJS seed)", () => {
    const config = createMoodleConfigPhp(baseParams);
    assert.ok(config.includes("$CFG->cachejs = false;"));
    assert.ok(!config.includes("$CFG->jsrev = 1;"));
    assert.ok(!config.includes("is_dir($CFG->localcachedir . '/requirejs')"));
  });

  it("enables the RequireJS seed without overriding Moodle's mutable revision", () => {
    const config = createMoodleConfigPhp({
      ...baseParams,
      requirejsSeeded: true,
    });
    assert.ok(!config.includes("$CFG->jsrev ="));
    // Stays on after a purge: the patched requirejs.php falls back per module
    // under the positive revision instead of dropping to jsrev=-1.
    assert.ok(config.includes("$CFG->cachejs = true;"));
    assert.ok(!config.includes("is_dir($CFG->localcachedir . '/requirejs')"));
    // Must NOT also emit the unconditional disable.
    assert.ok(!config.includes("$CFG->cachejs = false;"));
  });
});

describe("createPhpIniEntries", () => {
  it("returns an object with required keys", () => {
    const entries = createPhpIniEntries();
    assert.ok(entries["date.timezone"]);
    assert.ok(entries.memory_limit);
    assert.ok(entries.upload_max_filesize);
    assert.ok(entries["session.save_handler"]);
  });

  it("defaults timezone to UTC", () => {
    const entries = createPhpIniEntries();
    assert.strictEqual(entries["date.timezone"], "UTC");
  });

  it("accepts custom timezone", () => {
    const entries = createPhpIniEntries({ timezone: "Europe/Madrid" });
    assert.strictEqual(entries["date.timezone"], "Europe/Madrid");
  });

  it("disables display_errors", () => {
    const entries = createPhpIniEntries();
    assert.strictEqual(entries.display_errors, "0");
  });

  it("sets temp dir to TEMP_ROOT", () => {
    const entries = createPhpIniEntries();
    assert.strictEqual(entries.sys_temp_dir, TEMP_ROOT);
  });

  it("sets session save path under TEMP_ROOT", () => {
    const entries = createPhpIniEntries();
    assert.ok(entries["session.save_path"].startsWith(TEMP_ROOT));
  });

  it("enables the realpath cache for the immutable MEMFS tree", () => {
    const entries = createPhpIniEntries();
    assert.strictEqual(entries.realpath_cache_size, "8M");
    assert.strictEqual(entries.realpath_cache_ttl, "86400");
  });

  it("keeps OPcache in file-cache-only mode with timestamp validation on", () => {
    // PHP 8.5 runs this file cache under the `wasm` SAPI; reset/invalidate are
    // no-ops there, so the mtime check is the only guard against stale bytecode.
    const entries = createPhpIniEntries();
    assert.strictEqual(entries.error_log, "/internal/shared/php-errors.log");
    assert.strictEqual(entries["opcache.enable"], "1");
    assert.strictEqual(entries["opcache.file_cache_only"], "1");
    assert.strictEqual(entries["opcache.validate_timestamps"], "1");
    assert.strictEqual(entries["opcache.revalidate_freq"], "0");
    assert.strictEqual(
      entries["opcache.blacklist_filename"],
      OPCACHE_BLACKLIST_PATH,
    );
    assert.strictEqual(
      entries["opcache.file_update_protection"],
      undefined,
      "PHP default 2 s kept",
    );
  });

  it("enables the experimental OPcache SAPI switch from the URL or config", () => {
    assert.strictEqual(OPCACHE_SAPI_NAME, "uwsgi");
    assert.strictEqual(isOpcacheEnabled(null, {}), false, "off by default");
    assert.strictEqual(isOpcacheEnabled(null, { opcache: true }), true);
    assert.strictEqual(isOpcacheEnabled("1", {}), true);
    assert.strictEqual(isOpcacheEnabled("true", {}), true);
    assert.strictEqual(
      isOpcacheEnabled("0", { opcache: true }),
      false,
      "URL wins",
    );
    assert.strictEqual(isOpcacheEnabled("off", { opcache: true }), false);
    assert.strictEqual(
      isOpcacheEnabled("", { opcache: true }),
      true,
      "empty = unset",
    );
  });

  it("round-trips the panel toggle through the URL parameter", () => {
    for (const config of [{}, { opcache: false }, { opcache: true }]) {
      for (const enabled of [true, false]) {
        const param = opcacheUrlParam(enabled, config);
        assert.strictEqual(isOpcacheEnabled(param, config), enabled);
        assert.strictEqual(
          param === null,
          enabled === (config.opcache === true),
          "no parameter at the config default",
        );
      }
    }
  });

  it("blacklists the shared php.run({ code }) script path", () => {
    assert.strictEqual(
      OPCACHE_BLACKLIST_PATH,
      "/internal/shared/opcache-blacklist.txt",
    );
    assert.deepStrictEqual(OPCACHE_BLACKLIST.trimEnd().split("\n"), [
      "/internal/eval.php",
    ]);
  });
});
