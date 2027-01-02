/**
 * The console inside the real php-worker.js, with the fake runtime boundary
 * that php-worker-requests.test.js uses. The worker keeps module-level state,
 * so the tests below run in order.
 */
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { registerHooks } from "node:module";
import { describe, it } from "node:test";
import { MOOSH_ASSET } from "../../src/shared/console-commands.js";
import { createPhpBridgeChannel } from "../../src/shared/protocol.js";

const FAKE_URL = new URL("./fixtures/fake-worker-deps.mjs", import.meta.url)
  .href;
const FAKE_TAR = `data:text/javascript,${encodeURIComponent(`
  export const createDecodedTarStream = async (bytes, codec) => [bytes.length, codec];
  export const extractTarStreamToPhp = async (stream, php, root) => {
    (php.extracted ||= []).push([...stream, root]);
    await globalThis.mountHeld;
  };`)}`;
registerHooks({
  resolve(specifier, context, nextResolve) {
    if (context.parentURL?.endsWith("/php-worker.js")) {
      if (/runtime\/(?:php-loader|bootstrap)\.js$/u.test(specifier)) {
        return { url: FAKE_URL, shortCircuit: true };
      }
      if (specifier.endsWith("/streaming-tar-extract.js")) {
        return { url: FAKE_TAR, shortCircuit: true };
      }
    }
    return nextResolve(specifier, context);
  },
});
const { state } = await import(FAKE_URL);

const shell = [];
const downloads = [];
let mooshStatus = 200;
let mooshHeld = null;
const waiters = new Map();
let bridge = null;
const bridgeName = createPhpBridgeChannel("s1");
globalThis.BroadcastChannel = class extends EventTarget {
  constructor(name) {
    super();
    this.name = name;
    if (name === bridgeName) bridge = this;
  }
  postMessage(message) {
    if (this.name === bridgeName) waiters.get(message.id)?.(message.response);
    else shell.push(message);
  }
  close() {}
};
const worker = new EventTarget();
worker.location = new URL("https://example.test/php-worker.js");
worker.postMessage = () => {};
globalThis.self = worker;
globalThis.fetch = async (url) => {
  if (String(url).endsWith("/playground.config.json")) {
    return new Response(
      readFileSync(new URL("../../playground.config.json", import.meta.url)),
    );
  }
  if (String(url).endsWith(MOOSH_ASSET)) {
    downloads.push(String(url));
    await mooshHeld;
    return new Response("tar", { status: mooshStatus });
  }
  return new Response("missing", { status: 404 });
};
await import("../../php-worker.js");

// --- Helpers --------------------------------------------------------------
let count = 0;
const post = (data) =>
  worker.dispatchEvent(new MessageEvent("message", { data }));
const configure = (moodleBranch) =>
  post({
    kind: "configure-blueprint",
    runtimeParams: { scopeId: "s1", phpVersion: "8.3", moodleBranch },
  });
async function until(predicate) {
  for (let i = 0; i < 500; i += 1) {
    const found = predicate();
    if (found) return found;
    await new Promise((resolve) => setImmediate(resolve));
  }
  throw new Error("condition not met");
}
const settle = async () => {
  for (let i = 0; i < 20; i += 1) await new Promise((r) => setImmediate(r));
};
function send(url, headers = {}) {
  count += 1;
  const id = `r${count}`;
  return new Promise((resolve) => {
    waiters.set(id, resolve);
    bridge.dispatchEvent(
      new MessageEvent("message", {
        data: {
          kind: "http-request",
          id,
          request: {
            url: `https://example.test${url}`,
            method: "GET",
            headers,
          },
        },
      }),
    );
  });
}
function start(command) {
  count += 1;
  post({ kind: "run-command", id: `c${count}`, command });
  return `c${count}`;
}
const resultOf = (id) =>
  until(() => shell.find((m) => m.kind === "command-result" && m.id === id));
const run = (command) => resultOf(start(command));
const lists = () => shell.filter((m) => m.kind === "command-list");
const runs = () => state.runtimes.flatMap((runtime) => runtime.runs);
const succeed = { text: "out", errors: "", exitCode: 0 };
const crash = () => {
  throw new WebAssembly.RuntimeError("memory access out of bounds");
};

// --- Tests ----------------------------------------------------------------
describe("php-worker console", () => {
  it("answers what needs no PHP without starting it", async () => {
    configure("MOODLE_503_STABLE");
    const blocked = await run("plugin:install mod_x --run");
    assert.equal(blocked.blocked, true);
    assert.equal(blocked.exitCode, null);
    assert.match((await run('user:create "x')).stderr, /not closed/);
    assert.match((await run("help")).stdout, /admin\/cli\/cfg\.php/);
    assert.equal(state.runtimes.length, 0);
  });

  it("downloads moosh once, with the first command that needs it", async () => {
    state.runResult = succeed;
    await run("admin/cli/cfg.php --name=release");
    assert.equal(downloads.length, 0);
    mooshStatus = 404;
    assert.match(
      (await run("course:list")).stderr,
      /Unable to download moosh: 404/,
    );
    mooshStatus = 200;
    // No page waits for the download.
    let release;
    mooshHeld = new Promise((resolve) => {
      release = resolve;
    });
    const waiting = start("course:list");
    await until(() => downloads.length === 2);
    assert.equal((await send("/index.php")).status, 200);
    release();
    const result = await resultOf(waiting);
    assert.equal(result.stdout, "out");
    assert.equal(result.exitCode, 0);
    assert.equal(result.changed, false);
    await run("user:list");
    assert.deepEqual(downloads.slice(1), [
      `https://example.test/${MOOSH_ASSET}`,
    ]);
    assert.deepEqual(state.runtimes.at(-1).extracted, [
      [3, "zstd", "/www/moosh"],
    ]);
    assert.match(runs().at(-1), /"moosh","user:list","--moodle-path=/);
  });

  it("tells whether a command changed the site", async () => {
    assert.equal((await run("course:create c")).changed, false);
    assert.equal((await run("course:create c --run")).changed, true);
    // Another page is on its way: a reload would cancel it.
    let release;
    state.runResult = () =>
      new Promise((resolve) => {
        release = () => resolve(succeed);
      });
    const waiting = start("course:create c --run");
    await until(() => release);
    const page = send("/course/edit.php", { accept: "text/html,*/*" });
    release();
    assert.equal((await resultOf(waiting)).changed, false);
    await page;
    // What a page asks for in the background does not count.
    release = null;
    const next = start("course:create c --run");
    await until(() => release);
    const background = send("/lib/ajax/service.php");
    release();
    assert.equal((await resultOf(next)).changed, true);
    await background;
    // php.run() rejects when the exit code is not 0.
    state.runResult = () => {
      throw Object.assign(
        new Error("PHP.run() failed with exit code 2 and the following output"),
        {
          name: "PHPExecutionFailureError",
          response: {
            text: "\u001b[41m ERROR \u001b[0;0m| x",
            errors: "no",
            exitCode: 2,
          },
        },
      );
    };
    const failed = await run("course:create c --run");
    assert.equal(failed.exitCode, 2);
    assert.equal(failed.stderr, "no");
    assert.equal(failed.stdout, " ERROR | x");
    assert.equal(failed.changed, false);
    assert.equal(state.runtimes.length, 1);
  });

  it("lists the commands of moosh with those of admin/cli", async () => {
    state.runResult = {
      ...succeed,
      text: "course:list  List courses\nsql:dump  Dump\n",
    };
    post({ kind: "list-commands" });
    await until(() => lists().length === 1);
    const [{ commands }] = lists();
    assert.deepEqual(commands[0], {
      name: "course:list",
      description: "List courses",
      access: "read",
    });
    assert.equal(commands.at(-1).access, "blocked");
    assert.ok(commands.some(({ name }) => name === "admin/cli/checks.php"));
  });

  it("runs one command at a time, in the request queue", async () => {
    let release;
    state.runResult = () =>
      new Promise((resolve) => {
        release = () => resolve({ ...succeed, text: "slow" });
      });
    const first = start("course:list");
    await until(() => release);
    assert.match((await run("user:list")).stderr, /still running/);
    let answered = false;
    const page = send("/index.php").then((response) => {
      answered = true;
      return response;
    });
    await settle();
    assert.equal(answered, false);
    release();
    assert.equal((await resultOf(first)).stdout, "slow");
    assert.equal((await page).status, 200);
  });

  it("does not start a command that was cancelled while it waited", async () => {
    let release;
    state.handler = () =>
      new Promise((resolve) => {
        release = () => resolve(new Response("ok"));
      });
    const page = send("/index.php");
    await until(() => release);
    const before = runs().length;
    const id = start("course:create c --run");
    post({ kind: "cancel-command", id: "another" });
    post({ kind: "cancel-command", id });
    assert.equal((await resultOf(id)).stderr, "Cancelled.");
    // The next command does not have to wait for its turn in the queue.
    state.runResult = succeed;
    const next = start("course:list");
    release();
    await page;
    assert.equal((await resultOf(next)).exitCode, 0);
    assert.equal(runs().length, before + 1);
    state.handler = null;
  });

  it("starts a new runtime, with moosh, when a command crashes PHP", async () => {
    // Commands count as signs of a healthy runtime for the restart guard.
    state.runResult = succeed;
    for (let i = 0; i < 10; i += 1) await run("course:list");
    const before = state.runtimes.length;
    state.runResult = crash;
    const crashed = await run("user:create ana --password=secret-9 --run");
    assert.equal(crashed.exitCode, null);
    assert.match(crashed.stderr, /could not run: memory access/);
    state.runResult = succeed;
    assert.equal((await run("course:list")).exitCode, 0);
    assert.equal(state.runtimes.length, before + 1);
    assert.equal(state.runtimes.at(-1).extracted.length, 1);
    assert.equal((await send("/index.php")).status, 200);
  });

  it("starts a new runtime after any error that stopped PHP halfway", async () => {
    const before = state.runtimes.length;
    state.runResult = () => {
      throw new RangeError("Array buffer allocation failed");
    };
    assert.match((await run("course:list")).stderr, /allocation failed/);
    state.runResult = succeed;
    // Nor does a command start that is cancelled while moosh is unpacked.
    const ran = runs().length;
    let release;
    globalThis.mountHeld = new Promise((resolve) => {
      release = resolve;
    });
    const id = start("course:create c --run");
    await until(() => state.runtimes.at(-1).extracted);
    post({ kind: "cancel-command", id });
    release();
    globalThis.mountHeld = null;
    await settle();
    assert.equal(runs().length, ran);
    assert.equal((await run("course:list")).exitCode, 0);
    assert.equal(state.runtimes.length, before + 1);
  });

  it("does not list the commands again after the list crashed PHP", async () => {
    const before = { runtimes: state.runtimes.length, lists: lists().length };
    state.runResult = crash;
    post({ kind: "list-commands" });
    await until(() => state.runtimes.length > before.runtimes);
    // What the shell does after every start.
    post({ kind: "list-commands" });
    await until(() => lists().length === before.lists + 2);
    await settle();
    assert.equal(state.runtimes.length, before.runtimes + 1);
    assert.ok(lists().at(-1).commands.length > 0);
    state.runResult = succeed;
    assert.equal((await run("course:list")).exitCode, 0);
  });

  it("tells the shell when PHP does not start for a command", async () => {
    state.runResult = crash;
    state.bootstrapError = new Error("no space");
    await run("course:list");
    await settle();
    const mark = shell.length;
    assert.match((await run("course:list")).stderr, /no space/);
    const last = shell
      .slice(mark)
      .findLast((m) => ["progress", "error"].includes(m.kind));
    assert.equal(last.kind, "error");
    state.bootstrapError = null;
    state.runResult = succeed;
    assert.equal((await run("course:list")).exitCode, 0);
  });

  it("only offers the scripts of admin/cli before Moodle 5.2", async () => {
    configure("MOODLE_405_STABLE");
    const before = { downloads: downloads.length, lists: lists().length };
    assert.match((await run("course:list")).stderr, /needs Moodle 5\.2/);
    post({ kind: "list-commands" });
    await until(() => lists().length > before.lists);
    assert.ok(
      lists()
        .at(-1)
        .commands.every(({ name }) => name.startsWith("admin/cli/")),
    );
    assert.equal((await run("php admin/cli/purge_caches.php")).changed, true);
    assert.equal(downloads.length, before.downloads);
  });

  it("never puts a command in the log or in an error report", () => {
    const others = shell.filter((m) => m.kind !== "command-result");
    assert.doesNotMatch(JSON.stringify(others), /secret-9/);
  });
});
