---
id: ADR-0049
title: "Compile standard Moodle Gherkin setup scenarios into blueprint JSON"
status: Accepted
date: 2026-12-07
deciders: [erseco]
reviewers: []
related:
  issues: [169, 435, 436]
  prs: [440]
  sdds: [SDD-0003]
  adrs: [ADR-0017, ADR-0048]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0049: Compile standard Moodle Gherkin setup scenarios into blueprint JSON

## Status

Accepted

## Context

#169 originally asked for tracker scenarios "written in a standard format …
such as Behat". ADR-0017 chose explicit JSON instead, to stay deterministic.
Moodle's own setup vocabulary is the Behat data generator steps
(`the following "users" exist:` and friends, defined in
`lib/behat/classes/behat_core_generator.php`), and Moodle ships a tool that
runs exactly those steps without a browser (`admin/tool/generator`,
`runtestscenario.php`). ADR-0048 added a document entry point
(`parseBlueprintSource()`) and an on-demand front-end bundle.

## Problem

Can a Moodle `.feature` file be accepted as a tracker scenario without
introducing ambiguity, a Behat runtime, or a second execution engine?

## Decision drivers

- ADR-0017 determinism: no natural-language interpretation, no silent guesses.
- Use the real Gherkin grammar and Moodle's real step texts, not a lookalike.
- The blueprint executor stays the only thing that provisions.
- Unsupported input must fail at its source line.

## Options considered

### Option 1: Run Moodle's `tool_generator` in PHP-WASM

Highest fidelity (every core and plugin generator). Needs Composer's Behat
packages and the `tests/` directories the core bundle excludes. Investigated
separately in #436; not a prerequisite here.

### Option 2: A bespoke "Behat-like" mini language

Rejected: a second grammar to document and parse, and not what Moodle
developers write.

### Option 3: Parse with `@cucumber/gherkin`, compile an allowlist — chosen

The official Cucumber parser produces pickles (one per scenario or outline
example, Background included, data tables preserved). Each supported Moodle
step maps to an existing blueprint step; the result is validated like any
blueprint.

## Evidence

- `@cucumber/gherkin` 43.1 / `@cucumber/messages`: pickles expose step `type`
  (`Context`/`Action`/`Outcome`), data tables and AST ids that resolve to
  line/column; malformed tables raise `CompositeParserException` with a
  location. Pinned by `tests/blueprint/gherkin.test.js`.
- Entity/column names checked against `MOODLE_405_STABLE`
  `lib/behat/classes/behat_core_generator.php` (`users` → `user` generator,
  `preprocess_user()` password = username, categories by `idnumber`,
  `course enrolments` requires `user`, `course`, `role`) and
  `admin/tests/behat/behat_admin.php` (config rows `| name | value | plugin |`).
- Survey of all 1,427 `tests/behat/*.feature` files in `MOODLE_405_STABLE`
  (5,546 scenarios, every step including UI ones): 277 (5.0 %) compile fully
  with this allowlist. The top blockers are columns the blueprint steps do not
  accept (`courses.groupmode` 493, `courses.enablecompletion` 364,
  `users.idnumber` 331) and entities without a blueprint step (`question
  categories` 418, `groups` 238, `blocks` 114). Tracker scenarios are written
  for reproduction and are usually setup-only, but this is the ceiling of the
  mapping approach and the input for #436.
- Bundle: `dist/blueprint-formats.js` grows from ~200 KB (YAML) to ~450 KB;
  still loaded only for non-JSON input, the worker bundle is unchanged.

## Decision

We will accept Moodle `.feature` files wherever a blueprint document is read
(`?blueprint-url=`, **Import**, the editor), detected by a `.feature` name or a
first non-comment, non-tag line starting with `Feature:`. One scenario is
compiled: the only one, the one tagged `@moodle-playground`, or the one named
or numbered by `?blueprint-scenario=`. Its `Context` steps (`Given`, their
`And`/`But`, `Background`) are compiled through an explicit allowlist — users,
categories, courses, course enrolments, activities, config values and
`I log in as` — and any other setup step, entity or column is an error with
its line. `When`/`Then` steps are reported as not provisioned. The output is
ordinary blueprint JSON.

## Consequences

### Positive

- Tracker reporters can paste the Behat setup they already wrote.
- No new runtime, no change to execution, validation or persistence.

### Negative

- Moodle's steps evolve per branch; the allowlist is maintained by hand.
- Coverage is bounded by what blueprint steps accept (see Evidence).

### Neutral

- Semantics differ from `tool_generator` on purpose: it runs every untagged
  scenario and ignores `Background`; we run one chosen scenario including its
  `Background`, which is what reproducing one issue needs.

## Risks

- A column that blueprint steps silently ignore would lose data, so each
  entity has a column allowlist. Activities accept only `name`, `intro`,
  `section` and `idnumber` (stored as the course module idnumber): Behat
  passes other columns through `add_moduleinfo()` (completion, plugin
  settings), which `addModule` does not reproduce.
- Categories are created and looked up by name, so a Behat category whose
  name equals an existing site category (`Category 1`) resolves to the
  existing one. Documented; use distinct names.

## Validation

- `tests/blueprint/gherkin.test.js`: equivalence fixture
  (`tests/fixtures/blueprints/equivalence/gherkin-course.{feature,blueprint.json}`),
  scenario selection, one test per rejection.
- `tests/e2e/blueprint-formats.spec.mjs`: a `.feature` URL provisions its
  course and logs in as the scenario's user.

Revisit when #436 concludes or when blueprint steps gain the missing fields.

## Follow-up work

- #436: native generator reuse decides whether to widen the mapping or run
  Moodle's generators.
- Tracker userscript: detect a fenced `gherkin` block (not in this change).

## References

- [Moodle Behat: writing tests](https://moodledev.io/general/development/tools/behat/writing)
- [Moodle generator tool](https://moodledev.io/general/development/tools/generator)
- [cucumber/gherkin](https://github.com/cucumber/gherkin)
- [ADR-0017](ADR-0017-tracker-scenario-blueprints.md), [ADR-0048](ADR-0048-yaml-blueprint-serialization.md), [SDD-0003](../sdd/SDD-0003-concise-blueprint-authoring.md)
