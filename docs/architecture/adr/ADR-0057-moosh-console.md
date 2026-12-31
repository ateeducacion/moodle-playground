---
id: ADR-0057
title: "Run moosh 2 and admin/cli scripts from a console, in the runtime of the site"
status: Proposed
date: 2026-12-31
deciders: [erseco]
reviewers: []
related:
  issues: [469]
  prs: [503]
  sdds: []
  adrs: [ADR-0024, ADR-0027, ADR-0043]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.6"
---

# ADR-0057: Run moosh 2 and admin/cli scripts from a console, in the runtime of the site

## Status

Proposed.

## Context

Issue #469 asks for a way to run command line tools on the site of the
Playground. PHP-WASM cannot start processes, so there is no terminal. The sibling
playgrounds of Omeka S, Nextcloud and FacturaScripts have a console that runs the
command line tool of each application with `php.run()`.

Moodle has no single tool. It has the scripts of `admin/cli`, and the community
tool moosh. The branch `2.x` of moosh is a rewrite on Symfony Console that
supports Moodle 5.2 and newer.

## Problem

Which commands can run in the browser, and where: in the PHP runtime of the site,
in a second one, or behind an emulated `proc_open()`?

## Decision drivers

- The result must be visible in the open site at once, and be saved with it.
- Moodle must not take longer to start for visits that never use the console.
- A command must not break the site, or do something that a reload loses.
- No fork to maintain.

## Options considered

### Option 1: The runtime of the site, in the request queue

The command reads and writes the same files and database as the pages. Pages wait
while it runs.

### Option 2: A second PHP instance

Pages would not wait. But it needs a copy of Moodle and the database, or a file
system shared by two instances. SQLite has no file locks between them, and mobile
browsers do not have the memory (ADR-0024).

### Option 3: `sandboxedSpawnHandlerFactory` of WordPress Playground

It answers `proc_open("php …")` with another PHP instance. That solves a different
problem: PHP code that starts PHP. It has no list of allowed commands, and it
needs option 2.

### Option 4: Classic moosh (branch `master`) for older versions

It has a different syntax and runs external programs in many commands. The scripts
of `admin/cli` cover the basics in those versions.

## Evidence

Measured on 2026-12-31 with Chromium on a Mac, with Moodle 5.3.2 and 5.2.6
(PHP 8.3) and moosh at `79cefd84dd06`.

- moosh runs without changes. It needs three options: `--moodle-path`,
  `--no-user-check` (PHP has no POSIX functions here) and `--no-interaction`.
- The asset is 413 KB: 734 files, without the development dependencies. The first
  command, with the download from a local server, takes about as long as the next
  ones: 0.15 to 0.35 s for most.
- Every allowed command ran at least once on 5.3 with exit code 0, except
  `question:delete` on a real question and `questioncategory:delete`, which Moodle
  refused for a default category. A selection ran on 5.2. The scripts ran on all
  supported versions, and moosh also ran on `main` and with `?db=mysql`.
- `override:create` saves the override of a quiz and then fails with "Unsupported
  database family: sqlite", in `quiz_update_open_attempts()` of Moodle.
- `context:rebuild` fails with "Unsupported database family: sqlite".
  `check_database_schema.php` reports the length of every `id` column.
  `data:check` reports files that the bundle leaves out on purpose.
- `php.run()` marks the OPcache file cache as dirty (ADR-0043). The page after each
  command then took 500 to 550 ms, against 145 to 220 ms. With OPcache off for the
  command and the cache kept, that page took 170 to 270 ms, and the command took
  the same time.
- `moosh list --raw` gives the names and descriptions. The JSON format gives
  917 KB.

## Decision

We will run commands in the PHP runtime of the site, in the request queue.

- The worker has an allowlist. moosh commands and scripts that are not in it do
  not run, and the console gives a reason.
- moosh is pinned to a commit of `2.x` and built from upstream, without a fork. It
  is a separate asset, downloaded with the first use of the console.
- moosh runs on Moodle 5.2 and newer. The scripts of `admin/cli` run on all
  versions.
- A command runs with OPcache off, and does not discard the file cache of the
  pages. Its bytecode never reaches that cache, which is what ADR-0043 protects.
- Arguments reach PHP as data. There is no shell.
- Commands and their output are never logged, sent to Sentry or saved.

## Consequences

### Positive

- The console shows the state of the open site, and the journal saves what it
  changes.
- The core bundle and the start of Moodle do not change.

### Negative

- Pages wait while a command runs, and a command cannot be stopped.
- A new command of moosh needs a manual check before it runs here.

### Neutral

- A command counts as a PHP execution for the restart guard of crash recovery.
- The console code is similar to that of the sibling playgrounds. A shared library
  can be evaluated now that four projects have one.

## Risks

- moosh 2 is young, and the branch changes. The pin and the allowlist contain it.
- A command that uses too much memory crashes PHP. The worker then restarts it and
  restores the site, as after a crash in a page (ADR-0027).

## Validation

- `tests/shared/console-commands.test.js`, `tests/runtime/console-scripts.test.js`,
  `tests/runtime/php-worker-console.test.js`, `tests/shell/cli-console.test.js`
- `tests/runtime/opcache-cli-cache.test.js` for the file cache
- `tests/e2e/console.spec.mjs` runs both tools in a real browser

Review this decision if moosh publishes stable packages, or if PHP-WASM gets
processes that share a file system.

## Follow-up work

- Commands that save a file, such as `course:backup`, need a way to download it.

## References

- Issue [#469](https://github.com/ateeducacion/moodle-playground/issues/469)
- [moosh 2.x](https://github.com/tmuras/moosh/tree/2.x)
- [ADR-0043](ADR-0043-discard-opcache-file-cache-after-cli.md)
- Consoles of [Nextcloud](https://github.com/ateeducacion/nextcloud-playground/pull/198),
  [Omeka S](https://github.com/ateeducacion/omeka-s-playground/pull/323) and
  [FacturaScripts](https://github.com/erseco/facturascripts-playground/pull/263)
