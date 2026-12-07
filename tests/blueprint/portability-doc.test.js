import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { it } from "node:test";
import { getRegisteredStepNames } from "../../src/blueprint/steps/index.js";

// The alpine-moodle support matrix (ADR-0052) must list every step the
// playground runs, so a new step cannot ship without a portability verdict.
it("docs/blueprints/portability.md lists every registered step", () => {
  const doc = readFileSync(
    new URL("../../docs/blueprints/portability.md", import.meta.url),
    "utf8",
  );
  const missing = getRegisteredStepNames().filter(
    (name) => !doc.includes(`| \`${name}\` |`),
  );
  assert.deepEqual(missing, []);
});
