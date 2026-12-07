import { expect, test } from "./fixtures.mjs";
import {
  findMoodleFrame,
  specTimeoutMs,
  waitForPlaygroundReady,
} from "./helpers.mjs";

test.describe.configure({ timeout: specTimeoutMs });

// Moodle 4.5 saves user preferences through r.php. Its Slim request factory
// calls getallheaders(), which php-wasm's SAPI does not provide, and 4.5 never
// loads the polyfill it bundles (mistyped path in core\component). Every save
// exited 255 with nothing on stdout, stderr or error_log (#405).
test("Moodle 4.5 saves a user preference through the REST router", async ({
  page,
}) => {
  await page.goto("/?moodle=4.5", { waitUntil: "domcontentloaded" });
  await waitForPlaygroundReady(page);
  const frame = findMoodleFrame(page);
  await frame.waitForFunction(() => typeof window.require === "function");

  const saved = await frame.evaluate(
    () =>
      new Promise((resolve) => {
        window.require(["core_user/repository"], (repository) => {
          repository
            .setUserPreference("drawer-open-block", true)
            .then(resolve, (error) => resolve({ rejected: String(error) }));
        });
      }),
  );

  expect(saved).toEqual({ "drawer-open-block": "1" });
});
