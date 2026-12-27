# Testing, Linting, CI/CD Reference

This reference contains detailed test suite inventories, CI/CD pipeline structure,
browser compatibility notes, and manual validation guidance. For quick commands,
see the Testing section in AGENTS.md.

## Test Suites

Unit tests live in `tests/{blueprint,remote,runtime,scripts,shared,shell,sw}/` and run
with Node.js built-in `node:test` (no framework). Each file is named after the module it
covers. `tests/blueprint/doc-examples.test.js` and `portability-doc.test.js` also check
the documentation: YAML and Gherkin examples, and the alpine-moodle step table.

### End-to-End (`tests/e2e/`)

E2E tests use [Playwright](https://playwright.dev/) in Chromium and Firefox. They verify
the full flow: shell boot → WASM PHP runtime → Moodle loading → blueprint execution.

Run with `make test-e2e` (both browsers), `make test-e2e-chrome`, or `make test-e2e-firefox`.
First-time setup: `npm run test:e2e:install` (Chromium only; add Firefox with
`npx playwright install firefox`). Configuration in `playwright.config.mjs`.
The dev server auto-starts on port 8085. Workers: 2 in CI, 3 locally.

**Firefox compatibility:** Tests that require the Moodle runtime (SW + WASM bootstrap)
work in Firefox thanks to the IIFE-bundled Service Worker. The PHP networking spec is
disabled there because of CI flakiness (`test.fixme`).

### Mutation testing (StrykerJS)

`make test-mutation` mutates `src/shared/**`, `src/blueprint/**` and the persistence and
recovery modules of `src/runtime/`, `sw.js` and `php-worker.js` (list in
`stryker.config.json`) and reruns the unit
tests that cover each change ([ADR-0053](../../docs/architecture/adr/ADR-0053-mutation-testing-pilot-with-strykerjs.md)).
A surviving mutant is code the tests execute but never check. It is slow and not part
of CI: run it by hand after changing those modules. Runs are incremental (only changed
code and tests are retested; state in `reports/mutation/stryker-incremental.json`),
the report is `reports/mutation/index.html`, and no score threshold fails the run.
Scope and exclusions live in `stryker.config.json`; the `tap` runner counts each test
file as one test, so it cannot tell which test in a file killed a mutant.

## Linting and Formatting

The project uses [Biome](https://biomejs.dev/) for linting and formatting. Configuration is in `biome.json`.

- **Scope**: `src/**`, `tests/**`, `scripts/**`
- **Formatter**: 2-space indent, auto organize imports
- **Linter**: Recommended rules, with `noDescendingSpecificity` and `noDuplicateProperties` disabled

`make lint` runs in CI on every push to `main` and on pull requests.

### Bundle check

CI runs `npm run build-worker` instead of per-file `node --check`: bundling
resolves every import reachable from `php-worker.js` and `sw.js`, which the
unit tests (importing sources directly) cannot detect.

## CI/CD

`.github/workflows/ci.yml` builds, tests and deploys. It triggers on push to `main`, pull
requests, and manual dispatch.

```
build-id ─┬─ lint-and-test ──────────────┬── deploy-pages (main)
          └─ build ── e2e (chromium, ────┴── deploy-cloudflare (main)
             │         firefox)
             └─ Cloudflare preview + PR comment (same-repo PRs, inside build)
mysql-shim-candidate (pull requests, on its own)
```

| Job | Trigger | What it does |
|-----|---------|--------------|
| `build-id` | Always (except PR close) | Computes the Build ID that every later job reuses (ADR-0029) |
| `lint-and-test` | Always (except PR close) | `npm run build-worker`, unit tests with coverage (Codecov), `make lint` |
| `build` | Always (except PR close) | Builds the uncached Moodle branches and the docs, uploads the artifact, deploys the PR preview |
| `e2e` | After build | Playwright tests, one matrix job per browser |
| `mysql-shim-candidate` | Pull requests | Builds the default bundle with a mysql-shim that is not released yet and runs the `?db=mysql` tests in Chromium, Firefox and WebKit |
| `deploy-pages` | Push to main or manual | Deploys to GitHub Pages after all the jobs above |
| `deploy-cloudflare` | Push to main or manual | Deploys to Cloudflare Pages after all the jobs above |

Other workflows:

- `scheduled-base-rebuild.yml` runs `ci.yml` weekly to refresh the Moodle bundles.
- `check-new-moodle-branch.yml` opens an issue when Moodle publishes a new stable branch.
- `cloudflare-pages-cleanup.yml` deletes old Cloudflare Pages deployments.
- `update-agent-skills.yml` opens a PR when the vendored skills change upstream.

**Trying another mysql-shim:** the commit of the `mysql-shim-candidate` job is the
`MYSQL_SHIM_REF` line of that job in `ci.yml`. The published bundles keep the pin of
`scripts/fetch-mysql-shim.sh`. To do the same locally:

```bash
export MYSQL_SHIM_REF=<full commit SHA>
make bundle
npx playwright test tests/e2e/mysql-shim-candidate.spec.mjs
```

`lib/dml/mysql_shim/SOURCE.json` in a bundle has the commit of its library and a checksum
of the PHP files; the spec compares them with what runs inside Moodle. Without
`MYSQL_SHIM_REF`, the tests of what the candidate changes are skipped. The Playwright
project `webkit` exists only with `PLAYWRIGHT_WEBKIT=1`.

**Concurrency:** One run per branch, cancel-in-progress. A new push cancels stale runs.

**Artifact sharing:** Build produces a single `site-build` artifact, used by the e2e jobs
and the Cloudflare deploy; GitHub Pages gets the same files as a Pages artifact.
Build once, test and deploy the same artifact.

## Service Worker Bundling (Firefox Compatibility)

The Service Worker (`sw.js`) uses ES module `import` statements, but **Firefox does not
support ES module Service Workers** (Mozilla Bug 1360870). The SW is bundled with esbuild
into `sw.bundle.js` (IIFE format, no imports) at the project root and registered as
`type: "classic"`.

**Important scope rule:** The SW bundle MUST live at the project root, not in `dist/`.
A Service Worker's max scope is its own directory path — `/dist/sw.bundle.js` can only
control `/dist/`, but the SW needs to control `/`. Firefox strictly enforces this and
throws `SecurityError: "The operation is insecure"` if violated.

- Source: `sw.js` (ES module with imports — for development/readability)
- Bundle: `sw.bundle.js` (IIFE, no imports — served to browsers)
- Built by: `npm run build-worker` (esbuild.worker.mjs)
- Registered as: `type: "classic"` in `src/shared/service-worker-version.js`

## Firefox WASM Network Limitations

Outbound PHP requests go through `tcpOverFetch`. Requests without a body (GET) work in
every browser. In Firefox and Safari, requests that send a body can fail with errno 23
(EHOSTUNREACH), because those browsers do not support streaming request bodies.
The crash recovery system detects this via
`isEmscriptenNetworkError()` in `src/runtime/crash-recovery.js` and returns a user-friendly
502 response instead of crashing the runtime. In a cron task, the same error restarts the
runtime and stops cron (ADR-0054).

## Manual Validation Areas

- First boot install path, and a reload that keeps the journaled data
- Navigation inside Moodle (caching should make second page loads faster)
- GitHub Pages subpath behavior
- Service worker updates after redeploy
- Cache file creation in `/persist/moodledata/cache` (verify Moodle cache system initializes)

If a change touches routing or HTML rewriting, prefer checking real browser behavior, not only syntax.
