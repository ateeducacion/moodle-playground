---
id: ADR-0050
title: "Moodle's own Behat generators run in PHP-WASM; widen the Gherkin compiler first"
status: Accepted
date: 2026-12-07
deciders: [erseco]
reviewers: []
related:
  issues: [169, 435, 436]
  prs: [440, 441]
  sdds: [SDD-0003]
  adrs: [ADR-0011, ADR-0017, ADR-0047, ADR-0049]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0050: Moodle's own Behat generators run in PHP-WASM; widen the Gherkin compiler first

## Status

Accepted

## Context

ADR-0049 compiles a small allowlist of Moodle Behat setup steps into
blueprint steps, and its follow-up asked #436 to decide whether to widen that
mapping or run Moodle's own implementation: `tool_generator`'s test scenario
runner (`admin/tool/generator/classes/local/testscenario/runner.php`, CLI
`admin/tool/generator/cli/runtestscenario.php`, web page
`admin/tool/generator/runtestscenario.php`; under `public/` from 5.1, where
`vendor/` stays one level up). It exists in every supported branch,
4.4 → 5.3 and `main`. This is a spike: it records evidence and a decision, it
ships no runtime code.

## Problem

Can `tool_generator`'s runner execute a `.feature` in PHP-WASM, what does it
cost, and should the next step be the native runner or a wider compiler
mapping?

## Decision drivers

- Fidelity: run what Moodle runs, every core and plugin generator.
- Download size: the core bundle excludes `*/tests/*` (ADR-0011).
- Determinism and the existing blueprint executor (ADR-0017).
- One code path per Moodle branch is maintenance the project pays.

## Options considered

### Option 1: Keep the compiler as it is (ADR-0049)

Small, already validated, no extra download. Covers 5.0 % of Moodle 4.5's
Behat scenarios end to end.

### Option 2: Widen the compiler's mapping

The largest measured gaps are fields and entities, not the grammar:
`courses.groupmode` (493 scenarios), `courses.enablecompletion` (364),
`users.idnumber` (331), `groups` (238). Each needs a blueprint step to accept
the field or a new step, then one more row in the allowlist. Cheap, keeps
ADR-0049's guarantees, and grows only where scenarios need it.

### Option 3: Replace the compiler with the native runner

Highest fidelity for what it supports, but every `.feature` would download
Behat and the generators, ADR-0049's guarantees (errors at the line, JSON the
editor can show) are lost, and its semantics differ (see blocker 4).

### Option 4: Native runner as a later opt-in step

A separate, explicitly requested step with its own on-demand bundle, for
scenarios that need generators the compiler cannot express.

## Evidence

All measured on 2026-12-07 against `MOODLE_405_STABLE` at
`0837868db2e9781436f38110ba45071d86e1f06c` (the playground's build cache),
PHP 8.3 WASM, Chromium.

How to reproduce:

```sh
# 1. Behat payload (Moodle 4.5 require-dev versions), platform PHP 8.3
composer require --no-scripts --no-plugins "behat/behat:3.14.*" \
  "behat/mink:^1.11.0" "friends-of-behat/mink-extension:^2.7.5" \
  "oleg-andreyev/mink-phpwebdriver:1.3.*"
# 2. Generator and context files the core bundle excludes, from the Moodle tree
find . -path '*/tests/generator/*' -name '*.php'
#    + lib/tests/behat/behat_data_generators.php, admin/tests/behat/behat_admin.php,
#      course/tests/behat/behat_course.php, lib/tests/behat/behat_general.php,
#      user/tests/behat/behat_user.php
# 3. zip vendor/ + those files, serve the zip, and run this blueprint
```

```json
{ "steps": [
  { "step": "unzip", "data": { "resource": "url", "url": "<zip>" }, "destination": "/www/moodle" },
  { "step": "writeFile", "path": "/www/moodle/poc.feature", "data": { "resource": "url", "url": "<feature>" } },
  { "step": "runPhpCode", "code": "define('CLI_SCRIPT', true); require('/www/moodle/config.php'); \\core\\session\\manager::set_user(get_admin()); $r = new \\tool_generator\\local\\testscenario\\runner(); $r->init(); $f = $r->parse_feature(file_get_contents('/www/moodle/poc.feature')); foreach ($f->get_all_steps() as $s) { $s->execute(); /* record $s->is_executed(), $s->get_error() */ }" }
] }
```

The feature had seven `Given` steps: users (with `idnumber`), courses (with
`groupmode`, `enablecompletion`), course enrolments, groups, activities
(with `idnumber`, `completion`), question categories and questions.

**It runs.** `runner::init()` (Composer autoload + Behat libraries) took
0.04 s; `parse_feature()` accepted the feature; the first five steps ran in
0.04–0.18 s each; peak memory 47 MiB. The last two failed for the upstream
reason in blocker 1. The course page then showed the generated forum. No WASM-only
failure was found.

**What the payload is.** The runner needs, besides core:

| Part | Source | Size |
|---|---|---|
| `behat/behat` 3.14, `behat/mink`, `friends-of-behat/mink-extension`, `oleg-andreyev/mink-phpwebdriver` and their Symfony deps (Composer `require-dev`) | `composer install` | 11 MiB on disk |
| 108 `*/tests/generator/*.php` + 5 Behat context files (`behat_data_generators`, `behat_admin`, `behat_course`, `behat_general`, `behat_user`) | excluded from the core bundle (ADR-0011) | 476 KiB + 235 KiB |
| **Total, one branch** | | **2.5 MiB zip / 1.0 MiB tar.zst** |

`behat_session_trait` references `Facebook\WebDriver\WebDriverKeys`, so
`php-webdriver` is required even without a browser (first PoC run: fatal at
shutdown without it).

**Blockers found.**

1. **Context references are test-only upstream.** Every generator that
   resolves a `contextlevel`/`reference` pair calls
   `core\context_helper::resolve_behat_reference()`, which throws
   `cannot be used outside of tests` unless `BEHAT_SITE_RUNNING` or
   `PHPUNIT_TEST` is defined. In 4.5's `behat_core_generator.php` that is
   question categories (and so questions), `blocks`
   (`process_block_instance`), `role assigns`, `permission overrides`,
   cohorts with a context and `contentbank content`. This is Moodle's limit on
   any non-Behat site, not WASM; defining `BEHAT_SITE_RUNNING` changes
   behaviour well beyond generators and is rejected. So the native runner does
   **not** close the blocks and question-bank gaps either.
2. **Moodle 5.1+ ships a production `vendor/`.** 4.4–5.0 have no
   `vendor/autoload.php` in the playground bundle, so the Behat `vendor/` can
   be unpacked as is (what the PoC did). From 5.1 the core bundle builds a
   no-dev `vendor/`; the opt-in bundle would have to be a full dev `vendor/`
   built at the same Composer lock, replacing the core one.
3. **Per-branch payload.** Generators and context files differ per branch,
   so `scripts/build-moodle-bundle.sh` would emit one extra artifact per
   branch (7 today) and the manifest would need to point at it.
4. **Semantics differ from ADR-0049.** The runner runs every *untagged*
   scenario (a scenario tagged `@moodle-playground` is skipped), ignores
   `Background` (`parse_selected_scenarios`), accepts only generator, config
   and enable/disable-plugin steps, and one other step — `I log in as`, any
   `When`/`Then` — makes the whole feature invalid, so nothing runs. A
   `runMoodleScenario` step would have to strip UI steps and tags and inline
   `Background` before handing the feature over.

## Decision

We will keep the ADR-0049 compiler as the only Gherkin path and, when a
tracker scenario needs more, **widen its mapping first** (Option 2): accept
`groupmode`/`enablecompletion` on courses, `idnumber` on users and a `groups`
step, in that order of measured demand. Running Moodle's own generators in
PHP-WASM is proven feasible and stays the recorded path (Option 4) for
generators the compiler cannot express, as an opt-in step with a per-branch,
on-demand bundle, never part of the core download. Neither path covers
context-based generators (blocker 1) until Moodle allows them outside tests.

## Consequences

### Positive

- No new download or build artifact now; ADR-0049's guarantees stay.
- The cost and the blockers of the native path are known and measured.

### Negative

- Coverage grows only as fields are added to blueprint steps.

### Neutral

- Both read Gherkin, but scenarios written for the compiler are not directly
  runnable by the native runner (blocker 4); an opt-in step would adapt them.

## Risks

- The PoC covered one branch (4.5) and seven generator steps; generators
  beyond those inspected may hit more test-only code paths.

## Validation

- Reproduce with the commands and blueprint in Evidence; the runner's
  per-step results are the acceptance check. Revisit when a tracker scenario
  needs a generator that neither the compiler nor blueprint steps can
  express and that does not depend on a context reference.

## Follow-up work

- Widen the mapping when needed: course `groupmode`/`enablecompletion`, user
  `idnumber`, a `groups` step (one issue each, when a scenario needs it).
- Later, if needed: `runMoodleScenario` blueprint step + per-branch
  `generators-<branch>.tar.zst` from `build-moodle-bundle.sh`, loaded on demand.
- Upstream: ask Moodle whether `resolve_behat_reference()` can be allowed for
  `tool_generator`'s runner, which is already limited to site administrators
  (`moodle/site:config` on the web page; the CLI has no check).

## References

- [Moodle generator tool](https://moodledev.io/general/development/tools/generator)
- `admin/tool/generator/classes/local/testscenario/runner.php` (4.4+)
- [ADR-0011](ADR-0011-bundle-trim-and-runtime-tuning.md), [ADR-0049](ADR-0049-gherkin-setup-scenarios.md), [SDD-0003](../sdd/SDD-0003-concise-blueprint-authoring.md)
