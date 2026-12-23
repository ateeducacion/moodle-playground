# URL parameters

Append query parameters to the main app URL to pick a Moodle/PHP version, load a
blueprint, or turn on debugging. For example:

```text
https://moodle-playground.com/?moodle=4.5&php=8.3
```

For everyday workflows, see [Basic usage](usage.md). To build your own setups, see
[Blueprints](blueprints/index.md).

## Reference

| Parameter | Example | What it does |
|-----------|---------|--------------|
| `moodle` | `?moodle=4.4` or `?moodle=MOODLE_500_STABLE` | Selects the Moodle version or branch to boot. |
| `php` | `?php=8.3` | Selects the PHP version. Must be compatible with the Moodle branch, otherwise it falls back to a supported version. |
| `blueprint` | `?blueprint=<inline>` | Loads an inline blueprint. Accepts raw JSON, base64, gzip+base64url, or a `data:` URL. Highest precedence. |
| `blueprint-url` | `?blueprint-url=/assets/blueprints/examples/minimal.blueprint.json` | Fetches a blueprint from a relative or absolute URL: JSON, [YAML](blueprints/index.md#yaml), or a Moodle [`.feature` scenario](tracker-scenarios.md#gherkin-scenarios). |
| `blueprint-scenario` | `?blueprint-url=repro.feature&blueprint-scenario=2` | With a `.feature` URL, picks the scenario to provision, by name or 1-based number. Not needed when the feature has one scenario or one tagged `@moodle-playground`. |
| `debug` | `?debug=true` | Enables verbose runtime tracing and logs (any truthy value). |
| `profile` | `?profile=runtime-selection` | Profiles one or more subsystems (comma-separated list). Advanced. |
| `addonProxyUrl` | `?addonProxyUrl=https://proxy.example/` | Proxy base URL for browser-side plugin/theme ZIP downloads (works around CORS). |
| `phpCorsProxyUrl` | `?phpCorsProxyUrl=https://proxy.example/` | Proxy base URL for outbound PHP networking fallback (works around CORS). |
| `opcache` | `?opcache=0` | OPcache's file cache is **on by default** (`"opcache": true` in `playground.config.json`, ADR-0046); `?opcache=0` turns it off and `?opcache=1` forces it on. On PHP 8.3/8.4 it starts by reporting a whitelisted SAPI name (`uwsgi`) to PHP; warm navigation is 2–3.5× faster in Chromium, Firefox and WebKit, with no higher peak browser memory (issue #353). While the cache is live, PHP `memory_limit` is 512M (ADR-0044). PHP 8.5 runs the cache regardless. The info panel's "OPcache file cache" checkbox writes the same parameter and reloads without resetting (ADR-0040). See ADR-0039. |
| `cron` | `?cron=1` | Runs Moodle's scheduled and ad hoc tasks in the browser. **Off by default.** Tasks run one at a time, only while the tab is visible and no page is loading; progress appears in the log panel as `[cron]`. A long task delays the next page until it finishes. Overrides the blueprint's `runtime.cron`. See ADR-0054. |
| `db` | `?db=mysql` | **Experimental.** Runs Moodle on its own MySQL driver and SQL generator; the data still lives in the SQLite file, so persistence does not change. The default (`sqlite`, or no parameter) is the patched SQLite driver. Changing the value starts a clean site, like loading another blueprint. Named locks are always granted, text comparison is case-insensitive for ASCII only and `VARCHAR` lengths are not enforced. See ADR-0056. |
| `repo` / `owner` / `branch` (alias `ref`) | `?repo=org/plugin&branch=feature-x` | Sets the `{{REPO}}`, `{{OWNER}}`, and `{{BRANCH}}`/`{{REF}}` constants for the loaded blueprint. Use with `blueprint-url` to target a PR branch without hardcoding it. |

## Blueprint source precedence

When more than one source could provide a blueprint, the app picks the first match in
this order:

```text
blueprint  >  blueprint-url  >  saved session  >  project default  >  built-in minimal
```

!!! note "Internal parameters"
    `scope`, `runtime`, `path`, `clean`, and `reload` are internal plumbing set by the
    app itself (between the shell, the remote iframe, and the service worker). Do not set
    them by hand. To start fresh, use the **Reset Playground** button in the shell rather
    than a URL parameter.

## Examples

Boot a specific Moodle and PHP version:

```text
https://moodle-playground.com/?moodle=4.5&php=8.3
```

Load a blueprint by URL:

```text
https://moodle-playground.com/?blueprint-url=/assets/blueprints/examples/course-with-content.blueprint.json
```

Load an inline blueprint (raw JSON, URL-encoded):

```text
https://moodle-playground.com/?blueprint=%7B%22steps%22%3A%5B%7B%22step%22%3A%22installMoodle%22%7D%5D%7D
```

!!! tip
    Inline blueprints can also be base64 or gzip+base64url encoded, which keeps long URLs
    shorter. See [Blueprints](blueprints/index.md) for how to author and encode them.
