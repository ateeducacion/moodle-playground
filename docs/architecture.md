# Architecture

Moodle Playground runs a full Moodle LMS entirely in your browser. There is no
server: PHP is compiled to WebAssembly (via WordPress Playground's
[`@php-wasm/web`](https://github.com/WordPress/wordpress-playground)), Moodle's
code lives in an in-memory filesystem, and the database is a SQLite file in that
filesystem. Changes to the site are journaled to IndexedDB so a reload keeps them.

## Layered overview

```text
index.html              Shell UI (toolbar, address bar, log panel)
  └─ remote.html        Runtime host — registers the Service Worker
       ├─ sw.js         Service Worker — intercepts and routes requests
       └─ php-worker     PHP-WASM worker (dist/php-worker.bundle.js)
            └─ @php-wasm/web   WebAssembly PHP 8.x
                 ├─ Moodle core in MEMFS   (streamed from a tar.zst bundle)
                 └─ SQLite + moodledata    (MEMFS, journaled to IndexedDB)
```

## Runtime flow

The shell boots a scoped runtime host inside an iframe. That host registers the
Service Worker, which intercepts every request under
`/playground/<scope>/<runtime>/…` and forwards it to the PHP-WASM worker. On first
boot the worker streams the Moodle tar.zst bundle into MEMFS and loads a pre-built
install snapshot instead of running the slower CLI install. On a reload it restores
the journaled database and files instead of the snapshot. From then on, each page
request is executed by PHP inside WebAssembly against the SQLite file, and the
Service Worker returns the HTML to the iframe.

## Components

- **Shell UI** (`index.html`, `src/shell/main.js`) — the outer page: toolbar,
  address bar, runtime/version selector, log panel, and blueprint editor. It hosts
  the runtime in an iframe.
- **Runtime host** (`remote.html`, `src/remote/main.js`) — registers the Service
  Worker and hosts the scoped playground iframe.
- **Service Worker** (`sw.js`) — serves the static app files, routes scoped
  `/playground/<scope>/<runtime>/…` requests to the PHP-WASM worker, and rewrites
  Moodle-generated links and redirects so they work under a subpath. It also gives
  H5P iframes a page it can control, because Chromium does not let it control an
  `about:blank` iframe
  ([ADR-0055](architecture/adr/ADR-0055-controlled-h5p-iframes.md)).
- **PHP-WASM worker** (`dist/php-worker.bundle.js`) — owns the PHP runtime for a
  scope. It boots Moodle, applies runtime patches, runs blueprint steps, and serves
  each HTTP request through `@php-wasm/web`. There is one PHP instance, so PHP
  requests run one after another.
- **Cron scheduler** (`src/runtime/cron-scheduler.js`) — optional, off by default.
  It runs Moodle's scheduled and ad hoc tasks in the same worker, one task at a
  time, while the tab is visible and no page request is waiting
  ([ADR-0054](architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md)).
- **Moodle in MEMFS** — Moodle core is extracted from a prebuilt tar.zst bundle into
  the writable in-memory filesystem at `/www/moodle`. Mutable data lives in
  `/persist/moodledata`, which is also MEMFS but is journaled to IndexedDB.
- **SQLite** — the database is a single SQLite file in MEMFS, accessed through an
  experimental PDO driver patch. SQLite's own journal stays in memory; it is
  separate from the IndexedDB journal.
- **Generated assets** (`assets/moodle/`) — the prebuilt Moodle tar.zst bundles and
  the install snapshots, produced at build time and loaded into MEMFS at boot.

## Storage model (ephemeral by design)

The running site lives in Emscripten's MEMFS (the JavaScript heap). Changes under
`/persist` (such as the database and uploaded files) are journaled to IndexedDB and
restored on reload, but only for the same blueprint source. Loading a different
blueprint, or clicking **Reset Playground**, starts fresh. Derived caches and code
under `/www` are not journaled: plugins and files declared in the blueprint are
restored, other code edits are lost
([ADR-0035](architecture/adr/ADR-0035-blueprint-reload-checkpoints.md)).

The journal belongs to a scope, which normally lasts as long as the tab. A new tab
gets a new scope and a clean site. Closing a tab does not guarantee that its journal
is deleted from the browser. Only one tab can own a scope at a time
([ADR-0041](architecture/adr/ADR-0041-exclusive-scope-ownership.md)).

The playground is for exploration, demos, and testing, not for storing real data.

!!! warning "Implications"
    - **No backups.** Treat every site as disposable.
    - **Memory-bound.** Very large courses, backups, or plugins can exhaust WASM
      memory and crash the runtime.
    - **Experimental SQLite.** The PDO SQLite driver patch is not full parity with a
      production Moodle database.

## Subpath deployments and crash recovery

The app can run from a subpath such as GitHub Pages (`/moodle-playground`); the
Service Worker keeps the URL base path consistent so Moodle's redirects and links
resolve correctly. If the PHP runtime hits a fatal WASM error (out of memory, file
descriptor exhaustion), the worker snapshots the database and user files, boots a
fresh runtime, and restores state automatically, with guards to prevent restart
loops.

## Architecture Decision Records and Software Design Documents

Durable architecture decisions are tracked as **ADRs** under
[`docs/architecture/adr/`](architecture/adr/README.md).

Significant technical designs and design-gated proposals are tracked as **SDDs**
under [`docs/architecture/sdd/`](architecture/sdd/README.md).

ADRs and SDDs complement each other: an SDD describes the design and
implementation plan for a change, while an ADR records a specific decision and
its rationale. When an SDD contains a durable decision, that decision should
link to an existing ADR or propose a new one.

- [Architecture Decision Records](architecture/adr/README.md) — policy and
  [index](architecture/adr/records.md)
- [Software Design Documents](architecture/sdd/README.md) — policy and
  [index](architecture/sdd/records.md)

## Going deeper

This page is the practical overview. For the patch layout, SQLite driver details,
and the build pipeline, see the maintainers' documentation:

- [Maintainers > Contributing](maintainers/contributing.md)
- [Maintainers > Internal notes](maintainers/internal-notes.md)
