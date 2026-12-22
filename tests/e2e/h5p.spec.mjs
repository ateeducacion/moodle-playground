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

// The smallest package that needs the H5P iframe: one library with its own
// script, plus an image that the script loads from the content directory.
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
H5P.PlaygroundE2E = function (params, id) {
  this.attach = function ($container) {
    $container.append(H5P.jQuery("<p/>", { id: "e2e-text", text: params.text }));
    $container.append(H5P.jQuery("<img/>", { id: "e2e-image", src: H5P.getPath("images/pixel.png", id) }));
  };
};`;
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

// Chromium leaves about:blank iframes outside the Service Worker, so the assets
// H5P writes into its iframe went to the static host and got a 404 (#467).
test("an H5P activity renders in the player and opens in the editor", async ({
  page,
}) => {
  const blueprint = buildBlueprintParam({
    steps: [
      { step: "installMoodle", options: { siteName: "H5P E2E" } },
      { step: "login", username: "admin" },
      { step: "createCourse", fullname: "H5P course", shortname: "H5P" },
      {
        step: "addModule",
        module: "h5pactivity",
        course: "H5P",
        section: 1,
        name: "H5P activity",
        timecreated: 1748476800,
        files: [
          {
            filearea: "package",
            itemid: 0,
            filename: "e2e.h5p",
            data: { base64: buildH5pPackage() },
          },
        ],
      },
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

  const content = findMoodleFrame(page)
    .frameLocator("iframe.h5p-player")
    .frameLocator("iframe.h5p-iframe");
  await expect(content.locator("#e2e-text")).toHaveText("H5P content rendered");
  await expect
    .poll(() =>
      content.locator("#e2e-image").evaluate((image) => image.naturalWidth),
    )
    .toBe(1);

  await findMoodleFrame(page)
    .getByRole("link", { name: "Edit H5P content" })
    .click();
  await expect(
    findMoodleFrame(page)
      .frameLocator("iframe.h5p-editor-iframe")
      .getByText("E2E text field"),
  ).toBeVisible();
});
