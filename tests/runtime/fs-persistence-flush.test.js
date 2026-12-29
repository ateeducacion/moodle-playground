import assert from "node:assert/strict";
import { test } from "node:test";

import { createJournalFlusher } from "../../src/runtime/fs-persistence.js";

// Minimal IndexedDB stand-in: each readwrite transaction stays open until the
// test commits it.
function createFakeDb() {
  const commits = [];
  let notifyWrite;
  const writeOpened = new Promise((resolve) => {
    notifyWrite = resolve;
  });
  const db = {
    transaction(_store, mode) {
      const tx = {
        objectStore: () => ({
          delete() {},
          add: () => ({ result: 1 }),
        }),
      };
      if (mode === "readwrite") {
        commits.push(() => tx.oncomplete?.());
        notifyWrite();
      }
      return tx;
    },
  };
  return { db, commits, writeOpened };
}

const tick = () => new Promise((resolve) => setImmediate(resolve));

// Regression guard: an in-flight flush has already drained pendingOps, so a
// flushNow() that only looks at pendingOps returned at once. The OPcache
// reload then tore the worker down and aborted that IndexedDB transaction.
test("flushNow waits for a journal flush that is already in flight", async () => {
  const pendingOps = [
    { operation: "WRITE", path: "/persist/install-marker", nodeType: "file" },
  ];
  const rawPhp = { readFileAsBuffer: () => new Uint8Array([1]) };
  const { db, commits, writeOpened } = createFakeDb();
  const flusher = createJournalFlusher(rawPhp, db, pendingOps);

  const inFlight = flusher.flushNow();
  await writeOpened;
  assert.equal(pendingOps.length, 0, "the in-flight flush drained the ops");

  let settled = false;
  const second = flusher.flushNow().then(() => {
    settled = true;
  });
  await tick();
  await tick();
  assert.equal(settled, false, "flushNow returned before the write committed");

  commits[0]();
  await inFlight;
  await second;
  assert.equal(settled, true);
});

// A full disk aborts the transaction, and no request reports an error.
test("a flush that the browser aborts fails and keeps its changes", async () => {
  const op = { operation: "WRITE", path: "/persist/f", nodeType: "file" };
  const pendingOps = [op];
  const error = new Error("QuotaExceededError");
  const db = {
    transaction() {
      const tx = { error, objectStore: () => ({ add: () => ({}) }) };
      setImmediate(() => tx.onabort());
      return tx;
    },
  };
  const rawPhp = { readFileAsBuffer: () => new Uint8Array([1]) };

  const result = await createJournalFlusher(rawPhp, db, pendingOps).flushNow();
  assert.equal(result.ok, false);
  assert.equal(result.error, error);
  assert.equal(pendingOps.length, 1);
});
