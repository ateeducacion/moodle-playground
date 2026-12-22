import assert from "node:assert/strict";
import { describe, it } from "node:test";
import vm from "node:vm";
import {
  isH5pIframeScript,
  patchH5pIframeScript,
} from "../../src/shared/sw-h5p-iframe.js";

const PLAYER = "/h5p/h5plib/v128/joubel/core/js/h5p.js?ver=1";
const EDITOR =
  "/h5p/h5plib/v128/joubel/editor/scripts/h5peditor-editor.js?ver=1";
const BLANK = "/moodle-playground/__playground_blank__";

describe("isH5pIframeScript", () => {
  it("matches only the scripts that write into an H5P iframe", () => {
    assert.equal(isH5pIframeScript(PLAYER), true);
    assert.equal(isH5pIframeScript(EDITOR), true);
    assert.equal(
      isH5pIframeScript("/h5p/h5plib/v127/joubel/core/js/h5p.js"),
      true,
    );
    assert.equal(
      isH5pIframeScript("/h5p/h5plib/v128/joubel/core/js/h5p-x-api.js"),
      false,
    );
    assert.equal(isH5pIframeScript("/h5p/js/h5p_overrides.js"), false);
  });
});

describe("patched h5p.js", () => {
  // Runs the patched script against a page with the given iframes.
  function runPlayer({ frames, pageControlled = true, preventInit = false }) {
    const calls = [];
    const window = {};
    let domReady = () => {};
    const holder = {
      remove: () => calls.push("holder removed"),
      contentDocument: {
        open: () => calls.push("holder open"),
        close: () => calls.push("holder closed"),
      },
    };
    const context = vm.createContext({
      window,
      calls,
      frames,
      navigator: { serviceWorker: { controller: pageControlled ? {} : null } },
      Promise,
      setTimeout,
      document: {
        addEventListener: (type, listener) => {
          assert.equal(type, "DOMContentLoaded");
          domReady = listener;
        },
        createElement: () => holder,
        body: { appendChild: () => {} },
      },
    });
    const source = `window.H5P = {
      preventInit: ${preventInit},
      init(target) { calls.push(target); },
      jQuery: () => ({ toArray: () => frames }),
    };`;
    vm.runInContext(patchH5pIframeScript(PLAYER, source, BLANK), context);
    return { calls, init: window.H5P.init, domReady: () => domReady() };
  }

  function frame(controlled) {
    const listeners = [];
    return {
      contentWindow: {
        navigator: { serviceWorker: { controller: controlled ? {} : null } },
      },
      addEventListener: (type, listener) => {
        assert.equal(type, "load");
        listeners.push(listener);
      },
      load: () => {
        for (const listener of listeners) listener();
      },
    };
  }

  const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

  it("waits for every uncontrolled iframe to load the blank page", async () => {
    const frames = [frame(false), frame(false)];
    const { calls, init, domReady } = runPlayer({ frames });
    domReady();
    // H5P can call init() after the load event, so the holder cannot wait for it.
    assert.deepEqual(calls, ["holder open"]);
    init("body");
    assert.deepEqual(
      frames.map(({ src }) => src),
      [BLANK, BLANK],
    );
    frames[0].load();
    await settle();
    assert.deepEqual(calls, ["holder open"]);
    frames[1].load();
    await settle();
    assert.deepEqual(calls, [
      "holder open",
      "body",
      "holder closed",
      "holder removed",
    ]);
  });

  it("starts at once when the browser already controls the iframe", () => {
    const frames = [frame(true)];
    const { calls, init, domReady } = runPlayer({ frames });
    domReady();
    init("body");
    assert.deepEqual(calls, ["body"]);
    assert.equal(frames[0].src, undefined);
  });

  it("does not hold a page where nobody has to call init()", () => {
    const { calls, domReady } = runPlayer({
      frames: [frame(false)],
      preventInit: true,
    });
    domReady();
    assert.deepEqual(calls, []);
  });

  it("leaves H5P alone on a page without a Service Worker", () => {
    const frames = [frame(false)];
    const { calls, init } = runPlayer({ frames, pageControlled: false });
    init("body");
    assert.deepEqual(calls, ["body"]);
  });
});

describe("patched h5peditor-editor.js", () => {
  const source = `ns.Editor = function () {
  var populateIframe = function () {};
  $iframe.replaceAll(replace);
  $iframe.on('load', load);
  populateIframe();
};
`;

  it("loads the blank page and leaves the write to the load handler", () => {
    const patched = patchH5pIframeScript(EDITOR, source, BLANK);
    assert.match(
      patched,
      /\$iframe\.attr\("src", "\/moodle-playground\/__playground_blank__"\);\s+\$iframe\.replaceAll\(replace\);/u,
    );
    assert.match(patched, /\$iframe\.on\('load', load\);\n\};/u);
  });

  it("keeps an editor it does not recognise unchanged", () => {
    for (const other of [
      source.replace("$iframe.replaceAll(replace);", ""),
      source.replace("  populateIframe();\n", ""),
    ]) {
      assert.equal(patchH5pIframeScript(EDITOR, other, BLANK), other);
    }
  });
});
