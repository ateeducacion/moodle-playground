---
id: ADR-0054
title: "Run Moodle cron in the PHP worker, one task per queue slot"
status: Proposed
date: 2026-12-22
deciders: [erseco]
reviewers: []
related:
  issues: [465]
  prs: [470]
  sdds: []
  adrs: [ADR-0027, ADR-0043]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.6"
---

# ADR-0054: Run Moodle cron in the PHP worker, one task per queue slot

## Status

Proposed.

## Context

Nothing ran Moodle's scheduled or ad hoc tasks in the playground. There is one
PHP instance, and `php-worker.js` serialises every PHP request through
`requestQueue`, so anything cron does delays page loads.

WordPress Playground has the same constraint. It relied on WordPress's own
`wp-cron` and disabled it in
[wordpress-playground#3325](https://github.com/WordPress/wordpress-playground/pull/3325)
because runs of up to 30 seconds blocked every other request.

## Problem

Run due tasks without making navigation feel slow and without weakening crash
recovery.

## Decision drivers

- A page request must never wait for a whole cron run.
- Moodle's own task locking, scheduling and failure handling must be kept.
- It must work on every supported branch without patching core.

## Options considered

### Option 1: Call `\core\cron::run_main_process()`

It is Moodle's own entry point, but it runs every due task in one PHP request. A
new site has more than 80 overdue tasks, which took 5–7 seconds in total.

### Option 2: Run cron in a second PHP instance

It would not block pages, but two instances would write to the same SQLite file,
use more memory, and complicate persistence and crash recovery.

### Option 3: One task per queue slot

A small script asks `\core\task\manager` for the next due task, runs it, and
returns. The worker queues the next slice only when no page request is waiting.

## Evidence

One task per request, measured on 2026-12-22 on a developer laptop, with four
browsers running at the same time and the published bundles:

| Browser | Moodle | Requests | Total | Median | p95 | Max |
|---------|--------|----------|-------|--------|-----|-----|
| Chromium | 4.5 | 86 | 4.8 s | 40 ms | 94 ms | 734 ms |
| Chromium | 5.3 | 96 | 6.3 s | 34 ms | 365 ms | 691 ms |
| Firefox | 4.5 | 86 | 5.0 s | 44 ms | 113 ms | 675 ms |
| Firefox | 5.3 | 96 | 6.6 s | 35 ms | 225 ms | 813 ms |

- The slowest task was always `tool_langimport\task\update_langpacks_task`,
  which uses the network. No task failed.
  These figures cover a new site without extra plugins.
- `/admin/cron.php` answers "internet access to this page has been disabled"
  because `cronclionly` is on by default.
- `php.run()` marks the OPcache file cache as dirty (ADR-0043), so using it for
  cron would discard compiled pages after every pass. `php.request()` does not.
- The task manager methods used are public in Moodle 4.4, 4.5 and 5.3.

Safari was not measured.

## Decision

We will use option 3, in `src/runtime/cron-scheduler.js`:

- Each slice runs one task through `requestQueue`, using `php.request()` on a
  script the worker writes to the web root.
- A slice starts only when Moodle is ready, the tab is visible, and no page
  request has run for one second.
- A pass runs due scheduled tasks, then ad hoc tasks, up to 250 tasks. The next
  pass starts a minute later.
- A failed slice is logged, never shown as an error page, and ends the pass.
  Three in a row stop cron until reload. Tasks that Moodle marks as failed are
  logged and follow Moodle's own retry delay.
- A fatal WASM error uses the existing crash recovery and stops cron at once, so
  the same task cannot crash the runtime again. The user stays on their page.
- A task still marked as started when a slice begins died with the runtime.
  Moodle could not record that failure, so the slice postpones the task with
  Moodle's failure delay; otherwise it would be picked first every time.
- `\core\task\build_installed_themes_task` is removed from the queue instead of
  run. Moodle queues it after every plugin install, it took 48 seconds in Chromium
  on Moodle 5.3, and it only warms CSS that is compiled on first use anyway.
- Cron is off by default. `?cron=1` or `"runtime": { "cron": true }` in a
  blueprint turns it on, and the URL wins.

## Consequences

### Positive

- Scheduled and ad hoc tasks can be demonstrated and tested in the browser.
- A page waits for one task at most.

### Negative

- One long task still blocks navigation until it finishes. PHP cannot be
  interrupted in the middle of a task.
- Cron only advances while the tab is visible and idle.
- Each pass writes to the database, so it adds writes to the persistence journal.

### Neutral

- Moodle's `cron_enabled` setting is respected.

## Risks

- A plugin task that takes many seconds would freeze navigation for that long.
- Slower devices will take longer than the figures above.

## Validation

`tests/runtime/cron-scheduler.test.js`, `tests/runtime/php-worker-cron.test.js`
and `tests/e2e/cron.spec.mjs` (Moodle 4.5 and 5.3, Chromium and Firefox, with a
reload). Revisit if users report blocked navigation, or if a second PHP instance
becomes viable.

## Follow-up work

- Decide whether to turn it on by default after real use.
- Measure Safari.

## References

- Issue [#465](https://github.com/ateeducacion/moodle-playground/issues/465)
- [ADR-0027](ADR-0027-selective-crash-recovery-snapshots.md)
- [ADR-0043](ADR-0043-discard-opcache-file-cache-after-cli.md)
