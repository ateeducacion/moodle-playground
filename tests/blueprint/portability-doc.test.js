import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { it } from "node:test";
import { getRegisteredStepNames } from "../../src/blueprint/steps/index.js";

// The alpine-moodle support matrix (ADR-0052) must give every step the
// playground runs a verdict, and list no step the playground does not have.
it("docs/blueprints/portability.md has one verdict per registered step", () => {
  const doc = readFileSync(
    new URL("../../docs/blueprints/portability.md", import.meta.url),
    "utf8",
  );
  const section = doc.split("## Step support")[1].split("\n## ")[0];
  const rows = new Map(
    section
      .split("\n")
      .map((line) => line.split("|").map((cell) => cell.trim()))
      .filter((cells) => /^`\w+`$/u.test(cells[1] ?? ""))
      .map((cells) => [cells[1].slice(1, -1), cells[3]]),
  );
  const registered = getRegisteredStepNames();
  assert.deepEqual(
    registered.filter((name) => !rows.get(name)),
    [],
    "steps without an alpine-moodle verdict",
  );
  assert.deepEqual(
    [...rows.keys()].filter((name) => !registered.includes(name)),
    [],
    "rows for steps the playground does not register",
  );
});
