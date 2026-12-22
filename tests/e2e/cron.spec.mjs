import { expect, test } from "./fixtures.mjs";
import {
  buildBlueprintParam,
  findMoodleFrame,
  specTimeoutMs,
  waitForPlaygroundReady,
  waitForShellReady,
} from "./helpers.mjs";

test.describe.configure({ timeout: specTimeoutMs });

// Leaves only one scheduled task due (messaging cleanup) and queues one ad hoc
// task, so the test does not wait for the whole overdue backlog of a new site.
// runPhpCode does not load Moodle by itself.
const PREPARE = `
define('CLI_SCRIPT', true);
require('/www/moodle/config.php');
$DB->execute("UPDATE {task_scheduled} SET nextruntime = ?, lastruntime = 0", [time() + DAYSECS]);
$DB->set_field('task_scheduled', 'nextruntime', time() - 60, ['classname' => '\\\\core\\\\task\\\\messaging_cleanup_task']);
$DB->delete_records('task_adhoc');
// A task that died with the runtime: still marked as started, and overdue.
// The long previous delay keeps a slow test run from reaching the retry.
$DB->execute("UPDATE {task_scheduled} SET nextruntime = 1, timestarted = 1, faildelay = 43200 WHERE classname = ?", ['\\\\core\\\\task\\\\file_temp_cleanup_task']);
$adhoc = new \\core\\task\\refresh_mod_calendar_events_task();
$adhoc->set_custom_data(['plugins' => ['assign']]);
\\core\\task\\manager::queue_adhoc_task($adhoc);
// Queued by every plugin install and far too slow for WASM: cron must drop it.
\\core\\task\\manager::queue_adhoc_task(new \\core\\task\\build_installed_themes_task());
`;
const STATUS = `<?php
define('NO_MOODLE_COOKIES', true);
require(__DIR__ . '/config.php');
echo json_encode([
  'scheduled' => (int) $DB->get_field('task_scheduled', 'lastruntime', ['classname' => '\\\\core\\\\task\\\\messaging_cleanup_task']),
  'adhoc' => $DB->count_records('task_adhoc'),
  'interrupted' => $DB->get_record('task_scheduled', ['classname' => '\\\\core\\\\task\\\\file_temp_cleanup_task'], 'lastruntime, faildelay, timestarted'),
]);`;

async function readStatus(page) {
  try {
    return await findMoodleFrame(page)?.evaluate(async () => {
      const base = location.pathname.match(/^.*\/playground\/[^/]+\/[^/]+/)[0];
      const response = await fetch(`${base}/cronstatus.php`, {
        cache: "no-store",
      });
      return response.json();
    });
  } catch {
    return null; // The frame is navigating.
  }
}

const url = (moodle, webRoot, cron) =>
  `/?moodle=${moodle}&cron=${cron}&blueprint=${buildBlueprintParam({
    landingPage: "/my/",
    steps: [
      { step: "installMoodle", options: { siteName: "Cron E2E" } },
      { step: "login", username: "admin" },
      { step: "runPhpCode", code: PREPARE },
      { step: "writeFile", path: `${webRoot}/cronstatus.php`, data: STATUS },
    ],
  })}`;

for (const [moodle, webRoot] of [
  ["4.5", "/www/moodle"],
  ["5.3", "/www/moodle/public"],
]) {
  test(`cron runs due scheduled and ad hoc tasks on Moodle ${moodle} and keeps the result on reload`, async ({
    page,
  }) => {
    await page.goto(url(moodle, webRoot, 1), {
      waitUntil: "domcontentloaded",
    });
    await waitForPlaygroundReady(page);
    // Poll slower than the quiet period cron waits for, or it would never run.
    await expect
      .poll(() => readStatus(page), { timeout: 60_000, intervals: [4_000] })
      .toMatchObject({ scheduled: expect.any(Number), adhoc: 0 });
    const { scheduled, interrupted } = await readStatus(page);
    expect(scheduled).toBeGreaterThan(0);
    // Postponed with a failure delay instead of being picked first again.
    expect(Number(interrupted.lastruntime)).toBe(0);
    expect(Number(interrupted.faildelay)).toBe(86_400);
    expect(interrupted.timestarted).toBeNull();

    await page.waitForTimeout(2_000); // Debounced journal flush.
    await page.reload({ waitUntil: "domcontentloaded" });
    await waitForShellReady(page);
    await expect
      .poll(async () => (await readStatus(page))?.scheduled, {
        timeout: 60_000,
        intervals: [4_000],
      })
      .toBe(scheduled);
  });
}

test("cron stays off unless it is enabled", async ({ page }) => {
  await page.goto(url("5.3", "/www/moodle/public", 0), {
    waitUntil: "domcontentloaded",
  });
  await waitForPlaygroundReady(page);
  await page.waitForTimeout(12_000);
  expect(await readStatus(page)).toMatchObject({ scheduled: 0, adhoc: 2 });
});
