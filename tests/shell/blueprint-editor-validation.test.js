import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  createBlueprintValidationResult,
  escapeHtml,
  getInitialBlueprintCode,
  highlightJson,
} from "../../src/shell/blueprint-editor-core.js";

const valid = () => ({ valid: true, errors: [] });

describe("blueprint editor edge cases", () => {
  it("keeps unparseable seed text instead of discarding it", () => {
    assert.equal(getInitialBlueprintCode('{"steps": ['), '{"steps": [');
    assert.equal(getInitialBlueprintCode(42), "");
  });

  it("highlights nothing for non-string input and escapes non-strings to empty", () => {
    assert.equal(highlightJson(undefined), "");
    assert.equal(escapeHtml(5), "");
  });

  it("reports a parseBlueprint failure as a JSON-stage error", () => {
    const result = createBlueprintValidationResult('{"steps": 1}', {
      parseBlueprint: () => {
        throw new Error("steps must be an array");
      },
      validateBlueprint: () => assert.fail("must not validate"),
    });
    assert.deepEqual(result, {
      valid: false,
      stage: "json",
      message: "Invalid JSON: steps must be an array",
      errors: [],
      blueprint: null,
      format: "json",
    });
  });

  // #433: YAML in the editor, with the parser loaded on demand.
  describe("YAML", () => {
    const yaml = "steps:\n  - step: login\n    username: admin\n";
    const deps = {
      parseBlueprint: (doc) => doc,
      validateBlueprint: valid,
    };

    it("reports a loading stage until the YAML parser is available", () => {
      const result = createBlueprintValidationResult(yaml, deps);
      assert.equal(result.valid, false);
      assert.equal(result.stage, "loading");
      assert.equal(result.format, "yaml");
    });

    it("validates YAML once the parser is available", async () => {
      const { parseYamlBlueprint } = await import(
        "../../src/blueprint/formats/yaml.js"
      );
      const result = createBlueprintValidationResult(yaml, {
        ...deps,
        parseYaml: parseYamlBlueprint,
      });
      assert.equal(result.valid, true);
      assert.equal(result.format, "yaml");
      assert.equal(result.message, "✓ Valid YAML blueprint · 1 step");
      assert.deepEqual(result.blueprint, {
        steps: [{ step: "login", username: "admin" }],
      });
    });

    it("surfaces YAML parse errors with their position", async () => {
      const { parseYamlBlueprint } = await import(
        "../../src/blueprint/formats/yaml.js"
      );
      const result = createBlueprintValidationResult("steps: []\nx: .inf\n", {
        ...deps,
        parseYaml: parseYamlBlueprint,
      });
      assert.equal(result.stage, "json");
      assert.match(result.message, /not a JSON number.* at line 2/u);
    });

    // Review of #439: the editor must not trim YAML (indentation, lines).
    it("parses indented YAML and keeps line numbers of leading blank lines", async () => {
      const { parseYamlBlueprint } = await import(
        "../../src/blueprint/formats/yaml.js"
      );
      const yamlDeps = { ...deps, parseYaml: parseYamlBlueprint };
      assert.equal(
        createBlueprintValidationResult(
          "  landingPage: /\n  steps: []\n",
          yamlDeps,
        ).format,
        "yaml",
      );
      assert.match(
        createBlueprintValidationResult("\n\n\nsteps: []\nx: .inf\n", yamlDeps)
          .message,
        /line 5/u,
      );
    });

    // #435: a Moodle .feature typed or pasted into the editor.
    it("compiles a Gherkin scenario and counts the steps it cannot provision", async () => {
      const { compileFeatureToBlueprint } = await import(
        "../../src/blueprint/formats/gherkin.js"
      );
      const text =
        'Feature: F\n  Scenario: S\n    Given I log in as "admin"\n    Then I should see "x"\n';
      assert.equal(
        createBlueprintValidationResult(text, deps).message,
        "Loading Gherkin support…",
      );
      const result = createBlueprintValidationResult(text, {
        ...deps,
        parseGherkin: compileFeatureToBlueprint,
      });
      assert.equal(result.valid, true);
      assert.equal(result.format, "gherkin");
      assert.equal(
        result.message,
        "✓ Valid Gherkin blueprint · 1 step · 1 When/Then step not provisioned",
      );
      assert.deepEqual(result.blueprint, {
        steps: [{ step: "login", username: "admin" }],
      });
    });

    it("never needs the YAML parser for JSON", () => {
      const result = createBlueprintValidationResult('{"steps": []}', {
        ...deps,
        parseYaml: () => assert.fail("JSON must not reach the YAML parser"),
      });
      assert.equal(result.valid, true);
      assert.equal(result.format, "json");
    });
  });

  it("uses a generic message when the schema reports no details", () => {
    for (const errors of [undefined, []]) {
      const result = createBlueprintValidationResult("{}", {
        parseBlueprint: (json) => json,
        validateBlueprint: () => ({ valid: false, errors }),
      });
      assert.equal(result.stage, "schema");
      assert.equal(result.message, "Blueprint schema is invalid.");
    }
    const many = createBlueprintValidationResult("{}", {
      parseBlueprint: (json) => json,
      validateBlueprint: () => ({ valid: false, errors: ["a", "b"] }),
    });
    assert.equal(many.message, "Blueprint is invalid (2 issues): a");
    assert.deepEqual(many.errors, ["a", "b"]);
  });

  it("counts zero steps when the blueprint has no steps array", () => {
    const result = createBlueprintValidationResult("{}", {
      parseBlueprint: (json) => json,
      validateBlueprint: valid,
    });
    assert.equal(result.message, "✓ Valid blueprint · 0 steps");
    assert.equal(
      createBlueprintValidationResult('{"steps":[{}]}', {
        parseBlueprint: (json) => json,
        validateBlueprint: valid,
      }).message,
      "✓ Valid blueprint · 1 step",
    );
  });

  it("rejects non-string editor content as empty", () => {
    const result = createBlueprintValidationResult(null, {});
    assert.equal(result.message, "Blueprint cannot be empty.");
  });
});
