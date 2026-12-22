/**
 * Runs Moodle's scheduled and ad hoc tasks inside the PHP worker.
 *
 * There is a single PHP instance, so a cron run blocks every page request. Each
 * slice therefore runs ONE task and goes back through the request queue, and no
 * slice starts while a request is waiting or the tab is hidden.
 * See docs/architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md
 *
 * @module cron-scheduler
 */

export const CRON_SCRIPT_NAME = "__playground_cron.php";
const MARKER = "[playground-cron]";

const INTERVAL_MS = 60_000;
const START_DELAY_MS = 5_000;
const SLICE_GAP_MS = 50;
const BUSY_RETRY_MS = 1_000;
const MAX_SLICES = 250;
const MAX_CONSECUTIVE_ERRORS = 3;

/** `?cron=` wins over the blueprint's `runtime.cron`; off by default. */
export function isCronEnabled(param, blueprint) {
  if (param !== null && param !== undefined && param !== "") {
    return !["0", "false", "off", "no"].includes(String(param).toLowerCase());
  }
  return blueprint?.runtime?.cron === true;
}

/**
 * PHP for one slice. It is served through php.request(), not php.run(): a CLI
 * run discards the OPcache file cache (ADR-0043), which would slow down the next
 * page after every pass. admin/cron.php is not an option because `cronclionly`
 * is on by default, so this script emulates CLI the same way that one does.
 */
export function buildCronSlicePhp() {
  return `<?php
define('CLI_SCRIPT', true);
define('WEB_CRON_EMULATED_CLI', 'defined');
define('NO_OUTPUT_BUFFERING', true);
require(__DIR__ . '/config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/clilib.php');

$result = ['task' => null];
if (!moodle_needs_upgrading() && get_config('core', 'cron_enabled') !== '0') {
    raise_memory_limit(MEMORY_EXTRA);
    \\core\\cron::setup_user();
    if (!empty($_GET['first'])) {
        $laststart = get_config('tool_task', 'lastcronstart');
        set_config('lastcronstart', time(), 'tool_task');
        if ($laststart) {
            set_config('lastcroninterval', max(1, time() - $laststart), 'tool_task');
        }
    }
    // Nothing else runs in parallel here, so a task still marked as started died
    // with the runtime, before Moodle could record the failure. Postpone it the way
    // Moodle does, or it would be picked first again and block every other task.
    foreach (['task_scheduled', 'task_adhoc'] as $table) {
        foreach ($DB->get_records_select($table, 'timestarted IS NOT NULL') as $record) {
            $delay = min(DAYSECS, max(MINSECS, 2 * (int) $record->faildelay));
            $update = [
                'id' => $record->id,
                'faildelay' => $delay,
                'nextruntime' => time() + $delay,
                'timestarted' => null,
                'hostname' => null,
                'pid' => null,
            ];
            // Only ad hoc tasks have it. At 0 Moodle does not run the task again.
            if (!empty($record->attemptsavailable)) {
                $update['attemptsavailable'] = $record->attemptsavailable - 1;
            }
            $DB->update_record($table, (object) $update);
            $result['interrupted'][] = $record->classname;
        }
    }
    // Moodle queues this after every plugin install. It compiles the CSS of every
    // theme in one go, which blocks the only PHP instance for close to a minute.
    // It only warms a cache: a theme is compiled on first use anyway.
    $DB->delete_records('task_adhoc', ['classname' => '\\\\core\\\\task\\\\build_installed_themes_task']);
    ob_start();
    if ($task = \\core\\task\\manager::get_next_scheduled_task(time())) {
        $result['task'] = get_class($task);
        \\core\\cron::run_inner_scheduled_task($task);
    } else if ($task = \\core\\task\\manager::get_next_adhoc_task(time())) {
        $result['task'] = get_class($task);
        \\core\\cron::run_inner_adhoc_task($task);
    }
    $log = ob_get_clean();
    if (preg_match('/^.*(?:Scheduled|Adhoc) task failed:.*$/m', $log, $match)) {
        $result['failed'] = $match[0];
    }
}
echo '${MARKER}' . json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
`;
}

/** The slice result, or null when PHP stopped before printing it. */
export function parseCronSlice(text) {
  const index = text.lastIndexOf(MARKER);
  if (index === -1) return null;
  try {
    return JSON.parse(text.slice(index + MARKER.length));
  } catch {
    return null;
  }
}

/**
 * @param {object} options
 * @param {() => boolean} options.isIdle No page request is running or waiting.
 * @param {(slice: {first: boolean}) => Promise<{task: string|null, failed?: string}>} options.runSlice
 *   Runs one task through the request queue. An error with `cronFatal` set means
 *   the runtime crashed: cron stops, so the same task cannot crash it again.
 * @param {(level: "info"|"warn", message: string) => void} options.report
 */
export function createCronScheduler({
  isIdle,
  runSlice,
  report,
  maxSlices = MAX_SLICES,
  setTimer = (fn, ms) => setTimeout(fn, ms),
  clearTimer = (timer) => clearTimeout(timer),
}) {
  let timer = null;
  let running = false;
  let visible = true;
  let slicesInPass = 0;
  let consecutiveErrors = 0;

  function schedule(ms) {
    if (running) timer = setTimer(tick, ms);
  }

  function endPass() {
    if (slicesInPass > 0) report("info", `Ran ${slicesInPass} task(s).`);
    slicesInPass = 0;
    schedule(INTERVAL_MS);
  }

  function stop() {
    running = false;
    clearTimer(timer);
  }

  async function tick() {
    if (!visible || !isIdle()) {
      schedule(BUSY_RETRY_MS);
      return;
    }
    let result;
    try {
      result = await runSlice({ first: slicesInPass === 0 });
    } catch (error) {
      if (!running) return;
      consecutiveErrors += 1;
      report("warn", `Cron run failed: ${error?.message || error}`);
      if (error?.cronFatal || consecutiveErrors >= MAX_CONSECUTIVE_ERRORS) {
        stop();
        report("warn", "Cron stopped until the playground is reloaded.");
        return;
      }
      endPass();
      return;
    }
    if (!running) return;
    consecutiveErrors = 0;
    if (result.failed) report("warn", result.failed);
    if (result.interrupted) {
      report(
        "warn",
        `Postponed after a crash: ${result.interrupted.join(", ")}`,
      );
    }
    if (!result.task) {
      endPass();
      return;
    }
    slicesInPass += 1;
    if (slicesInPass >= maxSlices) {
      endPass();
      return;
    }
    schedule(SLICE_GAP_MS);
  }

  return {
    start() {
      running = true;
      schedule(START_DELAY_MS);
    },
    stop,
    setVisible(value) {
      visible = value;
    },
  };
}
