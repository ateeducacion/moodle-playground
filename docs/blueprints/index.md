# Blueprints overview

A **blueprint** is a JSON (or [YAML](#yaml)) file that describes how a Moodle Playground instance should look at boot. It is a list of **steps** that run in order — install Moodle, log in, create a course, enrol a user, install a plugin, and so on. When the playground boots with a blueprint, it replays those steps so you land on a ready-to-use site instead of an empty install.

This page is the hands-on tutorial. For the full list of step types and their fields, see the [reference](reference.md). For ready-made files you can open right away, see the [examples](examples.md).

## A minimal blueprint

```json title="demo.blueprint.json"
{
  "steps": [
    { "step": "installMoodle", "options": { "siteName": "My Moodle" } },
    { "step": "login", "username": "admin" },
    { "step": "setLandingPage", "path": "/" }
  ]
}
```

That installs Moodle, logs in as the admin, and opens the site home page. Every other step builds on top of this skeleton.

!!! note "Admin credentials"
    The default admin is `admin` / `password`. Change them with the `installMoodle` step's `options` (`adminUser`, `adminPass`, `adminEmail`) — see the walkthrough below.

## Loading a blueprint

There are four ways to get a blueprint into the playground.

=== "From a URL"

    Point `blueprint-url` at a relative or absolute file:

    ```
    https://moodle-playground.com/?blueprint-url=/assets/blueprints/examples/minimal.blueprint.json
    ```

=== "Inline"

    Pass the blueprint directly with `blueprint` (raw JSON, base64, gzip+base64url, or a `data:` URL). This has the highest precedence:

    ```
    https://moodle-playground.com/?blueprint=%7B%22steps%22%3A%5B%7B%22step%22%3A%22installMoodle%22%7D%5D%7D
    ```

=== "Import in the shell"

    Use **Import** in the **Blueprint** tab of the side panel to load a `.json` or `.yaml` blueprint file — or a Moodle [`.feature` scenario](../tracker-scenarios.md#gherkin-scenarios) — from your machine, no URL needed.

=== "Bundled default"

    With no override, the playground loads `assets/blueprints/default.blueprint.json`.

The source precedence is: `blueprint` > `blueprint-url` > saved session > project default > built-in minimal. See [URL parameters](../url-parameters.md) for the full parameter list.

!!! tip "Same blueprint = same data on reload"
    Within a tab, your changes are kept on reload **for the same blueprint source**. Loading a different blueprint — or clicking **Reset Playground** — starts fresh. A new tab starts a new site, and there is no supported way back to the site of a closed tab.

## YAML

A blueprint can also be written in YAML. It is the same format — the same
fields, the same steps, the same [schema](reference.md) — only without braces,
quotes and commas:

```yaml title="demo.blueprint.yaml"
# yaml-language-server: $schema=https://moodle-playground.com/assets/blueprints/blueprint-schema.json
landingPage: /course/view.php?id=2
steps:
  - step: createCourse
    fullname: YAML course
    shortname: YAML1
  - step: createUser
    username: student1
  - step: enrolUser
    username: student1
    course: YAML1
    role: student
  - step: login
    username: admin
```

YAML works wherever a blueprint *file* is read: `?blueprint-url=`, **Import**
in the shell, and the Blueprint editor. The playground converts it to JSON
before validating and running it, so the result is exactly what the equivalent
JSON produces — and **Export** always writes JSON, which other blueprint
consumers such as [alpine-moodle](https://github.com/erseco/alpine-moodle) read
unchanged. A document that starts with `{` is always read as JSON.

### Try it

- **By URL** — put the file anywhere it can be fetched (a GitHub repository, a
  gist, your own server) and pass its raw URL:

    ```text
    https://moodle-playground.com/?blueprint-url=https://raw.githubusercontent.com/<you>/<repo>/main/demo.blueprint.yaml
    ```

    Or open the bundled example:
    [`?blueprint-url=/assets/blueprints/examples/yaml-course.blueprint.yaml`](https://moodle-playground.com/?blueprint-url=/assets/blueprints/examples/yaml-course.blueprint.yaml).

- **Import** — in the shell, **Import** a `.yaml` / `.yml` file from your
  machine. The playground restarts with it.
- **Editor** — open the Blueprint panel, paste the YAML over the JSON and press
  **Run**. The status line says `✓ Valid YAML blueprint · N steps`, or shows
  the line and column of the first problem.

Converting an existing JSON blueprint is mechanical: drop the braces and
commas, keep one key per line, and quote any value that must stay text
(`"0042"`, `"1"`, `"true"`).

To keep the two forms equivalent, a few YAML features are rejected with an
error that names the line: tags (`!!binary`, `!include`…), merge keys (`<<`),
non-string keys, numbers JSON cannot write (`.inf`, `0042`, `+1`, `0x1F`, `.5`
— quote them), duplicate keys and several documents in one file. Anchors and
aliases work, with a bounded expansion, but an alias may not point back to
its own anchor. Files over 1 MiB are rejected too (that error has no line).

!!! tip "Quote values that must stay strings"
    YAML guesses types: `value: 1` is a number and `value: true` a boolean.
    Write `value: "1"` when a step expects text, exactly as you would in JSON.

`?blueprint=` inline values stay JSON (plain, base64 or gzip+base64url); the
editor's **Run** button produces one from YAML for you.

## Top-level fields

Most blueprints only need `steps`. The other fields are optional:

```json
{
  "$schema": "./blueprint-schema.json",
  "preferredVersions": { "php": "8.3", "moodle": "5.3" },
  "runtime": { "debug": 0, "debugdisplay": 0 },
  "constants": { "ADMIN_USER": "admin" },
  "landingPage": "/",
  "steps": [ ]
}
```

| Field | Purpose |
|-------|---------|
| `steps` | The ordered list of steps to run. Required unless the blueprint uses the [declarative shorthand](#declarative-shorthand). |
| `plugins`, `config`, `categories`, `users`, `courses` | [Declarative shorthand](#declarative-shorthand), expanded into steps that run before `steps`. |
| `constants` | Map of `{{KEY}}` values substituted everywhere before steps run. |
| `runtime` | `debug` / `debugdisplay` written to the config at boot, and `cron` to run scheduled tasks in the browser. |
| `landingPage` | Path to open after boot (leading slash). |
| `preferredVersions` | Preferred `php` / `moodle` — see [Runtime and versions](runtime.md). |
| `$schema` | Informational; points at `blueprint-schema.json`. |

## Declarative shorthand

For the common site setup you can describe *what* should exist instead of
listing every step. Five top-level keys are expanded into ordinary steps
before anything runs:

```yaml
config:
  enablecompletion: true        # core setting
  assign: { maxbytes: 0 }       # plugin setting
categories:
  - Sciences
users:
  - username: teacher1
    firstname: Grace
  - student1                    # a bare string is the username
courses:
  - shortname: DECL1
    fullname: Declarative course
    category: Sciences
    enrol:
      teacher1: editingteacher
      student1: student
    activities:
      - module: forum
        name: Declarative forum
        section: 1
steps:
  - step: login
    username: teacher1
```

[Open this example](https://moodle-playground.com/?blueprint-url=/assets/blueprints/examples/declarative-course.blueprint.yaml).

| Key | Expands to | Entries |
|-----|------------|---------|
| `plugins` | one `installMoodlePlugin` each | ZIP URL, or `{url, pluginType?, pluginName?}` |
| `config` | one `setConfigs` | `name: value`; `plugin: { name: value }` for plugin settings. Booleans become `1`/`0`. |
| `categories` | `createCategories` | name, or `{name, parent?, description?}`; a parent must be listed earlier |
| `users` | `createUsers` | username, or `{username, password?, email?, firstname?, lastname?}` (same defaults as `createUser`) |
| `courses` | `createCourses`, then `enrolUsers`, then one `addModule` per activity | `{shortname, fullname?, category?, summary?, format?, numsections?, enrol?, activities?}`; `fullname` defaults to `shortname` |

Rules:

- **Fixed order.** Expansion follows dependencies — plugins, config,
  categories, users, courses, enrolments, activities — and always runs
  **before** `steps`. Explicit steps can therefore use and override anything
  the shorthand created (a later `setConfig` wins).
- **References by name.** Categories by name, courses implicitly (activities
  and `enrol` live inside their course), users by username. A course's
  `category` and a category's `parent` must be declared in `categories`, and
  `enrol` may only name users declared in `users`, or `admin` (which must not
  be declared again). To use a category that already exists in the site, such
  as `Category 1`, write an explicit `createCourse` step instead. Values with
  `{{CONSTANTS}}` are not checked, since they are only known at run time.
- **No silent fields.** An unknown field, a duplicate username, shortname or
  category name, or a wrong type is a validation error with its path
  (`courses[0].enrol: user 'ghost' is not in 'users'`). Activity entries are
  the exception: like `addModule`, extra fields go to the module record.
- **Types.** Names and texts may be written as numbers in YAML (`shortname:
  101` is the text `"101"`); `numsections` and an activity's `section` must
  be whole numbers.
- Anything else — sections, roles, cohorts, themes, files, ordering between
  operations — stays an explicit step.
- After **Run**, the editor shows the expanded steps (what actually ran);
  keep your shorthand file as the source.

### Examples

A teacher and a class of students, one course, no categories:

```yaml
users:
  - username: teacher1
    firstname: Ada
  - student1
  - student2
  - student3
courses:
  - shortname: MATH1
    fullname: Mathematics
    enrol:
      teacher1: editingteacher
      student1: student
      student2: student
      student3: student
steps:
  - step: login
    username: teacher1
```

A plugin under test with its settings, and a course that uses it:

```yaml
plugins:
  - https://github.com/bynfrancesco/moodle-mod_board/archive/refs/heads/main.zip
config:
  enablecompletion: true      # core setting
  assign:                     # plugin settings: plugin -> name: value
    maxbytes: 0
courses:
  - shortname: BOARD
    activities:
      - module: board
        name: Brainstorm
```

Shorthand and explicit steps together — the step runs after the shorthand
and can override it:

```yaml
config:
  theme: boost
steps:
  - step: setConfig
    name: theme
    value: classic        # wins: steps run after the shorthand
  - step: createSection
    course: MATH1
    name: Week 1
courses:
  - shortname: MATH1
```

The same works in JSON (`{"users": ["student1"], "courses": [...]}`), by
`?blueprint-url=`, **Import** or the editor.

## Constants ({{KEY}})

Constants let you write a value once and reuse it. Every `{{KEY}}` placeholder is replaced (deeply, across all steps) before the blueprint runs.

```json
{
  "constants": {
    "ADMIN_USER": "admin",
    "ADMIN_PASS": "password",
    "ADMIN_EMAIL": "admin@example.com"
  },
  "steps": [
    {
      "step": "installMoodle",
      "options": {
        "adminUser": "{{ADMIN_USER}}",
        "adminPass": "{{ADMIN_PASS}}",
        "adminEmail": "{{ADMIN_EMAIL}}"
      }
    },
    { "step": "login", "username": "{{ADMIN_USER}}" }
  ]
}
```

Blueprint constants merge with constants derived from URL parameters — `{{REPO}}`, `{{OWNER}}`, `{{BRANCH}}`, and `{{REF}}` — which is how PR-preview blueprints target a branch without hardcoding it. See [URL parameters](../url-parameters.md).

## Build it up step by step

The snippets below stack into one blueprint. Add them to the `steps` array in this order.

### 1. Install Moodle and log in

```json
{ "step": "installMoodle", "options": { "siteName": "My Moodle", "adminPass": "password" } },
{ "step": "login", "username": "admin" }
```

`installMoodle` is a marker — the actual install happens during boot using its `options`. `login` runs over HTTP so the landing page opens already authenticated.

### 2. Create a user

```json
{
  "step": "createUser",
  "username": "teacher1",
  "firstname": "Jane",
  "lastname": "Teacher",
  "email": "teacher1@example.com"
}
```

Only `username` is required; the password defaults to `password`.

### 3. Create a course

```json
{ "step": "createCategory", "name": "Sample Courses" },
{
  "step": "createCourse",
  "fullname": "Getting Started with Moodle",
  "shortname": "INTRO101",
  "category": "Sample Courses"
}
```

`fullname` and `shortname` are required. The `shortname` is how later steps reference the course.

### 4. Enrol the user

```json
{
  "step": "enrolUser",
  "username": "teacher1",
  "course": "INTRO101",
  "role": "editingteacher"
}
```

`role` defaults to `student`.

### 5. Add a course module

```json
{
  "step": "addModule",
  "module": "label",
  "course": "INTRO101",
  "section": 1,
  "name": "Welcome",
  "intro": "<h3>Welcome!</h3><p>Created via a blueprint.</p>"
}
```

`module` and `course` are required. Other fields depend on the activity type — `label`, `assign`, and `page` are common starters.

### 6. Install a plugin from GitHub

```json
{
  "step": "installMoodlePlugin",
  "url": "https://github.com/moodlehq/moodle-block_participants/archive/refs/heads/master.zip"
}
```

Use a **GitHub archive ZIP URL** (`/archive/refs/heads/<branch>.zip` or `/archive/refs/tags/<tag>.zip`). The plugin type and name are auto-detected from the repo name (the `moodle-TYPE_NAME` convention). To add a theme instead, use `installTheme` and activate it with `setTheme`.

!!! tip "Many more steps exist"
    Users, categories, courses, sections, roles, scales, cohorts, language packs, file operations, raw PHP, and Moodle core PR overlays all have dedicated steps. The [reference](reference.md) lists every one with its fields.

## Common errors

- **Invalid JSON.** A trailing comma or missing quote stops the whole blueprint. Validate the file (most editors flag this) before loading it.
- **Wrong step name.** An unknown `step` value fails with `Unknown step type`. Check spelling against the [reference](reference.md).
- **Bad plugin URL.** `installMoodlePlugin` / `installTheme` need a real GitHub **archive** ZIP URL, and the branch or tag in the URL must exist on the remote — a not-yet-pushed branch returns 404.
- **Outbound download blocked.** The host of the file must allow cross-origin requests, or the configured proxy must accept it (`addonProxyUrl` / `phpCorsProxyUrl`, see [URL parameters](../url-parameters.md)). Downloads work in Chromium, Firefox and Safari. PHP code that *sends* data to an external service can still fail in Firefox and Safari.
- **Out of memory.** Very large plugins, courses, or backups can exhaust WASM memory and crash the runtime. Keep blueprints lean and split big restores.

## Next steps

- [Examples](examples.md) — copy-paste blueprints you can open immediately.
- [Reference](reference.md) — every top-level field, step, and step option.
- [Runtime and versions](runtime.md) — choosing PHP and Moodle versions.
- [URL parameters](../url-parameters.md) — loading and configuring blueprints from the URL.
