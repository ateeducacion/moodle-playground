import assert from "node:assert/strict";
import { readdirSync, readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { compileFeatureToBlueprint } from "../../src/blueprint/formats/gherkin.js";
import { validateBlueprint } from "../../src/blueprint/schema.js";
import {
  detectBlueprintFormat,
  parseBlueprintSource,
} from "../../src/blueprint/source.js";

const EQUIVALENCE = new URL(
  "../fixtures/blueprints/equivalence/",
  import.meta.url,
);
const read = (name) => readFileSync(new URL(name, EQUIVALENCE), "utf8");

const feature = (scenario, background = "") =>
  `Feature: Test\n${background}  Scenario: Only\n${scenario}`;
const compileSetup = (lines) => compileFeatureToBlueprint(feature(lines));

describe("compileFeatureToBlueprint", () => {
  it("compiles a Moodle setup scenario to its equivalent blueprint", () => {
    const { blueprint, scenario, skipped } = compileFeatureToBlueprint(
      read("gherkin-course.feature"),
    );
    assert.deepEqual(
      blueprint,
      JSON.parse(read("gherkin-course.blueprint.json")),
    );
    assert.equal(scenario, "Teacher and student in a course with a forum");
    assert.equal(validateBlueprint(blueprint).valid, true);
    // When/Then steps cannot be provisioned; they are reported, not dropped.
    assert.deepEqual(skipped, [
      'I am on the "Test forum" "forum activity" page',
      'I should see "Test forum"',
    ]);
  });

  it("accepts the singular, vertical-table form", () => {
    const { blueprint } = compileSetup(`    Given the following "course" exists:
      | shortname   | C2        |
      | numsections | 2         |
    And the following "activity" exists:
      | activity | assign |
      | course   | C2     |
      | name     | Essay  |
`);
    assert.deepEqual(blueprint.steps, [
      {
        step: "createCourses",
        courses: [{ shortname: "C2", fullname: "C2", numsections: 2 }],
      },
      { step: "addModule", module: "assign", course: "C2", name: "Essay" },
    ]);
  });

  it("makes one addModule step per activity row and passes instance fields through", () => {
    const { blueprint } =
      compileSetup(`    Given the following "activities" exist:
      | activity | course | name | grade |
      | assign   | C1     | A1   | 50    |
      | quiz     | C1     | Q1   | 10    |
`);
    assert.deepEqual(blueprint.steps, [
      {
        step: "addModule",
        module: "assign",
        course: "C1",
        name: "A1",
        grade: "50",
      },
      {
        step: "addModule",
        module: "quiz",
        course: "C1",
        name: "Q1",
        grade: "10",
      },
    ]);
  });

  it("puts courses at the top level for category 0", () => {
    const { blueprint } = compileSetup(`    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
`);
    assert.deepEqual(blueprint.steps[0].courses, [
      { fullname: "Course 1", shortname: "C1" },
    ]);
  });

  describe("scenario selection", () => {
    const two = `Feature: Two
  Scenario: First
    Given I log in as "admin"
  @moodle-playground
  Scenario: Second
    Given I log in as "teacher1"
  Scenario Outline: Third <who>
    Given I log in as "<who>"
    Examples:
      | who      |
      | student1 |
`;

    it("uses the scenario tagged @moodle-playground", () => {
      const { scenario, blueprint } = compileFeatureToBlueprint(two);
      assert.equal(scenario, "Second");
      assert.deepEqual(blueprint.steps, [
        { step: "login", username: "teacher1" },
      ]);
    });

    it("selects by number or by name, including outline examples", () => {
      assert.equal(
        compileFeatureToBlueprint(two, { scenario: 1 }).scenario,
        "First",
      );
      const third = compileFeatureToBlueprint(two, {
        scenario: "Third student1",
      });
      assert.deepEqual(third.blueprint.steps, [
        { step: "login", username: "student1" },
      ]);
    });

    it("lists the scenarios when the choice is ambiguous or unknown", () => {
      const untagged = two.replace("  @moodle-playground\n", "");
      assert.throws(
        () => compileFeatureToBlueprint(untagged),
        /has 3 scenarios; tag one with @moodle-playground.*1: First; 2: Second; 3: Third student1/u,
      );
      assert.throws(
        () => compileFeatureToBlueprint(two, { scenario: "Nope" }),
        /no single scenario matches 'Nope'/u,
      );
    });

    it("includes Background steps", () => {
      const { blueprint } = compileFeatureToBlueprint(
        feature(
          '    Given I log in as "teacher1"\n',
          '  Background:\n    Given I log in as "admin"\n',
        ),
      );
      assert.deepEqual(
        blueprint.steps.map((s) => s.username),
        ["admin", "teacher1"],
      );
    });
  });

  describe("rejects, with the line, instead of guessing", () => {
    const rejected = {
      "an unsupported setup step": [
        `    Given I am on "Course 1" course homepage\n`,
        /unsupported setup step 'I am on "Course 1" course homepage'.*\(line 3, column 5\)/u,
      ],
      "an unsupported entity": [
        `    Given the following "groups" exist:\n      | name | course | idnumber |\n      | G1   | C1     | G1       |\n`,
        /entity "groups" is not supported.*line 3/u,
      ],
      "an unsupported column": [
        `    Given the following "courses" exist:\n      | shortname | enablecompletion |\n      | C1        | 1                |\n`,
        /"courses" column 'enablecompletion' is not supported/u,
      ],
      "a missing required value": [
        `    Given the following "course enrolments" exist:\n      | user     | course |\n      | student1 | C1     |\n`,
        /"course enrolments" needs a 'role' value/u,
      ],
      "an undefined category": [
        `    Given the following "courses" exist:\n      | shortname | category |\n      | C1        | NOPE     |\n`,
        /category 'NOPE' is not defined earlier/u,
      ],
      "a non-numeric section": [
        `    Given the following "activities" exist:\n      | activity | course | section |\n      | forum    | C1     | one     |\n`,
        /'section' must be a whole number/u,
      ],
      "encrypted config values": [
        `    Given the following config values are set as admin:\n      | secret | x | auth_x | encrypted |\n`,
        /encrypted config value 'secret' is not supported/u,
      ],
      "a scenario with nothing to provision": [
        `    When I log in as "admin"\n`,
        /has no setup steps to provision/u,
      ],
    };
    for (const [what, [lines, pattern]] of Object.entries(rejected)) {
      it(what, () => {
        assert.throws(() => compileSetup(lines), pattern);
      });
    }

    it("a Gherkin syntax error", () => {
      assert.throws(
        () =>
          compileSetup(
            `    Given the following "users" exist:\n      | username | firstname |\n      | u1 |\n`,
          ),
        /inconsistent cell count.*\(line 5, column 7\)/u,
      );
    });

    it("a document without a feature", () => {
      assert.throws(
        () => compileFeatureToBlueprint("# only a comment\n"),
        /no 'Feature:' found/u,
      );
    });
  });
});

describe("shipped .feature examples", () => {
  const examples = new URL(
    "../../assets/blueprints/examples/",
    import.meta.url,
  );
  for (const file of readdirSync(examples).filter((f) =>
    f.endsWith(".feature"),
  )) {
    it(`compiles and validates ${file}`, () => {
      const { blueprint } = compileFeatureToBlueprint(
        readFileSync(new URL(file, examples), "utf8"),
      );
      assert.deepEqual(validateBlueprint(blueprint).errors, []);
    });
  }
});

describe("parseBlueprintSource with Gherkin", () => {
  it("detects a feature by content, after comments and tags", () => {
    assert.equal(
      detectBlueprintFormat("# c\n@mod @x\nFeature: F\n"),
      "gherkin",
    );
    assert.equal(detectBlueprintFormat("steps: []", "x.feature"), "gherkin");
    assert.equal(detectBlueprintFormat("Feature: looks: like yaml"), "gherkin");
    assert.equal(detectBlueprintFormat("feature: []"), "yaml");
  });

  it("compiles a feature and reports the scenario and skipped steps", async () => {
    const result = await parseBlueprintSource(read("gherkin-course.feature"), {
      hint: "repro.feature",
    });
    assert.equal(result.format, "gherkin");
    assert.equal(result.blueprint.steps.length, 7);
    assert.equal(result.skipped.length, 2);
  });

  it("forwards the scenario choice", async () => {
    const result = await parseBlueprintSource(
      'Feature: F\n  Scenario: A\n    Given I log in as "a"\n  Scenario: B\n    Given I log in as "b"\n',
      { scenario: "B" },
    );
    assert.deepEqual(result.blueprint.steps, [
      { step: "login", username: "b" },
    ]);
  });
});
