---
id: ADR-0055
title: "Load a controlled blank page into H5P iframes before H5P writes to them"
status: Accepted
date: 2026-12-22
deciders: [erseco]
reviewers: []
related:
  issues: [467]
  prs: [471]
  sdds: []
  adrs: [ADR-0001]
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Claude Code"
  model: "Claude Opus 5.6"
---

# ADR-0055: Load a controlled blank page into H5P iframes before H5P writes to them

## Status

Accepted.

## Context

Moodle files only exist inside the PHP runtime. The Service Worker has to
intercept every request for them, and it only sees requests from documents it
controls.

H5P renders its player and its editor inside an iframe that it fills with
`contentDocument.write()`. The iframe starts as `about:blank`.

## Problem

Chromium does not let the Service Worker control an `about:blank` iframe, before
or after the write. Every H5P script and stylesheet went to the static host and
returned 404, so the activity stayed empty (#467). Firefox controls these iframes.

## Decision drivers

- H5P must render in Chromium and keep working in Firefox.
- All supported Moodle branches ship their own copy of the H5P library.
- The fix should stop acting once a browser controls the iframe by itself.

## Options considered

1. **Load a real page into the iframe, then let H5P write to it.** A document
   loaded from a URL in scope is controlled, and stays controlled after
   `document.write()`. The write has to wait for the load: an earlier write
   cancels it.
2. **Rewrite the H5P asset URLs to the scoped runtime URL.** This does not work.
   Requests from an uncontrolled iframe never reach the Service Worker, whatever
   their URL is.
3. **Patch H5P in the Moodle bundles.** This needs a patch for each library
   version and a rebuild of every bundle.

## Decision

Option 1, applied by the Service Worker to the script responses, as WordPress
Playground does for the block editor iframe. See `src/shared/sw-h5p-iframe.js`.

- `/playground/<scope>/<runtime>/__playground_blank__` returns an empty HTML page
  from the Service Worker. The scope is in the URL because an image in an H5P
  stylesheet only sends the stylesheet as its referrer, which has no scope. The
  Service Worker then uses the client URL, which survives a worker restart. Its
  in-memory client contexts do not.
- `h5p.js` gets a wrapper around `H5P.init()`. It loads the blank page into each
  uncontrolled H5P iframe and calls the original function after the loads.
- Moodle's `h5p/js/embed.js` stops waiting for H5P about one second after the
  embed page is complete. It then never resizes the player or sends xAPI
  statements. From `DOMContentLoaded`, an open document in a hidden iframe keeps
  the embed page loading until H5P has written its own document.
- `h5peditor-editor.js` gets the blank page as the iframe `src`, and loses its
  first write. Its load handler already does the same write.

## Consequences

- In Chromium, the load event of a page with H5P iframes waits for the H5P assets.
- In Chromium, `H5P.init()` finishes asynchronously when the page has H5P
  iframes. In a browser that controls them it stays synchronous.
- The editor patch depends on two lines of the upstream script. If they change,
  the script is served unchanged and the e2e test fails in Chromium.
- `mod_hvp` ships its own copy of H5P under another path and is not patched.
- Other code that writes assets into an `about:blank` iframe has the same
  problem in Chromium and can use the same blank page.

## Evidence

Playwright, 2026-12-22, `navigator.serviceWorker.controller` inside an iframe of
a controlled page, after `document.write()`:

| Iframe | Chromium 161 | Firefox 162 | WebKit 27.2 |
|---|---|---|---|
| `about:blank` or no `src` | null | set | set |
| Page in scope, written after its load | set | set | set |
| Page in scope, written before its load | null | set | null |

The deployed demo failed in the same way in Chromium 149, 159 and 161, with 21
requests returning 404. A plain H5P activity without other plugins failed too.

Moodle 5.3 in Chromium 161, with the script of the H5P package delayed by 3 s:

- Without the hidden iframe, the embed page was complete before the H5P script
  ran. The player stayed collapsed and no xAPI statement was sent.
- H5P called `init()` at 307 ms and the page was complete at 304 ms, so a hidden
  iframe created inside `init()` was too late.
- With a blank page URL outside the scope, `core/images/throbber.gif` returned
  404 after a Service Worker restart.

## Validation

- `tests/sw/sw-h5p-iframe.test.js` and `tests/sw/sw-entry.test.js`.
- `tests/e2e/h5p.spec.mjs`, in Chromium and Firefox.
