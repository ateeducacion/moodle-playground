import assert from "node:assert/strict";
import {
  existsSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { DatabaseSync } from "node:sqlite";
import { describe, it } from "node:test";

import { createSnapshotManager } from "../../src/runtime/crash-recovery.js";

// The files that a real SQLite leaves when PHP dies with the connection open.
const php = {
  flushPersistence: async () => ({ enabled: true, ok: true }),
  _php: {
    fileExists: existsSync,
    readFileAsBuffer: readFileSync,
    writeFile: writeFileSync,
  },
};

// Those of the patched Moodle drivers, read from their source.
function pragmas(driver) {
  const source = readFileSync(
    new URL(`../../patches/shared/lib/dml/${driver}.php`, import.meta.url),
    "utf8",
  );
  const found = source.match(
    /\b(?:synchronous|journal_mode|temp_store|locking_mode)=\w+/gu,
  );
  assert.equal(found.length, 4);
  return found.map((pragma) => `PRAGMA ${pragma}`).join("; ");
}

describe("crash recovery with a real SQLite database", () => {
  for (const driver of [
    "sqlite3_pdo_moodle_database",
    "mysqli_sqlite_moodle_database",
  ]) {
    it(`keeps what was committed, and only that, with the pragmas of ${driver}`, async () => {
      const dir = mkdtempSync(join(tmpdir(), "moodle-crash-"));
      const path = join(dir, "moodle.sq3.php");
      const crashed = new DatabaseSync(path);
      try {
        // The smaller cache makes SQLite write pages before the transaction ends.
        crashed.exec(`${pragmas(driver)}; PRAGMA cache_size = 10;
          CREATE TABLE course (id INTEGER PRIMARY KEY, name TEXT)`);
        const insert = crashed.prepare("INSERT INTO course (name) VALUES (?)");
        crashed.exec("BEGIN");
        for (let i = 0; i < 2000; i++) insert.run("committed".repeat(20));
        crashed.exec("COMMIT; BEGIN");
        crashed.exec("UPDATE course SET name = 'unfinished'");

        const snapshot = createSnapshotManager({ postShell() {} });
        await snapshot.hydrate(php, path);
        crashed.close();
        for (const suffix of ["", "-journal", "-wal", "-shm"]) {
          rmSync(path + suffix, { force: true });
        }
        await snapshot.restore(php);

        const restored = new DatabaseSync(path);
        const { integrity_check: integrity } = restored
          .prepare("PRAGMA integrity_check")
          .get();
        const { rows } = restored
          .prepare(
            "SELECT COUNT(*) AS rows FROM course WHERE name LIKE 'committed%'",
          )
          .get();
        restored.close();
        assert.equal(integrity, "ok");
        assert.equal(rows, 2000);
      } finally {
        if (crashed.isOpen) crashed.close();
        rmSync(dir, { recursive: true, force: true });
      }
    });
  }
});
