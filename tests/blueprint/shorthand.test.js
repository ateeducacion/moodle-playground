import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { parseYamlBlueprint } from "../../src/blueprint/formats/yaml.js";
import { validateBlueprint } from "../../src/blueprint/schema.js";
import {
  expandShorthand,
  SHORTHAND_KEYS,
} from "../../src/blueprint/shorthand.js";

const fixture = (name) =>
  readFileSync(
    new URL(`../fixtures/blueprints/equivalence/${name}`, import.meta.url),
    "utf8",
  );

describe("expandShorthand", () => {
  it("expands the YAML fixture into the equivalent explicit steps", () => {
    const shorthand = parseYamlBlueprint(
      fixture("shorthand-course.blueprint.yaml"),
    );
    const expected = JSON.parse(fixture("shorthand-course.expanded.json"));
    assert.deepEqual(expandShorthand(shorthand), expected);
    assert.deepEqual(validateBlueprint(shorthand).errors, []);
    assert.deepEqual(validateBlueprint(expected).errors, []);
  });

  it("is described by the published JSON Schema", () => {
    const schema = JSON.parse(
      readFileSync(
        new URL(
          "../../assets/blueprints/blueprint-schema.json",
          import.meta.url,
        ),
        "utf8",
      ),
    );
    for (const key of SHORTHAND_KEYS) {
      assert.ok(schema.properties[key], `schema lacks '${key}'`);
      assert.ok(
        schema.anyOf.some((alt) => alt.required.includes(key)),
        `schema still requires 'steps' alongside '${key}'`,
      );
    }
  });

  it("leaves a blueprint without shorthand untouched (same object)", () => {
    const bp = { steps: [{ step: "login", username: "admin" }] };
    assert.equal(expandShorthand(bp), bp);
  });

  it("is idempotent", () => {
    const once = expandShorthand({ users: ["u1"] });
    assert.deepEqual(expandShorthand(once), once);
  });

  it("allows a blueprint made only of shorthand", () => {
    const bp = { courses: [{ shortname: "C1" }] };
    assert.deepEqual(validateBlueprint(bp).errors, []);
    assert.deepEqual(expandShorthand(bp).steps, [
      {
        step: "createCourses",
        courses: [{ shortname: "C1", fullname: "C1" }],
      },
    ]);
  });

  it("runs shorthand before explicit steps, so steps can override it", () => {
    const { steps } = expandShorthand({
      config: { theme: "boost" },
      steps: [{ step: "setConfig", name: "theme", value: "classic" }],
    });
    assert.deepEqual(
      steps.map((s) => s.step),
      ["setConfigs", "setConfig"],
    );
  });

  it("accepts enrolments of the default admin", () => {
    const { steps } = expandShorthand({
      courses: [{ shortname: "C1", enrol: { admin: "editingteacher" } }],
    });
    assert.equal(steps[1].enrolments[0].username, "admin");
  });

  describe("reports, instead of ignoring", () => {
    const cases = {
      "an unknown course field": [
        { courses: [{ shortname: "C1", teachers: ["t"] }] },
        /courses\[0\]: unknown field 'teachers'/u,
      ],
      "an enrolment of an undeclared user": [
        { courses: [{ shortname: "C1", enrol: { ghost: "student" } }] },
        /courses\[0\]\.enrol: user 'ghost' is not in 'users'/u,
      ],
      "an undeclared parent category": [
        { categories: [{ name: "B", parent: "A" }] },
        /categories\[0\]: parent 'A' is not declared earlier/u,
      ],
      "a duplicate username": [
        { users: ["u1", { username: "u1" }] },
        /users\[1\]: duplicate username 'u1'/u,
      ],
      "an activity without a module": [
        { courses: [{ shortname: "C1", activities: [{ name: "x" }] }] },
        /courses\[0\]\.activities\[0\]: 'module' is required/u,
      ],
      "a config value that is not a scalar": [
        { config: { forum: { maxbytes: [1] } } },
        /config\.forum\.maxbytes: must be a string, number or boolean/u,
      ],
      "a wrong top-level type": [
        { users: { u1: {} } },
        /users: must be an array/u,
      ],
    };
    for (const [what, [bp, pattern]] of Object.entries(cases)) {
      it(what, () => {
        assert.throws(() => expandShorthand(bp), pattern);
        const { valid, errors } = validateBlueprint(bp);
        assert.equal(valid, false);
        assert.match(errors.join("\n"), pattern);
      });
    }
  });
});
