// Which SQL dialect Moodle speaks to its database file.
//
// "sqlite" (default) is the patched sqlite3/PDO driver. "mysql" is the
// experimental opt-in mode (`?db=mysql`): Moodle's own MySQL driver and SQL
// generator run on a mysqli lookalike that keeps the data in the same kind of
// SQLite file in MEMFS, so persistence and crash recovery do not change.
// See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.

export const DB_DIALECT_SQLITE = "sqlite";
export const DB_DIALECT_MYSQL = "mysql";

const MOODLEDATA_ROOT = "/persist/moodledata";

/** Read the `db` URL parameter. Anything but "mysql" keeps the default. */
export function resolveDbDialect(param) {
  return String(param ?? "")
    .trim()
    .toLowerCase() === DB_DIALECT_MYSQL
    ? DB_DIALECT_MYSQL
    : DB_DIALECT_SQLITE;
}

/**
 * Database name for a scope and runtime. Each dialect has its own, so the
 * install marker (which records the name) can never vouch for the other
 * dialect's file.
 */
export function buildDatabaseName(
  scopeId,
  runtimeId,
  dialect = DB_DIALECT_SQLITE,
) {
  const scope = String(scopeId || "default").replace(/[^A-Za-z0-9_]/gu, "_");
  const runtime = String(runtimeId || "php").replace(/[^A-Za-z0-9_]/gu, "_");
  const suffix = dialect === DB_DIALECT_MYSQL ? "_mysql" : "";
  return `moodle_${scope}_${runtime}${suffix}`;
}

export function buildDatabaseFilePath(
  scopeId,
  runtimeId,
  dialect = DB_DIALECT_SQLITE,
) {
  return `${MOODLEDATA_ROOT}/${buildDatabaseName(scopeId, runtimeId, dialect)}.sq3.php`;
}

/**
 * The prebuilt install snapshot to load for a dialect, or null when the bundle
 * has none (the runtime then runs the CLI installer).
 *
 * The MySQL-dialect snapshot holds the same rows as the regular one in a
 * schema created by Moodle's MySQL generator, so the regular file must never
 * be loaded in its place.
 */
export function selectInstallSnapshot(manifest, dialect = DB_DIALECT_SQLITE) {
  const snapshot = manifest?.snapshot;
  if (dialect !== DB_DIALECT_MYSQL) {
    return snapshot?.url ? snapshot : null;
  }
  return snapshot?.mysql?.url ? snapshot.mysql : null;
}

/** Inflate a snapshot whose manifest entry says `compression: "gzip"`. */
export async function inflateSnapshot(bytes, info = {}) {
  if (info?.compression !== "gzip") {
    return bytes;
  }
  const stream = new Blob([bytes])
    .stream()
    .pipeThrough(new DecompressionStream("gzip"));
  return new Uint8Array(await new Response(stream).arrayBuffer());
}
