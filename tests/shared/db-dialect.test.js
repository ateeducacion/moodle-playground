import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { gzipSync } from "node:zlib";

import {
  buildDatabaseFilePath,
  buildDatabaseName,
  DB_DIALECT_MYSQL,
  DB_DIALECT_SQLITE,
  inflateSnapshot,
  resolveDbDialect,
  selectInstallSnapshot,
} from "../../src/shared/db-dialect.js";

describe("resolveDbDialect", () => {
  it("is SQLite unless the parameter says mysql", () => {
    for (const value of [
      null,
      undefined,
      "",
      "sqlite",
      "sqlite3",
      "mariadb",
      "mysqli",
      "1",
      "true",
      "my sql",
      "mysql2",
    ]) {
      assert.equal(resolveDbDialect(value), "sqlite", String(value));
    }
  });

  it("accepts mysql in any case and with surrounding spaces", () => {
    for (const value of ["mysql", "MySQL", " MYSQL ", "\tmysql\n"]) {
      assert.equal(resolveDbDialect(value), "mysql", JSON.stringify(value));
    }
  });

  it("names the two dialects", () => {
    assert.equal(DB_DIALECT_SQLITE, "sqlite");
    assert.equal(DB_DIALECT_MYSQL, "mysql");
  });
});

describe("database name and file", () => {
  it("keeps the existing name and path for SQLite", () => {
    assert.equal(
      buildDatabaseName("main", "php83-moodle53"),
      "moodle_main_php83_moodle53",
    );
    assert.equal(
      buildDatabaseName("main", "php83-moodle53", "sqlite"),
      "moodle_main_php83_moodle53",
    );
    assert.equal(
      buildDatabaseFilePath("main", "php83-moodle53"),
      "/persist/moodledata/moodle_main_php83_moodle53.sq3.php",
    );
  });

  it("gives the MySQL dialect its own name and file", () => {
    assert.equal(
      buildDatabaseName("main", "php83-moodle53", "mysql"),
      "moodle_main_php83_moodle53_mysql",
    );
    assert.equal(
      buildDatabaseFilePath("main", "php83-moodle53", "mysql"),
      "/persist/moodledata/moodle_main_php83_moodle53_mysql.sq3.php",
    );
  });

  it("falls back to default parts and replaces every unsafe character", () => {
    assert.equal(buildDatabaseName("", ""), "moodle_default_php");
    assert.equal(buildDatabaseName(null, undefined), "moodle_default_php");
    assert.equal(buildDatabaseName("a.b/c d", "r-1.2"), "moodle_a_b_c_d_r_1_2");
    assert.equal(
      buildDatabaseFilePath(undefined, undefined, "mysql"),
      "/persist/moodledata/moodle_default_php_mysql.sq3.php",
    );
    assert.equal(buildDatabaseName(42, 7), "moodle_42_7");
  });

  it("treats an unknown dialect as SQLite", () => {
    assert.equal(buildDatabaseName("s", "r", "postgres"), "moodle_s_r");
  });
});

describe("selectInstallSnapshot", () => {
  const regular = { url: "https://x/install.sq3", sha256: "a" };
  const mysql = {
    url: "https://x/install.mysql.sq3.gz",
    sha256: "b",
    compression: "gzip",
  };

  it("returns the regular snapshot for SQLite, even next to a MySQL one", () => {
    assert.equal(selectInstallSnapshot({ snapshot: regular }), regular);
    const both = { ...regular, mysql };
    assert.equal(selectInstallSnapshot({ snapshot: both }, "sqlite"), both);
    assert.equal(selectInstallSnapshot({ snapshot: both }, "other"), both);
  });

  it("returns only the MySQL snapshot for the MySQL dialect", () => {
    assert.equal(
      selectInstallSnapshot({ snapshot: { ...regular, mysql } }, "mysql"),
      mysql,
    );
    // The regular snapshot is never a substitute.
    assert.equal(selectInstallSnapshot({ snapshot: regular }, "mysql"), null);
  });

  it("returns null when there is nothing to download", () => {
    assert.equal(selectInstallSnapshot(undefined), null);
    assert.equal(selectInstallSnapshot(null, "mysql"), null);
    assert.equal(selectInstallSnapshot({}), null);
    assert.equal(selectInstallSnapshot({}, "mysql"), null);
    assert.equal(selectInstallSnapshot({ snapshot: { path: "p" } }), null);
    assert.equal(
      selectInstallSnapshot(
        { snapshot: { ...regular, mysql: { path: "p" } } },
        "mysql",
      ),
      null,
    );
  });
});

describe("inflateSnapshot", () => {
  const plain = new TextEncoder().encode("SQLite format 3\0 and some rows");

  it("returns the same bytes when the entry is not compressed", async () => {
    assert.equal(await inflateSnapshot(plain), plain);
    assert.equal(await inflateSnapshot(plain, {}), plain);
    assert.equal(await inflateSnapshot(plain, null), plain);
    assert.equal(await inflateSnapshot(plain, { compression: "zip" }), plain);
  });

  it("inflates a gzip entry", async () => {
    const packed = new Uint8Array(gzipSync(plain));
    const inflated = await inflateSnapshot(packed, { compression: "gzip" });

    assert.ok(inflated instanceof Uint8Array);
    assert.deepEqual([...inflated], [...plain]);
  });

  it("rejects bytes that are not gzip", async () => {
    await assert.rejects(inflateSnapshot(plain, { compression: "gzip" }));
  });
});
