---
id: ADR-0051
title: "Declarative blueprint shorthand expanded into steps before validation"
status: Accepted
date: 2026-12-07
deciders: [erseco]
reviewers: []
related:
  issues: [169, 437, 438]
  prs: [443]
  sdds: [SDD-0003]
  adrs: [ADR-0005, ADR-0017, ADR-0027, ADR-0048]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0051: Declarative blueprint shorthand expanded into steps before validation

## Status

Accepted

## Context

A typical blueprint spells out `createCategories`, `createUsers`,
`createCourses`, `enrolUsers` and one `addModule` per activity, repeating
shortnames and usernames across steps. Omeka S Blueprints and WordPress
Playground blueprints let authors describe the desired state instead. With
YAML (ADR-0048) the verbosity is the remaining cost of hand-written
blueprints. #437 asks for a backward-compatible shorthand, an MVP rather than
a new format.

## Problem

How can authors describe common entities declaratively without a second
execution model, without changing what existing blueprints do, and without
breaking step-index based crash recovery (ADR-0027)?

## Decision drivers

- Existing blueprints keep their exact meaning.
- One executor: the worker, checkpoints and timings only ever see steps.
- Deterministic expansion with a documented order and precedence.
- No silently ignored fields.
- Portability with alpine-moodle's runner (#438).

## Options considered

### Option 1: A declarative state model with reconciliation

Describe the full site and diff against it. Rejected: needs reading Moodle
state, ordering heuristics and idempotency the WASM runtime does not need
(every boot starts from the snapshot).

### Option 2: New "declarative" steps (`step: site`)

Keeps `steps` required, but nests everything one level deeper and still needs
the same expansion. No gain over top-level keys.

### Option 3: Top-level shorthand keys expanded into ordinary steps — chosen

Five keys, `plugins`, `config`, `categories`, `users`, `courses` (with nested
`enrol` and `activities`), are turned into existing steps by one pure
function, before validation and before the blueprint leaves the shell.

## Evidence

- `steps` is consumed by index in the worker (`bootstrap.js` checkpoints,
  `checkpoint.js` bounds), so expansion must happen once, before the blueprint
  is saved and posted: `resolver.js` `finalize()` is the point every shell
  source (`?blueprint=`, `?blueprint-url=`, Import, the editor's Run, the
  default blueprint) passes through. The remote frame's cold-start fallback
  (`src/remote/main.js`, when nothing is saved yet) fetches the default
  blueprint itself and applies the same expansion.
- `buildInstallConfig()` already reads the undocumented top-level `login` and
  `siteOptions`; the shorthand avoids both names.
- `createUser` defaults and `addModule`'s pass-through of extra fields are
  reused unchanged, so the expansion adds no new semantics to existing steps.
- alpine-moodle's PHP runner (`docs/blueprints.md`) "preserves unknown
  top-level fields" and supports `createUser(s)`, `createCategory`,
  `createCourse`, `enrolUser`, `setConfig(s)`, `installMoodlePlugin`; it
  reports `createCourses`, `createCategories`, `enrolUsers` and `addModule`
  as planned.
- Pinned by `tests/blueprint/shorthand.test.js` (YAML fixture ≡ explicit JSON
  fixture, order, precedence, one test per rejection, schema sync) and the
  e2e `declarative shorthand blueprint provisions its course`.

## Decision

We will accept the shorthand keys at the top level of a blueprint (JSON or
YAML). `expandShorthand()` (`src/blueprint/shorthand.js`) replaces them with
steps in dependency order — plugins → config → categories → users → courses →
enrolments → activities — **prepended** to the explicit `steps`, which then
run as before and can override anything the shorthand set. `steps` becomes
optional when a shorthand key is present. References are by name (category
name, username; courses implicit by nesting); `enrol` may only name declared
users or `admin`. Unknown fields, duplicates and wrong types are validation
errors with their path; activity entries alone pass extra fields to the
module record, as `addModule` does. A course's `category` must be declared
in `categories` (blueprint steps fall back to the default category on an
unknown name, so a typo would move the course silently). Names accept YAML
numbers as text; `numsections` and `section` must be whole numbers. Values
with `{{CONSTANTS}}` skip reference checks, because constants are substituted
at run time. Explicit steps are validated as written, so error indexes match
the author's `steps`. Blueprints without shorthand are returned unchanged
(same object).

## Consequences

### Positive

- Common sites shrink to a description; YAML + shorthand is the shortest form.
- No change to the executor, worker bundle semantics, checkpoints or timings.
- The expanded blueprint is what is saved, so a reload replays the same steps.

### Negative

- Two ways to write the same thing; the docs show both.
- After Run, the editor shows the expanded steps, not the shorthand the
  author wrote (the saved blueprint is the expanded one).
- Existing site categories (`Category 1`) cannot be referenced from the
  shorthand; an explicit step can.
- alpine-moodle currently ignores the shorthand keys silently (it preserves
  unknown top-level fields) and does not yet run the batch steps they expand
  to. Until #438 settles a shared spec, shorthand blueprints are
  playground-only.

### Neutral

- Ordering between shorthand entities is fixed; anything needing another
  order stays an explicit step.

## Risks

- Key collisions with future top-level fields: the five names are now
  reserved, listed in `SHORTHAND_KEYS` and in the published JSON Schema
  (a unit test keeps them in sync).

## Validation

- `make test` (shorthand, resolver and editor tests) and the e2e above.
- Revisit when alpine-moodle (#438) implements or rejects the keys, or when
  authors ask for sections, roles or cohorts in the shorthand.

## Follow-up work

- #438: shared, versioned spec so alpine-moodle can either expand the same
  keys or fail clearly on them.
- Possible later keys (not now): `sections`, `cohorts`, `roles`, `theme`.

## References

- [Omeka S Blueprints](https://github.com/omeka-s-contrib/omeka-s-blueprints)
- [WordPress Playground blueprints](https://developer.wordpress.org/playground/blueprints/)
- [alpine-moodle blueprints](https://github.com/erseco/alpine-moodle/blob/main/docs/blueprints.md)
- [ADR-0027](ADR-0027-selective-crash-recovery-snapshots.md), [ADR-0048](ADR-0048-yaml-blueprint-serialization.md), [SDD-0003](../sdd/SDD-0003-concise-blueprint-authoring.md)
