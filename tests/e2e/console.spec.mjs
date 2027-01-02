import { expect, test } from "./fixtures.mjs";
import {
  findMoodleFrame,
  readyTimeoutMs,
  specTimeoutMs,
  waitForMoodleContent,
} from "./helpers.mjs";

test.describe.configure({ timeout: specTimeoutMs });

async function openConsole(page) {
  // The buttons work once the shell has started, not when they are painted.
  await expect(page.locator("#runtime-id-value")).not.toHaveText("-");
  await page.locator("#console-toggle-button").click();
  await expect(page.locator("#console-input")).toBeEnabled({
    timeout: readyTimeoutMs,
  });
}

// Type a command and return the locator of its finished result.
async function run(page, command) {
  const count = await page.locator(".console__entry").count();
  await page.locator("#console-input").fill(command);
  await page.locator("#console-input").press("Enter");
  const entry = page.locator(".console__entry").nth(count);
  await expect(entry.locator(".console__status")).not.toHaveText("running…", {
    timeout: 60_000,
  });
  return entry;
}

test("runs moosh and admin/cli against the open site and keeps the changes", async ({
  page,
}) => {
  await page.goto("/", { waitUntil: "domcontentloaded" });
  await openConsole(page);

  // The arguments reach moosh as they were typed.
  // biome-ignore lint/suspicious/noTemplateCurlyInString: PHP must not read it.
  const name = "Physics $x {${print(1)}} 'c'";
  const command = `course:create phys --fullname="${name}"`;
  await expect(await run(page, command)).toContainText("Dry run");
  const created = await run(page, `moosh ${command} --run`);
  await expect(created.locator(".console__status")).toContainText("exit 0");
  await expect(created).toContainText("The page above was reloaded.");
  await expect((await run(page, "course:list")).locator("pre")).toContainText(
    name,
  );

  const script = "php admin/cli/cfg.php --name=console_test";
  await run(page, `${script} --set='a $b'`);
  await expect((await run(page, script)).locator("pre")).toHaveText("a $b");
  await expect(await run(page, "plugin:install mod_x --run")).toContainText(
    "not run",
  );
  // A script that asks for a value fails instead of waiting for it.
  await expect(await run(page, "admin/cli/reset_password.php")).toHaveClass(
    /is-error/,
  );
  await waitForMoodleContent(() => findMoodleFrame(page), ["#page"]);

  // Wait past the debounced journal flush, as the other persistence tests do.
  await page.waitForTimeout(2500);
  await page.reload({ waitUntil: "commit" });
  await openConsole(page);
  // Commands and output live in memory only.
  await expect(page.locator(".console__entry")).toHaveCount(0);
  await expect((await run(page, "course:list")).locator("pre")).toContainText(
    name,
  );
});

test("suggests the commands and works next to the side panel", async ({
  page,
}) => {
  await page.setViewportSize({ width: 1280, height: 500 });
  await page.goto("/", { waitUntil: "domcontentloaded" });
  await openConsole(page);
  await page.locator("#console-input").pressSequentially("sql:d");
  const suggestion = page.locator(".console__suggestion").first();
  await expect(suggestion).toContainText("not available here");
  await page.locator("#console-input").fill("");

  const height = async (selector) =>
    (await page.locator(selector).boundingBox()).height;
  expect(await height("#site-frame")).toBeGreaterThan(150);
  await page.locator("#console-expand").click();
  expect(await height("#site-frame")).toBeGreaterThan(100);
  await expect(page.locator("#console-input")).toBeInViewport();

  // On phones the console covers everything below the toolbar.
  await page.setViewportSize({ width: 390, height: 844 });
  const console = await page.locator("#console").boundingBox();
  expect([console.x, console.width]).toEqual([0, 390]);
  expect(console.y + console.height).toBe(844);
  await page.locator("#panel-toggle-button").click();
  await expect(page.locator("#console")).toBeHidden();
  await expect(page.locator("#side-panel")).toBeVisible();
});
