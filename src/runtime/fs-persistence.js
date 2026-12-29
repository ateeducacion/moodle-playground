import {
  hydrateUpdateFileOps,
  journalFSEvents,
  normalizeFilesystemOperations,
  replayFSJournal,
} from "@php-wasm/fs-journal";
import { __private__dont__use } from "@php-wasm/universal";
import { isEphemeralMoodlePath as isEphemeralPath } from "../shared/paths.js";

// Persist Moodle's mutable state (SQLite DB at /persist/moodledata/*.sq3.php,
// moodledata/filedir, config under /persist) to IndexedDB via @php-wasm/fs-journal,
// keyed by scopeId, so it survives reloads within the tab session (scopeId is
// sessionStorage-based — same durability as the nextcloud/facturascripts
// playgrounds). The bootstrap install gate (persisted install marker / "database
// already installed") then reuses it and skips CLI provisioning. OPcache is
// intentionally NOT journaled (measured no boot benefit; large cache).
const PERSIST_DB_PREFIX = "moodle-fs-journal";
const DB_VERSION = 1;
const STORE_NAME = "ops";
const FLUSH_DELAY_MS = 1500;
// SQLite changes a few pages of a file that can take tens of MB. So a database
// is saved in blocks, and a flush only saves the ones that changed. They are in
// the store of the ops, with the key [blocksId of the op, number of the block].
const BLOCK_BYTES = 64 * 1024;
const DATABASE_HEADER = "SQLite format 3\0";

// Derived caches under moodledata are disposable — Moodle regenerates them on
// demand (the component cache, the compiled DI "CompiledContainer", MUC, temp).
// Persisting them is not just wasteful: replaying a restored localcache into a
// fresh runtime can leave Moodle referencing a compiled container whose file
// didn't survive the journal round-trip (it is written via a temp-file + rename),
// surfacing as `Class "CompiledContainer" not found` on reload after creating
// content. Only real data — the SQLite DB, filedir, config, sessions — must
// persist; let Moodle rebuild the caches each boot.
function pathMatchesPrefix(path, pathPrefix) {
  if (!pathPrefix) return true;
  const normalizedPrefix = String(pathPrefix).replace(/\/$/u, "");
  return path === normalizedPrefix || path.startsWith(`${normalizedPrefix}/`);
}

/**
 * Check whether a journal operation affects a path prefix.
 *
 * @param {object} operation - Filesystem journal operation.
 * @param {string} pathPrefix - Path prefix to match.
 * @returns {boolean} Whether the operation touches the prefix.
 */
export function operationTouchesPathPrefix(operation, pathPrefix) {
  if (pathMatchesPrefix(operation?.path || "", pathPrefix)) {
    return true;
  }
  return (
    operation?.operation === "RENAME" &&
    pathMatchesPrefix(operation.toPath || "", pathPrefix)
  );
}

async function openDb(name) {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(name, DB_VERSION);
    req.onupgradeneeded = (e) => {
      const db = e.target.result;
      if (!db.objectStoreNames.contains(STORE_NAME)) {
        db.createObjectStore(STORE_NAME, { autoIncrement: true });
      }
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

// Runs the requests that `makeRequests` returns in one transaction, and resolves
// to their results. A request that needs the result of another one is made in
// `onResult(request, callback)`, and can be added to the same list.
async function inTransaction(db, mode, makeRequests) {
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_NAME, mode);
    // Every failure ends here. A full disk does not even send an error event.
    tx.onabort = () => reject(tx.error);
    const attempt = (work) => {
      try {
        work();
      } catch (error) {
        // Without this, the requests made until now would be saved.
        reject(error);
        tx.abort();
      }
    };
    const onResult = (request, callback) => {
      request.onsuccess = () => attempt(() => callback(request.result));
    };
    attempt(() => {
      const requests = makeRequests(tx.objectStore(STORE_NAME), onResult);
      tx.oncomplete = () => resolve(requests.map((request) => request.result));
    });
  });
}

function isDatabase(data) {
  const header = data?.subarray(0, DATABASE_HEADER.length);
  return new TextDecoder().decode(header) === DATABASE_HEADER;
}

function sameBytes(a, b) {
  if (a.length !== b?.length) return false;
  // Not `at()`: it takes 40 times longer here.
  const [viewA, viewB] = [a, b].map(
    ({ buffer, byteOffset }) => new DataView(buffer, byteOffset),
  );
  for (let i = 0; i < a.length; i++) {
    if (viewA.getUint8(i) !== viewB.getUint8(i)) return false;
  }
  return true;
}

function blocksRange(id, from = 0) {
  return IDBKeyRange.bound([id, from], [id, Number.POSITIVE_INFINITY]);
}

// Leaves in the store the blocks of `data`, and writes only the ones that are
// not there. It compares them with the store because another runtime can write.
function saveBlocks(store, onResult, id, data) {
  onResult(store.getAll(blocksRange(id)), (saved) => {
    const count = Math.ceil(data.length / BLOCK_BYTES);
    for (let i = 0; i < count; i++) {
      // A copy, because the store saves the whole buffer of a view.
      const block = data.slice(i * BLOCK_BYTES, (i + 1) * BLOCK_BYTES);
      if (!sameBytes(block, saved.at(i))) store.put(block, [id, i]);
    }
    store.delete(blocksRange(id, count));
  });
}

function joinBlocks(blocks) {
  const data = new Uint8Array(blocks.reduce((sum, b) => sum + b.length, 0));
  let offset = 0;
  for (const block of blocks) {
    data.set(block, offset);
    offset += block.length;
  }
  return data;
}

// The saved ops in the order of the journal, each with its key in the store.
async function loadOps(db) {
  const [values, keys] = await inTransaction(db, "readonly", (store) => [
    store.getAll(),
    store.getAllKeys(),
  ]);
  const saved = [];
  const blocks = new Map();
  (values || []).forEach((value, i) => {
    const key = keys.at(i);
    if (!Array.isArray(key)) {
      saved.push({ op: value, key });
      return;
    }
    const [id] = key;
    if (!blocks.has(id)) blocks.set(id, []);
    blocks.get(id).push(value);
  });
  for (const { op } of saved) {
    if (op.blocksId) op.data = joinBlocks(blocks.get(op.blocksId) || []);
  }
  return saved;
}

/**
 * What the store has, without the contents of the files: a site can take
 * hundreds of MB, and a flush only needs to know which files are there.
 *
 * @param {IDBDatabase} db - Database of the scope.
 * @param {{op: object, key: number}[]} saved - Result of loadOps().
 */
function createSavedOps(db, saved) {
  const describe = ({ op: { data: _, ...op }, key }) => ({ ...op, key });
  let savedOps = saved.map(describe);

  return {
    async list() {
      const [keys] = await inTransaction(db, "readonly", (store) => [
        store.getAllKeys(),
      ]);
      const opKeys = keys.filter((key) => !Array.isArray(key));
      // A runtime that was discarded can still save its last changes.
      if (opKeys.join() !== savedOps.map((op) => op.key).join()) {
        savedOps = (await loadOps(db)).map(describe);
      }
      return savedOps;
    },
    // `ops` is the whole journal. The objects of list() are already saved.
    async replace(ops) {
      const saved = new Set(savedOps);
      const kept = new Set(ops.filter((op) => saved.has(op)));
      const added = ops.filter((op) => !saved.has(op));
      // A saved file with a new name is a copy of its op, so it has the key of
      // its contents.
      const moved = added.filter((op) => op.operation === "WRITE" && op.key);
      const contents = new Map();
      if (moved.length > 0) {
        const found = await inTransaction(db, "readonly", (store) =>
          moved.map((op) => store.get(op.key)),
        );
        if (found.includes(undefined)) {
          throw new Error("The store changed during the flush");
        }
        moved.forEach((op, i) => {
          contents.set(op, found[i].data);
        });
      }
      const records = added.map((op) => {
        const { key: _, ...record } = op;
        return contents.has(op)
          ? { ...record, data: contents.get(op) }
          : record;
      });

      // A database goes on with its blocks, unless they moved to another path.
      const usedIds = new Set(ops.map((op) => op.blocksId));
      const keys = await inTransaction(db, "readwrite", (store, onResult) => {
        const requests = [];
        onResult(store.getAllKeys(), (storeKeys) => {
          const isStored = (op) => storeKeys.includes(op.key);
          if (moved.some((op) => op.blocksId && !isStored(op))) {
            throw new Error("The store changed during the flush");
          }
          // The blocks of the records that go away now. If another runtime has
          // replaced a record since list(), its blocks belong to the new one.
          const free = savedOps.filter(
            (op) => op.blocksId && !usedIds.has(op.blocksId) && isStored(op),
          );
          for (const op of savedOps) if (!kept.has(op)) store.delete(op.key);
          for (const record of records) {
            const { data } = record;
            if (isDatabase(data)) {
              // It goes on with the blocks of its path.
              const i = free.findIndex((op) => op.path === record.path);
              const [before] = i < 0 ? [] : free.splice(i, 1);
              record.blocksId = before?.blocksId ?? crypto.randomUUID();
              delete record.data;
              saveBlocks(store, onResult, record.blocksId, data);
            }
            // Keys grow, so what is added goes after what is kept.
            requests.push(store.add(record));
          }
          for (const op of free) store.delete(blocksRange(op.blocksId));
        });
        return requests;
      });
      savedOps = [
        ...kept,
        ...records.map((op, i) => describe({ op, key: keys[i] })),
      ];
    },
  };
}

async function clearDb(name) {
  const db = await openDb(name);
  await new Promise((resolve, reject) => {
    const tx = db.transaction(STORE_NAME, "readwrite");
    tx.objectStore(STORE_NAME).clear();
    tx.oncomplete = resolve;
    tx.onerror = () => reject(tx.error);
  });
  db.close();
}

// Collapse the raw journal ops, THEN hydrate only the survivors — the canonical
// fs-journal order (WordPress Playground's hydrate-fs-writes middleware does
// `hydrateUpdateFileOps(php, normalizeFilesystemOperations(ops))`). Hydrating the
// raw, un-collapsed list reads every write's content into memory: a heavy install
// rewrites the multi-MB SQLite DB hundreds of times within one flush window, so
// hydrating each one OOMs ("Array buffer allocation failed"). Normalizing first
// collapses the repeated same-path writes (and folds write-temp + rename) so each
// changed file is read exactly once.
export async function collapseAndHydrate(rawPhp, ops) {
  return hydrateUpdateFileOps(rawPhp, normalizeFilesystemOperations(ops));
}

function estimateWriteBytes(rawPhp, ops, getFileSize) {
  let estimatedBytes = 0;
  const resolveFileSize =
    getFileSize ||
    ((path) => rawPhp[__private__dont__use].FS.stat(path).size || 0);

  for (const op of ops) {
    if (op.operation !== "WRITE") continue;
    estimatedBytes += Number(resolveFileSize(op.path)) || 0;
  }

  return estimatedBytes;
}

/**
 * Flush selected pending operations into the persisted journal.
 *
 * Selected operations are removed from the pending queue before hydration so
 * concurrent filesystem events can continue to accumulate. On failure, the
 * selected operations are put back at the front of the queue.
 *
 * @param {object} options - Flush dependencies and limits.
 * @returns {Promise<object>} Flush result.
 */
export async function flushPendingOps({
  rawPhp,
  pendingOps,
  loadPersistedOps,
  replacePersistedOps,
  shouldFlush = () => true,
  maxBytes = Number.POSITIVE_INFINITY,
  getFileSize = null,
  gonePaths = new Set(),
}) {
  if (!pendingOps.some(shouldFlush)) {
    return {
      ok: true,
      flushedOps: 0,
      hydratedBytes: 0,
      estimatedBytes: 0,
    };
  }

  // PHP can go on while the store answers. So ask it first: the ops are then
  // taken and their files read without giving PHP a turn in between.
  let current;
  try {
    current = await loadPersistedOps();
  } catch (error) {
    return {
      ok: false,
      reason: "flush-failed",
      error,
      flushedOps: 0,
      hydratedBytes: 0,
      estimatedBytes: 0,
    };
  }
  const selectedOps = pendingOps.filter(shouldFlush);
  const remainingOps = pendingOps.filter((op) => !shouldFlush(op));
  pendingOps.splice(0, pendingOps.length, ...remainingOps);
  for (const op of selectedOps) {
    if (["DELETE", "RENAME"].includes(op.operation)) gonePaths.add(op.path);
  }
  const normalizedOps = normalizeFilesystemOperations(selectedOps);

  let estimatedBytes = 0;
  try {
    if (Number.isFinite(maxBytes)) {
      estimatedBytes = estimateWriteBytes(rawPhp, normalizedOps, getFileSize);
      if (estimatedBytes > maxBytes) {
        pendingOps.unshift(...selectedOps);
        return {
          ok: false,
          reason: "size-limit",
          flushedOps: 0,
          hydratedBytes: 0,
          estimatedBytes,
        };
      }
    }

    const hydrated = await hydrateUpdateFileOps(rawPhp, normalizedOps);
    // It only logs a file that it cannot read. Keep what was saved of it, save
    // the rest, and leave its change for the next flush.
    const unread = new Set(
      hydrated
        .filter(
          (op) =>
            op.operation === "WRITE" && !op.data && rawPhp.fileExists(op.path),
        )
        .map((op) => op.path),
    );
    const isLeft = (op) => op.operation !== "RENAME" && unread.has(op.path);
    const leftOps = hydrated.filter(isLeft);
    const readyOps = hydrated.filter((op) => !isLeft(op));
    let merged = normalizeFilesystemOperations([...current, ...readyOps]);
    // A file that changes and then moves becomes one WRITE of the new path, and
    // what was saved of the old path would come back in a reload. Remove it once
    // no pending change can need it. A file that is missing for another reason,
    // such as a replay that failed, keeps its record.
    const canClean = leftOps.length === 0 && pendingOps.length === 0;
    if (canClean) {
      merged = merged.filter(
        (op) =>
          !["CREATE", "WRITE"].includes(op.operation) ||
          op.nodeType !== "file" ||
          op.data ||
          !gonePaths.has(op.path) ||
          rawPhp.fileExists(op.path),
      );
    }
    await replacePersistedOps(merged);
    if (canClean) gonePaths.clear();
    pendingOps.unshift(...leftOps);
    const hydratedBytes = readyOps.reduce(
      (sum, op) =>
        sum + (op.operation === "WRITE" ? op.data?.byteLength || 0 : 0),
      0,
    );

    return {
      ...(leftOps.length > 0
        ? { ok: false, reason: "unreadable" }
        : { ok: true }),
      flushedOps: readyOps.length,
      hydratedBytes,
      estimatedBytes,
    };
  } catch (error) {
    // The next flush reads them again.
    for (const op of selectedOps) delete op.data;
    pendingOps.unshift(...selectedOps);
    return {
      ok: false,
      reason: "flush-failed",
      error,
      flushedOps: 0,
      hydratedBytes: 0,
      estimatedBytes,
    };
  }
}

export function createJournalFlusher(
  rawPhp,
  persistDb,
  pendingOps,
  saved = [],
) {
  const savedOps = createSavedOps(persistDb, saved);
  // Paths that PHP deleted or moved, and that the store may still have.
  const gonePaths = new Set();
  let flushTimer = null;
  let flushQueue = Promise.resolve();

  const enqueueFlush = (options = {}) => {
    const run = flushQueue.then(() =>
      flushPendingOps({
        rawPhp,
        pendingOps,
        loadPersistedOps: () => savedOps.list(),
        replacePersistedOps: (ops) => savedOps.replace(ops),
        gonePaths,
        ...options,
      }),
    );
    flushQueue = run.then(
      () => undefined,
      () => undefined,
    );
    return run;
  };

  const scheduleFlush = () => {
    if (flushTimer !== null) return;
    flushTimer = setTimeout(async () => {
      flushTimer = null;
      await enqueueFlush();
    }, FLUSH_DELAY_MS);
  };

  const flushNow = async ({ pathPrefix = null, maxBytes } = {}) => {
    if (flushTimer !== null) {
      clearTimeout(flushTimer);
      flushTimer = null;
    }
    // A debounced flush may already be mid-transaction with the ops it drained
    // from pendingOps; returning before it commits would let a caller tear the
    // worker down (runtime restart) and abort that IndexedDB transaction.
    await flushQueue;

    const shouldFlush = pathPrefix
      ? (op) => operationTouchesPathPrefix(op, pathPrefix)
      : () => true;
    const aggregate = {
      ok: true,
      flushedOps: 0,
      hydratedBytes: 0,
      estimatedBytes: 0,
    };

    while (pendingOps.some(shouldFlush)) {
      const result = await enqueueFlush({ shouldFlush, maxBytes });
      aggregate.flushedOps += result.flushedOps || 0;
      aggregate.hydratedBytes += result.hydratedBytes || 0;
      aggregate.estimatedBytes += result.estimatedBytes || 0;

      if (!result.ok) {
        return { ...aggregate, ...result, ok: false };
      }
    }

    return aggregate;
  };

  return { flushNow, scheduleFlush };
}

export async function clearJournal(scopeId) {
  await clearDb(`${PERSIST_DB_PREFIX}:${scopeId}`);
}

// SQLite names its temp files after the DB (`moodle_<scope>_<runtime>.sq3.php`
// → `.sq3.php-journal`, `-wal`, `-shm`). They live within one transaction, so
// journaling them only adds IndexedDB writes and can restore a stale hot journal.
export function isJournaledPersistPath(path = "") {
  if (/-(journal|wal|shm)$/u.test(path)) return false;
  return !isEphemeralPath(path);
}

/**
 * Replay the journal, tolerating ops that can't be applied to a fresh FS so a
 * single bad op never bricks the reload (e.g. an unlink of a file whose create
 * wasn't journaled). Fast path replays the whole batch; on failure, replay
 * op-by-op and skip the ones that throw — a failed unlink just means the file is
 * already gone, which is the intended end state.
 */
function replayResilient(rawPhp, ops) {
  if (!ops || ops.length === 0) return;
  try {
    replayFSJournal(rawPhp, ops);
  } catch {
    for (const op of ops) {
      try {
        replayFSJournal(rawPhp, [op]);
      } catch {
        // Skip un-appliable op.
      }
    }
  }
}

/**
 * Replay the persisted /persist journal onto the fresh PHP instance, then start
 * journaling new changes back to IndexedDB (debounced). Must run before Moodle
 * bootstraps so the install gate finds the restored database.
 */
export async function initFsPersistence(rawPhp, scopeId) {
  const persistDb = await openDb(`${PERSIST_DB_PREFIX}:${scopeId}`);
  const pendingPersistOps = [];
  const saved = await loadOps(persistDb);
  const flusher = createJournalFlusher(
    rawPhp,
    persistDb,
    pendingPersistOps,
    saved,
  );

  // Journal /persist — mutable app data (DB, moodledata, config), minus SQLite
  // temp files and derived caches (see isJournaledPersistPath).
  journalFSEvents(rawPhp, "/persist", (op) => {
    if (!isJournaledPersistPath(op.path)) return;
    pendingPersistOps.push(op);
    flusher.scheduleFlush();
  });

  // Drop cache and SQLite temp-file ops a pre-fix session may have journaled, so
  // an old journal can't restore a stale compiled container or hot journal.
  const savedPersistOps = saved
    .map(({ op }) => op)
    .filter((op) => isJournaledPersistPath(op.path));
  replayResilient(rawPhp, savedPersistOps);

  return {
    flushNow: flusher.flushNow,
  };
}
