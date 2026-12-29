import assert from "node:assert/strict";
import { afterEach, beforeEach, test } from "node:test";
import { isDeepStrictEqual } from "node:util";
import { __private__dont__use } from "@php-wasm/universal";

import { initFsPersistence } from "../../src/runtime/fs-persistence.js";

// IndexedDB with one store and real transactions: all of it is saved, or nothing.
// `rows` has the ops, and `blocks` what has a key like ["id", 0].
let rows;
let blocks;
let puts;
let wholeReads;
let failAdd;
let diskFull;
let lostKey;
let whileOpen;
beforeEach(() => {
  rows = new Map();
  blocks = new Map();
  puts = [];
  wholeReads = 0;
  failAdd = () => false;
  diskFull = false;
  lostKey = 0;
  whileOpen = () => {};
  let lastKey = 0;
  const transaction = (_store, mode) => {
    const work = new Map(rows);
    const workBlocks = new Map(blocks);
    // The entries of the blocks, in the order of their keys.
    const blockEntries = ({ id, from } = {}) =>
      [...workBlocks]
        .map(([key, data]) => [JSON.parse(key), data])
        .filter(([key]) => !id || (key[0] === id && key[1] >= from))
        .sort(([a], [b]) =>
          a[0] === b[0] ? a[1] - b[1] : a[0] < b[0] ? -1 : 1,
        );
    const answers = [];
    let aborted = false;
    const tx = {
      abort() {
        aborted = true;
      },
      objectStore: () => ({
        get(key) {
          const request = {
            result:
              key === lostKey ? undefined : structuredClone(work.get(key)),
          };
          answers.push(request);
          return request;
        },
        getAll(range) {
          if (!range) wholeReads++;
          const found = blockEntries(range).map(([, data]) => data);
          const request = {
            result: structuredClone(
              range ? found : [...work.values(), ...found],
            ),
          };
          answers.push(request);
          return request;
        },
        getAllKeys() {
          const request = {
            result: [...work.keys(), ...blockEntries().map(([key]) => key)],
          };
          answers.push(request);
          return request;
        },
        delete(key) {
          if (!key.id) return work.delete(key);
          for (const [found] of blockEntries(key)) {
            workBlocks.delete(JSON.stringify(found));
          }
        },
        add(op) {
          if (failAdd(op)) throw new Error("DataCloneError");
          work.set(++lastKey, structuredClone(op));
          return { result: lastKey };
        },
        put(data, key) {
          puts.push(key[1]);
          workBlocks.set(JSON.stringify(key), structuredClone(data));
        },
      }),
    };
    setImmediate(() => {
      whileOpen(mode);
      for (const request of answers) request.onsuccess?.();
      if (aborted || (diskFull && mode === "readwrite")) {
        tx.error = new Error("QuotaExceededError");
        tx.onabort();
        return;
      }
      if (mode === "readwrite") {
        rows = work;
        blocks = workBlocks;
      }
      tx.oncomplete();
    });
    return tx;
  };
  globalThis.IDBKeyRange = {
    bound: ([id, from], [last, to]) => {
      assert.deepEqual([last, to], [id, Infinity]);
      return { id, from };
    },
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
  delete globalThis.IDBKeyRange;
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

const BLOCK = 64 * 1024;

// An SQLite file with a different byte in each block.
function sqlite(bytes, mark = 1) {
  const data = new Uint8Array(bytes);
  for (let i = 0; i < bytes; i += BLOCK) data[i + 20] = mark + i / BLOCK;
  data.set(new TextEncoder().encode("SQLite format 3\0"));
  return data;
}

// Not `deepEqual`: to show the difference of two databases it takes GB of memory.
function assertSame(actual, expected) {
  assert.ok(isDeepStrictEqual(actual, expected), "the contents are different");
}

// The files that a reload gives back.
async function restored() {
  const php = createPhp();
  await initFsPersistence(php, "s");
  return Object.fromEntries(php.files);
}

async function siteWithDatabase(data) {
  const site = await siteWithPhoto();
  site.php.FS.write({ path: DB, data });
  assert.equal((await site.flushNow()).ok, true);
  puts.length = 0;
  return site;
}

test("a flush saves only the blocks of a database that changed", async () => {
  const data = sqlite(3 * BLOCK + 4096);
  const { php, flushNow } = await siteWithDatabase(data);
  assert.deepEqual(
    [...blocks.values()].map((block) => block.buffer.byteLength),
    [BLOCK, BLOCK, BLOCK, 4096],
  );
  assert.equal("data" in [...rows.values()][1], false);
  assertSame((await restored())[DB], data);

  data[2 * BLOCK - 1] = 9;
  data[3 * BLOCK] = 9;
  php.FS.write({ path: DB, data });
  wholeReads = 0;
  const result = await flushNow();
  assert.equal(result.ok, true);
  assert.equal(result.hydratedBytes, data.length);
  assert.deepEqual(puts, [1, 3]);
  assert.equal(wholeReads, 0);
  assertSame((await restored())[DB], data);

  // The same bytes again: nothing to save.
  php.FS.write({ path: DB, data });
  await flushNow();
  assert.deepEqual(puts, [1, 3]);
  assertSame((await restored())[DB], data);
});

test("a database can grow and shrink", async () => {
  const { php, flushNow } = await siteWithDatabase(sqlite(2 * BLOCK));
  for (const [bytes, saved] of [
    [2 * BLOCK + 4096, [2]],
    [4 * BLOCK, [2, 3]],
    [BLOCK + 4096, [1]],
    [BLOCK, []],
  ]) {
    puts.length = 0;
    const data = sqlite(bytes);
    php.FS.write({ path: DB, data });
    await flushNow();
    assert.deepEqual(puts, saved);
    assert.equal(blocks.size, Math.ceil(bytes / BLOCK));
    assertSame((await restored())[DB], data);
  }
});

test("a database that was saved whole is saved in blocks when it changes", async () => {
  const { php, flushNow } = await siteWithPhoto();
  const [, key] = rows.keys();
  rows.set(key, { ...rows.get(key), data: sqlite(BLOCK + 1) });
  assertSame((await restored())[DB], sqlite(BLOCK + 1));

  const data = sqlite(BLOCK + 1, 5);
  php.FS.write({ path: DB, data });
  await flushNow();
  assert.deepEqual(puts, [0, 1]);
  assert.equal(rows.has(key), false);
  assertSame((await restored())[DB], data);
});

test("a database can move, and another one can take its name", async () => {
  const old = sqlite(2 * BLOCK);
  const { php, flushNow } = await siteWithDatabase(old);
  php.FS.rename(DB, "/persist/old.db");
  php.reads.length = 0;
  await flushNow();
  assert.deepEqual(php.reads, []);
  assert.equal(blocks.size, 2);
  assertSame((await restored())["/persist/old.db"], old);

  // Both in one flush: the new database must not write on the blocks of the old.
  const data = sqlite(2 * BLOCK, 7);
  php.FS.write({ path: DB, data: old });
  await flushNow();
  php.FS.rename(DB, "/persist/older.db");
  php.FS.write({ path: DB, data });
  await flushNow();
  const files = await restored();
  assertSame(files["/persist/old.db"], old);
  assertSame(files["/persist/older.db"], old);
  assertSame(files[DB], data);
});

test("a database that is replaced or deleted leaves no blocks behind", async () => {
  const { php, flushNow } = await siteWithDatabase(sqlite(2 * BLOCK));
  const data = sqlite(2 * BLOCK, 7);
  php.FS.mknod("/persist/tmp", 0o100644);
  php.FS.write({ path: "/persist/tmp", data });
  php.FS.rename("/persist/tmp", DB);
  await flushNow();
  assert.equal(blocks.size, 2);
  assertSame((await restored())[DB], data);

  // It is not a database any more.
  php.FS.write({ path: DB, data: [1, 2] });
  await flushNow();
  assert.equal(blocks.size, 0);
  assert.deepEqual([...(await restored())[DB]], [1, 2]);

  php.FS.write({ path: DB, data });
  await flushNow();
  assert.equal(blocks.size, 2);
  php.FS.unlink(DB);
  await flushNow();
  assert.equal(blocks.size, 0);
  assert.deepEqual(Object.keys(await restored()), [PHOTO]);
});

test("a flush that fails leaves the blocks as they were", async () => {
  const old = sqlite(2 * BLOCK);
  const { php, flushNow } = await siteWithDatabase(old);
  const data = sqlite(3 * BLOCK, 7);
  php.FS.write({ path: DB, data });
  diskFull = true;
  assert.equal((await flushNow()).reason, "flush-failed");
  assertSame((await restored())[DB], old);

  diskFull = false;
  assert.equal((await flushNow()).ok, true);
  assertSame((await restored())[DB], data);
});

test("the blocks are compared with the ones in the store, not with the ones of the boot", async () => {
  const { php: old, flushNow: flushOld } = await siteWithDatabase(
    sqlite(2 * BLOCK),
  );
  const php = createPhp();
  const { flushNow } = await initFsPersistence(php, "s");
  old.FS.write({ path: DB, data: sqlite(3 * BLOCK, 5) });
  await flushOld();

  const data = sqlite(2 * BLOCK);
  data[BLOCK] = 9;
  php.FS.write({ path: DB, data });
  await flushNow();
  assertSame((await restored())[DB], data);
  assert.equal(blocks.size, 2);
});

test("two runtimes that save at the same time do not share or lose blocks", async () => {
  const { php: old, flushNow: flushOld } = await siteWithDatabase(
    sqlite(2 * BLOCK),
  );
  const php = createPhp();
  const { flushNow } = await initFsPersistence(php, "s");
  const late = sqlite(2 * BLOCK, 5);
  const moved = sqlite(2 * BLOCK, 7);
  // The other one saves between the moment when this flush reads the store and
  // the moment when it writes.
  const { readFileAsBuffer } = php;
  php.readFileAsBuffer = async (path) => {
    old.FS.write({ path: DB, data: late });
    await flushOld();
    return readFileAsBuffer(path);
  };
  php.FS.write({ path: DB, data: moved });
  php.FS.rename(DB, "/persist/moved.db");
  assert.equal((await flushNow()).ok, true);
  let files = await restored();
  assertSame(files[DB], late);
  assertSame(files["/persist/moved.db"], moved);

  // The same with the database in its place: the last one to save wins.
  const data = sqlite(2 * BLOCK, 9);
  php.FS.write({ path: DB, data });
  await flushNow();
  assertSame((await restored())[DB], data);
  assert.equal(new Set([...rows.values()].map((op) => op.blocksId)).size, 4);

  // The next flush removes what is left over.
  php.readFileAsBuffer = readFileAsBuffer;
  php.FS.write({ path: DB, data });
  await flushNow();
  files = await restored();
  assertSame(files[DB], data);
  assertSame(files["/persist/moved.db"], moved);
  assert.equal(blocks.size, 4);
});

test("a database that moves is saved, also if another runtime removes it", async () => {
  const data = sqlite(2 * BLOCK);
  const { php, flushNow } = await siteWithDatabase(data);
  const [, key] = rows.keys();
  let reads = 0;
  whileOpen = (mode) => {
    // The first one lists the store, and the second one reads the database.
    if (mode === "readonly" && ++reads === 2) {
      rows.delete(key);
      blocks.clear();
    }
  };
  php.FS.rename(DB, "/persist/moved.db");
  assert.equal((await flushNow()).ok, true);
  assert.equal(reads, 2);
  assertSame((await restored())["/persist/moved.db"], data);
  assert.equal(blocks.size, 2);
});
