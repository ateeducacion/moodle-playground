import assert from "node:assert/strict";
import { beforeEach, describe, it } from "node:test";
import {
  buildCronSlicePhp,
  createCronScheduler,
  isCronEnabled,
  parseCronSlice,
} from "../../src/runtime/cron-scheduler.js";

describe("isCronEnabled", () => {
  it("is off by default and lets the URL override the blueprint", () => {
    assert.equal(isCronEnabled(null, null), false);
    assert.equal(isCronEnabled(null, { runtime: { cron: true } }), true);
    assert.equal(isCronEnabled("0", { runtime: { cron: true } }), false);
    assert.equal(isCronEnabled("false", { runtime: { cron: true } }), false);
    assert.equal(isCronEnabled("1", { runtime: { cron: false } }), true);
    assert.equal(isCronEnabled("", { runtime: {} }), false);
  });
});

describe("parseCronSlice", () => {
  it("reads the marker even after debug output, and rejects anything else", () => {
    assert.deepEqual(parseCronSlice('notice\n[playground-cron]{"task":"a"}'), {
      task: "a",
    });
    assert.equal(parseCronSlice("Fatal error"), null);
    assert.equal(parseCronSlice("[playground-cron]{broken"), null);
  });
});

describe("buildCronSlicePhp", () => {
  it("runs one task through Moodle's own task manager", () => {
    const php = buildCronSlicePhp();
    assert.match(php, /define\('CLI_SCRIPT', true\)/);
    assert.match(php, /get_next_scheduled_task/);
    assert.match(php, /get_next_adhoc_task/);
    assert.match(php, /moodle_needs_upgrading/);
    assert.match(php, /cron_enabled/);
    assert.match(
      php,
      /delete_records\('task_adhoc', \['classname' => '\\\\core\\\\task\\\\build_installed_themes_task'\]\)/,
    );
  });
});

describe("createCronScheduler", () => {
  let timers;
  let idle;
  let results;
  let slices;
  let reports;
  let scheduler;

  const make = (options = {}) =>
    createCronScheduler({
      isIdle: () => idle,
      runSlice: async (slice) => {
        slices.push(slice);
        const next = results.shift() ?? { task: null };
        if (next instanceof Error) throw next;
        return next;
      },
      report: (level, message) => reports.push([level, message]),
      setTimer: (fn, ms) => {
        timers.push({ fn, ms });
        return timers.at(-1);
      },
      clearTimer: (timer) => {
        timers = timers.filter((t) => t !== timer);
      },
      ...options,
    });
  const fire = async () => {
    const timer = timers.shift();
    await timer.fn();
    return timer.ms;
  };

  beforeEach(() => {
    timers = [];
    idle = true;
    results = [];
    slices = [];
    reports = [];
    scheduler = make();
  });

  it("runs one task per slice, yields between them and then waits a minute", async () => {
    results = [{ task: "a" }, { task: "b" }, { task: null }];
    scheduler.start();
    await fire();
    assert.equal(slices.length, 1);
    assert.ok(timers[0].ms < 1000);
    await fire();
    await fire();
    assert.deepEqual(slices, [
      { first: true },
      { first: false },
      { first: false },
    ]);
    assert.equal(timers.length, 1);
    assert.equal(timers[0].ms, 60_000);
    assert.match(reports.at(-1)[1], /2 task/);
    await fire();
    assert.deepEqual(slices.at(-1), { first: true });
  });

  it("does nothing while a request is pending and resumes the same pass", async () => {
    results = [{ task: "a" }, { task: null }];
    scheduler.start();
    await fire();
    idle = false;
    await fire();
    await fire();
    assert.equal(slices.length, 1);
    idle = true;
    await fire();
    assert.deepEqual(slices.at(-1), { first: false });
  });

  it("does nothing while the tab is hidden", async () => {
    scheduler.setVisible(false);
    scheduler.start();
    await fire();
    assert.equal(slices.length, 0);
    scheduler.setVisible(true);
    await fire();
    assert.equal(slices.length, 1);
  });

  it("reports a task Moodle marked as failed and keeps going", async () => {
    results = [
      { task: "a", failed: "Scheduled task failed: a,boom" },
      { task: "b" },
    ];
    scheduler.start();
    await fire();
    await fire();
    assert.equal(slices.length, 2);
    assert.ok(reports.some(([level, m]) => level === "warn" && /boom/.test(m)));
  });

  it("uses up one attempt of an ad hoc task that died with the runtime", () => {
    assert.match(
      buildCronSlicePhp(),
      /if \(!empty\(\$record->attemptsavailable\)\) \{\s+\$update\['attemptsavailable'\] = \$record->attemptsavailable - 1;/,
    );
  });

  it("reports tasks postponed because the runtime died under them", async () => {
    results = [{ task: "a", interrupted: ["\\\\core\\\\x"] }];
    scheduler.start();
    await fire();
    assert.deepEqual(reports, [
      ["warn", "Postponed after a crash: \\\\core\\\\x"],
    ]);
  });

  it("ends the pass on an error and stops after three in a row", async () => {
    results = [
      new Error("x"),
      { task: "a" },
      new Error("x"),
      new Error("x"),
      new Error("x"),
    ];
    scheduler.start();
    await fire();
    assert.equal(timers[0].ms, 60_000);
    // A slice that works resets the count.
    await fire();
    await fire();
    await fire();
    assert.equal(timers.length, 1);
    await fire();
    assert.equal(timers.length, 0);
    assert.match(reports.at(-1)[1], /stopped/i);
  });

  it("stops at once when the slice crashed the runtime", async () => {
    results = [Object.assign(new Error("crash"), { cronFatal: true })];
    scheduler.start();
    await fire();
    assert.equal(timers.length, 0);
  });

  it("caps a pass so self-requeueing tasks cannot run for ever", async () => {
    scheduler = make({ maxSlices: 2 });
    results = [{ task: "a" }, { task: "a" }, { task: "a" }];
    scheduler.start();
    await fire();
    await fire();
    assert.equal(slices.length, 2);
    assert.equal(timers[0].ms, 60_000);
  });

  it("does not reschedule when stopped during a slice", async () => {
    let finish;
    scheduler = make({
      runSlice: () =>
        new Promise((r) => {
          finish = r;
        }),
    });
    scheduler.start();
    const running = fire();
    scheduler.stop();
    finish({ task: "a" });
    await running;
    assert.equal(timers.length, 0);
  });
});
