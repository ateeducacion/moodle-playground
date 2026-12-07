import assert from "node:assert/strict";
import { readdirSync, readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { stringify } from "yaml";
import {
  MAX_YAML_BYTES,
  parseYamlBlueprint,
} from "../../src/blueprint/formats/yaml.js";
import { validateBlueprint } from "../../src/blueprint/schema.js";
import {
  detectBlueprintFormat,
  parseBlueprintSource,
} from "../../src/blueprint/source.js";

const EXAMPLES = new URL("../../assets/blueprints/examples/", import.meta.url);
const EQUIVALENCE = new URL(
  "../fixtures/blueprints/equivalence/",
  import.meta.url,
);
const read = (dir, name) => readFileSync(new URL(name, dir), "utf8");

describe("parseYamlBlueprint", () => {
  it("parses a hand-written YAML twin into the same object as its JSON", () => {
    const fromJson = JSON.parse(
      read(EQUIVALENCE, "tracker-repro.blueprint.json"),
    );
    const fromYaml = parseYamlBlueprint(
      read(EQUIVALENCE, "tracker-repro.blueprint.yaml"),
    );
    assert.deepEqual(fromYaml, fromJson);
    assert.equal(validateBlueprint(fromYaml).valid, true);
  });

  // Every shipped example must survive JSON -> YAML -> parse unchanged, so
  // YAML can express any blueprint the JSON format can.
  for (const file of readdirSync(EXAMPLES).filter((f) =>
    f.endsWith(".blueprint.json"),
  )) {
    it(`round-trips ${file}`, () => {
      const json = JSON.parse(read(EXAMPLES, file));
      assert.deepEqual(parseYamlBlueprint(stringify(json)), json);
    });
  }

  for (const file of readdirSync(EXAMPLES).filter((f) =>
    f.endsWith(".blueprint.yaml"),
  )) {
    it(`parses and validates the ${file} example`, () => {
      const result = validateBlueprint(
        parseYamlBlueprint(read(EXAMPLES, file)),
      );
      assert.deepEqual(result.errors, []);
    });
  }

  it("keeps YAML 1.1 lookalikes as strings (core schema)", () => {
    assert.deepEqual(
      parseYamlBlueprint("steps: []\nyes: on\nd: 2024-01-01\nn: -1.5e3\n"),
      { steps: [], yes: "on", d: "2024-01-01", n: -1500 },
    );
  });

  // Review of #439: these would silently change value instead of failing.
  for (const source of ["0042", "+34123456789", "0x1F", "0o17", ".5", "1."]) {
    it(`rejects the non-JSON number ${source}`, () => {
      assert.throws(
        () => parseYamlBlueprint(`steps: []\nv: ${source}\n`),
        (error) =>
          error.message.includes(`'${source}' is not a JSON number`) &&
          error.message.includes("line 2"),
      );
    });
  }

  it("rejects an alias that refers to its own anchor", () => {
    assert.throws(
      () => parseYamlBlueprint("steps:\n  - &s\n    step: login\n    me: *s\n"),
      /alias refers to its own anchor/u,
    );
  });

  it("ends syntax errors with a period, not the library's colon", () => {
    assert.throws(
      () => parseYamlBlueprint("steps: []\nsteps: []\n"),
      /line 2, column 1\.$/u,
    );
  });

  const rejected = {
    "duplicate keys": ["steps: []\nsteps: []\n", /unique/u],
    "explicit tags": ["steps: !!binary aGVsbG8=\n", /tag .* is not allowed/u],
    "custom tags": ["steps: !include other.yaml\n", /tag .* is not allowed/u],
    "merge keys": [
      "base: &b {step: login}\nsteps:\n  - <<: *b\n",
      /merge keys/u,
    ],
    "collection keys": ["? [a, b]\n: x\nsteps: []\n", /keys must be strings/u],
    "number keys": ["1: x\nsteps: []\n", /keys must be strings/u],
    "non-finite numbers": ["steps: []\nx: .inf\n", /not a JSON number/u],
    "multiple documents": ["steps: []\n---\nsteps: []\n", /multiple/u],
    "syntax errors": ["steps: [a, b\n", /Invalid YAML blueprint/u],
    "a top-level list": ["- step: login\n", /must be a mapping/u],
    "a scalar document": ["just text\n", /must be a mapping/u],
  };
  for (const [what, [yaml, pattern]] of Object.entries(rejected)) {
    it(`rejects ${what}`, () => {
      assert.throws(() => parseYamlBlueprint(yaml), pattern);
    });
  }

  it("reports where an invalid node is", () => {
    assert.throws(
      () => parseYamlBlueprint("steps:\n  - step: login\n    x: .nan\n"),
      /line 3, column 8/u,
    );
  });

  it("bounds alias expansion (billion laughs)", () => {
    const lines = ["a: &a [x, x, x, x, x, x, x, x, x, x]"];
    for (let i = 0; i < 6; i++) {
      const prev = String.fromCharCode(97 + i);
      const next = String.fromCharCode(98 + i);
      lines.push(
        `${next}: &${next} [${Array(10).fill(`*${prev}`).join(", ")}]`,
      );
    }
    lines.push("steps: []");
    assert.throws(
      () => parseYamlBlueprint(`${lines.join("\n")}\n`),
      /resource exhaustion/u,
    );
  });

  it("rejects documents over the size limit", () => {
    const big = `steps: []\npad: "${"x".repeat(MAX_YAML_BYTES)}"\n`;
    assert.throws(() => parseYamlBlueprint(big), /larger than/u);
  });
});

describe("parseBlueprintSource", () => {
  it("keeps JSON on the dependency-free path", async () => {
    let loaded = false;
    const { blueprint, format } = await parseBlueprintSource(
      '  {"steps": []}',
      {
        loadFormats: async () => {
          loaded = true;
          return {};
        },
      },
    );
    assert.deepEqual(blueprint, { steps: [] });
    assert.equal(format, "json");
    assert.equal(loaded, false);
  });

  it("reports malformed JSON as JSON, not as YAML", async () => {
    await assert.rejects(
      parseBlueprintSource('{"steps": ['),
      /Invalid JSON blueprint/u,
    );
  });

  it("parses YAML through the optional formats module", async () => {
    const { blueprint, format } = await parseBlueprintSource(
      "steps:\n  - step: login\n    username: admin\n",
    );
    assert.equal(format, "yaml");
    assert.deepEqual(blueprint, {
      steps: [{ step: "login", username: "admin" }],
    });
  });

  it("rejects an empty document", async () => {
    await assert.rejects(parseBlueprintSource("  \n"), /empty/u);
  });

  it("detects the format from content", () => {
    assert.equal(detectBlueprintFormat('\n {"steps":[]}'), "json");
    assert.equal(detectBlueprintFormat("steps: []"), "yaml");
  });
});
