import assert from "node:assert/strict";
import { test } from "node:test";

import { blueprintSourceKey } from "../../src/shared/paths.js";

// The shell resets the persisted /persist when the blueprint *source* changes, so
// loading a different blueprint in a tab installs fresh instead of replaying the
// previous env. blueprintSourceKey is the stable per-source identity it compares.
test("blueprintSourceKey: different blueprint => different key, same => same, bare => default", () => {
  const a = "https://x/?blueprint-url=https://h/a.json";
  const b = "https://x/?blueprint-url=https://h/b.json";

  // A different blueprint-url => different key (triggers a clean boot).
  assert.notEqual(blueprintSourceKey(a), blueprintSourceKey(b));
  // The same blueprint-url => same key (keeps the persisted env).
  assert.equal(blueprintSourceKey(a), blueprintSourceKey(a));
  // No blueprint param => the default env.
  assert.equal(blueprintSourceKey("https://x/"), "default");

  // Inline blueprints are distinguished by content too.
  const i1 = "https://x/?blueprint-data=AAAA";
  const i2 = "https://x/?blueprint-data=BBBB";
  assert.notEqual(blueprintSourceKey(i1), blueprintSourceKey(i2));
  assert.notEqual(blueprintSourceKey(i1), blueprintSourceKey(a));
});

// The two database dialects keep separate database files, so switching between
// them must install fresh instead of pairing a new database with old files.
test("blueprintSourceKey: the database dialect is part of the identity", () => {
  assert.equal(blueprintSourceKey("https://x/?db=mysql"), "default|db:mysql");
  assert.equal(blueprintSourceKey("https://x/?db=MySQL"), "default|db:mysql");
  // The default dialect keeps the keys existing tabs already stored.
  assert.equal(blueprintSourceKey("https://x/?db=sqlite"), "default");
  assert.equal(blueprintSourceKey("https://x/?db=other"), "default");
  assert.equal(blueprintSourceKey("https://x/?db="), "default");

  const a = "https://x/?blueprint-url=https://h/a.json";
  assert.equal(blueprintSourceKey(a), "url:https://h/a.json");
  assert.equal(
    blueprintSourceKey(`${a}&db=mysql`),
    "url:https://h/a.json|db:mysql",
  );
  assert.equal(
    blueprintSourceKey(`${a}&blueprint-scenario=2&db=mysql`),
    "url:https://h/a.json#2|db:mysql",
  );
  const inline = "https://x/?blueprint-data=AAAA";
  assert.equal(
    blueprintSourceKey(`${inline}&db=mysql`),
    `${blueprintSourceKey(inline)}|db:mysql`,
  );
});
