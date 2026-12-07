# Portability with alpine-moodle

[alpine-moodle](https://github.com/erseco/alpine-moodle) is the Docker sibling
of this playground. Its PHP runner (`moodle-blueprint apply`, see
[its blueprint docs](https://github.com/erseco/alpine-moodle/blob/main/docs/blueprints.md))
applies the **same JSON blueprints** after Moodle is installed, so one file can
describe a scenario for a quick look in the browser and for a persistent
server. This page lists what is portable today. The plan to keep the two in
step is [ADR-0052](../architecture/adr/ADR-0052-shared-blueprint-specification.md).

## Write portable blueprints

- Use **JSON** and **explicit steps** from the ✅ rows on both sides below.
- Use `createCategory`, `createCourse` and `enrolUser` rather than
  `createCategories`, `createCourses` and `enrolUsers`, which alpine-moodle
  does not run yet (`createUsers` and `setConfigs` are fine). There is no
  portable way to add activities yet (`addModule` is planned there).
- Set the admin account with `setAdminAccount`, not with `installMoodle`
  `options` or the top-level `login`/`siteOptions`: alpine-moodle skips
  `installMoodle` (the container installs Moodle), so those values would be
  ignored and the image's admin password would stay.
- Refer to categories by **name** (`parent`, `category`) and make sure the
  name exists: alpine-moodle also accepts an `idnumber` and fails on an
  unknown category, while the playground ignores `idnumber` and silently uses
  the top level (categories) or the default category (courses).
- Errors behave differently: the playground keeps going after a failed step
  unless it has `critical: true` (ADR-0005); alpine-moodle stops at the first
  failure and ignores `critical`.
- [YAML](index.md#yaml), [Gherkin scenarios](../tracker-scenarios.md#gherkin-scenarios)
  and the [declarative shorthand](index.md#declarative-shorthand) are
  **playground front ends**. They become JSON steps inside the playground, but
  those steps are the batch forms and `addModule`, so the result is not
  portable yet either. alpine-moodle reads JSON only; with `steps` present it
  ignores shorthand keys such as `courses`, and a shorthand-only blueprint
  fails there with *must contain a "steps" array*.
- `preferredVersions` and `landingPage` are hints there: the image fixes the
  Moodle version, and no browser is opened. `vfs` resources and the built-in
  `{{MOODLE_DIRROOT}}` constant are playground-only.

## Step support

Inventory of 2026-12-07: playground `src/blueprint/steps/index.js`,
alpine-moodle `rootfs/usr/local/lib/moodle-blueprint/StepRegistry.php` at
[`eabf292`](https://github.com/erseco/alpine-moodle/tree/eabf292b3b93).

| Step | Playground | alpine-moodle | Notes |
|------|------------|---------------|-------|
| **Install and auth** | | | |
| `installMoodle` | ✅ | ➖ no-op (installed at container start) | its `options` (admin, site name, locale) are playground-only |
| `setAdminAccount` | ✅ | ✅ supported |  |
| `login` | ✅ | ➖ no-op (browser-only) |  |
| **Configuration** | | | |
| `setConfig` | ✅ | ✅ supported |  |
| `setConfigs` | ✅ | ✅ supported | alpine also accepts `values: {name: value}` |
| `setConfigFile` | ✅ | 🕓 planned (fails clearly) |  |
| `setConfigFiles` | ✅ | 🕓 planned (fails clearly) |  |
| `setTheme` | ✅ | ✅ supported | alpine also accepts `theme` for `name` |
| `setLandingPage` | ✅ | 🕓 planned (fails clearly) |  |
| **Users, categories, courses** | | | |
| `createUser` | ✅ | ✅ supported | alpine is idempotent by `username` |
| `createUsers` | ✅ | ✅ supported |  |
| `createCategory` | ✅ | ✅ supported | `idnumber` is alpine-only; `parent` by name on both (alpine also by idnumber, and fails if missing) |
| `createCategories` | ✅ | 🕓 planned (fails clearly) |  |
| `createCourse` | ✅ | ✅ supported | `category` by name; the playground falls back to the default category, alpine fails |
| `createCourses` | ✅ | 🕓 planned (fails clearly) |  |
| `createSection` | ✅ | 🕓 planned (fails clearly) |  |
| `createSections` | ✅ | 🕓 planned (fails clearly) |  |
| `enrolUser` | ✅ | ✅ supported |  |
| `enrolUsers` | ✅ | 🕓 planned (fails clearly) |  |
| `addModule` | ✅ | 🕓 planned (fails clearly) |  |
| `restoreCourse` | ✅ | 🕓 planned (fails clearly) |  |
| **Roles, scales, cohorts** | | | |
| `createRole` | ✅ | 🕓 planned (fails clearly) |  |
| `createRoles` | ✅ | 🕓 planned (fails clearly) |  |
| `importRolePreset` | ✅ | 🕓 planned (fails clearly) |  |
| `importRoles` | ✅ | 🕓 planned (fails clearly) |  |
| `createScale` | ✅ | 🕓 planned (fails clearly) |  |
| `createScales` | ✅ | 🕓 planned (fails clearly) |  |
| `createCohort` | ✅ | 🕓 planned (fails clearly) |  |
| `createCohorts` | ✅ | 🕓 planned (fails clearly) |  |
| **Plugins and languages** | | | |
| `installMoodlePlugin` | ✅ | ✅ supported | alpine also accepts `source` (resource), `zipUrl` and `bundled` |
| `installTheme` | ✅ | ✅ supported |  |
| `installLanguagePack` | ✅ | 🕓 planned (fails clearly) |  |
| **Files, code and maintenance** | | | |
| `mkdir` | ✅ | ⛔ disabled (unsafe) |  |
| `rmdir` | ✅ | ⛔ disabled (unsafe) |  |
| `writeFile` | ✅ | ⛔ disabled (unsafe) |  |
| `writeFiles` | ✅ | ⛔ disabled (unsafe) |  |
| `copyFile` | ✅ | ⛔ disabled (unsafe) |  |
| `moveFile` | ✅ | ⛔ disabled (unsafe) |  |
| `deleteFile` | ✅ | ❌ unknown step (fails) |  |
| `deleteFiles` | ✅ | ❌ unknown step (fails) |  |
| `unzip` | ✅ | ⛔ disabled (unsafe) |  |
| `request` | ✅ | ⛔ disabled (unsafe) |  |
| `runPhpCode` | ✅ | ⛔ disabled (unsafe) |  |
| `runPhpScript` | ✅ | ⛔ disabled (unsafe) |  |
| `purgeMoodleCaches` | ✅ | ❌ unknown step (fails) |  |
| `applyPrOverlay` | ✅ | ❌ unknown step (fails) | playground-only (PR previews) |

alpine-moodle also knows `runCli` (disabled as unsafe), which the playground
does not have.

## Top-level fields

| Field | Playground | alpine-moodle |
|-------|------------|---------------|
| `steps` | ✅ (optional with shorthand) | ✅ (required) |
| `constants` | ✅ (plus built-in `{{MOODLE_DIRROOT}}`) | ✅ |
| `resources` | ✅ (`url`, `base64`, `data-url`, `bundled`, `vfs`, `literal`) | ✅ except `vfs`; also `{resource: …}` forms, `dataUrl`/`data_url` |
| `preferredVersions` | ✅ | hint only |
| `landingPage` | ✅ | logged as a hint |
| `runtime`, `phpConstants` | ✅ | preserved, not applied |
| `login`, `siteOptions` (read at install) | ✅ | ignored |
| `plugins`, `config`, `categories`, `users`, `courses` (shorthand) | ✅ | ignored when `steps` is present; without `steps` the blueprint is rejected — see ADR-0052 |
