import { isScalar, LineCounter, parseDocument, visit } from "yaml";

// YAML is only another way to write the JSON blueprint (#433): the result must
// be what the equivalent JSON would parse to, so YAML-only features are
// rejected instead of silently coerced. See
// docs/architecture/adr/ADR-0048-yaml-blueprint-serialization.md.
export const MAX_YAML_BYTES = 1024 * 1024;
const MAX_ALIAS_COUNT = 100;

function fail(message, node, lineCounter) {
  const offset = node?.range?.[0];
  const where =
    offset === undefined
      ? ""
      : (({ line, col }) => ` at line ${line}, column ${col}`)(
          lineCounter.linePos(offset),
        );
  throw new Error(`Invalid YAML blueprint: ${message}${where}.`);
}

/**
 * Parse a YAML blueprint into the plain object its JSON form would produce.
 * YAML 1.2 core schema. Rejected: tags, merge keys, non-string keys,
 * non-finite numbers, duplicate keys, multiple documents and inputs over
 * MAX_YAML_BYTES; alias expansion is bounded.
 *
 * @param {string} text
 * @returns {object}
 */
export function parseYamlBlueprint(text) {
  if (typeof text !== "string") {
    throw new Error("Invalid YAML blueprint: input must be a string.");
  }
  if (new TextEncoder().encode(text).length > MAX_YAML_BYTES) {
    throw new Error(
      `Invalid YAML blueprint: larger than ${MAX_YAML_BYTES / 1024} KiB.`,
    );
  }

  const lineCounter = new LineCounter();
  const doc = parseDocument(text, {
    schema: "core",
    merge: false,
    lineCounter,
  });
  if (doc.errors.length > 0) {
    throw new Error(
      `Invalid YAML blueprint: ${doc.errors[0].message.split("\n")[0]}`,
    );
  }

  visit(doc, {
    Node(_key, node) {
      if (node.tag) {
        fail(`tag '${node.tag}' is not allowed`, node, lineCounter);
      }
      if (
        isScalar(node) &&
        typeof node.value === "number" &&
        !Number.isFinite(node.value)
      ) {
        fail(`'${node.source}' is not a JSON number`, node, lineCounter);
      }
    },
    Pair(_key, pair) {
      if (!isScalar(pair.key) || typeof pair.key.value !== "string") {
        fail("mapping keys must be strings", pair.key, lineCounter);
      }
      if (pair.key.value === "<<") {
        fail("merge keys ('<<') are not supported", pair.key, lineCounter);
      }
    },
  });

  let value;
  try {
    value = doc.toJS({ maxAliasCount: MAX_ALIAS_COUNT });
  } catch (error) {
    throw new Error(`Invalid YAML blueprint: ${error.message}`);
  }
  if (!value || typeof value !== "object" || Array.isArray(value)) {
    throw new Error(
      "Invalid YAML blueprint: the document must be a mapping (an object).",
    );
  }
  return value;
}
