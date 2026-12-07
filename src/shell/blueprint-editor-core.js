/**
 * Pure helpers for the editable Blueprint panel (no DOM access here — see
 * `blueprint-editor.js` for CodeJar wiring). Kept free of npm dependencies so
 * they can be unit tested directly; format parsers are injected.
 */
import { expandShorthand } from "../blueprint/shorthand.js";
import { detectBlueprintFormat } from "../blueprint/source.js";

/**
 * Escape a string for safe insertion into HTML text content.
 *
 * @param {*} value
 * @returns {string}
 */
export function escapeHtml(value) {
  if (typeof value !== "string") {
    return "";
  }
  return value
    .replaceAll("&", "&amp;")
    .replaceAll("<", "&lt;")
    .replaceAll(">", "&gt;")
    .replaceAll('"', "&quot;")
    .replaceAll("'", "&#39;");
}

// Matches, in priority order: a quoted string (optionally followed by the
// colon that marks it as an object key), a boolean literal, a null literal,
// or a number. Everything else (punctuation, whitespace) falls through
// untouched between matches.
const JSON_TOKEN_RE =
  /("(?:\\.|[^"\\])*")(\s*:)?|\b(true|false)\b|\b(null)\b|(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/gu;

/**
 * Render JSON source as HTML with `bp-tok-*` span classes for keys, strings,
 * numbers, booleans and null — a small hand-rolled tokenizer instead of a
 * full syntax-highlighting dependency.
 *
 * @param {string} code
 * @returns {string} HTML-safe markup.
 */
export function highlightJson(code) {
  const text = typeof code === "string" ? code : "";
  let html = "";
  let lastIndex = 0;

  for (const match of text.matchAll(JSON_TOKEN_RE)) {
    const [
      full,
      stringLiteral,
      colonSuffix,
      boolLiteral,
      nullLiteral,
      numberLiteral,
    ] = match;
    html += escapeHtml(text.slice(lastIndex, match.index));

    if (stringLiteral !== undefined) {
      const cssClass = colonSuffix ? "bp-tok-key" : "bp-tok-string";
      html += `<span class="${cssClass}">${escapeHtml(stringLiteral)}</span>`;
      html += escapeHtml(colonSuffix || "");
    } else if (boolLiteral !== undefined) {
      html += `<span class="bp-tok-boolean">${escapeHtml(boolLiteral)}</span>`;
    } else if (nullLiteral !== undefined) {
      html += `<span class="bp-tok-null">${escapeHtml(nullLiteral)}</span>`;
    } else if (numberLiteral !== undefined) {
      html += `<span class="bp-tok-number">${escapeHtml(numberLiteral)}</span>`;
    }

    lastIndex = match.index + full.length;
  }

  html += escapeHtml(text.slice(lastIndex));
  return html;
}

/**
 * Pretty-print a JSON string with 2-space indentation.
 *
 * @param {string} rawText
 * @returns {string}
 * @throws {SyntaxError} if `rawText` is not valid JSON.
 */
export function formatBlueprintText(rawText) {
  return JSON.stringify(JSON.parse(rawText), null, 2);
}

/**
 * Compute the code to seed the editor with from source text (typically the
 * hidden `#blueprint-textarea` value). Pretty-prints valid JSON; falls back
 * to the raw text unchanged if it can't be parsed, so partially-typed or
 * externally-supplied text is never discarded.
 *
 * @param {*} sourceText
 * @returns {string}
 */
export function getInitialBlueprintCode(sourceText) {
  const text = typeof sourceText === "string" ? sourceText : "";
  if (!text.trim()) {
    return "";
  }
  try {
    return formatBlueprintText(text);
  } catch {
    return text;
  }
}

function describeBlueprintErrors(errors) {
  if (!errors || errors.length === 0) {
    return "Blueprint schema is invalid.";
  }
  if (errors.length === 1) {
    return `Blueprint is invalid: ${errors[0]}`;
  }
  return `Blueprint is invalid (${errors.length} issues): ${errors[0]}`;
}

/**
 * Run the editor content through the parse -> blueprint normalize -> blueprint
 * schema validation pipeline, mapping the result to a single user-facing
 * status. Never throws.
 *
 * The editor accepts JSON, YAML (#433) and Moodle Gherkin scenarios (#435).
 * JSON is parsed here; the other formats need the optional `parseYaml` /
 * `parseGherkin` dependencies, loaded on demand: until they are available
 * such a document reports the "loading" stage and the caller revalidates once
 * they arrive. Parse errors keep the "json" stage name for compatibility.
 *
 * @param {string} rawText
 * @param {{parseBlueprint: Function, validateBlueprint: Function, parseYaml?: Function, parseGherkin?: Function}} deps
 * @returns {{valid: boolean, stage: "json"|"loading"|"schema"|"valid", message: string, errors: string[], blueprint: object|null, format: "json"|"yaml"|"gherkin"}}
 */
export function createBlueprintValidationResult(rawText, deps) {
  const { parseBlueprint, validateBlueprint, parseYaml, parseGherkin } = deps;

  const trimmed = typeof rawText === "string" ? rawText.trim() : "";
  const format = trimmed ? detectBlueprintFormat(trimmed) : "json";
  const invalid = (stage, message) => ({
    valid: false,
    stage,
    message,
    errors: [],
    blueprint: null,
    format,
  });
  if (!trimmed) {
    return invalid("json", "Blueprint cannot be empty.");
  }

  const parser = { yaml: parseYaml, gherkin: parseGherkin }[format];
  let parsedDocument;
  let skipped = [];
  if (format === "json") {
    try {
      parsedDocument = JSON.parse(trimmed);
    } catch (error) {
      return invalid("json", `Invalid JSON: ${error.message}`);
    }
  } else if (typeof parser !== "function") {
    return invalid(
      "loading",
      `Loading ${format === "yaml" ? "YAML" : "Gherkin"} support…`,
    );
  } else {
    try {
      // Untrimmed: indentation and line numbers must match the editor.
      const parsed = parser(rawText);
      // The Gherkin compiler also reports the When/Then steps it skipped.
      parsedDocument = format === "gherkin" ? parsed.blueprint : parsed;
      skipped = format === "gherkin" ? parsed.skipped : [];
    } catch (error) {
      return invalid("json", error.message);
    }
  }

  let blueprint;
  try {
    blueprint = parseBlueprint(parsedDocument);
  } catch (error) {
    return invalid("json", `Invalid ${format.toUpperCase()}: ${error.message}`);
  }

  const { valid, errors } = validateBlueprint(blueprint);
  if (!valid) {
    return {
      valid: false,
      stage: "schema",
      message: describeBlueprintErrors(errors),
      errors,
      blueprint,
      format,
    };
  }

  let stepCount = 0;
  try {
    const { steps } = expandShorthand(blueprint);
    stepCount = Array.isArray(steps) ? steps.length : 0;
  } catch {
    /* the injected validator already reported it */
  }
  return {
    valid: true,
    stage: "valid",
    message: `✓ Valid ${{ json: "", yaml: "YAML ", gherkin: "Gherkin " }[format]}blueprint · ${stepCount} ${stepCount === 1 ? "step" : "steps"}${skipped.length ? ` · ${skipped.length} When/Then ${skipped.length === 1 ? "step" : "steps"} not provisioned` : ""}`,
    errors: [],
    blueprint,
    format,
  };
}

/**
 * Build the URL to navigate to in order to run an edited blueprint: sets
 * `blueprint=<encodedBlueprint>` and removes any `blueprint-url` param,
 * preserving everything else on the current URL.
 *
 * @param {string} currentHref
 * @param {string} encodedBlueprint
 * @returns {string}
 */
export function buildBlueprintRunUrl(currentHref, encodedBlueprint) {
  const url = new URL(currentHref);
  url.searchParams.set("blueprint", encodedBlueprint);
  url.searchParams.delete("blueprint-url");
  return url.toString();
}
