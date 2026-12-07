import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { compileFeatureToBlueprint } from "../../src/blueprint/formats/gherkin.js";
import { parseYamlBlueprint } from "../../src/blueprint/formats/yaml.js";
import { validateBlueprint } from "../../src/blueprint/schema.js";

// Every complete YAML and Gherkin example in the usage docs must be a valid
// blueprint, so the docs cannot drift from the parsers.
const blocks = (file, lang) =>
  [
    ...readFileSync(
      new URL(`../../docs/${file}`, import.meta.url),
      "utf8",
    ).matchAll(new RegExp(`\`\`\`${lang}[^\\n]*\\n([\\s\\S]*?)\`\`\``, "gu")),
  ].map((m) => m[1]);

describe("documentation examples", () => {
  for (const [i, text] of blocks("blueprints/index.md", "yaml").entries()) {
    it(`blueprints/index.md YAML example ${i + 1} is valid`, () => {
      assert.deepEqual(validateBlueprint(parseYamlBlueprint(text)).errors, []);
    });
  }
  const features = blocks("tracker-scenarios.md", "gherkin").filter((t) =>
    /^Feature:/mu.test(t),
  );
  for (const [i, text] of features.entries()) {
    it(`tracker-scenarios.md feature ${i + 1} compiles and is valid`, () => {
      const { blueprint } = compileFeatureToBlueprint(text);
      assert.deepEqual(validateBlueprint(blueprint).errors, []);
    });
  }
});
