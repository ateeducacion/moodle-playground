# Basic usage

This page explains how to drive the hosted app at
[moodle-playground.com](https://moodle-playground.com) from the browser: the
toolbar, the side panel, loading blueprints, and resetting state.

If you just want the fastest path to a running site, see
[Quick start](getting-started.md). To run the app on your own machine, see
[Run it locally](local-development.md).

## Open the playground

1. Go to [https://moodle-playground.com](https://moodle-playground.com)
   (mirrors: `https://moodle-playground.pages.dev/` and
   `https://ateeducacion.github.io/moodle-playground/`).
2. Wait for the first boot. PHP runs as WebAssembly and loads a prebuilt Moodle
   site into memory, so the first load takes a few seconds. Boot progress is
   shown in the **Logs** tab.
3. The app is ready when the **address bar** becomes editable. By default you
   land logged in as the site administrator on the site home page.

!!! note "Default credentials"
    Username `admin`, password `password`. A blueprint can override these via an
    `installMoodle` step — see [Blueprints](blueprints/index.md).

## The toolbar

The top bar is a minimal browser chrome for the Moodle site running inside the
iframe:

- **Back** (arrow) — go back to the previous Moodle page.
- **Refresh** (↻) — reload the current Moodle page.
- **Home** (house icon) — go to the site root (`/`).
- **Address bar** — the URL *inside* Moodle. Type a path and press Enter to
  navigate. For example:

    ```text
    /admin/index.php
    /course/management.php
    /user/preferences.php
    ```

- **Console** — run moosh commands and Moodle scripts against the site. See
  [Console](console.md).
- **Docs** — opens these docs in a new tab.
- **GitHub** — opens the project repository in a new tab.
- **Toggle sidebar** (panel icon, far right) — show or hide the side panel.

!!! tip
    The address bar takes paths relative to the Moodle site, not full URLs.
    Internal runtime routing (scope, runtime, service worker) is handled for you;
    see [URL parameters](url-parameters.md) for the parameters on the *app* URL.

## The side panel

Click the **Toggle sidebar** button to open the panel. It has four tabs.

### Info — choose Moodle and PHP versions

The **Info** tab holds the runtime configuration:

- **Moodle version** — pick a built branch (4.4, 4.5, 5.0, 5.1, 5.2, 5.3 LTS default, or
  `main`).
- **PHP version** — pick a PHP version compatible with the selected branch
  (8.1–8.5; the list updates automatically, default 8.3).
- **OPcache file cache** — on by default. It keeps compiled PHP code and makes
  navigation faster. Turn it off only to rule it out when debugging.
- **Apply & Reset** — appears after you change a version. Applying is
  destructive: it boots a fresh, clean install on the new versions. If you only
  change OPcache, the button reads **Apply & Reload** and your data is kept.
- **Runtime ID** — a copyable identifier for the active runtime.
- **Moodle release** — the exact Moodle release that is running.
- **Playground build** — a copyable [Build ID](local-development.md#the-build-id).
  Include it when you report a problem.
- **Reset Playground** — see [Reset the playground](#reset-the-playground).

!!! warning
    Switching the Moodle or PHP version reinstalls from scratch. All current
    courses, users, and data are lost.

You can also set versions from the app URL without opening the panel:

```text
https://moodle-playground.com/?moodle=4.4&php=8.3
```

See [URL parameters](url-parameters.md) for the full list.

### Logs — runtime log

The **Logs** tab streams boot and runtime messages, including blueprint step
progress and errors. Use **Copy** to grab the full log or **Clear** to empty it.
For more verbose tracing, open the app with `?debug=true`:

```text
https://moodle-playground.com/?debug=true
```

### PHP — diagnostics

The **PHP** tab captures the running runtime's `phpinfo()` output (PHP
version, loaded extensions, limits). Use **Refresh** to re-capture it.

### Blueprint — edit, run, import, export

The **Blueprint** tab is an editor with the active blueprint as JSON. You can edit
it, or paste a JSON, [YAML](blueprints/index.md#yaml) or
[Gherkin](tracker-scenarios.md#gherkin-scenarios) blueprint over it. The status
line below the editor shows whether it is valid.

- **Run** — boot a fresh site with the blueprint in the editor. The current site
  is lost.
- **Export** — download the blueprint in the editor as
  `moodle-playground.blueprint.json`.
- **Import** — load a blueprint file from your computer (see below).
- **Copy** — copy the blueprint to the clipboard.

## Load a blueprint

A blueprint is a JSON or YAML file that provisions the site at boot (courses, users,
plugins, and more). See [Blueprints](blueprints/index.md) for the format.

=== "From a file"

    1. Open the **Blueprint** tab in the side panel.
    2. Click **Import** and choose a `.json`, `.yaml` or Moodle `.feature` file.

    The app reloads with the blueprint applied to a fresh runtime.

=== "From a URL"

    Pass `blueprint-url` on the app URL (relative or absolute):

    ```text
    https://moodle-playground.com/?blueprint-url=/assets/blueprints/examples/minimal.blueprint.json
    ```

=== "Inline"

    Pass the blueprint directly with `blueprint` (raw JSON, base64, or a
    `data:` URL). Inline blueprints take the highest precedence:

    ```text
    https://moodle-playground.com/?blueprint=%7B%22steps%22%3A%5B%7B%22step%22%3A%22installMoodle%22%7D%5D%7D
    ```

Ready-made examples live under
`assets/blueprints/examples/` — see the
[Blueprint examples](blueprints/examples.md).

## Reset the playground

Click **Reset Playground** in the **Info** tab to discard the current site and
boot a clean install of the active configuration. Unless a blueprint was supplied
via `?blueprint=` or `?blueprint-url=`, reset also clears any imported blueprint
so you start from the default.

!!! note
    Reset is the supported way to recover a stuck or broken session. Do not add
    `?clean=1` to the app URL — that is an internal parameter the shell manages
    itself.

## Run scheduled tasks (cron)

Moodle's scheduled and ad hoc tasks do not run by default. To run them, add
`cron=1` to the app URL:

```text
https://moodle-playground.com/?cron=1
```

A blueprint can ask for the same with `"runtime": { "cron": true }`. The URL
parameter wins, so `?cron=0` turns it off.

- Tasks start a few seconds after Moodle is ready, and again a minute after each
  pass ends.
- They run one at a time, only while the tab is visible and no page is loading.
- Progress and failed tasks appear in the **Logs** tab as `[cron]`.
- A long task delays the next page until it finishes.
- If a task crashes PHP, the runtime restarts, you stay on your page, and cron
  stops until you reload.

Moodle blocks `/admin/cron.php` in the browser by default, so opening that page is
not an alternative. Details are in
[ADR-0054](architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md).

## Ephemeral state

Moodle runs in memory, and its database and files are also saved to the browser's
IndexedDB. Keep this model in mind:

- **Within a tab**, your data survives a page reload — but only for the
  **same blueprint source**. Loading a different blueprint, or clicking **Reset
  Playground**, starts fresh.
- **Each tab has its own site** (the session scope lives in `sessionStorage`).
  Opening the app in a new tab starts clean.
- **A closed tab is not a backup.** There is no supported way back to its site, but
  its data may stay in IndexedDB until you clear the browser's site data.
- **Editing Moodle's code is not saved.** Changes to PHP files under `/www` are lost
  on reload, except the plugins and files that the blueprint declares.

Your Moodle site is never uploaded to a server. The browser does make some requests:

- It downloads the runtime, plugins, language packs and blueprint files, some of
  them through a proxy.
- When something fails, it sends an error report to the project's Sentry. The report
  contains the error text, the page URL (including an inline blueprint), the path of
  the Moodle page that failed, and the browser, PHP and Moodle versions. It can also
  include the last 2000 characters of the PHP error log, which may quote data from
  your site.

Local and self-hosted copies send these reports too. To turn them off, remove
`sentry.dsn` from `playground.config.json`.

Do not put real passwords or personal data in a blueprint or in the site.

## Limitations & troubleshooting

- **Ephemeral by design** — do not rely on the data after the tab closes. Keep a
  blueprint if you want to reproduce a setup later. **Export** saves the blueprint,
  not the changes you made in Moodle.
- **Browser support** — Chromium-based browsers work best. Plugins, themes, course
  backups and language packs also download in Firefox and Safari, but PHP requests
  that send data to an external service can fail there.
- **H5P** — Moodle's own H5P activities work. Activities of the third-party `mod_hvp`
  plugin may stay empty in Chromium
  ([known issue](KNOWN-ISSUES.md#7-mod_hvp-activities-may-stay-empty-in-chromium)).
- **Memory-bound** — very large courses, backups, or plugins can exhaust WASM
  memory and crash the runtime. Prefer smaller fixtures.
- **Experimental SQLite driver** — the database runs on an experimental SQLite
  PDO patch, so behavior is not a full production-parity Moodle.

If a boot gets stuck or a page misbehaves:

1. Open the **Logs** tab (and reload with `?debug=true`) to read what failed.
2. Click **Reset Playground** to force a clean boot.
3. Try a Chromium-based browser if network-dependent steps fail.

For how the pieces fit together, see [Architecture](architecture.md).
