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

async function readStatus(page, query = "") {
  try {
    return await findMoodleFrame(page)?.evaluate(async (search) => {
      const base = location.pathname.match(/^.*\/playground\/[^/]+\/[^/]+/)[0];
      const response = await fetch(`${base}/cronstatus.php${search}`, {
        cache: "no-store",
      });
      return response.json();
    }, query);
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

// Replaces a core ad hoc task with `body` and queues it as the only due task.
// Every page is loaded as a student.
const taskUrl = (body) =>
  `/?moodle=4.5&cron=1&blueprint=${buildBlueprintParam({
    landingPage: "/user/preferences.php",
    steps: [
      { step: "installMoodle", options: { siteName: "Cron E2E" } },
      {
        step: "createUser",
        username: "student1",
        password: "Student1!",
        email: "student1@example.com",
      },
      {
        step: "writeFile",
        path: "/www/moodle/lib/classes/task/refresh_mod_calendar_events_task.php",
        data: `<?php
namespace core\\task;
class refresh_mod_calendar_events_task extends adhoc_task {
    public function execute() { ${body} }
}`,
      },
      {
        step: "writeFile",
        path: "/www/moodle/cronstatus.php",
        data: `<?php
require(__DIR__ . '/config.php');
$task = $DB->get_record('task_adhoc', ['classname' => '\\\\core\\\\task\\\\refresh_mod_calendar_events_task'], 'attemptsavailable, faildelay, timestarted');
echo json_encode([
  'user' => $USER->username,
  'sesskey' => sesskey(),
  'exec' => json_decode(get_config('core', 'e2e_exec') ?: 'null'),
  'page' => empty($_GET['exec']) ? null : exec('ls /', $out, $code) . $code,
  'task' => $task,
]);`,
      },
      {
        step: "runPhpCode",
        code: `
define('CLI_SCRIPT', true);
require('/www/moodle/config.php');
$DB->execute("UPDATE {task_scheduled} SET nextruntime = ?", [time() + DAYSECS]);
$DB->delete_records('task_adhoc');
\\core\\task\\manager::queue_adhoc_task(new \\core\\task\\refresh_mod_calendar_events_task());
`,
      },
      { step: "login", username: "student1" },
    ],
  })}`;

const workerLog = (page) =>
  page.evaluate(() => document.querySelector("#log-panel")?.textContent || "");

test("a task that starts processes gets an error instead of blocking the site", async ({
  page,
}) => {
  await page.goto(
    taskUrl(`
      exec('ls /', $out, $exec);
      system('ls /', $system);
      $shell = shell_exec('ls /');
      $popen = popen('ls /', 'r');
      $popenclose = is_resource($popen) ? pclose($popen) : null;
      $pipes = [];
      $proc = proc_open('ls /', [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
      $stderr = is_resource($proc) ? stream_get_contents($pipes[2]) : null;
      $procclose = is_resource($proc) ? proc_close($proc) : null;
      set_config('e2e_exec', json_encode(compact('exec', 'system', 'shell', 'stderr', 'procclose')));
    `),
    { waitUntil: "domcontentloaded" },
  );
  await waitForPlaygroundReady(page);
  // php-wasm turns the 127 into 1 for exec() and system().
  await expect
    .poll(async () => (await readStatus(page))?.exec, {
      timeout: 60_000,
      intervals: [4_000],
    })
    .toMatchObject({ exec: 1, system: 1, procclose: 127 });
  // A page is protected as well.
  expect((await readStatus(page, "?exec=1")).page).toMatch(/^[1-9]/);
});

test("a task that overflows the stack restarts PHP and keeps the user's session", async ({
  page,
}) => {
  await page.goto(
    // Freeing a long chain of nested objects recurses once per object.
    taskUrl(`
      $node = null;
      for ($i = 0; $i < 400000; $i++) {
          $next = new \\stdClass();
          $next->next = $node;
          $node = $next;
      }
      unset($next);
      $node = null;
    `),
    { waitUntil: "domcontentloaded" },
  );
  await waitForPlaygroundReady(page);
  const before = await readStatus(page);
  expect(before.user).toBe("student1");
  await expect
    .poll(() => workerLog(page), { timeout: 90_000 })
    .toContain("Cron stopped until the playground is reloaded");
  const after = await readStatus(page);
  expect(after).toMatchObject({ user: "student1", sesskey: before.sesskey });
  expect(after.task.timestarted).not.toBeNull();
  expect(findMoodleFrame(page).url()).toContain("/user/preferences.php");

  // The next cron run postpones the task and uses up one attempt.
  await page.waitForTimeout(2_000); // Debounced journal flush.
  await page.reload({ waitUntil: "domcontentloaded" });
  await waitForShellReady(page);
  await expect
    .poll(async () => (await readStatus(page))?.task, {
      timeout: 60_000,
      intervals: [4_000],
    })
    .toMatchObject({
      attemptsavailable: before.task.attemptsavailable - 1,
      faildelay: 60,
      timestarted: null,
    });
});
