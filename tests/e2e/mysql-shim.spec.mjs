import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { expect, test } from "./fixtures.mjs";
import {
  buildBlueprintParam,
  getMoodleFrame,
  navigateWithinPlayground,
  specTimeoutMs,
  waitForPlaygroundReady,
} from "./helpers.mjs";

// Which library answers in `?db=mysql`, and what Moodle gets from it. The
// bundle has the npm package @erseco/mysql-sqlite-bridge. To try a version of it
// before its release:
//
//   MYSQL_SQLITE_BRIDGE_DIR=<checkout> make bundle
//   MYSQL_SQLITE_BRIDGE_DIR=<checkout> npx playwright test tests/e2e/mysql-shim.spec.mjs
//
// See docs/architecture/adr/ADR-0056-mysql-dialect-on-sqlite.md.
test.describe.configure({ timeout: specTimeoutMs });

const read = (path) =>
  readFileSync(fileURLToPath(new URL(path, import.meta.url)), "utf8");
const lock = JSON.parse(read("../../package-lock.json"));
const expectedVersion = process.env.MYSQL_SQLITE_BRIDGE_DIR
  ? "local"
  : lock.packages["node_modules/@erseco/mysql-sqlite-bridge"].version;
const WEB_ROOT = "/www/moodle/public";

const STUDENTS = [
  ["zoido", "Andrés", "Zoido"],
  ["nunez", "María", "Núñez"],
  ["avila", "Ñandú", "Ávila"],
  ["munoz", "José Ángel", "Muñoz Peña"],
  ["garcia", "Ana", "García"],
];

async function boot(page, mode) {
  const blueprint = buildBlueprintParam({
    landingPage: "/my/",
    steps: [
      { step: "installMoodle", options: { siteName: "Shim E2E" } },
      { step: "login", username: "admin" },
      {
        step: "createUsers",
        users: STUDENTS.map(([username, firstname, lastname]) => ({
          username,
          firstname,
          lastname,
          password: "Student1234!",
          email: `${username}@example.com`,
        })),
      },
      { step: "createCourse", fullname: "Álgebra", shortname: "SHIM" },
      {
        step: "enrolUsers",
        enrolments: STUDENTS.map(([username]) => ({
          username,
          course: "SHIM",
          role: "student",
        })),
      },
      {
        step: "writeFile",
        path: `${WEB_ROOT}/shimprobe.php`,
        data: read("./mysql-shim-probe.php"),
      },
    ],
  });
  await page.goto(`/?moodle=5.3&${mode}blueprint=${blueprint}`, {
    waitUntil: "domcontentloaded",
  });
  await waitForPlaygroundReady(page);
}

// From inside remote.html, which the Service Worker controls, so that the request
// reaches the PHP worker like any other of the site. The Moodle frame inside it
// may still be navigating, and this one is not.
async function probe(page, params = {}) {
  const frame = page.frame({ url: /remote\.html/u });
  const text = await frame.evaluate(async (query) => {
    const site = document.querySelector("#remote-frame").src;
    const base = new URL(site).pathname.match(
      /^.*\/playground\/[^/]+\/[^/]+/,
    )[0];
    const response = await fetch(`${base}/shimprobe.php?${query}`, {
      cache: "no-store",
    });
    return response.text();
  }, new URLSearchParams(params).toString());
  return JSON.parse(text);
}

const ENROLLED =
  "SELECT COUNT(DISTINCT ue.userid) FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid";

// Ask for the pending writes, and wait until they are stored.
async function storeNow(page) {
  const log = page.locator("#log-panel");
  const stored = async () =>
    (await log.textContent()).split("Persistence journal flushed").length;
  const before = await stored();
  await page
    .locator("#site-frame")
    .evaluate((frame) =>
      frame.contentWindow.postMessage(
        { kind: "flush-persistence" },
        location.origin,
      ),
    );
  await expect.poll(stored).toBeGreaterThan(before);
}

test("Moodle's connection runs on the library that the bundle was built with", async ({
  page,
}) => {
  await boot(page, "db=mysql&");
  const { driver, library, answers } = await probe(page, {
    sql: JSON.stringify([ENROLLED]),
  });
  expect(driver).toBe("mysqli_sqlite_moodle_database");
  expect(library.file).toBe(`${WEB_ROOT}/lib/dml/mysql_shim/src/Engine.php`);
  expect(library.source).toEqual({
    package: "@erseco/mysql-sqlite-bridge",
    version: expectedVersion,
    sha256: library.sha256,
  });
  expect(library.statements).toBeGreaterThan(0);
  expect(answers).toEqual([[[STUDENTS.length]]]);
});

test("the default database mode does not use the library", async ({ page }) => {
  await boot(page, "");
  const { driver, library, answers } = await probe(page, {
    sql: JSON.stringify([ENROLLED]),
  });
  expect(driver).toBe("sqlite3_pdo_moodle_database");
  expect(library).toBeNull();
  expect(answers).toEqual([[[STUDENTS.length]]]);
});

test.describe("what the library answers", () => {
  test("statements give what MySQL 8.4 gives", async ({ page }) => {
    await boot(page, "db=mysql&");
    const columns = ["id", "name", "price", "ratio"];
    const names = [["Álbum"], ["beta"], ["ñandú"], ["zebra"]];
    const cases = [
      // assignments, from left to right
      ["UPDATE {shim_probe} SET price = 7, ratio = price WHERE id = 1", true],
      ["SELECT ratio FROM {shim_probe} WHERE id = 1", [[7]]],
      ["UPDATE {shim_probe} SET price = 2.5, ratio = 2.5 WHERE id = 1", true],
      // DECIMAL rounds a tie away from zero, and DOUBLE to the even number
      [
        "SELECT id, ROUND(price) AS a, ROUND(ratio) AS b FROM {shim_probe} WHERE id < 4 ORDER BY id",
        [
          [1, 3, 2],
          [2, 4, 4],
          [3, 5, 4],
        ],
      ],
      ["SELECT 5.5 % 2 AS n", [[1.5]]],
      [
        "SELECT @@innodb_ft_min_token_size, @@innodb_ft_enable_stopword",
        [[3, 1]],
      ],
      // PHP writes small numbers with an exponent
      ["UPDATE {shim_probe} SET price = 4.0E-6 WHERE id = 4", true],
      ["SELECT price FROM {shim_probe} WHERE id = 4", [[0]]],
      // texts, without minding the case or the accents
      ["SELECT name FROM {shim_probe} WHERE name LIKE '%ALBUM%'", [["Álbum"]]],
      [
        "SELECT name FROM {shim_probe} WHERE name BETWEEN 'a' AND 'b'",
        [["Álbum"]],
      ],
      ["SELECT name FROM {shim_probe} ORDER BY name", names],
      [
        "SELECT a.name FROM {shim_probe} a JOIN {shim_probe} b ON b.id = a.id ORDER BY name",
        names,
      ],
      [
        "SELECT DATE_FORMAT('2024-01-02', '%Y') AS v UNION SELECT 'año'",
        [[2024], ["año"]],
      ],
      // error numbers, and no id overwritten through SQLite's own name for it
      ["UPDATE {shim_probe} SET rowid = 9 WHERE id = 1", { error: 1054 }],
      ["SELECT 1 AS a UNION SELECT 1, 2", { error: 1222 }],
      ["SELECT (SELECT 1, 2) AS a", { error: 1241 }],
      ["SELECT id FROM {shim_probe} ORDER BY id", [[1], [2], [3], [4]]],
    ];
    const { answers } = await probe(page, {
      do: "table",
      sql: JSON.stringify(cases.map(([sql]) => sql)),
    });
    // The columns that Moodle sees, before and after the table changes.
    expect(answers.shift()).toEqual([columns, [...columns, "extra"]]);
    // Each statement next to its answer, so that a failure names it.
    expect(cases.map(([sql], i) => [sql, answers[i]])).toEqual(cases);
  });

  test("grades are stored, added up, sorted, found without accents and kept", async ({
    page,
  }) => {
    await boot(page, "db=mysql&");
    // Grade of each item, and the total of the course out of 20.
    const grades = {
      avila: [7.125, 10],
      garcia: [9.99999, 0],
      munoz: [5, 6.33333],
      nunez: [10, 10],
      zoido: [0, 0.00001],
    };
    const expected = Object.entries(grades).map(([username, [a, b]]) => [
      username,
      a,
      b,
      Number((a + b).toFixed(5)),
    ]);
    const stored = JSON.stringify([
      `SELECT u.username, MAX(CASE WHEN i.itemname = 'Oral' THEN g.finalgrade END) AS oral,
              MAX(CASE WHEN i.itemname = 'Escrito' THEN g.finalgrade END) AS escrito,
              MAX(CASE WHEN i.itemtype = 'course' THEN g.finalgrade END) AS total
         FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid JOIN {user} u ON u.id = g.userid
     GROUP BY u.username ORDER BY u.username`,
    ]);
    expect(
      (
        await probe(page, {
          do: "grade",
          grades: JSON.stringify(grades),
          sql: stored,
        })
      ).answers,
    ).toEqual([expected]);

    const report = async (search, students) => {
      await navigateWithinPlayground(
        page,
        `/grade/report/grader/index.php?id=2&gpr_search=${encodeURIComponent(search)}`,
      );
      const rows = getMoodleFrame(page).locator("tr.userrow");
      // The initials of the picture come before the name.
      await expect(rows.locator("a.username")).toHaveText(
        students.map((name) => new RegExp(`${name}$`, "u")),
      );
      return rows;
    };
    const all = [
      "Ñandú Ávila",
      "Ana García",
      "José Ángel Muñoz Peña",
      "María Núñez",
      "Andrés Zoido",
    ];
    const rows = await report("", all);
    await expect(rows.locator("td.course")).toHaveText([
      /17\.13/,
      /10\.00/,
      /11\.33/,
      /20\.00/,
      /0\.00/,
    ]);
    await report("nunez", ["María Núñez"]);
    await report("MUÑOZ", ["José Ángel Muñoz Peña"]);

    await storeNow(page);
    await page.reload({ waitUntil: "domcontentloaded" });
    await waitForPlaygroundReady(page);
    expect((await probe(page, { sql: stored })).answers).toEqual([expected]);
    await report("", all);
  });
});
