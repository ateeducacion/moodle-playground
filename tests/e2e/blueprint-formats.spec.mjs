import { expect, test } from "./fixtures.mjs";
import {
  getMoodleFrame,
  specTimeoutMs,
  waitForPlaygroundReady,
} from "./helpers.mjs";

test.describe.configure({ timeout: specTimeoutMs });

// #433: a YAML blueprint loaded by URL provisions exactly like its JSON form.
test("a YAML ?blueprint-url= provisions the course it describes", async ({
  page,
}) => {
  await page.goto(
    "/?blueprint-url=assets/blueprints/examples/yaml-course.blueprint.yaml",
    { waitUntil: "domcontentloaded" },
  );
  await waitForPlaygroundReady(page);
  const moodle = getMoodleFrame(page);
  await expect(moodle.locator("body")).toContainText("YAML course");
  await expect(moodle.locator("body")).toContainText("YAML forum");
});

// The shell is not bundled: YAML support is fetched on demand from
// dist/blueprint-formats.js. Make sure that URL resolves in the served site.
test("the shell loads YAML support on demand", async ({ page }) => {
  await page.goto("/", { waitUntil: "domcontentloaded" });
  const parsed = await page.evaluate(async () => {
    const { parseBlueprintSource } = await import("./src/blueprint/source.js");
    return parseBlueprintSource(
      "steps:\n  - step: login\n    username: admin\n",
    );
  });
  expect(parsed).toEqual({
    format: "yaml",
    blueprint: { steps: [{ step: "login", username: "admin" }] },
  });
});
