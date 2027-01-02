# Moodle Playground

[![CI](https://github.com/ateeducacion/moodle-playground/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/ateeducacion/moodle-playground/actions/workflows/ci.yml?query=branch%3Amain)
[![Coverage](https://codecov.io/gh/ateeducacion/moodle-playground/graph/badge.svg)](https://codecov.io/gh/ateeducacion/moodle-playground)

> Run a full Moodle site in the browser — no server required.

<p align="center">
  <a href="https://moodle-playground.pages.dev/" target="_blank" rel="noopener noreferrer">
    <img src="assets/playground-preview-button.svg" alt="Try on Moodle Playground" width="224">
  </a>
</p>

[Live demo](https://moodle-playground.com/) · [Documentation](https://moodle-playground.com/docs/) · [Blueprints](https://moodle-playground.com/docs/blueprints/reference/)

<p align="center">
  <a href="https://moodle-playground.com/">
    <img src=".github/screenshot.png" alt="Moodle Playground with the side panel open" width="800">
  </a>
</p>

Moodle Playground runs [Moodle™](https://moodle.org) entirely in the browser using WebAssembly, powered by [WordPress Playground](https://github.com/WordPress/wordpress-playground)'s `@php-wasm/web` runtime. New instances start from a pre-built SQLite snapshot. Mutable data is journaled to IndexedDB per scope and can survive reloads; closing a tab does not guarantee deletion. Runtime code edits outside declared blueprint files are still volatile. Moodle executes locally, while runtime assets and blueprint resources are downloaded as needed.

## Getting Started

### Try it online

Open the [live demo](https://moodle-playground.com/) — no install needed.

### Run it locally

```bash
git clone https://github.com/ateeducacion/moodle-playground.git
cd moodle-playground
make up
```

Then open <http://localhost:8080>.

`make up` builds every supported Moodle version, so the first run is slow. For a
single version, see [Run it locally](docs/local-development.md).

The playground boots Moodle 5.3 LTS on PHP 8.3 by default. Pick another version
with `?moodle=5.0&php=8.3` (for example) or the version picker.

### Prerequisites

- Node.js 24+
- npm
- Python 3 for Moodle patch/build helpers and docs
- PHP 8.3 with `pdo_sqlite` (to build Moodle bundles, and for `make up-local`)
- Composer (to build Moodle 5.1+ bundles)
- Git

## How It Works

```text
index.html          Shell UI (toolbar, address bar, log panel)
  └─ remote.html    Runtime host — registers the Service Worker
       ├─ sw.js     Intercepts requests → routes to PHP worker
       └─ php-worker.js
            └─ @php-wasm/web (WebAssembly, PHP 8.1–8.5)
                 ├─ Moodle core in writable MEMFS  (streamed from tar.zst)
                 └─ SQLite + moodledata in MEMFS    (/persist journaled to IndexedDB)
```

1. The shell boots a scoped runtime host inside an iframe.
2. The Service Worker intercepts all requests under `/playground/<scope>/<runtime>/…`.
3. The PHP worker streams the Moodle tar.zst bundle into writable MEMFS and restores persisted state or loads a pre-built install snapshot.
4. Moodle runs against a MEMFS-backed SQLite file; changes under `/persist` are journaled to IndexedDB, excluding derived caches.
5. If the PHP runtime crashes (WASM OOM / file descriptor exhaustion), the worker snapshots the DB and user files, boots a fresh runtime, and restores state automatically.

**Default credentials:** username `admin`, password `password`.

### Disposable by design

Moodle runs in memory, and changes are journaled to IndexedDB so that a reload in the same tab keeps them. A new tab starts a new site. Closing a tab leaves its site behind: there is no supported way back to it, but its data may stay in the browser until you clear the site data. The playground is meant for exploration, demos, and testing, not for storing data.

### Scheduled tasks

Moodle's scheduled and ad hoc tasks do not run by default. Add `?cron=1` to the URL, or `"runtime": { "cron": true }` to a blueprint, to run them while the tab is visible and idle. See [Basic usage](docs/usage.md#run-scheduled-tasks-cron).

### Console

The **Console** button runs [moosh 2](https://github.com/tmuras/moosh/tree/2.x) commands (Moodle 5.2 or newer) and official `admin/cli` scripts (all versions) against the open site. See [Console](docs/console.md).

## Blueprints

Blueprints are step-based JSON (or [YAML](docs/blueprints/index.md#yaml)) files that configure and provision a playground instance at boot. Inspired by [WordPress Playground Blueprints](https://wordpress.github.io/wordpress-playground/), they use Moodle-native naming and semantics.

```json
{
  "landingPage": "/course/view.php?id=2",
  "steps": [
    { "step": "installMoodle", "options": { "siteName": "My Moodle" } },
    { "step": "login", "username": "admin" },
    { "step": "installMoodlePlugin", "url": "https://github.com/moodlehq/moodle-block_participants/archive/refs/heads/master.zip" },
    { "step": "createCourse", "fullname": "Physics 101", "shortname": "PHYS101" },
    { "step": "addModule", "module": "label", "course": "PHYS101", "name": "Welcome", "intro": "<p>Hello World!</p>" }
  ]
}
```

A default blueprint is bundled at [`assets/blueprints/default.blueprint.json`](assets/blueprints/default.blueprint.json). Override it by:

- Passing `?blueprint=<inline-json-or-base64>` or `?blueprint-url=<url>` in the URL
- Importing a `.json`, `.yaml` or Moodle `.feature` file from the **Blueprint** tab of the side panel, or editing the blueprint there

Blueprints can provision:

- Site title, locale, timezone, and admin credentials (`installMoodle`)
- User sessions (`login`)
- Additional users (`createUser`, `createUsers`)
- Course categories (`createCategory`, `createCategories`)
- Courses and sections (`createCourse`, `createCourses`, `createSection`)
- Enrolments (`enrolUser`, `enrolUsers`)
- Course modules (`addModule` — label, assign, folder, etc.)
- Plugins and themes from ZIP URLs (`installMoodlePlugin`, `installTheme`)
- Moodle config values (`setConfig`, `setConfigs`)
- Filesystem operations (`writeFile`, `mkdir`, `unzip`, etc.)
- Arbitrary PHP code (`runPhpCode`, `runPhpScript`)

Use `constants` for `{{PLACEHOLDER}}` substitution and `resources` for named file references.

See the [Blueprint reference](docs/blueprints/reference.md) for the full format, all step types, and examples. A sample blueprint is at [`blueprint-sample.json`](blueprint-sample.json).

Schema: [`assets/blueprints/blueprint-schema.json`](assets/blueprints/blueprint-schema.json).

See the [development docs](docs/maintainers/contributing.md) and [`AGENTS.md`](AGENTS.md) for the full command reference.

## Sibling Docker runtime: alpine-moodle

Moodle Playground focuses on browser-based, ephemeral Moodle instances for demos, QA, and shareable test scenarios.

For Docker-based development, CI, plugin development, and persistent integration testing, the sibling project [`alpine-moodle`](https://github.com/erseco/alpine-moodle) can apply a compatible subset of Moodle Playground `blueprint.json` files during container startup.

This means a plugin or course demo can keep a single declarative `blueprint.json` and run it either:

- in Moodle Playground for fast browser validation and sharing, or
- in alpine-moodle for a real Docker-based Moodle environment.

See [`docs/blueprints/runtime.md`](docs/blueprints/runtime.md) for compatibility notes and a portable, Docker-compatible example.

## Contributing

Contributions are welcome. See the [development docs](docs/maintainers/contributing.md) to get started.

## License

See [LICENSE](LICENSE).

## Trademark

"Moodle™" and the Moodle logo are trademarks or registered trademarks of
[Moodle Pty Ltd](https://moodle.com/) and its associated entities, used here for
identification and descriptive purposes only.

Moodle Playground is an independent, community-maintained open-source project built by
[Área de Tecnología Educativa (ATE)](https://www3.gobiernodecanarias.org/medusa/ecoescuela/ate/).
It is **not** affiliated with, endorsed by, sponsored by, or approved by Moodle Pty Ltd or
Moodle HQ. It runs the open-source Moodle™ software in the browser for demonstration,
testing, and educational purposes.

See Moodle's [trademark guidelines](https://moodle.com/trademarks/) for details.
