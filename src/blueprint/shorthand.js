// Declarative shorthand (#437): top-level `plugins`, `config`, `categories`,
// `users` and `courses` describe the site; expandShorthand() turns them into
// ordinary steps placed *before* the explicit `steps`, so the executor, crash
// recovery and every other consumer only ever see steps. Unknown fields are
// errors, never ignored. See
// docs/architecture/adr/ADR-0051-declarative-blueprint-shorthand.md.

// Expansion order = dependency order: plugins provide modules, config may
// target plugins, courses need categories, enrolments need users and courses.
export const SHORTHAND_KEYS = [
  "plugins",
  "config",
  "categories",
  "users",
  "courses",
];

// Field types: "text" accepts strings (and numbers, as YAML reads `101`),
// "int" a whole number (or its digits as a string).
const USER_FIELDS = {
  username: "text",
  password: "text",
  email: "text",
  firstname: "text",
  lastname: "text",
};
const CATEGORY_FIELDS = { name: "text", parent: "text", description: "text" };
const COURSE_FIELDS = {
  shortname: "text",
  fullname: "text",
  category: "text",
  summary: "text",
  format: "text",
  numsections: "int",
};
const PLUGIN_FIELDS = { url: "text", pluginType: "text", pluginName: "text" };
// Created by installMoodle; may be enrolled without being declared. A
// renamed admin (installMoodle options.adminUser) must be declared.
const BUILTIN_USERS = new Set(["admin"]);

class ShorthandError extends Error {
  constructor(path, message) {
    super(`${path}: ${message}`);
  }
}

// `{{KEY}}` values are only known after constants are substituted, at run
// time, so references that use them are not checked here.
const isTemplate = (value) => typeof value === "string" && value.includes("{{");

/**
 * @param {object} blueprint
 * @returns {object} The same object when it has no shorthand; otherwise a
 *   copy without the shorthand keys whose `steps` start with the expansion.
 * @throws {Error} on invalid shorthand (message starts with the field path).
 */
export function expandShorthand(blueprint) {
  if (!hasShorthand(blueprint)) return blueprint;

  const { plugins, config, categories, users, courses, ...rest } = blueprint;
  const steps = [];
  const add = (step, key, list) => {
    if (list.length) steps.push({ step, [key]: list });
  };

  for (const [i, plugin] of list("plugins", plugins).entries()) {
    steps.push({
      step: "installMoodlePlugin",
      ...named(`plugins[${i}]`, plugin, "url", PLUGIN_FIELDS),
    });
  }

  add("setConfigs", "configs", expandConfig(config));

  const categoryNames = new Set();
  add(
    "createCategories",
    "categories",
    list("categories", categories).map((entry, i) => {
      const path = `categories[${i}]`;
      const cat = named(path, entry, "name", CATEGORY_FIELDS);
      if (
        cat.parent !== undefined &&
        !categoryNames.has(cat.parent) &&
        !isTemplate(cat.parent)
      ) {
        throw new ShorthandError(
          path,
          `parent '${cat.parent}' is not declared earlier in 'categories'`,
        );
      }
      unique(path, categoryNames, cat.name, "category name");
      return cat;
    }),
  );

  const usernames = new Set();
  add(
    "createUsers",
    "users",
    list("users", users).map((entry, i) => {
      const path = `users[${i}]`;
      const user = named(path, entry, "username", USER_FIELDS);
      if (BUILTIN_USERS.has(user.username)) {
        throw new ShorthandError(
          path,
          `'${user.username}' already exists; enrol it without declaring it`,
        );
      }
      unique(path, usernames, user.username, "username");
      return user;
    }),
  );

  const enrolments = [];
  const modules = [];
  const shortnames = new Set();
  add(
    "createCourses",
    "courses",
    list("courses", courses).map((entry, i) => {
      const path = `courses[${i}]`;
      const { enrol, activities, ...course } = fields(
        path,
        entry,
        { ...COURSE_FIELDS, enrol: "any", activities: "any" },
        ["shortname"],
      );
      unique(path, shortnames, course.shortname, "shortname");
      if (
        course.category !== undefined &&
        !categoryNames.has(course.category) &&
        !isTemplate(course.category)
      ) {
        // Blueprint steps fall back to the default category on an unknown
        // name; a typo must not move the course silently.
        throw new ShorthandError(
          path,
          `category '${course.category}' is not declared in 'categories'`,
        );
      }
      enrolments.push(
        ...expandEnrol(`${path}.enrol`, enrol, course.shortname, usernames),
      );
      modules.push(
        ...expandActivities(`${path}.activities`, activities, course.shortname),
      );
      return { ...course, fullname: course.fullname ?? course.shortname };
    }),
  );
  add("enrolUsers", "enrolments", enrolments);
  steps.push(...modules);

  if (rest.steps !== undefined && !Array.isArray(rest.steps)) {
    throw new ShorthandError("steps", "must be an array");
  }
  return { ...rest, steps: [...steps, ...(rest.steps || [])] };
}

export function hasShorthand(blueprint) {
  return (
    !!blueprint &&
    typeof blueprint === "object" &&
    SHORTHAND_KEYS.some((key) => blueprint[key] !== undefined)
  );
}

function list(key, value) {
  if (value === undefined) return [];
  if (!Array.isArray(value)) {
    throw new ShorthandError(key, "must be an array");
  }
  return value;
}

function isPlainObject(value) {
  return value !== null && typeof value === "object" && !Array.isArray(value);
}

function typed(path, key, value, type) {
  if (type === "any") return value;
  if (type === "int") {
    if (Number.isInteger(value) && value >= 0) return value;
    if (typeof value === "string" && /^\d+$/u.test(value)) return Number(value);
    throw new ShorthandError(path, `'${key}' must be a whole number`);
  }
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);
  throw new ShorthandError(path, `'${key}' must be text`);
}

function fields(path, value, spec, required) {
  if (!isPlainObject(value)) {
    throw new ShorthandError(path, "must be an object");
  }
  const out = {};
  for (const [key, v] of Object.entries(value)) {
    if (!Object.hasOwn(spec, key)) {
      throw new ShorthandError(
        path,
        `unknown field '${key}' (allowed: ${Object.keys(spec).join(", ")})`,
      );
    }
    out[key] = typed(path, key, v, spec[key]);
  }
  for (const key of required) {
    if (out[key] === undefined || out[key] === "") {
      throw new ShorthandError(path, `'${key}' is required`);
    }
  }
  return out;
}

// A bare string (or number) is shorthand for `{ [key]: value }`.
function named(path, value, key, spec) {
  return typeof value === "string" || typeof value === "number"
    ? fields(path, { [key]: value }, spec, [key])
    : fields(path, value, spec, [key]);
}

function unique(path, seen, value, what) {
  if (seen.has(value)) {
    throw new ShorthandError(path, `duplicate ${what} '${value}'`);
  }
  seen.add(value);
}

// `{ name: value }` sets core config; `{ plugin: { name: value } }` sets
// plugin config. Core settings are scalars, so the two cannot be confused.
function expandConfig(config) {
  if (config === undefined) return [];
  if (!isPlainObject(config)) {
    throw new ShorthandError("config", "must be an object");
  }
  const out = [];
  for (const [name, value] of Object.entries(config)) {
    if (isPlainObject(value)) {
      for (const [setting, v] of Object.entries(value)) {
        out.push({
          name: setting,
          value: scalar(`config.${name}.${setting}`, v),
          plugin: name,
        });
      }
    } else {
      out.push({ name, value: scalar(`config.${name}`, value) });
    }
  }
  return out;
}

function scalar(path, value) {
  if (typeof value === "boolean") return value ? "1" : "0";
  if (typeof value === "string" || typeof value === "number") {
    return String(value);
  }
  throw new ShorthandError(path, "must be a string, number or boolean");
}

// `enrol: { username: role }`.
function expandEnrol(path, enrol, course, usernames) {
  if (enrol === undefined) return [];
  if (!isPlainObject(enrol)) {
    throw new ShorthandError(path, "must be an object of username: role");
  }
  return Object.entries(enrol).map(([username, role]) => {
    if (
      !usernames.has(username) &&
      !BUILTIN_USERS.has(username) &&
      !isTemplate(username)
    ) {
      throw new ShorthandError(path, `user '${username}' is not in 'users'`);
    }
    if (typeof role !== "string" || !role) {
      throw new ShorthandError(path, `role for '${username}' is required`);
    }
    return { username, course, role };
  });
}

// One addModule per activity; extra fields go to the module record, as with
// an explicit addModule step.
function expandActivities(path, activities, course) {
  return list(path, activities).map((activity, i) => {
    const at = `${path}[${i}]`;
    if (!isPlainObject(activity)) {
      throw new ShorthandError(at, "must be an object");
    }
    if (typeof activity.module !== "string" || !activity.module) {
      throw new ShorthandError(at, "'module' is required");
    }
    if (activity.course !== undefined || activity.step !== undefined) {
      throw new ShorthandError(
        at,
        "'course' and 'step' come from the enclosing course",
      );
    }
    const out = { step: "addModule", course, ...activity };
    if (activity.section !== undefined) {
      out.section = typed(at, "section", activity.section, "int");
    }
    for (const key of ["name", "intro"]) {
      if (activity[key] !== undefined) {
        out[key] = typed(at, key, activity[key], "text");
      }
    }
    return out;
  });
}
