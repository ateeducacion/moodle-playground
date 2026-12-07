// One entry point for blueprint *documents* (a file, a fetched URL body, the
// editor text): detect the serialization, parse it, and return the canonical
// JSON object every consumer already understands. JSON stays dependency-free;
// other formats load dist/blueprint-formats.js on demand.
// See docs/architecture/adr/ADR-0048-yaml-blueprint-serialization.md.

const FEATURE_HINT = /\.feature(?:[?#]|$)/iu;

/**
 * Decide how to parse a blueprint document. A document starting with `{` is
 * JSON, so every existing blueprint keeps its exact behaviour. A Moodle
 * `.feature` file (#435) is recognised by its `Feature:` line — after any
 * comments and tags — or by a `.feature` name. Anything else is read as YAML,
 * which is a superset of JSON.
 *
 * @param {string} text
 * @param {string} [hint] File name or URL.
 * @returns {"json"|"yaml"|"gherkin"}
 */
export function detectBlueprintFormat(text, hint = "") {
  const trimmed = typeof text === "string" ? text.trimStart() : "";
  if (trimmed.startsWith("{")) return "json";
  if (FEATURE_HINT.test(hint || "")) return "gherkin";
  const firstLine = trimmed
    .split("\n")
    .map((line) => line.trim())
    .find((line) => line && !line.startsWith("#") && !line.startsWith("@"));
  return firstLine?.startsWith("Feature:") ? "gherkin" : "yaml";
}

let formatsModule = null;

/**
 * Load the optional front ends. Browsers fetch the esbuild bundle (the shell
 * is not bundled, so it cannot resolve npm packages); Node — the unit tests —
 * imports the sources directly.
 *
 * @returns {Promise<{parseYamlBlueprint: Function, compileFeatureToBlueprint: Function}>}
 */
export function loadBlueprintFormats() {
  formatsModule ||= (
    globalThis.process?.versions?.node
      ? import("./formats/index.js")
      : import(new URL("../../dist/blueprint-formats.js", import.meta.url).href)
  ).catch((error) => {
    formatsModule = null; // a failed download must not disable YAML for good
    throw error;
  });
  return formatsModule;
}

/**
 * Parse a blueprint document into its canonical JSON object.
 *
 * @param {string} text
 * @param {{hint?: string, scenario?: string|number, loadFormats?: typeof loadBlueprintFormats}} [options]
 *   `hint` is a file name or URL; `scenario` picks one scenario of a feature.
 * @returns {Promise<{blueprint: object, format: "json"|"yaml"|"gherkin", scenario?: string, skipped?: string[]}>}
 */
export async function parseBlueprintSource(text, options = {}) {
  const { hint = "", scenario, loadFormats = loadBlueprintFormats } = options;
  if (typeof text !== "string" || !text.trim()) {
    throw new Error("Blueprint document is empty.");
  }
  const format = detectBlueprintFormat(text, hint);
  if (format === "json") {
    try {
      return { blueprint: JSON.parse(text), format };
    } catch (error) {
      throw new Error(`Invalid JSON blueprint: ${error.message}`);
    }
  }
  const formats = await loadFormats();
  if (format === "gherkin") {
    return { ...formats.compileFeatureToBlueprint(text, { scenario }), format };
  }
  return { blueprint: formats.parseYamlBlueprint(text), format };
}
