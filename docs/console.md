# Console

The **Console** button of the toolbar (or Ctrl + backtick) opens a console below
the site. It runs commands against the site of the tab, with two tools:

- [moosh 2](https://github.com/tmuras/moosh/tree/2.x), in Moodle 5.2 or newer.
- Official scripts of Moodle's `admin/cli`, in all versions.

```text
course:list
course:create physics --fullname="Physics 101" --run
user:create ana --firstname=Ana --run
cache:purge
admin/cli/cfg.php --name=release
admin/cli/scheduled_task.php --list
```

- **Most commands of moosh that change something need `--run`.** Without it, they
  only tell what they would do.
- `help` shows the scripts, `list` shows all the commands of moosh, and
  `help course:create` shows the arguments of one. The first word `moosh` or `php`
  is optional.
- Enter runs the line. Tab completes the suggestion. The arrows move through the
  suggestions, or through the history if there are none. Escape closes the
  suggestions.
- Ctrl + backtick works when the focus is outside the page of the site.
- When a command that changes the site ends with code 0, the page of the site is
  reloaded, unless another page or a form is already waiting for its turn.
- There is no shell. Quotes and the backslash work, but `|`, `;`, `>` and `$()`
  are plain text. Put class names in quotes:
  `task:run '\core\task\cache_cleanup_task'`.
- The history and the output are only in memory. A reload clears them.

## Limits

- Only the commands that were tried on the Playground run. For the others, the
  console says why they do not. These are commands that:
    - start other programs, such as `sql:dump` or `archive:dump`
    - send or save files, such as `course:backup`
    - change the code of Moodle, such as `plugin:install`; use a
      [blueprint](blueprints/index.md) for that
    - show access keys, such as `user:login`
    - do not work with SQLite, such as `context:rebuild`, `override:create` and
      `admin/cli/check_database_schema.php`
- Nothing can answer a question. A script that asks for a value reads an empty
  line: pass the value as an option.
- A command that runs cannot be stopped, and the pages of the site wait for it.
- `course:copy` only queues the copy. Run `admin/cli/adhoc_task.php --execute` to
  make it. Until then, Moodle does not let you delete that course.
- `admin/cli/checks.php` ends with code 2 when it finds a problem, and a
  Playground always has some, such as a cron that never ran.

## How it works

| Part | File |
|---|---|
| Interface | `src/shell/cli-console.js`, `src/styles/console.css` |
| Allowed commands, and how a line is read | `src/shared/console-commands.js` |
| Queue, download of moosh and result | `runConsoleCommand()` in `php-worker.js` |
| PHP that starts a command | `src/runtime/console-scripts.js` |
| Build of moosh | `scripts/build-moosh-bundle.mjs` |

The shell sends `run-command` with an ID to the PHP worker, through `remote.html`.
The worker checks the command against the allowlist, waits for its turn in the
request queue, and runs it in the PHP of the site. It answers with
`command-result`. See [ADR-0057](architecture/adr/ADR-0057-moosh-console.md).

moosh is a separate file of about 0.4 MB. The browser downloads it when you open
the console on Moodle 5.2 or newer, not when Moodle starts. `make build-moosh`
builds it, and `make bundle` too if Composer is installed.

### Update moosh

1. Change `MOOSH_COMMIT` in `src/shared/console-commands.js` and run
   `make build-moosh`.
2. Look for new commands in `list`. A new command does not run until it is in
   `READ_COMMANDS`, `RUN_COMMANDS` or `WRITE_COMMANDS`. Run it once on the oldest
   and the newest supported Moodle before you add it.
