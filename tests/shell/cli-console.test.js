import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { Window } from "happy-dom";
import { initCliConsole } from "../../src/shell/cli-console.js";

const html = readFileSync(new URL("../../index.html", import.meta.url), "utf8");
const BODY = html.match(/<body[^>]*>([\s\S]*)<\/body>/)[1];
const COMMANDS = [
  { name: "user:list", description: "list users", access: "read" },
  { name: "user:info", description: "show user info", access: "read" },
  { name: "user:add", description: "adds an account", access: "write" },
  { name: "db:convert-type", description: "Convert", access: "blocked" },
];

function open({ ready = true, commands = COMMANDS } = {}) {
  const win = new Window({
    settings: {
      disableIframePageLoading: true,
      disableJavaScriptFileLoading: true,
      disableCSSFileLoading: true,
    },
  });
  win.document.body.innerHTML = BODY;
  globalThis.window = win;
  globalThis.document = win.document;
  const env = { win, document: win.document };
  const $ = (selector) => env.document.querySelector(selector);
  const sent = [];
  const site = { reloads: 0, available: true };
  const cli = initCliConsole({
    postToRemote: (message) => {
      sent.push(message);
      return site.available;
    },
    reloadSite: () => {
      site.reloads += 1;
      return true;
    },
  });
  if (ready) cli.setReady(true);
  $("#console-toggle-button").click();
  if (ready && commands) cli.handleMessage({ kind: "command-list", commands });
  const input = $("#console-input");
  return {
    ...env,
    $,
    cli,
    sent,
    site,
    input,
    entries: () => [...env.document.querySelectorAll(".console__entry")],
    type(text) {
      input.value = text;
      input.dispatchEvent(new env.win.Event("input"));
    },
    key(key, target = input, extra = {}) {
      const event = new env.win.KeyboardEvent("keydown", {
        key,
        bubbles: true,
        cancelable: true,
        ...extra,
      });
      target.dispatchEvent(event);
      return event;
    },
    run(command) {
      input.value = command;
      this.key("Enter");
      return sent.at(-1);
    },
    answer(id, result = {}) {
      cli.handleMessage({ kind: "command-result", id, exitCode: 0, ...result });
    },
    commands: () => sent.filter(({ kind }) => kind === "run-command"),
    suggestions: () =>
      $("#console-suggestions").hidden
        ? []
        : [...$("#console-suggestions").children],
  };
}

describe("console results", () => {
  it("ignores answers to other commands", () => {
    const c = open();
    c.cli.handleMessage({
      kind: "command-result",
      id: "early",
      stdout: "early",
    });
    const { id } = c.run("site:list");
    c.answer("another", { stdout: "other" });
    const again = c.entries()[0].querySelector("button");
    assert.match(c.entries()[0].textContent, /running…/);
    assert.equal(again.hidden, true);
    c.answer(id, { stdout: "mine", durationMs: 1149 });
    assert.match(c.entries()[0].textContent, /exit 0, 1\.1 s.*mine/s);
    assert.equal(again.hidden, false);
    c.answer(id, { stdout: "late" });
    assert.doesNotMatch(c.$("#console-output").textContent, /early|other|late/);
  });

  it("runs one command at a time", () => {
    const c = open();
    const { id } = c.run("site:list");
    assert.equal(c.$("#console-run").textContent, "Running…");
    assert.equal(c.$("#console-run").disabled, true);
    c.run("user:list");
    assert.equal(c.commands().length, 1);
    c.answer(id);
    c.entries()[0].querySelector("button").click();
    assert.equal(c.sent.at(-1).command, "site:list");
    assert.notEqual(c.sent.at(-1).id, id);
    assert.equal(c.entries().length, 2);
  });

  it("marks an error by the exit code, not by stderr", () => {
    const c = open();
    c.answer(c.run("site:list").id, { stderr: "Found 1 site(s)." });
    c.answer(c.run("nope").id, { stderr: "not found", exitCode: 127 });
    c.answer(c.run("site:list").id, { stderr: "crash", exitCode: null });
    c.answer(c.run("db:clear").id, {
      stderr: "needs MySQL",
      exitCode: null,
      blocked: true,
    });
    assert.deepEqual(
      c
        .entries()
        .map((entry) => [
          entry.classList.contains("is-error"),
          entry.classList.contains("is-blocked"),
          entry.querySelector(".console__status").textContent,
        ]),
      [
        [false, false, "exit 0, 0.0 s"],
        [true, false, "exit 127, 0.0 s"],
        [true, false, "failed"],
        [false, true, "not run"],
      ],
    );
  });

  it("inserts the output as text and keeps the alignment of tables", () => {
    const c = open();
    c.answer(c.run("<b>x</b>").id, {
      stdout: "\n  +--+\n  | <img src=x> |\n\n",
      stderr: "<i>e</i>",
    });
    const [entry] = c.entries();
    assert.equal(entry.querySelector("img, i, b"), null);
    assert.equal(
      entry.querySelector("pre").textContent,
      "  +--+\n  | <img src=x> |",
    );
  });

  it("fails at once without a site, and empties the output", () => {
    const c = open();
    c.site.available = false;
    c.run("site:list");
    assert.match(c.entries()[0].textContent, /failed.*not available/s);
    c.site.available = true;
    const { id } = c.run("user:list");
    c.$("#console-clear").click();
    // The running command stays.
    assert.equal(c.entries().length, 1);
    c.answer(id);
    c.$("#console-clear").click();
    assert.equal(c.entries().length, 0);
    assert.equal(c.$("#console-empty").hidden, false);
  });
});

describe("console keyboard", () => {
  it("moves through the suggestions and completes one with Tab", () => {
    const c = open();
    c.type("user:");
    assert.deepEqual(
      c
        .suggestions()
        .map((s) => s.querySelector(".console__suggestion-name").textContent),
      ["user:list", "user:info", "user:add"],
    );
    assert.match(c.suggestions()[2].textContent, /changes the site/);
    assert.equal(c.input.getAttribute("aria-expanded"), "true");
    c.key("ArrowUp");
    c.key("ArrowDown");
    c.key("ArrowDown");
    assert.equal(
      c.input.getAttribute("aria-activedescendant"),
      "console-suggestion-1",
    );
    assert.equal(c.key("Tab").defaultPrevented, true);
    assert.equal(c.input.value, "user:info ");
    assert.equal(c.suggestions().length, 0);
    // With no suggestion open, Tab moves the focus as usual.
    assert.equal(c.key("Tab").defaultPrevented, false);
  });

  it("closes the suggestions with Escape and picks one with a click", () => {
    const c = open();
    c.type("db:");
    assert.match(c.suggestions()[0].textContent, /not available here/);
    c.key("Escape");
    assert.equal(c.suggestions().length, 0);
    assert.equal(c.$("#console").hidden, false);
    c.type("user:l");
    c.suggestions()[0].click();
    assert.equal(c.input.value, "user:list ");
    c.type("user:list --info");
    assert.equal(c.suggestions().length, 0);
  });

  it("asks for the commands once per runtime, and only if it is in use", () => {
    const c = open({ commands: null });
    const asked = () =>
      c.sent.filter(({ kind }) => kind === "list-commands").length;
    assert.equal(asked(), 1);
    // A page of the site that loads is also "ready".
    c.cli.setReady(true);
    c.type("user:l");
    assert.equal(c.suggestions().length, 0);
    c.cli.handleMessage({ kind: "command-list", commands: COMMANDS });
    assert.equal(c.suggestions().length, 1);
    c.$("#console-close").click();
    c.cli.setReady(false);
    c.cli.setReady(true);
    assert.equal(asked(), 1);
    c.$("#console-toggle-button").click();
    assert.equal(asked(), 2);
  });

  it("moves through the history with the arrows", () => {
    const c = open();
    for (const command of ["site:list", "user:list", "user:list"]) {
      c.answer(c.run(command).id);
    }
    const seen = ["ArrowUp", "ArrowUp", "ArrowUp", "ArrowDown", "ArrowDown"];
    assert.deepEqual(
      seen.map((key) => {
        c.key(key);
        return c.input.value;
      }),
      ["user:list", "site:list", "site:list", "user:list", ""],
    );
  });

  it("keeps the line being typed when the arrows leave it", () => {
    const c = open();
    c.type("course:create Draft");
    c.key("ArrowUp");
    c.key("ArrowDown");
    assert.equal(c.input.value, "course:create Draft");
    c.answer(c.run("user:list").id);
    c.type("course:create Draft");
    const seen = ["ArrowDown", "ArrowUp", "ArrowUp", "ArrowDown"];
    assert.deepEqual(
      seen.map((key) => {
        c.key(key);
        return c.input.value;
      }),
      ["course:create Draft", "user:list", "user:list", "course:create Draft"],
    );
  });

  it("opens and closes with Ctrl + backtick, and returns the focus", () => {
    const c = open();
    const dock = c.$("#console");
    const toggle = c.$("#console-toggle-button");
    assert.equal(c.document.activeElement, c.input);
    c.key("`", c.input, { ctrlKey: true });
    assert.equal(dock.hidden, true);
    assert.equal(toggle.getAttribute("aria-expanded"), "false");
    assert.equal(c.document.activeElement, toggle);
    c.key("`", c.document.body);
    assert.equal(dock.hidden, true);
    c.key("Dead", c.document.body, { ctrlKey: true, code: "Backquote" });
    assert.equal(dock.hidden, false);
  });

  it("grows, shrinks and waits for the site", () => {
    const c = open({ ready: false });
    assert.equal(c.input.disabled, true);
    assert.equal(c.$("#console-run").disabled, true);
    const expand = c.$("#console-expand");
    expand.click();
    assert.equal(c.$("#console").classList.contains("is-tall"), true);
    assert.equal(expand.textContent, "Shrink");
    expand.click();
    assert.equal(expand.textContent, "Expand");
    c.cli.setReady(true);
    assert.equal(c.input.disabled, false);
  });
});
