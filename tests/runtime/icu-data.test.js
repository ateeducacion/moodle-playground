import assert from "node:assert/strict";
import { afterEach, beforeEach, describe, it, mock } from "node:test";
import { loadIcuData } from "../../src/runtime/icu-data.js";

const PRIMARY = "https://cdn-a.example/icu.dat";
const MIRROR = "https://cdn-b.example/icu.dat";
const INTEGRITY = "sha256-abc";

// Answers each request with the next outcome: an Error is a network failure, a
// number an HTTP error status, a string the downloaded body.
function fakeFetch(outcomes) {
  const requested = [];
  const fetchImpl = async (url, init) => {
    assert.equal(init.integrity, INTEGRITY);
    requested.push(url);
    const outcome = outcomes[requested.length - 1];
    if (outcome instanceof Error) throw outcome;
    return typeof outcome === "number"
      ? new Response("error page", { status: outcome })
      : new Response(outcome);
  };
  return { requested, fetchImpl };
}

const readUrl = async (url) => (await fetch(url)).text();
const offline = () => new TypeError("NetworkError");

describe("loadIcuData", () => {
  beforeEach(() => mock.method(console, "warn", () => {}));
  afterEach(() => mock.restoreAll());

  it("serves the primary download without contacting the mirror", async () => {
    const { requested, fetchImpl } = fakeFetch(["icu"]);
    const url = await loadIcuData([PRIMARY, MIRROR], {
      integrity: INTEGRITY,
      fetchImpl,
    });
    assert.match(url, /^blob:/);
    assert.equal(await readUrl(url), "icu");
    assert.deepEqual(requested, [PRIMARY]);
  });

  for (const [name, failure] of [
    ["a network error", offline()],
    ["an HTTP error", 503],
  ]) {
    it(`falls back to the mirror after ${name}`, async () => {
      const { requested, fetchImpl } = fakeFetch([failure, "icu"]);
      const url = await loadIcuData([PRIMARY, MIRROR], {
        integrity: INTEGRITY,
        fetchImpl,
      });
      assert.equal(await readUrl(url), "icu");
      assert.deepEqual(requested, [PRIMARY, MIRROR]);
    });
  }

  it("falls back when the connection drops halfway through the body", async () => {
    const dropped = {
      ok: true,
      blob: async () => {
        throw offline();
      },
    };
    const fetchImpl = async (url) =>
      url === PRIMARY ? dropped : new Response("icu");
    const url = await loadIcuData([PRIMARY, MIRROR], {
      integrity: INTEGRITY,
      fetchImpl,
    });
    assert.equal(await readUrl(url), "icu");
  });

  // Chromium does this when its blob storage is full.
  it("returns a verified request for the working URL when the blob cannot be read", async () => {
    const unreadable = {
      slice: () => ({ arrayBuffer: () => Promise.reject(new DOMException()) }),
    };
    const requested = [];
    const input = await loadIcuData([PRIMARY, MIRROR], {
      integrity: INTEGRITY,
      fetchImpl: async (url) => {
        requested.push(url);
        if (url === PRIMARY) throw offline();
        return { ok: true, blob: async () => unreadable };
      },
    });
    assert.deepEqual(requested, [PRIMARY, MIRROR]);
    assert.ok(input instanceof Request);
    assert.equal(input.url, MIRROR);
    assert.equal(input.integrity, INTEGRITY);
  });

  it("tries every mirror again when the first round fails", async () => {
    const { requested, fetchImpl } = fakeFetch([offline(), offline(), "icu"]);
    const url = await loadIcuData([PRIMARY, MIRROR], {
      integrity: INTEGRITY,
      fetchImpl,
      retryDelayMs: 0,
    });
    assert.equal(await readUrl(url), "icu");
    assert.deepEqual(requested, [PRIMARY, MIRROR, PRIMARY]);
  });

  // The module that calls this is evaluated once per worker, but a failed boot
  // is retried in the same worker: a rejection would make every retry fail.
  it("returns a verified request to retry later when everything fails", async () => {
    const { requested, fetchImpl } = fakeFetch([offline(), 500, 500, 500]);
    const input = await loadIcuData([PRIMARY, MIRROR], {
      integrity: INTEGRITY,
      fetchImpl,
      retryDelayMs: 0,
    });
    assert.equal(requested.length, 4);
    assert.ok(input instanceof Request);
    assert.equal(input.url, PRIMARY);
    assert.equal(input.integrity, INTEGRITY);
  });
});
