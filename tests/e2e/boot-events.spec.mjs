import { expect, test } from "@playwright/test";
import { markFailedNavigation } from "../../src/shared/landing-response.js";

const root = process.env.PLAYWRIGHT_WEB_ROOT ?? ".";
const host = "https://host.example";
const app = "https://play.example";

// Exercise the real shell across origins. Stub the runtime boundary so the
// test controls the order of the two readiness signals and terminal errors.
async function embed(page, origin = host, status = null, type = "text/html") {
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
  await page.route(`${app}/**`, async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (status && path === "/remote.html")
      return route.fulfill({ path: `${root}/remote.html` });
    if (status && path.startsWith("/playground/")) {
      const child = path.endsWith("child.php");
      const html =
        child || status >= 500 ? "Error" : '<iframe src="child.php"></iframe>';
      const response = await markFailedNavigation(
        new Response(
          type === "text/html"
            ? `<!doctype html><body>${html}</body>`
            : "Database unavailable",
          {
            status: child ? 500 : status,
            headers: { "content-type": type },
          },
        ),
      );
      return route.fulfill({
        status: response.status,
        contentType: response.headers.get("content-type"),
        body: await response.text(),
      });
    }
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
          runtimes: [{ id: "php83-moodle53", default: true }],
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
        controller: { postMessage() {} },
        register: async () => ({ update: async () => {} }),
        addEventListener() {},
      },
    });
    if (location.pathname === "/remote.html") {
      window.Worker = class extends EventTarget {
        terminate() {}
        postMessage({ kind, runtimeParams }) {
          if (kind === "configure-blueprint") {
            window.startWorker = () =>
              this.dispatchEvent(
                new MessageEvent("message", {
                  data: {
                    kind: "worker-ready",
                    scopeId: runtimeParams.scopeId,
                  },
                }),
              );
          }
        }
      };
      return;
    }
    window.BroadcastChannel = class extends BroadcastChannel {
      constructor(name) {
        super(name);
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

for (const [status, type] of [
  [200, "text/html"],
  [500, "text/html"],
  [504, "text/html"],
  [500, "text/plain"],
]) {
  const outcome = status === 200 ? "completed" : "failed";
  const title =
    status === 200
      ? "a failed child iframe does not fail the landing page"
      : `landing HTTP ${status} (${type}) fails boot`;
  test(title, async ({ page }) => {
    const frame = await embed(page, host, status, type);
    await send(page, "enable");
    expect(await flush(page)).toEqual([]);
    // A recoverable PHP asset error must not end the boot.
    await emit(frame, "ready", "error");
    expect(await flush(page)).toEqual([]);
    const remote = await frame
      .locator("#site-frame")
      .elementHandle()
      .then((el) => el.contentFrame());
    await remote.waitForFunction(() => !!window.startWorker);
    await remote.evaluate(() => window.startWorker());
    await remote.waitForFunction(() =>
      document
        .querySelector("#remote-frame")
        .contentWindow.location.pathname.startsWith("/playground/"),
    );
    await page.waitForFunction(() => window.results.length > 0);
    if (status === 200)
      await remote.waitForFunction(() =>
        document
          .querySelector("#remote-frame")
          .contentWindow.frames[0]?.location.pathname.endsWith("child.php"),
      );
    await emit(frame, "frame-ready", "ready", "error");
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
