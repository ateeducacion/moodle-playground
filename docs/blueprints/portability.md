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
- Prefer the singular steps (`createCourse`, `enrolUser`, `createCategory`):
  alpine-moodle does not run the batch forms yet.
- [YAML](index.md#yaml), [Gherkin scenarios](../tracker-scenarios.md#gherkin-scenarios)
  and the [declarative shorthand](index.md#declarative-shorthand) are
  **playground front ends**. They become ordinary JSON steps inside the
  playground; alpine-moodle reads JSON only, and today it *ignores* unknown
  top-level keys such as `courses` instead of rejecting them.
- `preferredVersions` and `landingPage` are hints there: the image fixes the
  Moodle version, and no browser is opened. `vfs` resources are browser-only.

## Step support

Inventory of 2026-12-07: playground `src/blueprint/steps/index.js`,
alpine-moodle `rootfs/usr/local/lib/moodle-blueprint/StepRegistry.php`.

| Step | Playground | alpine-moodle | Notes |
|------|------------|---------------|-------|
| **Install and auth** | | | |
| `installMoodle` | ✅ | ➖ no-op (installed at container start) |  |
| `setAdminAccount` | ✅ | ✅ supported |  |
| `login` | ✅ | ➖ no-op (browser-only) |  |
| **Configuration** | | | |
| `setConfig` | ✅ | ✅ supported |  |
| `setConfigs` | ✅ | ✅ supported | alpine also accepts `values: {name: value}` |
| `setConfigFile` | ✅ | 🕓 planned (fails clearly) |  |
| `setConfigFiles` | ✅ | 🕓 planned (fails clearly) |  |
| `setTheme` | ✅ | ✅ supported |  |
| `setLandingPage` | ✅ | 🕓 planned (fails clearly) |  |
| **Users, categories, courses** | | | |
| `createUser` | ✅ | ✅ supported | alpine is idempotent by `username` |
| `createUsers` | ✅ | ✅ supported |  |
| `createCategory` | ✅ | ✅ supported | alpine is idempotent by `idnumber` or name + parent |
| `createCategories` | ✅ | 🕓 planned (fails clearly) |  |
| `createCourse` | ✅ | ✅ supported | alpine is idempotent by `shortname` |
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
| `installMoodlePlugin` | ✅ | ✅ supported | alpine also accepts `source` (resource) and `zipUrl` |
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
| `steps` | ✅ | ✅ (required) |
| `constants` | ✅ | ✅ |
| `resources` | ✅ (`url`, `base64`, `data-url`, `bundled`, `vfs`, `literal`) | ✅ except `vfs` |
| `preferredVersions` | ✅ | hint only |
| `landingPage` | ✅ | logged as a hint |
| `runtime`, `phpConstants` | ✅ | preserved, not applied |
| `plugins`, `config`, `categories`, `users`, `courses` (shorthand) | ✅ | ignored silently — see ADR-0052 |
