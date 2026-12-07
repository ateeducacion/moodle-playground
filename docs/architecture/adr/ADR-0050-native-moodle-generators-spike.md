---
id: ADR-0050
title: "Moodle's own Behat generators run in PHP-WASM; keep the Gherkin compiler as the default"
status: Proposed
date: 2026-12-07
deciders: [erseco]
reviewers: []
related:
  issues: [169, 435, 436]
  prs: []
  sdds: [SDD-0003]
  adrs: [ADR-0011, ADR-0049]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0050: Moodle's own Behat generators run in PHP-WASM; keep the Gherkin compiler as the default

## Status

Proposed

## Context

ADR-0049 compiles a small allowlist of Moodle Behat setup steps into
blueprint steps. #436 asks whether the playground could instead run Moodle's
own implementation: `tool_generator`'s test scenario runner
(`admin/tool/generator/classes/local/testscenario/runner.php`, CLI
`runtestscenario.php`, web page `runtestscenario.php`), present in every
supported branch (4.4 → 5.3). This is a spike: it records evidence and a
decision, it ships no runtime code.

## Problem

Can `tool_generator`'s runner execute a `.feature` in PHP-WASM, what does it
cost, and should it replace or complement the compiler?

## Decision drivers

- Fidelity: run what Moodle runs, every core and plugin generator.
- Download size: the core bundle excludes `*/tests/*` (ADR-0011).
- Determinism and the existing blueprint executor (ADR-0017).
- One code path per Moodle branch is maintenance the project pays.

## Options considered

### Option 1: Keep only the compiler (ADR-0049)

Small, already validated, no extra download. Covers 5.8 % of Moodle 4.5's
Behat scenarios end to end; misses `groups`, `courses.groupmode`,
`courses.enablecompletion`, `users.idnumber`, question banks, blocks.

### Option 2: Replace the compiler with the native runner

Highest fidelity, but every `.feature` would download Behat and the
generators, and the ADR-0049 guarantees (errors at the line, explicit
allowlist, JSON output the editor can show) are lost.

### Option 3: Compiler by default; native runner as a later opt-in — chosen

Keep ADR-0049 as the default path. Add the native runner only if the coverage
gap shows up in real tracker scenarios, as a separate, explicitly requested
step with its own on-demand bundle.

## Evidence

All measured on 2026-12-07 against `MOODLE_405_STABLE`, PHP 8.3 WASM,
Chromium, through a throwaway blueprint (`unzip` the payload into
`/www/moodle`, `writeFile` the feature, `runPhpCode` the runner).

**It runs.** `runner::init()` (Composer autoload + Behat libraries) took
0.04 s; `parse_feature()` accepted the feature; executing users, courses
(with `groupmode` and `enablecompletion`), course enrolments, groups and an
activity (with `idnumber`, `completion`) took 0.04–0.18 s per step; peak
memory 47 MiB. The course page then showed the generated forum. No WASM-only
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

1. **Context references are test-only upstream.** Generators that take
   `contextlevel`/`reference` (e.g. `question categories`, and through it
   `questions`) call `core\context_helper::resolve_behat_reference()`, which
   throws `cannot be used outside of tests` unless `BEHAT_SITE_RUNNING` or
   `PHPUNIT_TEST` is defined. This is Moodle's own limit on any non-Behat
   site, not WASM; defining `BEHAT_SITE_RUNNING` changes behaviour well
   beyond generators and is rejected.
2. **Moodle 5.1+ ships a production `vendor/`.** 4.4–5.0 have no
   `vendor/autoload.php` in the playground bundle, so the Behat `vendor/` can
   be unpacked as is (what the PoC did). From 5.1 the core bundle builds a
   no-dev `vendor/`; the opt-in bundle would have to be a full dev `vendor/`
   built at the same Composer lock, replacing the core one.
3. **Per-branch payload.** Generators and context files differ per branch,
   so `scripts/build-moodle-bundle.sh` would emit one extra artifact per
   branch (7 today) and the manifest would need to point at it.
4. **Semantics differ from ADR-0049.** The runner runs every untagged
   scenario and ignores `Background` (by design, see `parse_selected_scenarios`),
   and reports errors per step, not per line.

## Decision

We will keep the ADR-0049 compiler as the only Gherkin path for now. Running
Moodle's own generators in PHP-WASM is proven feasible (above) and is the
recorded upgrade path when tracker scenarios hit the compiler's coverage
gap; it would be an opt-in blueprint step backed by a per-branch, on-demand
bundle, never part of the core download.

## Consequences

### Positive

- No new download or build artifact now; ADR-0049's guarantees stay.
- The cost and the blockers of the native path are known and measured.

### Negative

- Coverage stays at the allowlist until the opt-in path is built.

### Neutral

- The compiler's allowlist and the native runner read the same Gherkin, so
  scenarios written today keep working if the native path is added later.

## Risks

- The PoC covered one branch (4.5) and seven generator steps; other
  generators may hit more test-only code paths like blocker 1.

## Validation

- Reproduce: build the payload above for a branch, serve it, and run the
  three-step blueprint; the runner's per-step results are the acceptance
  check. Revisit when a tracker scenario needs an entity ADR-0049 rejects.

## Follow-up work

- If accepted later: `runMoodleScenario` blueprint step + per-branch
  `generators-<branch>.tar.zst` from `build-moodle-bundle.sh`, loaded on demand.
- Upstream: ask Moodle whether `resolve_behat_reference()` can be allowed for
  `tool_generator` (it already runs only for admins with developer debugging).

## References

- [Moodle generator tool](https://moodledev.io/general/development/tools/generator)
- `admin/tool/generator/classes/local/testscenario/runner.php` (4.4+)
- [ADR-0011](ADR-0011-bundle-trim-and-runtime-tuning.md), [ADR-0049](ADR-0049-gherkin-setup-scenarios.md), [SDD-0003](../sdd/SDD-0003-concise-blueprint-authoring.md)
