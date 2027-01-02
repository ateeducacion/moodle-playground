import assert from "node:assert/strict";
import { execFileSync, spawnSync } from "node:child_process";
import { describe, it } from "node:test";
import {
  buildAdminScript,
  buildMooshScript,
} from "../../src/runtime/console-scripts.js";

const hasPhp = !spawnSync("php", ["-v"]).error;

describe("console scripts", () => {
  it("puts the options of the console before what the user typed", () => {
    const script = buildMooshScript(
      "course:list",
      ["--", "x"],
      "/www/moodle/public",
    );
    assert.match(
      script,
      /"--moodle-path=\/www\/moodle\/public","--no-user-check","--no-ansi","--no-interaction","--","x"\]/,
    );
    assert.match(script, /require '\/www\/moosh\/vendor\/autoload\.php'/);
    assert.match(
      buildAdminScript("admin/cli/cfg.php", []),
      /require '\/www\/moodle\/admin\/cli\/cfg\.php'/,
    );
  });

  it("passes the arguments as data", { skip: !hasPhp }, () => {
    // biome-ignore lint/suspicious/noTemplateCurlyInString: PHP must not read it.
    const args = ["a $b {${print(1)}}", "c'd\\", '"é\n<?php', ""];
    const script = buildAdminScript("admin/cli/cfg.php", args)
      .replace(/^chdir.*$/mu, "")
      .replace(/^require.*$/mu, "echo json_encode([$argv, $argc]);");
    const output = execFileSync("php", { input: script, encoding: "utf8" });
    assert.deepEqual(JSON.parse(output), [["admin/cli/cfg.php", ...args], 5]);
  });
});
