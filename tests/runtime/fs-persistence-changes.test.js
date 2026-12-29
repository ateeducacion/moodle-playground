import assert from "node:assert/strict";
import { afterEach, beforeEach, test } from "node:test";
import { __private__dont__use } from "@php-wasm/universal";

import { initFsPersistence } from "../../src/runtime/fs-persistence.js";

// IndexedDB with one store and real transactions: all of it is saved, or nothing.
let rows;
let failAdd;
let diskFull;
let lostKey;
let whileOpen;
beforeEach(() => {
  rows = new Map();
  failAdd = () => false;
  diskFull = false;
  lostKey = 0;
  whileOpen = () => {};
  let lastKey = 0;
  const transaction = (_store, mode) => {
    const work = new Map(rows);
    let aborted = false;
    const tx = {
      abort() {
        aborted = true;
      },
      objectStore: () => ({
        get: (key) => ({ result: key === lostKey ? undefined : work.get(key) }),
        getAll: () => ({ result: [...work.values()] }),
        getAllKeys: () => ({ result: [...work.keys()] }),
        delete: (key) => work.delete(key),
        add(op) {
          if (failAdd(op)) throw new Error("DataCloneError");
          work.set(++lastKey, op);
          return { result: lastKey };
        },
      }),
    };
    setImmediate(() => {
      whileOpen(mode);
      if (aborted || (diskFull && mode === "readwrite")) {
        tx.error = new Error("QuotaExceededError");
        tx.onabort();
        return;
      }
      if (mode === "readwrite") rows = work;
      tx.oncomplete();
    });
    return tx;
  };
  globalThis.indexedDB = {
    open() {
      const req = {
        result: { transaction, objectStoreNames: { contains: () => true } },
      };
      setImmediate(() => req.onsuccess());
      return req;
    },
  };
});
afterEach(() => {
  delete globalThis.indexedDB;
});

// The calls of PHP that the journal listens to, on a Map of files.
function createPhp() {
  const files = new Map();
  const reads = [];
  const unreadable = new Set();
  const FS = {
    write({ path, data }) {
      files.set(path, new Uint8Array(data));
    },
    rename(from, to) {
      files.set(to, files.get(from));
      files.delete(from);
    },
    truncate() {},
    unlink: (path) => files.delete(path),
    symlink() {},
    mknod() {},
    mkdir() {},
    rmdir() {},
    lookupPath: (path, { parent } = {}) => ({
      path: parent ? path.slice(0, path.lastIndexOf("/")) : path,
      node: { mode: 0 },
    }),
    isLink: () => false,
    isDir: () => false,
    isFile: () => true,
    stat: (path) => ({ size: files.get(path).byteLength }),
  };
  return {
    files,
    reads,
    unreadable,
    FS,
    [__private__dont__use]: { FS },
    addEventListener() {},
    removeEventListener() {},
    fileExists: (path) => files.has(path),
    readFileAsBuffer(path) {
      reads.push(path);
      if (unreadable.has(path)) throw new RangeError("Array buffer allocation");
      return files.get(path);
    },
    writeFile: (path, data) => files.set(path, data),
  };
}

const DB = "/persist/site.db";
const PHOTO = "/persist/photo.jpg";
const saved = () =>
  [...rows.values()].map((op) => [op.path, [...(op.data ?? [])]]);

async function siteWithPhoto() {
  const php = createPhp();
  const { flushNow } = await initFsPersistence(php, "s");
  php.FS.write({ path: PHOTO, data: [1, 1, 1] });
  php.FS.write({ path: DB, data: [1] });
  assert.equal((await flushNow()).ok, true);
  php.reads.length = 0;
  return { php, flushNow };
}

test("a flush saves only the files that changed", async () => {
  const { php, flushNow } = await siteWithPhoto();
  for (const data of [[2], [3, 3]]) {
    const [photo, db] = rows.keys();
    php.FS.write({ path: DB, data });
    assert.equal((await flushNow()).hydratedBytes, data.length);
    assert.deepEqual(saved(), [
      [PHOTO, [1, 1, 1]],
      [DB, data],
    ]);
    assert.equal([...rows.keys()][0], photo);
    assert.equal(rows.has(db), false);
  }
  assert.deepEqual(php.reads, [DB, DB]);

  // The same after a reload.
  const next = createPhp();
  const persistence = await initFsPersistence(next, "s");
  const [photo] = rows.keys();
  next.FS.write({ path: DB, data: [4] });
  await persistence.flushNow();
  assert.deepEqual(saved()[1], [DB, [4]]);
  assert.equal([...rows.keys()][0], photo);
});

test("a saved file that moves keeps its contents, and does not count for the limit", async () => {
  const { php, flushNow } = await siteWithPhoto();
  php.unreadable.add("/persist/trash/photo.jpg");
  php.FS.rename(PHOTO, "/persist/trash/photo.jpg");
  const result = await flushNow({ maxBytes: 1 });
  assert.equal(result.ok, true);
  assert.equal(result.estimatedBytes, 0);
  assert.deepEqual(php.reads, []);
  assert.deepEqual(saved(), [
    [DB, [1]],
    ["/persist/trash/photo.jpg", [1, 1, 1]],
  ]);
  assert.deepEqual(Object.keys([...rows.values()][1]).sort(), [
    "data",
    "nodeType",
    "operation",
    "path",
  ]);
});

test("a file that cannot be read keeps what was saved, and does not stop the rest", async () => {
  const { php, flushNow } = await siteWithPhoto();
  php.unreadable.add(PHOTO);
  php.FS.write({ path: PHOTO, data: [2, 2, 2] });
  php.FS.write({ path: DB, data: [2] });
  const result = await flushNow();
  assert.equal(result.ok, false);
  assert.equal(result.reason, "unreadable");
  assert.deepEqual(saved(), [
    [PHOTO, [1, 1, 1]],
    [DB, [2]],
  ]);

  // Its change is still pending, without another write.
  php.unreadable.clear();
  assert.equal((await flushNow()).ok, true);
  assert.deepEqual(saved(), [
    [DB, [2]],
    [PHOTO, [2, 2, 2]],
  ]);
});

test("a file that cannot be read does not undo the move of the one before", async () => {
  const { php, flushNow } = await siteWithPhoto();
  php.FS.rename(PHOTO, "/persist/old.jpg");
  php.FS.write({ path: PHOTO, data: [2] });
  php.unreadable.add(PHOTO);
  assert.equal((await flushNow()).reason, "unreadable");
  assert.deepEqual(saved(), [
    [DB, [1]],
    ["/persist/old.jpg", [1, 1, 1]],
  ]);
  php.unreadable.clear();
  await flushNow();
  assert.deepEqual(saved()[2], [PHOTO, [2]]);
});

test("a file that changes and then moves does not come back with its old name", async () => {
  const { php, flushNow } = await siteWithPhoto();
  php.FS.write({ path: PHOTO, data: [2] });
  php.FS.rename(PHOTO, "/persist/new.jpg");
  await flushNow();
  const moved = [
    [DB, [1]],
    ["/persist/new.jpg", [2]],
  ];
  assert.deepEqual(saved(), moved);

  // The same when the change waited for this flush, because it was unreadable.
  php.FS.write({ path: "/persist/new.jpg", data: [3] });
  php.unreadable.add("/persist/new.jpg");
  assert.equal((await flushNow()).ok, false);
  assert.deepEqual(saved(), moved);
  php.unreadable.clear();
  php.FS.rename("/persist/new.jpg", PHOTO);
  await flushNow();
  assert.deepEqual(saved(), [
    [DB, [1]],
    [PHOTO, [3]],
  ]);

  // Another file can have the old name now.
  php.FS.write({ path: PHOTO, data: [4] });
  php.FS.rename(PHOTO, "/persist/new.jpg");
  php.FS.write({ path: PHOTO, data: [5] });
  await flushNow();
  assert.deepEqual(new Map(saved()).get(PHOTO), [5]);
  assert.deepEqual(new Map(saved()).get("/persist/new.jpg"), [4]);
});

test("a file that changes, moves and cannot be read keeps what was saved", async () => {
  const { php, flushNow } = await siteWithPhoto();
  php.FS.write({ path: PHOTO, data: [2] });
  php.FS.rename(PHOTO, "/persist/new.jpg");
  php.FS.write({ path: DB, data: [2] });
  php.unreadable.add("/persist/new.jpg");
  assert.equal((await flushNow()).reason, "unreadable");
  assert.deepEqual(saved(), [
    [PHOTO, [1, 1, 1]],
    [DB, [2]],
  ]);

  php.unreadable.clear();
  assert.equal((await flushNow()).ok, true);
  assert.deepEqual(saved(), [
    [DB, [2]],
    ["/persist/new.jpg", [2]],
  ]);
  const next = createPhp();
  await initFsPersistence(next, "s");
  assert.deepEqual([...next.files.keys()], [DB, "/persist/new.jpg"]);
});

test("what PHP does while the store works is saved too", async () => {
  const { php, flushNow } = await siteWithPhoto();
  const names = ["/persist/1.jpg", "/persist/2.jpg", "/persist/3.jpg"];
  let from = PHOTO;
  whileOpen = () => {
    const to = names.shift();
    if (!to) return;
    php.FS.rename(from, to);
    php.FS.write({ path: from, data: [names.length] });
    from = to;
  };
  php.FS.write({ path: PHOTO, data: [9] });
  assert.equal((await flushNow()).ok, true);
  assert.equal(names.length, 0);
  assert.deepEqual(
    new Map(saved()),
    new Map([...php.files].map(([path, data]) => [path, [...data]])),
  );
});

test("a file that could not be restored keeps its record", async () => {
  await siteWithPhoto();
  const php = createPhp();
  const { writeFile } = php;
  php.writeFile = (path, data) => {
    if (path === PHOTO) throw new RangeError("Array buffer allocation");
    writeFile(path, data);
  };
  const { flushNow } = await initFsPersistence(php, "s");
  assert.equal(php.files.has(PHOTO), false);
  php.FS.write({ path: DB, data: [2] });
  php.FS.mknod("/persist/tmp", 0o100644);
  php.FS.write({ path: "/persist/tmp", data: [2] });
  php.FS.unlink("/persist/tmp");
  assert.equal((await flushNow()).ok, true);
  assert.deepEqual(saved(), [
    [PHOTO, [1, 1, 1]],
    [DB, [2]],
  ]);
});

test("a file that is replaced and then deleted does not come back", async () => {
  const { php, flushNow } = await siteWithPhoto();
  php.FS.mknod("/persist/tmp", 0o100644);
  php.FS.write({ path: "/persist/tmp", data: [2] });
  php.FS.rename("/persist/tmp", PHOTO);
  php.FS.unlink(PHOTO);
  assert.equal((await flushNow()).ok, true);
  assert.deepEqual(new Map(saved()).has(PHOTO), false);
  assert.deepEqual(new Map(saved()).get(DB), [1]);
});

test("a move fails when the record of the file has just gone", async () => {
  const { php, flushNow } = await siteWithPhoto();
  const before = new Map(rows);
  [lostKey] = rows.keys();
  php.FS.rename(PHOTO, "/persist/old.jpg");
  assert.equal((await flushNow()).reason, "flush-failed");
  assert.deepEqual(rows, before);

  lostKey = 0;
  assert.equal((await flushNow()).ok, true);
  assert.deepEqual(saved()[1], ["/persist/old.jpg", [1, 1, 1]]);
});

test("a flush that fails changes nothing, and the next one saves it all", async () => {
  const { php, flushNow } = await siteWithPhoto();
  const before = new Map(rows);
  php.FS.write({ path: PHOTO, data: [2, 2, 2] });
  php.FS.write({ path: DB, data: [2] });

  failAdd = (op) => op.path === DB;
  let result = await flushNow();
  assert.equal(result.reason, "flush-failed");
  assert.equal(result.error.message, "DataCloneError");
  assert.deepEqual(rows, before);

  failAdd = () => false;
  diskFull = true;
  result = await flushNow();
  assert.equal(result.error.message, "QuotaExceededError");
  assert.deepEqual(rows, before);

  diskFull = false;
  assert.equal((await flushNow()).ok, true);
  assert.deepEqual(saved(), [
    [PHOTO, [2, 2, 2]],
    [DB, [2]],
  ]);
});

test("a flush takes in what a discarded runtime saved after the boot", async () => {
  const { php: old, flushNow: flushOld } = await siteWithPhoto();
  const php = createPhp();
  const { flushNow } = await initFsPersistence(php, "s");
  old.FS.write({ path: DB, data: [2] });
  old.FS.write({ path: "/persist/late.txt", data: [2] });
  await flushOld();

  php.FS.write({ path: DB, data: [3] });
  await flushNow();
  assert.deepEqual(saved(), [
    [PHOTO, [1, 1, 1]],
    ["/persist/late.txt", [2]],
    [DB, [3]],
  ]);
});
