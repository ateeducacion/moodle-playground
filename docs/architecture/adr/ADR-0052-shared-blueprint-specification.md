---
id: ADR-0052
title: "Canonical JSON blueprint as the shared contract with alpine-moodle; no separate repository yet"
status: Proposed
date: 2026-12-07
deciders: [erseco]
reviewers: []
related:
  issues: [169, 438]
  prs: []
  sdds: [SDD-0003]
  adrs: [ADR-0048, ADR-0049, ADR-0050, ADR-0051]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0052: Canonical JSON blueprint as the shared contract with alpine-moodle; no separate repository yet

## Status

Proposed

## Context

Two consumers read Moodle blueprints: this playground (JavaScript, WASM) and
alpine-moodle (PHP runner `moodle-blueprint`, Docker). alpine-moodle points
its `$schema` at `raw.githubusercontent.com/…/main/assets/blueprints/blueprint-schema.json`
and documents itself as "Moodle Playground-compatible". ADR-0048, ADR-0049 and
ADR-0051 added three authoring front ends (YAML, Gherkin, shorthand) on the
playground side. Omeka S Blueprints keeps its schema apart from its
consumers. #438 is exploratory: inventory, a proposal and a decision; no new
repository and no consumer migration.

## Problem

What is the shared contract between the two consumers, how is it versioned
and tested, where do the front ends live, and should the specification move
to its own repository?

## Decision drivers

- Existing blueprint URLs, JSON files and both consumers keep working.
- A PHP consumer must not need JavaScript.
- Unsupported input fails clearly, on both sides.
- Small team: one source of truth, no release ceremony without a need.

## Options considered

### Option 1: Extract a `moodle-blueprints` repository/package now

Clean ownership, but a third place to release and pin, for two consumers
maintained by the same people. Premature (the issue says so too).

### Option 2: Each consumer keeps its own notion of the format

Today's state. Drift is already visible: field aliases only alpine-moodle
accepts (`setConfigs.values`, `installMoodlePlugin.source`/`zipUrl`), batch
steps only the playground runs, shorthand keys alpine-moodle ignores.

### Option 3: Canonical JSON in this repository, versioned schema URL, shared fixtures — chosen

## Evidence

Inventory (2026-12-07), in full in
[Portability with alpine-moodle](../../blueprints/portability.md):

- Playground: 46 steps (`src/blueprint/steps/index.js`).
- alpine-moodle (`StepRegistry.php`): 11 implemented (`setConfig(s)`,
  `setAdminAccount`, `installMoodlePlugin`, `installTheme`, `setTheme`,
  `createCategory`, `createCourse`, `createUser(s)`, `enrolUser`), 2 no-op
  (`installMoodle`, `login`), 10 disabled as unsafe (files, `request`,
  `runPhpCode`/`Script`), 19 planned that fail clearly (batch forms,
  `addModule`, roles, scales, cohorts, sections, `restoreCourse`,
  `installLanguagePack`, config files, `setLandingPage`); `deleteFile(s)`,
  `purgeMoodleCaches`, `applyPrOverlay` are unknown there; `runCli` exists
  only there.
- alpine-moodle preserves unknown top-level fields, so it silently ignores
  the ADR-0051 shorthand keys.
- Both already share the field names of the implemented steps and the
  resource descriptors (except browser-only `vfs`).

## Decision

1. **Contract.** The canonical, interchange form is the **JSON blueprint of
   explicit steps** — what the playground front ends produce after parsing
   YAML, compiling Gherkin and expanding shorthand. YAML, Gherkin and
   shorthand are *producer-side* front ends: a consumer may implement them,
   but is only required to read canonical JSON. A PHP consumer never needs
   JavaScript.
2. **Schema location and URL.** The JSON Schema stays in this repository
   (`assets/blueprints/blueprint-schema.json`), which owns it. It is also
   published at a versioned, stable URL,
   `https://moodle-playground.com/schemas/blueprint/v1.json`, when this ADR is
   accepted; the current path keeps working.
3. **Versioning.** `v1` is today's format. Within a major version, changes are
   additive only (new steps, new optional fields, new front ends). A removal
   or a change of meaning needs `v2` at a new URL. Blueprints may name the
   version through `$schema`; consumers treat a missing `$schema` as `v1`.
4. **Compatibility rules for consumers.** Unknown or unsupported steps fail
   clearly (both already do). Reserved top-level keys that a consumer does
   not implement (today the shorthand keys) must fail clearly instead of
   being ignored — the one change requested from alpine-moodle. Field aliases
   (`values`, `source`, `zipUrl`) are consumer extensions, not part of `v1`.
5. **Shared fixtures.** `tests/fixtures/blueprints/` is the shared suite:
   `equivalence/` (already: YAML ≡ JSON, Gherkin ≡ JSON, shorthand ≡ JSON) and,
   added with the versioned schema, `valid/` and `invalid/` canonical JSON
   cases. alpine-moodle consumes them by URL at a pinned commit.
6. **No separate repository now.** Extract the schema and fixtures into their
   own repository/package only when a consumer outside these two appears, or
   when alpine-moodle needs to pin spec releases independently of playground
   releases. Until then the playground maintainers own the spec; alpine-moodle
   maintainers own their support column in the portability page.

## Consequences

### Positive

- One contract that both runtimes can test against, without new repositories.
- Front ends can evolve in the playground without touching PHP.

### Negative

- Shorthand, YAML and Gherkin blueprints are not portable until alpine-moodle
  implements them or the playground offers an "export as JSON" for authors.

### Neutral

- The support matrix is documentation, kept complete by
  `tests/blueprint/portability-doc.test.js`.

## Risks

- The `main` raw URL in alpine-moodle's docs drifts with every playground
  change; the versioned URL (decision 2) removes that.

## Validation

- Inventory and matrix: `docs/blueprints/portability.md`, checked by
  `tests/blueprint/portability-doc.test.js`.
- Accepting this ADR is the trigger for the migration below.

## Follow-up work

Migration, none of which breaks an existing URL, file or consumer:

1. Publish `/schemas/blueprint/v1.json` (copy of the current schema) and add
   `valid/` + `invalid/` fixtures; keep `assets/blueprints/blueprint-schema.json`.
2. alpine-moodle: point `$schema` at `v1`, run the shared fixtures in CI,
   reject reserved shorthand keys clearly.
3. Playground: an "export as JSON" action in the Blueprint editor so YAML,
   Gherkin and shorthand authors can hand canonical JSON to alpine-moodle.
4. Re-evaluate extraction (decision 6) at the next consumer.

## References

- [alpine-moodle blueprints](https://github.com/erseco/alpine-moodle/blob/main/docs/blueprints.md)
- [Omeka S Blueprints](https://github.com/omeka-s-contrib/omeka-s-blueprints)
- [SDD-0003](../sdd/SDD-0003-concise-blueprint-authoring.md), [ADR-0048](ADR-0048-yaml-blueprint-serialization.md), [ADR-0049](ADR-0049-gherkin-setup-scenarios.md), [ADR-0051](ADR-0051-declarative-blueprint-shorthand.md)
