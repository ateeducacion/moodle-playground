// H5P writes its player and editor into an empty iframe. Chromium does not let
// the Service Worker control an about:blank iframe, so every asset requested
// from it goes to the static host and fails. The patches below load a real,
// controlled page into the iframe before H5P writes to it.
// See docs/architecture/adr/ADR-0055-controlled-h5p-iframes.md

export const BLANK_PAGE_PATH = "/__playground_blank__";

const PLAYER_SCRIPT =
  /^\/h5p\/h5plib\/v\d+\/joubel\/core\/js\/h5p\.js(?:\?|$)/u;
const EDITOR_SCRIPT =
  /^\/h5p\/h5plib\/v\d+\/joubel\/editor\/scripts\/h5peditor-editor\.js(?:\?|$)/u;

export function isH5pIframeScript(requestPath) {
  return PLAYER_SCRIPT.test(requestPath) || EDITOR_SCRIPT.test(requestPath);
}

// Runs in the page, after h5p.js. Delays H5P.init() until its iframes have
// loaded the blank page: writing earlier cancels that load and loses control.
//
// Moodle's embed page stops waiting for H5P about one second after its own load
// event. An open document in a hidden iframe holds that event back until H5P
// has written its document. It has to exist by DOMContentLoaded, because
// H5P.init() can run after the load event. The timeout leaves the load event of
// the blank page first: a write inside it does not hold the page back.
//
// A string rather than a serialized function, so that coverage or mutation
// instrumentation of this module cannot leak into the page.
const controlPlayerIframes = (blankUrl) => `
;(function () {
  var H5P = window.H5P;
  if (!H5P || !H5P.init || !navigator.serviceWorker || !navigator.serviceWorker.controller) return;
  var init = H5P.init;
  var holder = null;
  function uncontrolledFrames(target) {
    return H5P.jQuery("iframe.h5p-iframe:not(.h5p-initialized)", target).toArray().filter(function (frame) {
      return !frame.contentWindow.navigator.serviceWorker.controller;
    });
  }
  function release() {
    if (!holder) return;
    holder.contentDocument.close();
    holder.remove();
    holder = null;
  }
  document.addEventListener("DOMContentLoaded", function () {
    // With preventInit nobody has to call H5P.init(), so nothing would release.
    if (H5P.preventInit || !uncontrolledFrames(document.body).length) return;
    holder = document.createElement("iframe");
    holder.hidden = true;
    document.body.appendChild(holder);
    holder.contentDocument.open();
  });
  H5P.init = function (target) {
    var self = this;
    var frames = uncontrolledFrames(target);
    if (!frames.length) return init.call(self, target);
    Promise.all(frames.map(function (frame) {
      return new Promise(function (resolve) {
        frame.addEventListener("load", resolve, { once: true });
        frame.src = ${JSON.stringify(blankUrl)};
      });
    })).then(function () {
      setTimeout(function () {
        try {
          init.call(self, target);
        } finally {
          release();
        }
      }, 0);
    });
  };
})();
`;

// The editor also populates its iframe from a load handler, so it only needs a
// controlled page to load and no write before that.
function patchEditorScript(source, blankUrl) {
  const insert = "$iframe.replaceAll(replace);";
  const earlyWrite = /\n {2}populateIframe\(\);\n\};/u;
  if (!source.includes(insert) || !earlyWrite.test(source)) return source;
  return source
    .replace(
      insert,
      () => `$iframe.attr("src", ${JSON.stringify(blankUrl)});\n  ${insert}`,
    )
    .replace(earlyWrite, "\n};");
}

export function patchH5pIframeScript(requestPath, source, blankUrl) {
  if (EDITOR_SCRIPT.test(requestPath)) {
    return patchEditorScript(source, blankUrl);
  }
  if (PLAYER_SCRIPT.test(requestPath)) {
    return source + controlPlayerIframes(blankUrl);
  }
  return source;
}
