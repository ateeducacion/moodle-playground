# ADR Index

This page lists every Architecture Decision Record in Moodle Playground. See
[Architecture Decision Records](README.md) for the policy and
[`ADR-0000-template.md`](ADR-0000-template.md) for the starting point.

The index is maintained by hand. When an ADR is added, superseded, or changes
status, update the table.

ADR-0001 through ADR-0023 were migrated from the former `docs/decisions/`
folder and keep their original lightweight format (see
[Legacy ADRs](README.md#legacy-adrs-00010023)).

| ID | Title | Status | Date |
|---|---|---|---|
| [ADR-0000](ADR-0000-template.md) | Template | Template | — |
| [ADR-0001](ADR-0001-sw-level-scoped-static-asset-caching.md) | Service Worker-level caching for scoped static assets | Accepted | 2026-03-27 |
| [ADR-0002](ADR-0002-plugin-auto-detection-from-github-urls.md) | Plugin type and name auto-detection from GitHub URLs | Accepted | 2026-03-27 |
| [ADR-0003](ADR-0003-direct-db-inserts-for-course-modules.md) | Direct database inserts for course module addition (WASM SQLite compat) | Accepted | 2026-03-27 |
| [ADR-0004](ADR-0004-opcache-tuning-and-runtime-ux-defaults.md) | OPcache tuning and runtime UX defaults for WASM (amended by ADR-0011) | Accepted | 2026-03-27 |
| [ADR-0005](ADR-0005-resilient-blueprint-step-execution.md) | Resilient blueprint step execution with graceful error handling | Accepted | 2026-03-27 |
| [ADR-0006](ADR-0006-moodle-langpack-proxy-allowance.md) | Language pack installation via the CORS proxy and Moodle's lang_installer | Accepted | 2026-06-08 |
| [ADR-0007](ADR-0007-course-restore-step.md) | Course backup (.mbz) restore blueprint step | Accepted | 2026-06-08 |
| [ADR-0008](ADR-0008-blueprint-roles-scales-cohorts-provisioning.md) | Blueprint provisioning for roles, scales and cohorts | Accepted | 2026-06-08 |
| [ADR-0009](ADR-0009-file-backed-config-settings-blueprint-steps.md) | File-backed Moodle configuration settings in blueprints | Accepted | 2026-06-08 |
| [ADR-0010](ADR-0010-build-time-localcache-seed.md) | Build-time localcache seed (theme CSS + DI container) | Accepted | 2026-06 |
| [ADR-0011](ADR-0011-bundle-trim-and-runtime-tuning.md) | Bundle content trim and php.ini / runtime tuning (amends ADR-0004) | Accepted | 2026-06 |
| [ADR-0012](ADR-0012-worker-static-fast-path.md) | Static-file fast path bypassing the serial PHP request queue | Accepted | 2026-06 |
| [ADR-0013](ADR-0013-build-time-requirejs-combined-bundle-seed.md) | Build-time RequireJS combined-bundle seed (re-enable cachejs) | Superseded by ADR-0033 | 2026-06 |
| [ADR-0014](ADR-0014-production-require-of-tests-files-patch.md) | Patch production code that require_once()s files under tests/ | Accepted | 2026-06 |
| [ADR-0015](ADR-0015-firefox-request-body-buffering.md) | Buffer the request body synchronously for Firefox (SW fetch handler) | Accepted | 2026-06 |
| [ADR-0016](ADR-0016-runtime-pr-file-overlay.md) | Runtime PR file overlay for Moodle core PR previews (`applyPrOverlay`) | Accepted | 2026-06-28 |
| [ADR-0017](ADR-0017-tracker-scenario-blueprints.md) | Explicit Moodle Playground scenario blocks in tracker issues | Accepted | 2026-07-01 |
| [ADR-0018](ADR-0018-core-bundle-solid-compression-experiment.md) | Solid compression for core bundles (tar.zst) — experiment that led to adoption | Accepted | 2026-07-05 |
| [ADR-0019](ADR-0019-streaming-tar-zstd-core-bundle-extraction.md) | Streaming (bounded-memory) extraction for tar.zst core bundles (amended by ADR-0020) | Accepted | 2026-07-05 |
| [ADR-0020](ADR-0020-preserve-empty-directories-in-tar-bundle.md) | Preserve empty plugin-type-root directories in the tar.zst bundle | Accepted | 2026-07-06 |
| [ADR-0021](ADR-0021-blueprint-per-step-timing-diagnostics.md) | Blueprint per-step timing instrumentation + `[blueprint-perf]` diagnostics channel | Accepted | 2026-07-08 |
| [ADR-0022](ADR-0022-browser-side-course-backup-download.md) | Browser-side course backup (.mbz) download with progress | Accepted | 2026-07-08 |
| [ADR-0023](ADR-0023-resilient-resource-fetch-and-non-fatal-steps.md) | Resilient resource fetching + non-fatal-by-default blueprint steps | Accepted | 2026-07-08 |
| [ADR-0024](ADR-0024-browser-memory-and-emscripten-configuration.md) | Lower base PHP memory_limit and Emscripten INITIAL_MEMORY for browser WASM environments | Accepted | 2026-07-12 |
| [ADR-0025](ADR-0025-boot-time-asset-delivery-and-runtime-lifecycle.md) | Boot-time asset delivery overlap, static fast-paths, and long-lived runtime diagnostics | Accepted | 2026-07-12 |
| [ADR-0026](ADR-0026-playground-config-minimization.md) | Playground-specific minimization of Moodle configuration and features for memory and simplicity | Accepted | 2026-07-12 |
| [ADR-0027](ADR-0027-selective-crash-recovery-snapshots.md) | Coherent selective crash recovery checkpoints | Accepted | 2026-07-12 |
| [ADR-0028](ADR-0028-sentry-error-monitoring.md) | Sentry error monitoring via a minimal hand-rolled envelope client | Accepted | 2026-08-15 |
| [ADR-0029](ADR-0029-build-identification-and-cache-versioning.md) | Timestamped Build IDs for deployment identification and cache versioning | Accepted | 2026-08-16 |
| [ADR-0030](ADR-0030-pinned-moodle-prereleases.md) | Pinned Moodle prerelease channels | Accepted | 2026-09-16 |
| [ADR-0031](ADR-0031-proxy-worker-response-sandboxing.md) | Proxy worker serves generic responses as sandboxed data | Accepted | 2026-09-25 |
| [ADR-0032](ADR-0032-moodle-53-lts-default-branch.md) | Moodle 5.3 LTS is the default branch | Accepted | 2026-10-03 |
| [ADR-0033](ADR-0033-moodle-owned-javascript-revisions.md) | Moodle-owned JavaScript revisions and versioned RequireJS seeds | Accepted | 2026-10-16 |
| [ADR-0034](ADR-0034-public-immutable-esm-cache.md) | Cache public immutable ESM responses inside the existing scope | Accepted | 2026-10-16 |
| [ADR-0035](ADR-0035-blueprint-reload-checkpoints.md) | Checkpoint provisioning and restore volatile blueprint artifacts | Accepted (amended by ADR-0036) | 2026-10-16 |
| [ADR-0036](ADR-0036-redownload-blueprint-archives-on-reload.md) | Download blueprint plugin and unzip archives again on reload | Accepted (extended by ADR-0037) | 2026-10-16 |
| [ADR-0037](ADR-0037-blueprint-archive-hash-verification-on-reload.md) | Verify re-downloaded blueprint archives against a checkpointed hash on reload | Accepted | 2026-10-16 |
| [ADR-0038](ADR-0038-opcache-file-cache-timestamp-validation.md) | Validate OPcache file-cache timestamps and blacklist the eval script path | Accepted | 2026-10-16 |
| [ADR-0039](ADR-0039-experimental-opcache-via-sapi-name.md) | Start OPcache's file cache on PHP 8.3/8.4 via the `uwsgi` SAPI name, behind an experimental flag | Accepted (amended by ADR-0046) | 2026-10-16 |
| [ADR-0040](ADR-0040-opcache-panel-toggle.md) | Expose the experimental OPcache flag as an info-panel toggle that reloads without resetting | Accepted | 2026-10-17 |
| [ADR-0041](ADR-0041-exclusive-scope-ownership.md) | Exclusive ownership of a playground scope | Accepted | 2026-10-18 |
| [ADR-0042](ADR-0042-stream-static-cache-bodies.md) | Stream service-worker static responses while caching them | Accepted | 2026-10-18 |
| [ADR-0043](ADR-0043-discard-opcache-file-cache-after-cli.md) | Discard the OPcache file cache after CLI runs, before the next web request | Accepted | 2026-10-18 |
| [ADR-0044](ADR-0044-opcache-file-cache-memory-limit.md) | Raise PHP memory_limit to 512M while the OPcache file cache is live | Accepted | 2026-10-18 |
| [ADR-0045](ADR-0045-sw-skip-cross-origin-requests.md) | Leave cross-origin requests to the browser instead of passing them through the Service Worker | Accepted | 2026-10-19 |
| [ADR-0046](ADR-0046-opcache-on-by-default.md) | Turn the OPcache file cache on by default | Accepted | 2026-10-19 |
| [ADR-0047](ADR-0047-moodle-dirroot-blueprint-constant.md) | Expose the runtime web root to blueprints as `{{MOODLE_DIRROOT}}` | Accepted | 2026-10-22 |
| [ADR-0048](ADR-0048-yaml-blueprint-serialization.md) | Accept YAML as an alternative serialization of the blueprint JSON | Accepted | 2026-12-07 |
| [ADR-0049](ADR-0049-gherkin-setup-scenarios.md) | Compile standard Moodle Gherkin setup scenarios into blueprint JSON | Accepted | 2026-12-07 |
| [ADR-0050](ADR-0050-native-moodle-generators-spike.md) | Moodle's own Behat generators run in PHP-WASM; widen the Gherkin compiler first | Accepted | 2026-12-07 |
| [ADR-0051](ADR-0051-declarative-blueprint-shorthand.md) | Declarative blueprint shorthand expanded into steps before validation | Accepted | 2026-12-07 |
| [ADR-0052](ADR-0052-shared-blueprint-specification.md) | Canonical JSON blueprint as the shared contract with alpine-moodle; no separate repository yet | Accepted | 2026-12-07 |
| [ADR-0053](ADR-0053-mutation-testing-pilot-with-strykerjs.md) | Mutation testing pilot with StrykerJS on src/shared and src/blueprint, run by hand | Accepted | 2026-12-09 |
| [ADR-0054](ADR-0054-browser-cron-one-task-per-queue-slot.md) | Run Moodle cron in the PHP worker, one task per queue slot | Proposed | 2026-12-22 |
| [ADR-0055](ADR-0055-controlled-h5p-iframes.md) | Load a controlled blank page into H5P iframes before H5P writes to them | Proposed | 2026-12-22 |
| [ADR-0056](ADR-0056-mysql-dialect-on-sqlite.md) | Offer the MySQL dialect on the SQLite file as an opt-in database mode | Proposed | 2026-12-23 |
| [ADR-0057](ADR-0057-moosh-console.md) | Run moosh 2 and admin/cli scripts from a console, in the runtime of the site | Proposed | 2026-12-31 |
| [ADR-0058](ADR-0058-embed-events.md) | Report opt-in boot outcomes to the embedding page | Accepted | 2027-01-02 |

PR #341 review follow-up: ADR-0033 clarifies production JS after purges,
ADR-0034 qualifies warm-cache evidence and header visibility, and ADR-0035 covers
early checkpoints, shell identity, partial artifacts and non-replayed crash recovery.
All three were accepted when PR #341 merged.

The second-review follow-up also clears the separate on-disk hook registries
on plugin/overlay restore; ADR-0035 records this distinction from MUC.

ADR-0037 (issue #345) adds the SHA-256 of each installed archive to the ADR-0035
checkpoint so an ADR-0036 re-download can be verified before it runs, and retries
failed plugin downloads with a message that names the archive.
