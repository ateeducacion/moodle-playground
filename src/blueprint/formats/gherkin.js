import {
  AstBuilder,
  compile,
  GherkinClassicTokenMatcher,
  Parser,
} from "@cucumber/gherkin";
import { IdGenerator } from "@cucumber/messages";

// Standard Moodle Behat *setup* steps compiled to blueprint steps (#435).
// Only an explicit allowlist is understood; anything else in the setup is an
// error at its line, never a guess. Entity and column names follow Moodle's
// behat_core_generator (lib/behat/classes/behat_core_generator.php).
// See docs/architecture/adr/ADR-0049-gherkin-setup-scenarios.md.

export const SCENARIO_TAG = "@moodle-playground";
export const MAX_FEATURE_BYTES = 256 * 1024;

const ENTITY_STEP = /^the following "([^"]+)" (exist|exists):$/u;
const CONFIG_STEP = /^the following config values are set as admin:$/u;
const LOGIN_STEP = /^I log in as "([^"]+)"$/u;

// Behat entity (plural and singular) -> the converter for its rows.
const ENTITIES = {
  users: usersStep,
  user: usersStep,
  categories: categoriesStep,
  category: categoriesStep,
  courses: coursesStep,
  course: coursesStep,
  "course enrolments": enrolmentsStep,
  "course enrolment": enrolmentsStep,
  activities: activitiesStep,
  activity: activitiesStep,
};

export const SUPPORTED_STEPS = [
  ...Object.keys(ENTITIES)
    .filter((name) => name.endsWith("s"))
    .map((name) => `the following "${name}" exist:`),
  "the following config values are set as admin:",
  'I log in as "<username>"',
];

class FeatureError extends Error {
  constructor(message, location) {
    const where = location
      ? ` (line ${location.line}${location.column ? `, column ${location.column}` : ""})`
      : "";
    super(`Invalid Gherkin scenario: ${message}${where}.`);
  }
}

/**
 * Compile one scenario of a Moodle `.feature` file into a blueprint.
 *
 * Setup steps (`Given` and the `And`/`But` that follow it, including a
 * `Background`) become blueprint steps. Action and outcome steps (`When`,
 * `Then`) cannot be provisioned; they are returned in `skipped` so the caller
 * can show them, and are never silently dropped from the report.
 *
 * @param {string} text
 * @param {{scenario?: string|number}} [options] Scenario name or 1-based
 *   index. Optional when the feature has one scenario, or exactly one tagged
 *   `@moodle-playground`.
 * @returns {{blueprint: {steps: object[]}, scenario: string, skipped: string[]}}
 */
export function compileFeatureToBlueprint(text, options = {}) {
  if (typeof text !== "string" || !text.trim()) {
    throw new FeatureError("the feature is empty");
  }
  if (new TextEncoder().encode(text).length > MAX_FEATURE_BYTES) {
    throw new FeatureError(`larger than ${MAX_FEATURE_BYTES / 1024} KiB`);
  }

  const newId = IdGenerator.incrementing();
  let document;
  try {
    document = new Parser(
      new AstBuilder(newId),
      new GherkinClassicTokenMatcher(),
    ).parse(text);
  } catch (error) {
    const first = error.errors?.[0];
    throw new FeatureError(
      (first?.message || error.message).replace(/^\(\d+:\d+\): /u, ""),
      first?.location,
    );
  }
  if (!document.feature) {
    throw new FeatureError("no 'Feature:' found");
  }

  const pickle = selectPickle(
    compile(document, "scenario.feature", newId),
    options.scenario,
  );
  const locations = collectStepLocations(document.feature);

  // Behat names categories by idnumber, blueprint steps by name: remember
  // the categories this scenario creates so later rows can refer to them.
  const categories = new Map();
  const steps = [];
  const skipped = [];
  for (const step of pickle.steps) {
    const location = locations.get(step.astNodeIds[0]);
    if (step.type === "Action" || step.type === "Outcome") {
      skipped.push(step.text);
      continue;
    }
    steps.push(...[compileStep(step, { location, categories })].flat());
  }
  if (steps.length === 0) {
    throw new FeatureError(
      `scenario '${pickle.name}' has no setup steps to provision`,
    );
  }
  return { blueprint: { steps }, scenario: pickle.name, skipped };
}

function selectPickle(pickles, wanted) {
  if (pickles.length === 0) {
    throw new FeatureError("the feature has no scenarios");
  }
  const list = () =>
    pickles.map((p, i) => `${i + 1}: ${p.name || "(unnamed)"}`).join("; ");

  if (wanted !== undefined && wanted !== null && wanted !== "") {
    // An exact name wins; otherwise a plain 1-based number.
    const byName = pickles.filter((p) => p.name === String(wanted));
    if (byName.length === 1) return byName[0];
    const byIndex = /^[1-9]\d*$/u.test(String(wanted))
      ? pickles[Number(wanted) - 1]
      : undefined;
    if (byIndex) return byIndex;
    throw new FeatureError(
      `no single scenario matches '${wanted}'. Scenarios: ${list()}`,
    );
  }
  if (pickles.length === 1) return pickles[0];
  const tagged = pickles.filter((p) =>
    p.tags.some((t) => t.name === SCENARIO_TAG),
  );
  if (tagged.length === 1) return tagged[0];
  throw new FeatureError(
    `the feature has ${pickles.length} scenarios; tag one with ${SCENARIO_TAG}, or add ?blueprint-scenario=<name or number> to the URL. Scenarios: ${list()}`,
  );
}

function collectStepLocations(feature) {
  const map = new Map();
  const walk = (children = []) => {
    for (const child of children) {
      const block = child.background || child.scenario;
      for (const step of block?.steps || []) map.set(step.id, step.location);
      if (child.rule) walk(child.rule.children);
    }
  };
  walk(feature.children);
  return map;
}

function compileStep(step, ctx) {
  const { location } = ctx;
  const rows = step.argument?.dataTable?.rows.map((row) =>
    row.cells.map((cell) => cell.value),
  );

  const entity = step.text.match(ENTITY_STEP);
  if (entity) {
    const [, name, verb] = entity;
    const convert = Object.hasOwn(ENTITIES, name) ? ENTITIES[name] : null;
    if (!convert) {
      throw new FeatureError(
        `entity "${name}" is not supported. Supported: ${Object.keys(ENTITIES).join(", ")}`,
        location,
      );
    }
    if (!rows) {
      throw new FeatureError(`"${name}" needs a data table`, location);
    }
    const records =
      verb === "exists"
        ? verticalRecord(rows, name, location)
        : tableRecords(rows);
    return convert(records, ctx);
  }

  if (CONFIG_STEP.test(step.text)) {
    if (!rows) {
      throw new FeatureError("config values need a data table", location);
    }
    return configStep(rows, ctx);
  }

  const login = step.text.match(LOGIN_STEP);
  if (login) {
    return { step: "login", username: login[1] };
  }

  throw new FeatureError(
    `unsupported setup step '${step.text}'. Supported: ${SUPPORTED_STEPS.join(" | ")}`,
    location,
  );
}

// `the following "users" exist:` — a header row, then one row per record.
function tableRecords(rows) {
  const [header, ...body] = rows;
  return body.map((row) =>
    Object.fromEntries(header.map((key, i) => [key, row[i]])),
  );
}

// `the following "course" exists:` — one `| key | value |` row per field.
function verticalRecord(rows, entity, location) {
  if (rows.some((row) => row.length !== 2)) {
    throw new FeatureError(
      `"${entity}" needs exactly two cells per row (| field | value |)`,
      location,
    );
  }
  return [Object.fromEntries(rows)];
}

function pick(records, location, entity, { required = [], allowed = [] }) {
  const known = new Set([...required, ...allowed]);
  for (const record of records) {
    for (const key of Object.keys(record)) {
      if (!known.has(key)) {
        throw new FeatureError(
          `"${entity}" column '${key}' is not supported. Supported: ${[...known].join(", ")}`,
          location,
        );
      }
    }
    for (const key of required) {
      if (!record[key]) {
        throw new FeatureError(
          `"${entity}" needs a '${key}' value in every row`,
          location,
        );
      }
    }
  }
  return records;
}

function usersStep(records, { location }) {
  const users = pick(records, location, "users", {
    required: ["username"],
    allowed: ["password", "firstname", "lastname", "email"],
  }).map((user) => ({
    // Behat's preprocess_user(): the password defaults to the username.
    password: user.username,
    ...user,
  }));
  return { step: "createUsers", users };
}

function categoriesStep(records, ctx) {
  const categories = pick(records, ctx.location, "categories", {
    required: ["idnumber"],
    allowed: ["name", "category"],
  }).map((cat) => {
    const name = cat.name || cat.idnumber;
    if ([...ctx.categories.values()].includes(name)) {
      // Blueprint steps find a category by name, so names must be unique.
      throw new FeatureError(
        `category name '${name}' is used twice`,
        ctx.location,
      );
    }
    const out = { name };
    if (cat.category && cat.category !== "0") {
      out.parent = resolveCategory(cat.category, ctx);
    }
    if (ctx.categories.has(cat.idnumber)) {
      throw new FeatureError(
        `category idnumber '${cat.idnumber}' is used twice`,
        ctx.location,
      );
    }
    ctx.categories.set(cat.idnumber, name);
    return out;
  });
  return { step: "createCategories", categories };
}

function resolveCategory(idnumber, { categories, location }) {
  const name = categories.get(idnumber);
  if (!name) {
    throw new FeatureError(
      `category '${idnumber}' is not defined earlier in this scenario`,
      location,
    );
  }
  return name;
}

function coursesStep(records, ctx) {
  const { location } = ctx;
  const courses = pick(records, location, "courses", {
    required: ["shortname"],
    allowed: ["fullname", "category", "format", "numsections", "summary"],
  }).map((course) => {
    const out = { ...course, fullname: course.fullname || course.shortname };
    if (course.category === "0" || course.category === "") {
      delete out.category;
    } else if (course.category) {
      out.category = resolveCategory(course.category, ctx);
    }
    if (course.numsections !== undefined) {
      out.numsections = toInteger(course.numsections, "numsections", location);
    }
    return out;
  });
  return { step: "createCourses", courses };
}

function enrolmentsStep(records, { location }) {
  const enrolments = pick(records, location, "course enrolments", {
    required: ["user", "course", "role"],
  }).map(({ user, course, role }) => ({ username: user, course, role }));
  return { step: "enrolUsers", enrolments };
}

// addModule creates one module, so each row becomes its own step. Only the
// columns addModule applies are accepted: Behat passes other columns through
// add_moduleinfo() (completion, plugin settings…), which addModule does not
// reproduce, so they would be lost silently.
function activitiesStep(records, { location }) {
  pick(records, location, "activities", {
    required: ["activity", "course"],
    allowed: ["name", "intro", "section", "idnumber"],
  });
  return records.map((record) => activityStep(record, location));
}

function activityStep(record, location) {
  const { activity, course, name, intro, section, idnumber } = record;
  const out = { step: "addModule", module: activity, course };
  if (name !== undefined) out.name = name;
  if (intro !== undefined) out.intro = intro;
  if (section !== undefined) {
    out.section = toInteger(section, "section", location);
  }
  // Behat's activity idnumber is the course module idnumber.
  if (idnumber !== undefined) out.cmidnumber = idnumber;
  return out;
}

function configStep(rows, { location }) {
  const configs = rows.map((row) => {
    const [name, value, plugin, encrypted] = row;
    if (!name) {
      throw new FeatureError("a config row needs a name", location);
    }
    if (encrypted) {
      throw new FeatureError(
        `encrypted config value '${name}' is not supported`,
        location,
      );
    }
    return plugin ? { name, value, plugin } : { name, value };
  });
  return { step: "setConfigs", configs };
}

function toInteger(value, field, location) {
  if (!/^\d+$/u.test(String(value))) {
    throw new FeatureError(`'${field}' must be a whole number`, location);
  }
  return Number(value);
}
