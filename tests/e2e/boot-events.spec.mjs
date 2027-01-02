import { expect, test } from "@playwright/test";

const root = process.env.PLAYWRIGHT_WEB_ROOT ?? ".";
const host = "https://host.example";
const app = "https://play.example";

// Exercise the real shell across origins. Stub the runtime boundary so the
// test controls the order of the two readiness signals and terminal errors.
async function embed(page, origin = host) {
  await page.route("https://cdn.jsdelivr.net/**", (route) => route.abort());
  await page.route(`${host}/`, (route) =>
    route.fulfill({
      contentType: "text/html",
      body: `<!doctype html><script>
      window.results = [];
      addEventListener("message", e => results.push(e.data));
    </script><iframe src="${app}/"></iframe>`,
    }),
  );
  await page.route(`${app}/**`, (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === "/") return route.fulfill({ path: `${root}/index.html` });
    if (path.endsWith(".css"))
      return route.fulfill({ body: "", contentType: "text/css" });
    if (
      path.endsWith(".js") &&
      (path.startsWith("/src/") || path.startsWith("/lib/"))
    )
      return route.fulfill({
        path: root + path,
        contentType: "text/javascript",
      });
    if (path === "/playground.config.json")
      return route.fulfill({
        json: {
          bootEventParentOrigin: origin,
          defaultBlueprintUrl: "./demo.json",
        },
      });
    if (path === "/demo.json") return route.fulfill({ json: { steps: [] } });
    if (path.endsWith(".json")) return route.fulfill({ json: {} });
    return route.fulfill({ body: "", contentType: "text/html" });
  });
  await page.addInitScript(() => {
    if (location.hostname !== "play.example") return;
    Object.defineProperty(navigator, "serviceWorker", {
      value: {
        controller: {},
        register: async () => ({ update: async () => {} }),
        addEventListener() {},
      },
    });
    window.BroadcastChannel = class extends EventTarget {
      constructor() {
        super();
        window.channel = this;
      }
    };
    window.addEventListener("message", (e) => {
      if (e.data === "flush") {
        window.parent.postMessage("flushed", e.origin);
      }
    });
  });
  await page.goto(host);
  const frame = page.frame({ url: `${app}/` });
  await frame.waitForFunction(() => !!window.channel);
  return frame;
}

async function send(page, type) {
  await page.evaluate(
    ({ type, app }) => {
      document
        .querySelector("iframe")
        .contentWindow.postMessage(
          type === "flush"
            ? type
            : { type: `moodle-playground:${type}`, version: 1 },
          app,
        );
    },
    { type, app },
  );
}

async function flush(page) {
  await send(page, "flush");
  await page.waitForFunction(() => window.results.includes("flushed"));
  return page.evaluate(() =>
    window.results.splice(0).filter((x) => x !== "flushed"),
  );
}

async function emit(frame, ...kinds) {
  await frame.evaluate((kinds) => {
    for (const kind of kinds)
      window.channel.dispatchEvent(
        new MessageEvent("message", {
          data: { kind, path: "/private?secret=1", detail: "sensitive detail" },
        }),
      );
  }, kinds);
}

for (const outcome of ["completed", "failed"]) {
  test(`embedded boot: ${outcome}`, async ({ page }) => {
    const frame = await embed(page);
    await send(page, "enable");
    expect(await flush(page)).toEqual([]);
    // A recoverable PHP asset error must not end the boot.
    await emit(frame, "ready", "error");
    expect(await flush(page)).toEqual([]);
    await emit(
      frame,
      outcome === "completed" ? "frame-ready" : "boot-failed",
      "frame-ready",
      "ready",
      "error",
    );
    expect(await flush(page)).toEqual([
      { type: "moodle-playground:boot", version: 1, outcome },
    ]);
  });
}

for (const mode of ["disabled", "wrong origin", "revoked", "late"]) {
  test(`silent embedded boot: ${mode}`, async ({ page }) => {
    const frame = await embed(
      page,
      mode === "disabled"
        ? null
        : mode === "wrong origin"
          ? "https://other.example"
          : host,
    );
    if (mode !== "late") await send(page, "enable");
    if (mode === "revoked") await send(page, "disable");
    expect(await flush(page)).toEqual([]);
    await emit(frame, "frame-ready", "ready");
    await send(page, "enable");
    expect(await flush(page)).toEqual([]);
    await emit(frame, "error");
    expect(await flush(page)).toEqual([]);
  });
}
