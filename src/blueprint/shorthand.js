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

const USER_FIELDS = ["username", "password", "email", "firstname", "lastname"];
const CATEGORY_FIELDS = ["name", "parent", "description"];
const COURSE_FIELDS = [
  "shortname",
  "fullname",
  "category",
  "summary",
  "format",
  "numsections",
];
const PLUGIN_FIELDS = ["url", "pluginType", "pluginName"];
// Created by installMoodle; may be enrolled without being declared.
const BUILTIN_USERS = new Set(["admin"]);

class ShorthandError extends Error {
  constructor(path, message) {
    super(`${path}: ${message}`);
  }
}

/**
 * @param {object} blueprint
 * @returns {object} The same object when it has no shorthand; otherwise a
 *   copy without the shorthand keys whose `steps` start with the expansion.
 * @throws {Error} on invalid shorthand (message starts with the field path).
 */
export function expandShorthand(blueprint) {
  if (!blueprint || typeof blueprint !== "object") return blueprint;
  if (!SHORTHAND_KEYS.some((key) => blueprint[key] !== undefined)) {
    return blueprint;
  }

  const { plugins, config, categories, users, courses, ...rest } = blueprint;
  const steps = [];
  const add = (step, key, list) => {
    if (list.length) steps.push({ step, [key]: list });
  };

  for (const [i, plugin] of list("plugins", plugins).entries()) {
    const out =
      typeof plugin === "string"
        ? { url: plugin }
        : fields(`plugins[${i}]`, plugin, PLUGIN_FIELDS, ["url"]);
    steps.push({ step: "installMoodlePlugin", ...out });
  }

  add("setConfigs", "configs", expandConfig(config));

  const categoryNames = new Set();
  add(
    "createCategories",
    "categories",
    list("categories", categories).map((entry, i) => {
      const path = `categories[${i}]`;
      const cat = named(path, entry, "name", CATEGORY_FIELDS);
      if (cat.parent !== undefined && !categoryNames.has(cat.parent)) {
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
      const user = named(`users[${i}]`, entry, "username", USER_FIELDS);
      unique(`users[${i}]`, usernames, user.username, "username");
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
        [...COURSE_FIELDS, "enrol", "activities"],
        ["shortname"],
      );
      unique(path, shortnames, course.shortname, "shortname");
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

function fields(path, value, allowed, required) {
  if (!isPlainObject(value)) {
    throw new ShorthandError(path, "must be an object");
  }
  for (const key of Object.keys(value)) {
    if (!allowed.includes(key)) {
      throw new ShorthandError(
        path,
        `unknown field '${key}' (allowed: ${allowed.join(", ")})`,
      );
    }
  }
  for (const key of required) {
    if (typeof value[key] !== "string" || !value[key]) {
      throw new ShorthandError(path, `'${key}' is required`);
    }
  }
  return value;
}

// A bare string is shorthand for `{ [key]: string }`.
function named(path, value, key, allowed) {
  return typeof value === "string"
    ? fields(path, { [key]: value }, allowed, [key])
    : fields(path, value, allowed, [key]);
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
    if (!usernames.has(username) && !BUILTIN_USERS.has(username)) {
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
    if (!isPlainObject(activity)) {
      throw new ShorthandError(`${path}[${i}]`, "must be an object");
    }
    if (typeof activity.module !== "string" || !activity.module) {
      throw new ShorthandError(`${path}[${i}]`, "'module' is required");
    }
    if (activity.course !== undefined || activity.step !== undefined) {
      throw new ShorthandError(
        `${path}[${i}]`,
        "'course' and 'step' come from the enclosing course",
      );
    }
    return { step: "addModule", course, ...activity };
  });
}
