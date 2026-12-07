---
id: SDD-0003
title: "Concise blueprint authoring: YAML, Gherkin and declarative shorthand"
status: Implemented
date: 2026-12-07
authors: [erseco]
reviewers: []
related:
  issues: [169, 433, 435, 436, 437, 438]
  prs: []
  adrs: [ADR-0017, ADR-0048, ADR-0049, ADR-0050, ADR-0051, ADR-0052]
  sdds: []
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# SDD-0003: Concise blueprint authoring: YAML, Gherkin and declarative shorthand

## Status

Implemented

## Summary

Issue #169 asks for a quicker way than blueprint JSON to describe the setup a
Moodle Tracker issue needs. This design keeps JSON as the only format that is
validated and executed, and adds front ends that compile to it: YAML (#433),
standard Moodle Gherkin setup scenarios (#435) and a declarative shorthand
inside the blueprint itself (#437). Native Moodle generator reuse (#436) and a
shared specification with alpine-moodle (#438) are investigated, not shipped.

## Problem statement

A blueprint spells out every operation as a step with quoted keys. That is
precise but verbose for the common case — a few users, a course, enrolments,
an activity — and it is not the language Moodle developers already use for
test setups (Behat's `the following "users" exist:` tables). ADR-0017 chose
explicit JSON for tracker scenarios to stay deterministic; any shorthand must
keep that property.

## Goals

- Write the same blueprint in YAML (#433).
- Turn a standard Moodle `.feature` setup scenario into a blueprint, with
  unsupported steps rejected at their source line (#435).
- Describe users, categories, courses, enrolments, activities, site config and
  plugins as data, expanded into the existing steps in a documented order (#437).
- Every front end produces canonical JSON that passes `validateBlueprint()`
  before execution, and equivalence fixtures prove two forms are the same.

## Non-goals

- Running Behat, browser interactions or assertions.
- Natural-language interpretation of free-text "steps to reproduce".
- Changing the meaning of any existing JSON blueprint, URL or tracker block.
- Creating a new repository or package (#438 records the decision only).

## Current state

- Inline `?blueprint=` values: `parseBlueprintParam()` in
  `src/blueprint/parser.js` (JSON, base64, gzip+base64url, `data:`).
- Documents: `?blueprint-url=` and the default URL called `response.json()` in
  `src/blueprint/resolver.js`; **Import** called `JSON.parse` in
  `src/shell/main.js`; the editor parsed JSON in
  `src/shell/blueprint-editor-core.js`.
- Validation: `validateBlueprint()` in `src/blueprint/schema.js`; execution in
  the worker, `executeBlueprint()` in `src/blueprint/executor.js`.

## Proposed design

```text
 .json ─┐
 .yaml ─┼─ parseBlueprintSource() ─┐
 .feature ─ compileFeature() ──────┼─ expandShorthand() ─ validateBlueprint() ─ executeBlueprint()
 ?blueprint= ─ parseBlueprintParam ┘        (#437)              (unchanged)          (unchanged)
```

Each stage returns plain JSON. Front ends with npm dependencies (YAML,
Gherkin) are built into `dist/blueprint-formats.js` and loaded only for
non-JSON input, because the shell is not bundled (ADR-0048).

## Technical design

| Phase | Issue | Change | ADR |
|---|---|---|---|
| 1 | #433 | `src/blueprint/source.js`, `src/blueprint/formats/yaml.js`, YAML in resolver/import/editor | [ADR-0048](../adr/ADR-0048-yaml-blueprint-serialization.md) |
| 2 | #435 | `src/blueprint/formats/gherkin.js`: `@cucumber/gherkin` pickles → steps, explicit scenario selection | [ADR-0049](../adr/ADR-0049-gherkin-setup-scenarios.md) |
| 3 | #436 | Spike: `tool_generator` / Behat generators in PHP-WASM; decision only | [ADR-0050](../adr/ADR-0050-native-moodle-generators-spike.md) |
| 4 | #437 | Shorthand keys expanded into steps before validation | [ADR-0051](../adr/ADR-0051-declarative-blueprint-shorthand.md) |
| 5 | #438 | Shared, versioned specification with alpine-moodle; decision only | [ADR-0052](../adr/ADR-0052-shared-blueprint-specification.md) |

Phases ship as stacked pull requests in this order; each keeps the previous
behaviour and the full unit/e2e suites green.

## User experience

Authors pick the form they find easiest; the playground behaves the same.
Errors name the line (YAML, Gherkin) or the field (shorthand). **Export** and
**Run** always produce JSON, so a YAML or Gherkin scenario can still be shared
as an ordinary blueprint link.

## Testing strategy

- Equivalence fixtures in `tests/fixtures/blueprints/equivalence/`: the same
  blueprint in each form must parse to the same canonical object.
- One unit test per rejected construct; a round trip of every shipped example.
- One e2e per front end that boots and checks the provisioned content.

## Risks and mitigations

- *Mapping drift* between Behat generators and blueprint steps: mappings are an
  explicit allowlist checked against Moodle's `behat_core_generator`, and
  unsupported columns fail instead of being dropped.
- *Bundle cost*: front ends stay out of the worker bundle; the JSON path
  downloads nothing new.

## ADRs required or referenced

| Decision | ADR | Status |
|---|---|---|
| Explicit, deterministic tracker scenarios (constraint for every phase) | [ADR-0017](../adr/ADR-0017-tracker-scenario-blueprints.md) | Accepted |
| YAML serialization (phase 1) | [ADR-0048](../adr/ADR-0048-yaml-blueprint-serialization.md) | Accepted |
| Gherkin setup scenarios (phase 2) | [ADR-0049](../adr/ADR-0049-gherkin-setup-scenarios.md) | Accepted |
| Native generators spike (phase 3) | [ADR-0050](../adr/ADR-0050-native-moodle-generators-spike.md) | Accepted |
| Declarative shorthand (phase 4) | [ADR-0051](../adr/ADR-0051-declarative-blueprint-shorthand.md) | Accepted |
| Shared specification with alpine-moodle (phase 5) | [ADR-0052](../adr/ADR-0052-shared-blueprint-specification.md) | Accepted |
