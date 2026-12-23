import { expect, test } from "./fixtures.mjs";
import {
  buildBlueprintParam,
  findMoodleFrame,
  specTimeoutMs,
  waitForPlaygroundReady,
  waitForShellReady,
} from "./helpers.mjs";

test.describe.configure({ timeout: specTimeoutMs });

// Reports which driver serves the site and, with ?note=, writes a row through
// Moodle's own API so a reload can be asked for it again.
const STATUS = `<?php
define('NO_MOODLE_COOKIES', true);
require(__DIR__ . '/config.php');
$note = optional_param('note', '', PARAM_ALPHANUMEXT);
if ($note !== '') {
    set_config('playground_dialect_note', $note);
}
echo json_encode([
  'family' => $DB->get_dbfamily(),
  'driver' => get_class($DB),
  'dbname' => $CFG->dbname,
  'note' => get_config('core', 'playground_dialect_note'),
  'courses' => array_values($DB->get_fieldset_select('course', 'shortname', 'id <> ?', [SITEID])),
  'enrolled' => $DB->count_records_sql(
      "SELECT COUNT(DISTINCT ue.userid) FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid"),
  'tables' => count($DB->get_tables(false)),
  'upgrade' => moodle_needs_upgrading(),
]);`;

async function readStatus(page, query = "") {
  try {
    return await findMoodleFrame(page)?.evaluate(async (search) => {
      const base = location.pathname.match(/^.*\/playground\/[^/]+\/[^/]+/)[0];
      const response = await fetch(`${base}/dbstatus.php${search}`, {
        cache: "no-store",
      });
      return response.json();
    }, query);
  } catch {
    return null; // The frame is navigating.
  }
}

const url = (moodle, webRoot, db) =>
  `/?moodle=${moodle}${db ? `&db=${db}` : ""}&blueprint=${buildBlueprintParam({
    landingPage: "/my/",
    steps: [
      { step: "installMoodle", options: { siteName: "Dialect E2E" } },
      { step: "login", username: "admin" },
      {
        step: "createUser",
        username: "dialectstudent",
        password: "Student1234!",
        firstname: "Dialect",
        lastname: "Student",
        email: "dialect@example.com",
      },
      {
        step: "createCourse",
        fullname: "Dialect course",
        shortname: "DIALECT",
      },
      {
        step: "enrolUser",
        username: "dialectstudent",
        course: "DIALECT",
        role: "student",
      },
      { step: "writeFile", path: `${webRoot}/dbstatus.php`, data: STATUS },
    ],
  })}`;

for (const [moodle, webRoot] of [
  ["4.5", "/www/moodle"],
  ["5.3", "/www/moodle/public"],
]) {
  // See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
  test(`Moodle ${moodle} runs on the MySQL dialect with ?db=mysql, keeps its data on reload and starts clean when the dialect changes`, async ({
    page,
  }) => {
    await page.goto(url(moodle, webRoot, "mysql"), {
      waitUntil: "domcontentloaded",
    });
    await waitForPlaygroundReady(page);

    const status = await readStatus(page, "?note=kept-on-reload");
    expect(status).toMatchObject({
      family: "mysql",
      driver: "mysqli_sqlite_moodle_database",
      note: "kept-on-reload",
      courses: ["DIALECT"],
      enrolled: 1,
      upgrade: false,
    });
    expect(status.dbname).toMatch(/_mysql$/);
    expect(status.tables).toBeGreaterThan(400);

    // A page that reads through the driver renders for the logged-in admin.
    const frame = findMoodleFrame(page);
    await frame.goto(
      new URL("course/index.php", `${frame.url().split("/my/")[0]}/`).href,
    );
    await expect(
      findMoodleFrame(page).getByRole("link", { name: "Dialect course" }),
    ).toBeVisible();

    await page.waitForTimeout(2_000); // Debounced journal flush.
    await page.reload({ waitUntil: "domcontentloaded" });
    await waitForShellReady(page);
    await expect
      .poll(async () => (await readStatus(page))?.note, {
        timeout: 60_000,
        intervals: [2_000],
      })
      .toBe("kept-on-reload");
    expect(await readStatus(page)).toMatchObject({
      family: "mysql",
      courses: ["DIALECT"],
      enrolled: 1,
    });

    // The same blueprint on the default dialect is another site: clean boot.
    await page.goto(url(moodle, webRoot, null), {
      waitUntil: "domcontentloaded",
    });
    await waitForPlaygroundReady(page);
    const regular = await readStatus(page);
    expect(regular).toMatchObject({
      family: "sqlite",
      note: false,
      courses: ["DIALECT"],
      enrolled: 1,
    });
    expect(regular.dbname).not.toMatch(/_mysql$/);
  });
}
