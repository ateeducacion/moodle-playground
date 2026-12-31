import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  buildConsoleCommands,
  isMooshSupported,
  parseCommandLine,
  resolveConsoleCommand,
} from "../../src/shared/console-commands.js";
import { MOODLE_BRANCHES } from "../../src/shared/version-resolver.js";

const resolve = (line, moodleVersion = "5.3") =>
  resolveConsoleCommand(line, { moodleVersion });

describe("console command line", () => {
  it("splits words like a shell, without running one", () => {
    assert.deepEqual(
      parseCommandLine(`a 'b $c' "d \\" e" f\\ g '' | ; $(x) > y`),
      ["a", "b $c", 'd " e', "f g", "", "|", ";", "$(x)", ">", "y"],
    );
    assert.deepEqual(parseCommandLine(String.raw`'\core\task\x' "\core"`), [
      String.raw`\core\task\x`,
      String.raw`\core`,
    ]);
    assert.throws(() => parseCommandLine("a 'b"), /' that is not closed/);
    assert.throws(() => parseCommandLine("a\0b"), /not allowed/);
  });
});

describe("console commands", () => {
  it("runs moosh and scripts, with or without the program first", () => {
    const course = {
      tool: "moosh",
      name: "course:list",
      args: ["-i"],
      access: "read",
    };
    assert.deepEqual(resolve("course:list -i"), course);
    assert.deepEqual(resolve("moosh course:list -i"), course);
    assert.deepEqual(resolve("php admin/cli/cfg.php --name=x"), {
      tool: "script",
      name: "admin/cli/cfg.php",
      args: ["--name=x"],
      access: "read",
    });
  });

  it("knows which lines change the site", () => {
    const writes = (line) => resolve(line).access === "write";
    for (const line of [
      "course:create a --run",
      "cache:purge",
      "maintenance:on",
      "admin/cli/cfg.php --name=a --set=b",
      "admin/cli/cfg.php --name=a --unset",
      "admin/cli/scheduled_task.php -e=x",
      "admin/cli/adhoc_task.php --execute",
      "admin/cli/adhoc_task.php --taskslimit=1",
      "admin/cli/adhoc_task.php --failed",
      "admin/cli/adhoc_task.php -c=x",
      "admin/cli/maintenance.php --enable",
      "admin/cli/purge_caches.php",
    ]) {
      assert.equal(writes(line), true, line);
    }
    for (const line of [
      "course:create a",
      "course:list --run",
      "admin/cli/cfg.php --name=a",
      "admin/cli/scheduled_task.php --list",
      "admin/cli/adhoc_task.php",
      "admin/cli/maintenance.php",
      "admin/cli/checks.php",
    ]) {
      assert.equal(writes(line), false, line);
    }
  });

  it("does not run what is not listed, and says why", () => {
    for (const [line, reason] of [
      ["sql:dump", /starts another program/],
      ["plugin:install mod_x", /changes the code of Moodle/],
      ["user:login admin", /access keys/],
      ["context:rebuild", /SQLite/],
      ["admin/cli/check_database_schema.php", /SQLite/],
      ["new:command", /has not been checked/],
      // Symfony would run an abbreviation or another path to the same thing.
      ["course:lis", /has not been checked/],
      ["admin/cli/../cli/cfg.php", /has not been checked/],
      ["admin/cli/upgrade.php", /has not been checked/],
      ["--version", /has not been checked/],
    ]) {
      const { result } = resolve(line);
      assert.equal(result.blocked, true, line);
      assert.match(result.stderr, reason);
    }
  });

  it("explains itself without PHP", () => {
    for (const line of ["", "help", "moosh help"]) {
      assert.match(resolve(line).result.stdout, /admin\/cli\/checks\.php/);
    }
    assert.equal(resolve("help course:create").tool, "moosh");
  });

  it("runs moosh only in the versions that it supports", () => {
    assert.deepEqual(
      MOODLE_BRANCHES.filter(({ version }) => isMooshSupported(version)).map(
        ({ version }) => version,
      ),
      MOODLE_BRANCHES.filter(
        ({ version }) => version === "dev" || Number(version) >= 5.2,
      ).map(({ version }) => version),
    );
    assert.match(
      resolve("course:list", "5.1").result.stderr,
      /needs Moodle 5\.2 or newer, and this site is Moodle 5\.1/,
    );
    assert.equal(resolve("admin/cli/cfg.php", "4.4").tool, "script");
  });

  it("builds the suggestions, what runs here first", () => {
    const commands = buildConsoleCommands(
      "completion   Dump the shell completion script\nsql:dump  Dump\ncourse:create  Create\n\ncourse:list  List courses\n",
    );
    assert.deepEqual(
      commands
        .filter(({ name }) => !name.startsWith("admin/"))
        .map(({ name, access }) => [name, access]),
      [
        ["course:list", "read"],
        ["course:create", "write"],
        ["sql:dump", "blocked"],
      ],
    );
    assert.deepEqual(Object.keys(commands.at(-2)), [
      "name",
      "description",
      "access",
    ]);
  });
});
