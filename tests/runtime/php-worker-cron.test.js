/**
 * Cron inside the real php-worker.js, with the fake runtime boundary that
 * php-worker-requests.test.js uses. Separate file: that suite deliberately uses
 * up the module-level restart budget that the crash case here needs.
 */
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { registerHooks } from "node:module";
import { describe, it, mock } from "node:test";
import { createPhpBridgeChannel } from "../../src/shared/protocol.js";

const FAKE_URL = new URL("./fixtures/fake-worker-deps.mjs", import.meta.url)
  .href;
registerHooks({
  resolve(specifier, context, nextResolve) {
    if (
      (specifier === "./src/runtime/php-loader.js" ||
        specifier === "./src/runtime/bootstrap.js") &&
      context.parentURL?.endsWith("/php-worker.js")
    ) {
      return { url: FAKE_URL, shortCircuit: true };
    }
    return nextResolve(specifier, context);
  },
});
const { state } = await import(FAKE_URL);

const FATAL = "memory access out of bounds";
const shell = [];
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
worker.location = new URL("https://example.test/php-worker.js?scope=stale");
worker.postMessage = () => {};
globalThis.self = worker;
globalThis.fetch = async (url) =>
  String(url).endsWith("/playground.config.json")
    ? new Response(
        readFileSync(new URL("../../playground.config.json", import.meta.url)),
      )
    : new Response("missing", { status: 404 });

await import("../../php-worker.js");

let nextId = 0;
function send(url) {
  nextId += 1;
  const id = `r${nextId}`;
  return new Promise((resolve) => {
    waiters.set(id, (response) =>
      resolve({ ...response, text: new TextDecoder().decode(response.body) }),
    );
    bridge.dispatchEvent(
      new MessageEvent("message", {
        data: {
          kind: "http-request",
          id,
          request: {
            url: `https://example.test${url}`,
            method: "GET",
            headers: {},
          },
        },
      }),
    );
  });
}
function configure(data) {
  worker.dispatchEvent(new MessageEvent("message", { data }));
}
const shellSince = (start) => shell.slice(start);
const details = (messages) => messages.map((m) => m.detail || m.message || "");
async function warmUp(count) {
  for (let i = 0; i < count; i += 1) await send("/index.php");
}
function defaultHandler(_runtime, request) {
  return new Response(
    request.url.includes("__playground_autologin") ? '{"ok":true}' : "ok",
  );
}

describe("php-worker cron", () => {
  const cronRequests = () =>
    state.runtimes.flatMap((r) =>
      r.requests.filter((q) => q.url.includes("__playground_cron.php")),
    );
  const slice = (result) =>
    new Response(`[playground-cron]${JSON.stringify(result)}`);
  const settle = async () => {
    for (let i = 0; i < 20; i += 1) {
      await new Promise((resolve) => setImmediate(resolve));
    }
  };
  const advance = async (ms) => {
    // Step by step: the scheduler re-arms its timer asynchronously.
    for (let elapsed = 0; elapsed < ms; elapsed += 1_000) {
      mock.timers.tick(1_000);
      await settle();
    }
  };
  const boot = async (cron, blueprint = null) => {
    configure({
      kind: "configure-blueprint",
      runtimeParams: { scopeId: "s1", cron },
      blueprint,
    });
    await send("/index.php");
    await settle();
  };

  // Cron goes off first: a timer that outlives its mock breaks the next test.
  const stopMockedCron = () => {
    configure({
      kind: "configure-blueprint",
      runtimeParams: { scopeId: "s1", cron: null },
    });
    mock.timers.reset();
  };

  it("runs only when enabled, between page requests, and survives a crash", async () => {
    mock.timers.enable({ apis: ["setTimeout", "Date"], now: Date.now() });
    try {
      state.handler = null;
      await boot(null);
      await advance(120_000);
      assert.equal(cronRequests().length, 0);

      await boot(null, { runtime: { cron: true } });
      state.handler = (_r, q) =>
        q.url.includes("cron") ? slice({ task: "a" }) : new Response("ok");
      await advance(5_000);
      assert.equal(cronRequests().length, 1);
      assert.match(cronRequests()[0].url, /first=1/);
      assert.ok(
        state.runtimes
          .at(-1)
          .writes.some(([path]) => path.endsWith("/__playground_cron.php")),
      );

      // A page that is still loading keeps cron out of the queue.
      let release;
      state.handler = (_r, q) =>
        q.url.includes("cron")
          ? slice({ task: "b" })
          : new Promise((resolve) => {
              release = () => resolve(new Response("page"));
            });
      const page = send("/course/view.php");
      await settle();
      await advance(10_000);
      assert.equal(cronRequests().length, 1);
      release();
      assert.equal((await page).text, "page");
      await advance(3_000);
      const resumed = cronRequests().length;
      assert.ok(resumed > 1);

      configure({ kind: "page-visibility", visible: false });
      await advance(10_000);
      assert.equal(cronRequests().length, resumed);
      configure({ kind: "page-visibility", visible: true });

      // Bad output is logged and does not break the queue.
      let start = shell.length;
      state.handler = (_r, q) =>
        new Response(q.url.includes("cron") ? "Fatal error: z" : "ok");
      await advance(3_000);
      assert.ok(
        details(shellSince(start)).some((d) =>
          /\[cron\].*Fatal error: z/.test(d),
        ),
      );
      assert.ok(!shellSince(start).some((m) => m.kind === "error"));
      assert.equal((await send("/index.php")).text, "ok");

      // A crash restarts the runtime once and stops cron.
      await warmUp(12);
      const runtimes = state.runtimes.length;
      start = shell.length;
      state.handler = (_r, q) => {
        if (q.url.includes("cron")) throw new Error(FATAL);
        return defaultHandler(_r, q);
      };
      await advance(63_000);
      assert.equal(state.runtimes.length, runtimes + 1);
      assert.ok(details(shellSince(start)).some((d) => /Cron stopped/.test(d)));
      const count = cronRequests().length;
      await advance(180_000);
      assert.equal(cronRequests().length, count);
      assert.equal((await send("/index.php")).status, 200);
    } finally {
      stopMockedCron();
      state.handler = null;
    }
  });

  // Boots a runtime with cron on and only two page requests, then crashes the
  // next cron slice once.
  const crashCron = async (slicesBefore, error = new Error(FATAL)) => {
    let slices = 0;
    state.handler = (r, q) => {
      if (!q.url.includes("cron")) return defaultHandler(r, q);
      slices += 1;
      if (slices > slicesBefore) throw error;
      return slice({ task: `t${slices}` });
    };
    await boot("1");
    const before = { shell: shell.length, runtimes: state.runtimes.length };
    await advance(5_000 + (slicesBefore + 3) * 1_000);
    return before;
  };

  it("counts slices as requests, so an early crash still restarts, without leaving the page", async () => {
    mock.timers.enable({ apis: ["setTimeout", "Date"], now: Date.now() });
    try {
      const before = await crashCron(12);
      assert.equal(state.runtimes.length, before.runtimes + 1);
      const ready = shellSince(before.shell).filter((m) => m.kind === "ready");
      assert.equal(ready.length, 1);
      assert.equal(ready[0].path, undefined);
      assert.ok(
        details(shellSince(before.shell)).some((d) => /Cron stopped/.test(d)),
      );
    } finally {
      stopMockedCron();
      state.handler = null;
    }
  });

  const withCrash = async (slicesBefore, error, check) => {
    mock.timers.enable({ apis: ["setTimeout", "Date"], now: Date.now() });
    try {
      await check(await crashCron(slicesBefore, error));
    } finally {
      stopMockedCron();
      state.handler = null;
      state.rawFiles.clear();
    }
  };

  for (const [name, error] of [
    ["an early crash", new Error(FATAL)],
    ["a stack overflow", new RangeError("Maximum call stack size exceeded")],
    ["an error nobody has seen before", new TypeError("x is not a function")],
  ]) {
    it(`always restarts and stops cron after ${name}`, () =>
      withCrash(0, error, async (before) => {
        assert.equal(state.runtimes.length, before.runtimes + 1);
        const messages = shellSince(before.shell);
        assert.ok(!details(messages).some((d) => /Not restarting/.test(d)));
        assert.ok(details(messages).some((d) => /Cron stopped/.test(d)));
        assert.equal((await send("/index.php")).status, 200);
      }));
  }

  it("keeps the runtime when a task only makes PHP exit with an error", () =>
    withCrash(
      0,
      Object.assign(
        new Error("PHP.run() failed with exit code 255. unreachable"),
        {
          source: "request",
          response: { exitCode: 255 },
        },
      ),
      (before) => {
        assert.equal(state.runtimes.length, before.runtimes);
        assert.ok(
          !details(shellSince(before.shell)).some((d) =>
            /Cron stopped/.test(d),
          ),
        );
      },
    ));

  it("keeps the user logged in as themselves after a crash", async () => {
    const file = "/persist/moodledata/sessions/sess_student";
    const db = "/persist/moodledata/moodle_s1_";
    mock.timers.enable({ apis: ["setTimeout", "Date"], now: Date.now() });
    try {
      let armed = false;
      state.handler = (r, q) => {
        if (!q.url.includes("cron")) return defaultHandler(r, q);
        if (armed) throw new Error(FATAL);
        return slice({ task: null });
      };
      await boot("1");
      const old = state.runtimes.at(-1);
      old.importCookies([["MoodleSession", "student"]]);
      state.rawFiles.set(file, new TextEncoder().encode("USER|student"));
      // hydrate() reads whichever DB name the default selection resolves to.
      const read = old._php.readFileAsBuffer;
      old._php.readFileAsBuffer = (path) =>
        path.startsWith(db) ? new Uint8Array([1]) : read(path);
      armed = true;
      await advance(8_000);
      const fresh = state.runtimes.at(-1);
      assert.notEqual(fresh, old);
      assert.deepEqual(fresh.cookies, [["MoodleSession", "student"]]);
      assert.ok(fresh._php.written.some((path) => path.startsWith(db)));
      assert.ok(fresh._php.written.includes(file));
      assert.ok(
        !fresh.requests.some((q) => q.url.includes("__playground_autologin")),
      );
    } finally {
      stopMockedCron();
      state.handler = null;
      state.rawFiles.clear();
    }
  });

  it("stops cron and unlocks the shell when the recovery boot fails", async () => {
    mock.timers.enable({ apis: ["setTimeout", "Date"], now: Date.now() });
    try {
      let armed = false;
      state.handler = null;
      await boot("1");
      state.handler = (r, q) => {
        if (!q.url.includes("cron")) return defaultHandler(r, q);
        if (armed) {
          state.refreshError = new Error("no bundle");
          throw new Error(FATAL);
        }
        return slice({ task: "a" });
      };
      await advance(20_000);
      armed = true;
      const start = shell.length;
      await advance(2_000);
      const messages = shellSince(start);
      assert.ok(
        messages.some((m) => m.kind === "error" && /no bundle/.test(m.detail)),
      );
      assert.ok(details(messages).some((d) => /Cron stopped/.test(d)));

      // The next boot, from a page, navigates as usual.
      const next = shell.length;
      state.handler = null;
      assert.equal((await send("/index.php")).status, 200);
      assert.equal(
        shellSince(next).find((m) => m.kind === "ready").path,
        "/my/",
      );
    } finally {
      stopMockedCron();
      state.handler = null;
    }
  });
});
