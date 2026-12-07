// One entry point for blueprint *documents* (a file, a fetched URL body, the
// editor text): detect the serialization, parse it, and return the canonical
// JSON object every consumer already understands. JSON stays dependency-free;
// other formats load dist/blueprint-formats.js on demand.
// See docs/architecture/adr/ADR-0048-yaml-blueprint-serialization.md.

/**
 * Decide how to parse a blueprint document. A document starting with `{` is
 * JSON, so every existing blueprint keeps its exact behaviour; anything else
 * is read as YAML, which is a superset of JSON.
 *
 * @param {string} text
 * @returns {"json"|"yaml"}
 */
export function detectBlueprintFormat(text) {
  const trimmed = typeof text === "string" ? text.trimStart() : "";
  return trimmed.startsWith("{") ? "json" : "yaml";
}

let formatsModule = null;

/**
 * Load the optional front ends. Browsers fetch the esbuild bundle (the shell
 * is not bundled, so it cannot resolve npm packages); Node — the unit tests —
 * imports the sources directly.
 *
 * @returns {Promise<{parseYamlBlueprint: (text: string) => object}>}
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
 * @param {{loadFormats?: typeof loadBlueprintFormats}} [options]
 * @returns {Promise<{blueprint: object, format: "json"|"yaml"}>}
 */
export async function parseBlueprintSource(text, options = {}) {
  const { loadFormats = loadBlueprintFormats } = options;
  if (typeof text !== "string" || !text.trim()) {
    throw new Error("Blueprint document is empty.");
  }
  const format = detectBlueprintFormat(text);
  if (format === "json") {
    try {
      return { blueprint: JSON.parse(text), format };
    } catch (error) {
      throw new Error(`Invalid JSON blueprint: ${error.message}`);
    }
  }
  const { parseYamlBlueprint } = await loadFormats();
  return { blueprint: parseYamlBlueprint(text), format };
}
