---
id: ADR-0053
title: "Mutation testing pilot with StrykerJS on src/shared and src/blueprint, run by hand"
status: Proposed
date: 2026-12-09
deciders: [erseco]
reviewers: []
related:
  issues: []
  prs: [446]
  sdds: []
  adrs: [ADR-0048, ADR-0049, ADR-0050, ADR-0051]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.5"
---

# ADR-0053: Mutation testing pilot with StrykerJS on src/shared and src/blueprint, run by hand

## Status

Proposed

## Context

Unit-test line coverage is already high across the playgrounds (facturascripts-playground
reports 99.58 % statements in CI). Coverage only says a line ran during a test, not that a
test checks its result, so it no longer tells weak tests from strong ones.

Mutation testing does: it makes small changes to the source (negate a condition, drop a
statement, change an operator, empty a string) and reruns the tests. A change that no
test notices ("surviving mutant") is code the suite executes without checking.

The logic most exposed to that gap is the pure, branch-heavy code: the blueprint engine
(`src/blueprint/**`, about 6,500 lines, with the YAML, Gherkin and shorthand front ends
added in ADR-0048 to ADR-0051) and the shared helpers (`src/shared/**`: paths, URL
rewriting under subpaths, protocol, monitoring). Most production failures seen in Sentry
are environmental (PHP fatals, slow networks, WASM) and outside what mutation testing can
find; this ADR does not target them.

## Problem

Should the repository adopt mutation testing, with which tool, over which code, and how
often should it run?

## Decision drivers

- Keep the existing test framework (`node:test`, happy-dom); no rewrite of 95 test files.
- Find unchecked branches in the logic that the rest of the runtime depends on.
- Do not slow down PRs or make CI flaky: mutation runs take minutes to hours.
- One new dev dependency at most, widely used and maintained.

## Options considered

### Option 1: StrykerJS with the `tap` test runner

StrykerJS is the maintained mutation-testing framework for JavaScript. Its
`@stryker-mutator/tap-runner` runs any file that prints TAP, which includes the built-in
`node:test` runner, so the current tests run unchanged.

- Pros: no test changes; per-test-file coverage so each mutant only reruns the files that
  execute it; incremental mode; HTML report.
- Cons: the tap runner treats a whole test file as one test and runs each file in its own
  process, so it is slower and less precise than the Jest/Vitest/Mocha runners; mutants
  that only run at module load ("static") go undetected.

### Option 2: StrykerJS after migrating the tests to Vitest or Mocha

Finer reporting and faster runs, but it means porting every test file for a tool that is
not yet proven useful here.

### Option 3: No mutation testing

Keep relying on coverage and review. Costs nothing, but leaves the "executed but never
checked" gap invisible.

## Evidence

- StrykerJS tap runner documentation: supports the Node.js built-in test runner; a test is
  always a test file; each file runs in a separate process; coverage is per test file
  (<https://github.com/stryker-mutator/stryker-js/blob/master/docs/tap-runner.md>).
- Incremental mode is supported for the tap runner with "tests per file without location"
  reporting (<https://github.com/stryker-mutator/stryker-js/blob/master/docs/incremental.md>).
- Setup experiment on this repository, `src/shared/paths.js` only: 100 mutants, mutation
  score 79 % (78 killed, 1 timeout, 19 survived, 2 without coverage), 96 s wall time on a
  10-core laptop (24 s sandbox copy, 36 s initial run of the 95 test files, 32 s mutants).
- First full run of the pilot scope (`src/shared/**` + `src/blueprint/**`, 49 files) on
  the same laptop with 9 runner processes: 6,738 mutants, mutation score 76.65 % (5,134
  killed, 30 timeouts, 1,441 survived, 132 without coverage, 1 error), 2.28 test files
  rerun per mutant on average, 26 min 14 s. An immediate second run reused all 6,738
  results and took 53 s. Lowest scores: `steps/check-result.js` 50 %,
  `steps/moodle-config-files.js` 59.7 %, `steps/helpers.js` 61.6 %, `resolver.js` 64.5 %.
- Sampled survivors contain both kinds of result. Real gaps: emptying the `catch` in
  `src/blueprint/resolver.js` that tells the user a `?blueprint=` value was ignored fails
  no test, and `hasData()` in `steps/moodle-config-files.js` can always return `true`
  unnoticed (empty config values are never exercised). Noise: removing the
  `basePath === "/"` early returns in `src/shared/sw-url-rewrite.js` is an equivalent
  mutant (the general branch returns the same value), and `console.warn` text in
  `steps/check-result.js` is not behaviour. Survivors by mutator: StringLiteral 419,
  ConditionalExpression 403, LogicalOperator 126, Regex 123, OptionalChaining 80.

## Decision

We will pilot StrykerJS with the `tap` runner (`@stryker-mutator/core` and
`@stryker-mutator/tap-runner` as dev dependencies), configured in `stryker.config.json`
to mutate `src/shared/**` and `src/blueprint/**`, and the runtime modules that guard
the persistence and recovery invariants (`fs-persistence.js`, `crash-recovery.js`,
`php-compat.js`, `config-template.js`, `manifest.js`) and the two request entry points,
`sw.js` and `php-worker.js`. The scope grows a few files at a time; `bootstrap.js` and
the DOM-heavy shell/remote code are not in it yet. It runs by hand through
`make test-mutation` / `npm run test:mutation`, in incremental mode, with no score
threshold (`thresholds.break: null`). It is not part of CI.

## Consequences

### Positive

- Surviving mutants point at specific unchecked branches in the blueprint engine and shared
  helpers, which can be fixed with targeted assertions.
- Incremental runs keep later runs short after the first full one.

### Negative

- A larger dev-dependency tree (Stryker pulls in Babel for instrumentation).
- The first full run takes about 26 minutes on a 10-core laptop (see Evidence) and the
  tap runner cannot name the test that killed a mutant, only its file.

### Neutral

- Reports and sandboxes (`reports/`, `.stryker-tmp/`) are git-ignored.
- The other playgrounds share `src/shared/**`; they can adopt the same configuration if
  the pilot pays off.

## Risks

- Noise: equivalent mutants (changes that cannot alter behaviour) and log-message strings
  survive without meaning a real gap. Mitigation: read survivors per module, do not chase
  a score.
- Tests that depend on timing can time out under mutation load and show as `Timeout`
  rather than killed.

## Validation

The pilot succeeds if triaging the survivors in one module finds real unchecked behaviour
that leads to new assertions or fixes. Revisit when:

- a full run no longer fits a manual workflow (then consider a scheduled CI job with the
  incremental file cached, or narrowing `mutate`);
- survivors are mostly equivalent mutants (then drop the pilot);
- the tap runner limitations block useful triage (then reconsider Option 2).

## Follow-up work

- Triage the survivors of the first full run, starting with the lowest-scoring modules
  and the two real gaps listed in Evidence.
- Decide on a scheduled job and on the sibling playgrounds after that triage.
- Extending to the runtime modules (stacked PR after #450) added 1,453 mutants in
  under 3 minutes incrementally; first scores: `crash-recovery.js` 72.2 %,
  `php-compat.js` 79.8 %, `config-template.js` 81.8 %, `fs-persistence.js` 82.2 %,
  `manifest.js` 87.5 %. Its survivors showed that nothing checked the anchoring of
  the `phpConstants` name check (the only thing keeping a blueprint from writing PHP
  into `config.php`) or that restored crash snapshots recreate parent directories.
- Adding `sw.js` and `php-worker.js` (1,188 mutants, about 2 minutes incrementally)
  scored 79.3 % and 59.6 %. Much of `php-worker.js` is shell trace text and branches
  that are equivalent in practice; the real gaps were the escaping of PHP output in
  the worker error page and, in `sw.js`, routing of static paths and cross-origin
  referrers, non-HTML bodies, and which messages may clear the scoped cache.

## References

- StrykerJS: <https://stryker-mutator.io/docs/stryker-js/introduction/>
- Tap runner: <https://github.com/stryker-mutator/stryker-js/blob/master/docs/tap-runner.md>
- Incremental mode: <https://github.com/stryker-mutator/stryker-js/blob/master/docs/incremental.md>
- ADR-0048 to ADR-0051 (blueprint front ends covered by the pilot scope)
