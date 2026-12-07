---
id: ADR-0048
title: "Accept YAML as an alternative serialization of the blueprint JSON"
status: Accepted
date: 2026-12-07
deciders: [erseco]
reviewers: []
related:
  issues: [169, 433]
  prs: []
  sdds: [SDD-0003]
  adrs: [ADR-0017]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0048: Accept YAML as an alternative serialization of the blueprint JSON

## Status

Accepted

## Context

Blueprints are JSON (`assets/blueprints/blueprint-schema.json`). Issue #169
asks for quicker authoring by non-technical users; #433 is its first step:
YAML as another way to write the *same* document, not a new provisioning
model. JSON reaches the playground from four places: `?blueprint=`,
`?blueprint-url=`, shell **Import** and the Blueprint editor
(`src/blueprint/resolver.js`, `src/shell/main.js`, `src/shell/blueprint-editor*.js`).

The shell is served as unbundled ES modules (`index.html` → `src/shell/main.js`),
so it cannot import npm packages; only the worker and the Service Worker go
through esbuild (`esbuild.worker.mjs`). The worker bundle is ~4 MB and is
downloaded on every cold boot.

## Problem

How do we accept YAML without changing what any existing blueprint means,
without a second execution path, and without making the JSON path heavier?

## Decision drivers

- Existing JSON blueprints, URLs and tracker scenarios must behave identically.
- One canonical representation (JSON) before validation and execution, so
  other consumers ([alpine-moodle](https://github.com/erseco/alpine-moodle))
  never see YAML.
- YAML features JSON cannot represent must not be coerced silently.
- No cost for JSON users: no larger worker, no extra download.

## Options considered

### Option 1: YAML everywhere, including `?blueprint=`

Inline values are already JSON, base64, gzip+base64url or `data:` URLs
detected by content (`src/blueprint/parser.js`). Adding YAML to that detection
makes every short base64 string ambiguous. Rejected: the editor's **Run**
button already turns any document into a compact JSON link.

### Option 2: YAML for documents (files, URL bodies, editor), JSON inline — chosen

A single async entry point, `parseBlueprintSource()` in
`src/blueprint/source.js`, turns a document into the canonical object. A
document whose first non-blank character is `{` is JSON, so existing files are
never handed to the YAML parser. Everything else is YAML 1.2.

### Option 3: Bundle the shell

Would let the shell import `yaml` directly, but changes how the whole shell is
built and served for one feature. Rejected.

## Evidence

- `yaml` 2.x ([eemeli/yaml](https://github.com/eemeli/yaml)) runs in browsers
  without dependencies; `parseDocument` reports duplicate keys
  (`DUPLICATE_KEY`) and multiple documents (`MULTIPLE_DOCS`) as errors, and
  `toJS({ maxAliasCount })` throws on alias expansion attacks. Probed locally
  with `yaml` 2.9.1; pinned by `tests/blueprint/yaml.test.js`.
- With the core schema, `.inf` becomes `Infinity`, which `JSON.stringify`
  turns into `null`, and `!!binary` becomes a `Uint8Array`: both would change
  meaning on the way to JSON, hence the explicit rejections.
- The optional bundle `dist/blueprint-formats.js` is ~200 KB; the worker bundle
  size is unchanged (3,996,476 bytes before and after on this branch).

## Decision

We will accept YAML wherever a blueprint *document* is read
(`?blueprint-url=`, shell **Import**, the Blueprint editor), parsed with
`yaml` under the YAML 1.2 core schema and reduced to the object the equivalent
JSON would produce. Tags, merge keys, non-string keys, numbers JSON cannot
write (non-finite, leading zeros, `+`, hex/octal, `.5`), duplicate keys and
multiple documents are rejected with the line and column; documents over
1 MiB are rejected before parsing; aliases are bounded and may not form a
cycle. JSON remains the canonical format:
it is what is validated, persisted, encoded in links, exported and executed.

The YAML front end lives in `src/blueprint/formats/` and is built to
`dist/blueprint-formats.js`, which the shell imports only for non-JSON input.

## Consequences

### Positive

- Shorter, comment-friendly blueprints with zero change for JSON users.
- Front ends added later (#435 Gherkin) plug into the same entry point and the
  same lazy bundle.

### Negative

- A new runtime dependency (`yaml`) and a third esbuild output to keep built.
- YAML's type guessing (`1` vs `"1"`) is the author's responsibility, exactly
  as in JSON; the docs call it out.

### Neutral

- `?blueprint=` is unchanged; inline links stay JSON.

## Risks

- A stale or missing `dist/blueprint-formats.js` breaks only YAML input; the
  editor reports "YAML support could not be loaded" instead of failing silently.

## Validation

- `tests/blueprint/yaml.test.js`: equivalence fixture
  (`tests/fixtures/blueprints/equivalence/`), a JSON → YAML → JSON round trip
  of every shipped example, and one test per rejected feature.
- `tests/blueprint/resolver-sources.test.js`: YAML `?blueprint-url=`.
- `tests/e2e/blueprint-formats.spec.mjs`: a YAML URL provisions its course.

Revisit if the schema gains values YAML cannot express losslessly.

## Follow-up work

- #435 Gherkin importer on the same entry point.
- #437/#438 declarative shorthand and the shared specification.

## References

- Issues #169, #433; [SDD-0003](../sdd/SDD-0003-concise-blueprint-authoring.md);
  [ADR-0017](ADR-0017-tracker-scenario-blueprints.md).
- [YAML 1.2.2 core schema](https://yaml.org/spec/1.2.2/#103-core-schema).
