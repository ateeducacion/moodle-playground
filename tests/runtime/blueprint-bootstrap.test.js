import assert from "node:assert/strict";
import { it } from "node:test";
import { gzipSync } from "node:zlib";
import {
  flushBlueprintPersistence,
  loadInstallSnapshot,
  resetRecoveredMoodleCaches,
} from "../../src/runtime/bootstrap.js";

it("writes the empty blueprint checkpoint before returning a restored snapshot", async () => {
  const calls = [];
  const snapshot = await loadInstallSnapshot(
    {
      writeFile: async () => calls.push("db"),
      run: async (code) => {
        calls.push(code.includes("SELECT value") ? "read" : "checkpoint");
        return {
          text: code.includes("SELECT value") ? "null" : "checkpoint-saved",
        };
      },
    },
    {
      dbFile: "/persist/fixture",
      appBaseUrl: "https://example.test/",
      publish() {},
      blueprint: { steps: [{ step: "installMoodle" }] },
      prefetched: Promise.resolve(new Uint8Array(100)),
    },
  );
  assert.deepEqual(calls, ["db", "read", "checkpoint"]);
  assert.equal(snapshot.checkpoint.resuming, false);
});

it("clears recovered DB caches before another PHP request without changing asset revisions", async () => {
  let script;
  await resetRecoveredMoodleCaches({
    run: async (code) => {
      script = code;
      return { text: "recovery-caches-cleared" };
    },
  });
  assert.match(script, /require\('\/www\/moodle\/config.php'\)/);
  assert.match(script, /cache_helper::purge_all\(\)/);
  assert.doesNotMatch(
    script,
    /purge_all_caches|js_reset_all_caches|theme_reset_all_caches/,
  );
  await assert.rejects(
    resetRecoveredMoodleCaches({ run: async () => ({ text: "failed" }) }),
    /could not be cleared/,
  );
  // A debugdisplay notice before the marker is not a failed purge.
  await resetRecoveredMoodleCaches({
    run: async () => ({ text: "Notice: x\nrecovery-caches-cleared" }),
  });
});

it("keeps the session usable and warns on flush failure, rejection or unavailable persistence", async () => {
  for (const flushPersistence of [
    async () => ({ ok: false, reason: "quota" }),
    async () => {
      throw new Error("quota");
    },
    async () => ({ ok: true, enabled: false }),
  ]) {
    const messages = [];
    await flushBlueprintPersistence({ flushPersistence }, (message) =>
      messages.push(message),
    );
    assert.ok(
      messages.some((message) => /reload may not keep it/.test(message)),
    );
  }
});

it("reports successful persistence cost without changing the flush result", async () => {
  const messages = [];
  const result = {
    enabled: true,
    ok: true,
    hydratedBytes: 8192,
    flushedOps: 2,
  };
  assert.equal(
    await flushBlueprintPersistence(
      { flushPersistence: async () => result },
      (message) => messages.push(message),
    ),
    result,
  );
  assert.ok(messages.some((message) => /8192 bytes.*2 ops/.test(message)));
});

function snapshotPhp(calls) {
  return {
    writeFile: async (path, bytes) => calls.push({ path, bytes }),
    run: async () => ({ text: "null" }),
  };
}

const MYSQL_SNAPSHOT = {
  url: "https://example.test/install.mysql.sq3.gz",
  compression: "gzip",
};

it("loads and inflates the MySQL dialect snapshot for the MySQL dialect", async () => {
  const database = Uint8Array.from({ length: 4096 }, (_, i) => (i * 131) % 251);
  const calls = [];
  const messages = [];
  const loaded = await loadInstallSnapshot(snapshotPhp(calls), {
    dbFile: "/persist/moodledata/m_mysql.sq3.php",
    appBaseUrl: "https://example.test/",
    publish: (message) => messages.push(message),
    manifest: {
      snapshot: {
        url: "https://example.test/install.sq3",
        mysql: MYSQL_SNAPSHOT,
      },
    },
    prefetched: Promise.resolve(new Uint8Array(gzipSync(database))),
    dbDialect: "mysql",
  });

  assert.deepEqual(loaded, { checkpoint: null });
  assert.equal(calls.length, 1);
  assert.equal(calls[0].path, "/persist/moodledata/m_mysql.sq3.php");
  assert.deepEqual([...calls[0].bytes], [...database]);
  assert.ok(
    messages.some((message) => /snapshot loaded \(4096 bytes\)/.test(message)),
  );
});

it("never loads the regular snapshot for the MySQL dialect", async () => {
  const originalFetch = globalThis.fetch;
  const fetched = [];
  globalThis.fetch = async (url) => {
    fetched.push(String(url));
    return new Response(new Uint8Array(4096), { status: 200 });
  };
  try {
    const calls = [];
    const messages = [];
    const loaded = await loadInstallSnapshot(snapshotPhp(calls), {
      dbFile: "/persist/moodledata/m_mysql.sq3.php",
      appBaseUrl: "https://example.test/",
      publish: (message) => messages.push(message),
      moodleBranch: "MOODLE_405_STABLE",
      manifest: { snapshot: { url: "https://example.test/install.sq3" } },
      dbDialect: "mysql",
    });

    assert.equal(loaded, false);
    assert.deepEqual(calls, []);
    assert.deepEqual(fetched, []);
    assert.ok(
      messages.some((message) =>
        /No snapshot for this database dialect/.test(message),
      ),
    );
  } finally {
    globalThis.fetch = originalFetch;
  }
});

it("falls back to a full install when the MySQL dialect snapshot is damaged", async () => {
  const calls = [];
  const messages = [];
  const loaded = await loadInstallSnapshot(snapshotPhp(calls), {
    dbFile: "/persist/moodledata/m_mysql.sq3.php",
    appBaseUrl: "https://example.test/",
    publish: (message) => messages.push(message),
    manifest: { snapshot: { mysql: MYSQL_SNAPSHOT } },
    prefetched: Promise.resolve(new Uint8Array(500).fill(1)),
    dbDialect: "mysql",
  });

  assert.equal(loaded, false);
  assert.deepEqual(calls, []);
  assert.ok(messages.some((message) => /could not be inflated/.test(message)));
});

it("writes the regular snapshot untouched for SQLite, whatever else the manifest lists", async () => {
  const database = new Uint8Array(
    gzipSync(Uint8Array.from({ length: 4096 }, (_, i) => (i * 131) % 251)),
  );
  const calls = [];
  const loaded = await loadInstallSnapshot(snapshotPhp(calls), {
    dbFile: "/persist/moodledata/m.sq3.php",
    appBaseUrl: "https://example.test/",
    publish() {},
    manifest: {
      snapshot: {
        url: "https://example.test/install.sq3",
        mysql: MYSQL_SNAPSHOT,
      },
    },
    prefetched: Promise.resolve(database),
  });

  assert.deepEqual(loaded, { checkpoint: null });
  assert.equal(calls[0].bytes, database);
});
