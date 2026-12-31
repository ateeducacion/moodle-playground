/**
 * What the console may run: commands of moosh 2 and official scripts of
 * admin/cli. The shell uses it for the suggestions, and the PHP worker enforces
 * it: what is not listed here does not run.
 * See docs/architecture/adr/ADR-0057-moosh-console.md.
 */

// The commit of the branch 2.x of tmuras/moosh in the asset.
export const MOOSH_COMMIT = "79cefd84dd06e6c583e39179153f8dd615708ebd";
export const MOOSH_ASSET = `assets/moosh/moosh-${MOOSH_COMMIT.slice(0, 12)}.tar.zst`;
export const MOOSH_ROOT = "/www/moosh";

const READ_COMMANDS = new Set([
  "activity:info",
  "activity:list",
  "auth:info",
  "auth:list",
  "badge:info",
  "cache:info",
  "category:info",
  "category:list",
  "cohort:list",
  "completion:status",
  "config:get",
  "context:info",
  "context:search",
  "course:info",
  "course:last-visited",
  "course:list",
  "course:top",
  "enrol:list",
  "event:list",
  "event:log",
  "file:info",
  "file:list",
  "filter:list",
  "gradebook:freeze-list",
  "gradecategory:list",
  "gradeitem:list",
  "group:list",
  "grouping:list",
  "help",
  "list",
  "outcome:list",
  "override:list",
  "plugin:usage",
  "profilefield:info",
  "question:list",
  "questioncategory:list",
  "recyclebin:list",
  "report:concurrency",
  "role:list",
  "site:info",
  "sql:select",
  "system:check",
  "task:list",
  "theme:info",
  "user:info",
  "user:list",
  "user:online",
]);

// Without the option --run, these only tell what they would do.
const RUN_COMMANDS = new Set([
  "activity:create",
  "activity:delete",
  "activity:mod",
  "auth:mod",
  "badge:create",
  "badge:delete",
  "badge:mod",
  "block:create",
  "block:delete",
  "block:mod",
  "category:create",
  "category:delete",
  "category:mod",
  "cohort:create",
  "cohort:delete",
  "cohort:enrol",
  "cohort:mod",
  "cohort:unenrol",
  "completion:mark",
  "completion:reset",
  "config:set",
  "context:freeze",
  "context:unfreeze",
  "course:copy",
  "course:create",
  "course:delete",
  "course:enrol",
  "course:mod",
  "course:reset",
  "course:unenrol",
  "dashboard:reset",
  "enrol:create",
  "enrol:delete",
  "enrol:mod",
  "filter:mod",
  "gradecategory:create",
  "gradecategory:delete",
  "gradecategory:mod",
  "gradeitem:create",
  "gradeitem:delete",
  "gradeitem:mod",
  "group:create",
  "group:delete",
  "group:mod",
  "grouping:create",
  "grouping:delete",
  "grouping:mod",
  "outcome:create",
  "outcome:map",
  "override:delete",
  "profilefield:create",
  "profilefield:delete",
  "question:delete",
  "questioncategory:create",
  "questioncategory:delete",
  "questioncategory:mod",
  "recyclebin:purge",
  "recyclebin:restore",
  "role:create",
  "role:delete",
  "role:mod",
  "section:copy",
  "task:adhoc",
  "task:mod",
  "user:create",
  "user:delete",
  "user:mod",
]);

// These act at once: they do not have a mode that only tells.
const WRITE_COMMANDS = new Set([
  "cache:purge",
  "cache:rebuild",
  "debug:off",
  "debug:on",
  "maintenance:off",
  "maintenance:on",
  "task:run",
]);

const FILES =
  "works with files on the server, and the console cannot send or save them.";
const PROCESS =
  "starts another program, and the browser cannot run one. Moodle's own pages can do most of it.";
const CODE_FILES =
  "changes the code of Moodle, which is not saved: a reload would undo it. Add plugins with a blueprint.";
const SECRETS =
  "creates or shows access keys. Use the site administration pages.";
const SQLITE = "does not work with SQLite, the database of the Playground.";
const BLOCKED_COMMANDS = new Map([
  ["admin:login", SECRETS],
  ["archive:dump", PROCESS],
  ["archive:restore", PROCESS],
  ["backup:empty-files", PROCESS],
  ["backup:info", PROCESS],
  ["category:export", FILES],
  ["category:import", FILES],
  ["config:export", FILES],
  ["config:import", FILES],
  ["context:rebuild", SQLITE],
  ["course:backup", FILES],
  ["course:restore", FILES],
  [
    "data:check",
    "reports files as lost that the Playground leaves out on purpose.",
  ],
  ["database:check", SQLITE],
  ["file:stats", PROCESS],
  ["file:upload", FILES],
  ["gradebook:import", FILES],
  ["log:export", FILES],
  ["log:unpack", FILES],
  ["make:build", PROCESS],
  ["moodle:download", CODE_FILES],
  [
    "php:eval",
    "runs any PHP code. Use a blueprint with the step runPhpCode instead.",
  ],
  [
    "override:create",
    "fails halfway for a quiz with SQLite, the database of the Playground.",
  ],
  ["plugin:download", CODE_FILES],
  ["plugin:install", CODE_FILES],
  ["plugin:reinstall", CODE_FILES],
  ["plugin:uninstall", CODE_FILES],
  ["session:kill", "would also close your session in the Playground."],
  ["sql:cli", PROCESS],
  [
    "sql:drop",
    "would leave the site without tables. To start over, use Reset Playground in the side panel.",
  ],
  ["sql:dump", PROCESS],
  ["sql:run", "changes the database directly. Use sql:select to read it."],
  ["user:login", SECRETS],
  [
    "webservice:call",
    "calls the site through its web address, which PHP cannot reach here.",
  ],
]);

// The last value is the options that change something, or none if the script
// always does.
const ADMIN_SCRIPTS = new Map(
  [
    [
      "adhoc_task",
      "Run the ad hoc tasks that are waiting",
      "write",
      /^(?:-[cekl]|--(?:execute|id|failed|classname|taskslimit|keep-alive))(?:=|$)/u,
    ],
    ["cfg", "Show or change the settings", "write", /^--(?:set|unset)(?:=|$)/u],
    ["checks", "Run the status, security and performance checks", "read"],
    [
      "fix_course_sequence",
      "Check or fix the order of the activities",
      "write",
      /^(?:-f|--fix)(?:=|$)/u,
    ],
    ["fix_deleted_users", "Fix users that were deleted badly", "write"],
    [
      "maintenance",
      "Show or change the maintenance mode",
      "write",
      /^--(?:enable|disable)/u,
    ],
    ["purge_caches", "Purge the caches", "write"],
    ["reset_password", "Set the password of a user", "write"],
    [
      "scheduled_task",
      "List, change or run the scheduled tasks",
      "write",
      /^(?:-e|--(?:execute|enable|disable))(?:=|$)/u,
    ],
  ].map(([name, description, access, writes]) => [
    `admin/cli/${name}.php`,
    { description, access, writes },
  ]),
);

const UNLISTED =
  "does not exist, or has not been checked in the Playground. Type help to see what runs here.";
const HELP = [
  "Official scripts of Moodle, in all versions:",
  ...[...ADMIN_SCRIPTS].map(
    ([name, { description }]) => `  ${name.padEnd(38)}${description}`,
  ),
  "",
  "Commands of moosh 2, in Moodle 5.2 or newer:",
  "  list                                  Show all of them",
  "  help course:create                    Show the arguments of one",
  "",
  "Most commands of moosh that change something only tell what they would do,",
  "until you add --run. Add --help to a script to see its options.",
].join("\n");

/** Whether moosh 2 supports this version of Moodle ("5.3", or "dev"). */
export function isMooshSupported(moodleVersion) {
  if (moodleVersion === "dev") {
    return true;
  }
  const [major, minor] = String(moodleVersion).split(".").map(Number);
  return major > 5 || (major === 5 && minor >= 2);
}

/**
 * Turn a typed line into a command to run or an answer that needs no PHP:
 * `{ tool, name, args, access }`, where `tool` is "moosh" or "script", or
 * `{ result: { stdout | stderr, exitCode, blocked } }`.
 */
export function resolveConsoleCommand(line, { moodleVersion }) {
  let words;
  try {
    words = parseCommandLine(line);
  } catch (error) {
    return { result: { stderr: error.message, exitCode: null } };
  }
  if (words[0] === "moosh" || words[0] === "php") {
    words.shift();
  }

  const [name = "help", ...args] = words;
  if (name === "help" && args.length === 0) {
    return { result: { stdout: HELP, exitCode: 0 } };
  }
  const script = ADMIN_SCRIPTS.get(name);
  if (script) {
    const { access, writes } = script;
    const changes =
      access === "write" && (!writes || args.some((arg) => writes.test(arg)));
    return { tool: "script", name, args, access: changes ? "write" : "read" };
  }
  if (name === "admin/cli/check_database_schema.php") {
    return block(`${name} ${SQLITE}`);
  }
  const access = getMooshAccess(name);
  if (access === "blocked") {
    return block(`${name} ${BLOCKED_COMMANDS.get(name) || UNLISTED}`);
  }
  if (!isMooshSupported(moodleVersion)) {
    return block(
      `moosh needs Moodle 5.2 or newer, and this site is Moodle ${moodleVersion}. The scripts of admin/cli run here: type help to see them.`,
    );
  }
  const changes =
    access === "write" && (WRITE_COMMANDS.has(name) || args.includes("--run"));
  return { tool: "moosh", name, args, access: changes ? "write" : "read" };
}

/**
 * The suggestions of the console. `mooshList` is what `moosh list --raw`
 * prints: a name and its description in each line.
 */
export function buildConsoleCommands(mooshList = "") {
  const scripts = [...ADMIN_SCRIPTS].map(([name, { description, access }]) => ({
    name,
    description,
    access,
  }));
  const commands = mooshList
    .split("\n")
    .map((line) => line.match(/^(\S+)\s+(.+)$/u))
    .filter((match) => match && match[1] !== "completion")
    .map(([, name, description]) => ({
      name,
      description,
      access: getMooshAccess(name),
    }));
  const order = { read: 0, write: 1, blocked: 2 };
  return [...commands, ...scripts].sort(
    (a, b) => order[a.access] - order[b.access],
  );
}

function getMooshAccess(name) {
  if (READ_COMMANDS.has(name)) {
    return "read";
  }
  return RUN_COMMANDS.has(name) || WRITE_COMMANDS.has(name)
    ? "write"
    : "blocked";
}

function block(stderr) {
  return { result: { stderr, exitCode: null, blocked: true } };
}

/**
 * Split a line at its spaces, with single quotes, double quotes and backslash
 * as in a shell. There is no shell: |, ;, > and $() are plain text.
 */
export function parseCommandLine(line) {
  const text = String(line);
  // PHP receives C strings: a NUL would cut an argument after it was checked.
  if (text.includes("\0")) {
    throw new Error("The command contains a character that is not allowed.");
  }

  const args = [];
  let current = null;
  let quote = null;
  for (let i = 0; i < text.length; i += 1) {
    const char = text[i];
    const next = text[i + 1];
    if (quote) {
      if (char === quote) {
        quote = null;
      } else if (
        char === "\\" &&
        quote === '"' &&
        (next === '"' || next === "\\")
      ) {
        current += next;
        i += 1;
      } else {
        current += char;
      }
    } else if (char === '"' || char === "'") {
      quote = char;
      current ??= "";
    } else if (/\s/u.test(char)) {
      if (current !== null) {
        args.push(current);
        current = null;
      }
    } else if (char === "\\" && next !== undefined) {
      current = (current ?? "") + next;
      i += 1;
    } else {
      current = (current ?? "") + char;
    }
  }
  if (quote) {
    throw new Error(`The command has a ${quote} that is not closed.`);
  }
  if (current !== null) {
    args.push(current);
  }
  return args;
}
