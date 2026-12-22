import { zipSync } from "fflate";
import { expect, test } from "./fixtures.mjs";
import {
  buildBlueprintParam,
  findMoodleFrame,
  navigateWithinPlayground,
  specTimeoutMs,
  waitForPlaygroundReady,
} from "./helpers.mjs";

test.describe.configure({ timeout: specTimeoutMs });

const PIXEL =
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==";

// Moodle's embed page waits about one second for H5P once it is complete. Delay
// the script of the package so that a first view is slower than that.
const DELAY_PACKAGE_SCRIPT = `<?php
$config = '/www/moodle/config.php';
$delay = 'if (str_contains($_SERVER["REQUEST_URI"] ?? "", "/cachedassets/") && str_contains($_SERVER["REQUEST_URI"], ".js")) { $until = microtime(true) + 3; while (microtime(true) < $until); }';
file_put_contents($config, preg_replace('/^<\\?php/', '$0 ' . addcslashes($delay, '\\\\$'), file_get_contents($config), 1));
`;

// The smallest package that needs the H5P iframe: one library with its own
// script, an image that it loads from the content directory, and an answer
// button that reports to Moodle.
function buildH5pPackage() {
  const library = {
    title: "Playground E2E",
    machineName: "H5P.PlaygroundE2E",
    majorVersion: 1,
    minorVersion: 0,
    patchVersion: 0,
    runnable: 1,
    embedTypes: ["iframe"],
    preloadedJs: [{ path: "e2e.js" }],
  };
  const script = `var H5P = H5P || {};
window.embedPageStateAtLoad = window.parent.document.readyState;
H5P.PlaygroundE2E = function (params, id) {
  H5P.EventDispatcher.call(this);
  var self = this;
  this.contentId = id;
  this.attach = function ($container) {
    $container.append(H5P.jQuery("<p/>", { id: "e2e-text", text: params.text }));
    $container.append(H5P.jQuery("<img/>", { id: "e2e-image", src: H5P.getPath("images/pixel.png", id) }));
    $container.append(H5P.jQuery("<button/>", { id: "e2e-answer", text: "Answer" }).on("click", function () {
      var event = self.createXAPIEventTemplate("answered");
      event.setScoredResult(1, 1, self, true, true);
      self.trigger(event);
    }));
  };
};
H5P.PlaygroundE2E.prototype = Object.create(H5P.EventDispatcher.prototype);`;
  const manifest = {
    title: "Playground E2E",
    language: "und",
    mainLibrary: library.machineName,
    embedTypes: ["iframe"],
    license: "U",
    preloadedDependencies: [
      { machineName: library.machineName, majorVersion: 1, minorVersion: 0 },
    ],
  };
  const semantics = [{ name: "text", type: "text", label: "E2E text field" }];
  const json = (value) => Buffer.from(JSON.stringify(value));
  return Buffer.from(
    zipSync({
      "h5p.json": json(manifest),
      "content/content.json": json({ text: "H5P content rendered" }),
      "content/images/pixel.png": Buffer.from(PIXEL, "base64"),
      "H5P.PlaygroundE2E-1.0/library.json": json(library),
      "H5P.PlaygroundE2E-1.0/semantics.json": json(semantics),
      "H5P.PlaygroundE2E-1.0/e2e.js": Buffer.from(script),
    }),
  ).toString("base64");
}

async function openH5pActivity(page, username) {
  const blueprint = buildBlueprintParam({
    steps: [
      { step: "installMoodle", options: { siteName: "H5P E2E" } },
      { step: "login", username: "admin" },
      { step: "createCourse", fullname: "H5P course", shortname: "H5P" },
      {
        step: "createUser",
        username: "student1",
        password: "Student1!",
        email: "student1@example.com",
        firstname: "Alice",
        lastname: "Test",
      },
      {
        step: "enrolUser",
        username: "student1",
        course: "H5P",
        role: "student",
      },
      {
        step: "addModule",
        module: "h5pactivity",
        course: "H5P",
        section: 1,
        name: "H5P activity",
        timecreated: 1748476800,
        enabletracking: 1,
        grademethod: 1,
        reviewmode: 1,
        files: [
          {
            filearea: "package",
            itemid: 0,
            filename: "e2e.h5p",
            data: { base64: buildH5pPackage() },
          },
        ],
      },
      { step: "runPhpCode", code: DELAY_PACKAGE_SCRIPT },
      { step: "login", username },
      { step: "setLandingPage", path: "/course/view.php?id=2" },
    ],
  });
  await page.goto(`/?blueprint=${blueprint}`);
  await waitForPlaygroundReady(page);

  const activityUrl = await findMoodleFrame(page)
    .locator('a[href*="/mod/h5pactivity/view.php"]')
    .first()
    .getAttribute("href");
  const cmid = new URL(activityUrl, page.url()).searchParams.get("id");
  await navigateWithinPlayground(page, `/mod/h5pactivity/view.php?id=${cmid}`);
}

const playerContent = (page) =>
  findMoodleFrame(page)
    .frameLocator("iframe.h5p-player")
    .frameLocator("iframe.h5p-iframe");

// Chromium leaves about:blank iframes outside the Service Worker, so the assets
// H5P writes into its iframe went to the static host and got a 404 (#467).
test("a student can view and answer an H5P activity on the first view", async ({
  page,
  browserName,
}) => {
  await openH5pActivity(page, "student1");
  const content = playerContent(page);
  await expect(content.locator("#e2e-text")).toHaveText("H5P content rendered");
  await expect
    .poll(() =>
      content.locator("#e2e-image").evaluate((image) => image.naturalWidth),
    )
    .toBe(1);

  // Moodle stops waiting for H5P soon after the embed page is complete.
  expect(
    await content.locator("body").evaluate(() => window.embedPageStateAtLoad),
  ).not.toBe("complete");

  // Images in H5P stylesheets only name the stylesheet as their referrer. They
  // must still resolve after the browser stops an idle Service Worker.
  if (browserName === "chromium") {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send("ServiceWorker.enable");
    await cdp.send("ServiceWorker.stopAllWorkers");
    const status = await content.locator("body").evaluate(async () => {
      const css = document.querySelector('link[href*="/styles/h5p.css"]').href;
      const image = new URL("../images/throbber.gif", css);
      return (await fetch(image, { referrer: css, cache: "no-store" })).status;
    });
    expect(status).toBe(200);
  }

  const statement = page.waitForResponse((response) =>
    response.url().includes("core_xapi_statement_post"),
  );
  await content.locator("#e2e-answer").click();
  expect((await (await statement).json())[0]).toMatchObject({
    error: false,
    data: [true],
  });
});

test("the H5P editor opens", async ({ page }) => {
  await openH5pActivity(page, "admin");
  await findMoodleFrame(page)
    .getByRole("link", { name: "Edit H5P content" })
    .click();
  await expect(
    findMoodleFrame(page)
      .frameLocator("iframe.h5p-editor-iframe")
      .getByText("E2E text field"),
  ).toBeVisible();
});
