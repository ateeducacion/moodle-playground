# Moodle Tracker scenarios

A **Moodle Playground Scenario** is an explicit [blueprint](blueprints/index.md)
embedded in a Moodle Tracker issue description. When the
["Open in Moodle Playground" userscript](browser-userscripts.md) finds one on an
issue page, it adds a button that boots the playground **preconfigured with the
context needed to reproduce the issue** — the course, users, enrolments and
activities the bug needs, already in place.

The scenario is machine-readable JSON. Free-text "Steps to reproduce" are **not**
interpreted: converting arbitrary human-written steps into a Moodle setup would be
unreliable, so the format is explicit and deterministic instead.

## Writing a scenario

The payload is an ordinary blueprint JSON object — the same format as any
playground blueprint (`steps` array required; `landingPage`, `preferredVersions`,
`runtime`, `constants` and `resources` optional). See the
[blueprint reference](blueprints/reference.md) for every step type.

Two placements inside the issue description are supported — exactly these two:

### Form A — fenced code block

Use a fenced code block with the `moodle-playground` language. This is the
canonical form for markdown contexts (and tracker descriptions that keep the
backticks as literal text):

````markdown
```moodle-playground
{
  "landingPage": "/course/view.php?id=2",
  "steps": [
    { "step": "createCourse", "fullname": "Reproduction course", "shortname": "REPRO" },
    { "step": "createUser", "username": "student", "password": "password",
      "firstname": "Test", "lastname": "Student", "email": "student@example.com" },
    { "step": "enrolUser", "username": "student", "course": "REPRO", "role": "student" },
    { "step": "addModule", "module": "data", "course": "REPRO", "section": 1,
      "name": "DB without comments", "comments": 0 },
    { "step": "login", "username": "admin" }
  ]
}
```
````

### Form B — marker phrase + code block

The tracker's rich-text editor converts markdown fences into code blocks and
drops the language, so the fence marker can get lost. In that case, put the
marker phrase **`Moodle Playground Scenario`** (for example as a heading) right
before a code block containing the JSON:

```markdown
### Moodle Playground Scenario

{ "landingPage": "/my/", "steps": [ ... ] }   ← inside a code block
```

### Detection rules

Detection is text-based and deterministic (no natural-language inference):

1. The first marker wins: a ` ```moodle-playground ` fence, or the phrase
   `Moodle Playground Scenario` (case-insensitive).
2. The first balanced `{ ... }` JSON object after the marker is the scenario.
   It is parsed with `JSON.parse` — never executed — and must be an object with
   a `steps` array.
3. A marker with no JSON object after it is treated as a mention, not a
   scenario (no error).
4. A marker **with** broken JSON (or JSON without `steps`) shows a warning
   badge on the issue; the exact error is in the badge's tooltip.

!!! tip
    Keep the JSON in a code block, typed with straight quotes (`"`), not the
    typographic quotes the rich-text editor produces in normal paragraphs. The
    block content is used verbatim.

## Gherkin scenarios

Moodle developers already describe test setups in Behat's Gherkin syntax. The
playground can turn the **setup** part of a standard Moodle `.feature` file
into a blueprint — no Behat runner, no browser automation, no guessing:

```gherkin title="repro.feature"
Feature: Assignment reproduction

  Scenario: A course with a teacher, a student and an assignment
    Given the following "courses" exist:
      | fullname            | shortname | numsections |
      | Reproduction course | REPRO     | 3           |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
      | student1 | Student   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | REPRO  | editingteacher |
      | student1 | REPRO  | student        |
    And the following "activities" exist:
      | activity | name            | course | section |
      | assign   | Test assignment | REPRO  | 1       |
    And I log in as "teacher1"
```

Load it with `?blueprint-url=…/repro.feature`, **Import** the file, or paste it
into the Blueprint editor ([example](https://moodle-playground.com/?blueprint-url=/assets/blueprints/examples/tracker-scenario.feature)).
The playground compiles it to an ordinary blueprint and validates that before
anything runs.

### What is understood

Only this allowlist, with Moodle's own entity and column names
(`lib/behat/classes/behat_core_generator.php`):

| Gherkin step | Columns | Blueprint step |
|---|---|---|
| `the following "users" exist:` | `username`\*, `password`, `firstname`, `lastname`, `email` | `createUsers` (password defaults to the username, as in Behat) |
| `the following "categories" exist:` | `idnumber`\*, `name`, `category` (parent idnumber, `0` = top) | `createCategories` |
| `the following "courses" exist:` | `shortname`\*, `fullname`, `category` (idnumber), `format`, `numsections`, `summary` | `createCourses` (`fullname` defaults to `shortname`) |
| `the following "course enrolments" exist:` | `user`\*, `course`\*, `role`\* | `enrolUsers` |
| `the following "activities" exist:` | `activity`\*, `course`\*, `name`, `intro`, `section`, `idnumber` | one `addModule` per row |
| `the following config values are set as admin:` | `| name | value | plugin |` rows | `setConfigs` |
| `I log in as "<username>"` | — | `login` |

\* required. The singular, vertical form (`the following "course" exists:` with
`| key | value |` rows) works for the same entities. Course sections come from
the course's `numsections`.

### Rules

- **Setup only.** `Given` steps (with their `And`/`But`, and any
  `Background`) are provisioned. `When`/`Then` steps are not run; the shell
  log lists them and the editor counts them, so nothing disappears silently.
- **Unsupported means error.** A setup step, entity or column outside the
  allowlist stops the import with its line number — remove it or provision it
  with an explicit blueprint step instead. If a URL cannot be used, the shell
  log says why and the playground boots the default site. Categories are
  referenced by `idnumber` and must be defined earlier in the same scenario;
  give them names that do not already exist in the site (not `Category 1`).
- **One scenario.** A feature with several scenarios needs one tagged
  `@moodle-playground`, or `?blueprint-scenario=<name or number>` on the URL.
  `Scenario Outline` examples count as separate scenarios.
- English keywords only, as in Moodle's own features.

### Examples

**A tracker reproduction by URL.** Save the feature in a gist or a repository
and open its raw URL:

```text
https://moodle-playground.com/?blueprint-url=https://gist.githubusercontent.com/<you>/<id>/raw/repro.feature
```

**Several scenarios in one file.** Tag the one to provision:

```gherkin
Feature: Quiz reproduction

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |

  Scenario: Teacher view
    Given the following "users" exist:
      | username |
      | teacher1 |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And I log in as "teacher1"

  @moodle-playground
  Scenario: Student view
    Given the following "users" exist:
      | username |
      | student1 |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activities" exist:
      | activity | name   | course | idnumber |
      | quiz     | Quiz 1 | C1     | quiz1    |
    And I log in as "student1"
```

…or leave the tags alone and choose on the URL, by name or number:
`?blueprint-url=…/repro.feature&blueprint-scenario=Teacher%20view` or
`&blueprint-scenario=1`. Changing the scenario boots a clean site.

**Reusing a Moodle core feature.** Core features usually mix setup with UI
steps such as `And I am on "Course 1" course homepage`, which stop the
import. Copy the `Given … exist:` tables (and the `Background`) into a new
file; that is the part the playground provisions.

**Reading an error.** Importing

```gherkin
    And the following "groups" exist:
```

stops with `Invalid Gherkin scenario: entity "groups" is not supported.
Supported: users, … (line 12, column 5).` Remove the step, or load the
feature and then add the missing data with explicit
[blueprint steps](blueprints/reference.md).

## What the tracker button does

On `moodle.atlassian.net/browse/<KEY>` pages the userscript adds one floating
button at the bottom-right:

| Issue description | Button |
|-------------------|--------|
| Valid scenario block | **▶ Open issue scenario in Moodle Playground** — opens the playground with the scenario encoded inline (`?blueprint=`, base64url) |
| No scenario block | **▶ Open in Moodle Playground (starter site)** — opens the [starter scenario](#the-starter-scenario) |
| Broken scenario block | **⚠ Moodle Playground: invalid scenario block** — a non-clickable badge; hover it to read the error |

The scenario blueprint is passed **verbatim**: what you wrote in the issue is
exactly what the playground loads (the playground then validates it like any
other blueprint). The existing per-version compare/PR preview badges from the
[userscript's compare mode](browser-userscripts.md#compare-mode) are independent
and unchanged.

To disable the starter button, set `STARTER_SCENARIO = false` in the userscript
(via your userscript manager's editor).

## The starter scenario

When an issue has no scenario block, the starter button loads the bundled
[`tracker-starter`](https://github.com/ateeducacion/moodle-playground/blob/main/assets/blueprints/examples/tracker-starter.blueprint.json)
blueprint — the generic pre-setup proposed in
[issue #166](https://github.com/ateeducacion/moodle-playground/issues/166):

- One course: **Reproduction course** (`REPRO`, topics format, 3 sections)
- Three users: `admin` / `password`, `teacher` / `password`,
  `student` / `password` — teacher and student enrolled in the course as
  `editingteacher` and `student`
- Sample activities: a forum, an assignment, a quiz and a page
- Logged in as admin, landing on the course page

## Limitations

- **Free-text steps are not converted.** Only the explicit scenario block is
  read; ordinary "Steps to reproduce" prose is ignored.
- **Only supported blueprint steps are provisioned.** Unknown steps fail
  blueprint validation in the playground (with a clear error); see the
  [reference](blueprints/reference.md) for the supported list.
- **Quiz questions cannot be created.** `addModule` creates the quiz activity
  structure only; add questions manually after boot.
- **No Moosh.** Provisioning uses the playground's own blueprint engine inside
  the WASM runtime.
- **URL length.** The scenario travels inline in the URL (base64url). Typical
  scenarios are a few hundred bytes; for very large setups prefer hosting a
  blueprint file and linking it with `?blueprint-url=` (see
  [URL parameters](url-parameters.md)).

## See also

- [Browser userscripts](browser-userscripts.md) — installing the tracker/PR button.
- [Blueprints overview](blueprints/index.md) and [reference](blueprints/reference.md).
- [Blueprint examples](blueprints/examples.md) — including `tracker-starter`.
