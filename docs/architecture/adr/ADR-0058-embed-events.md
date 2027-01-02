---
id: ADR-0058
title: "Report opt-in boot outcomes to the embedding page"
status: Accepted
date: 2027-01-02
deciders: [erseco]
reviewers: []
related:
  issues: [468]
  prs: [506]
  sdds: []
  adrs: []
supersedes: []
superseded_by: []
ai_assistance:
  tool: "Codex"
  model: "GPT-6"
---

# ADR-0058: Report opt-in boot outcomes to the embedding page

## Status

Accepted. See the [deployment guide](../../embedded-boot-events.md) for how to use it.

## Context

[Issue #468](https://github.com/ateeducacion/moodle-playground/issues/468)
asks how an organisation embedding Playground can measure whether visitors
reach Moodle. The host can count iframe insertions, but that count alone
cannot tell it whether Moodle reached its landing page.

## Problem

How can a host count successful and failed starts without receiving Moodle
content or requiring Playground to operate a collection service?

## Decision drivers

- Keep existing deployments silent by default.
- Give the host control over consent, aggregation, retention and forwarding.
- Make the complete payload small enough to audit and test exhaustively.

## Options considered

1. **Parent message only.** The embedding page can count outcomes locally.
   Standalone deployments get no reporting.
2. **Configurable HTTP endpoint.** Supports standalone forks but adds a
   network destination and requires decisions about request metadata and retries.
3. **Both.** Covers both cases but creates two delivery paths to audit and
   a risk of counting a start twice. No standalone requirement justifies this yet.

## Evidence

At commit `8827384`, `src/shell/main.js` handles worker `ready` before
the landing page has necessarily loaded. It also handles `frame-ready` on
later navigations and receives paths and error details. Forwarding those
messages would expose more than a boot outcome. Service worker setup can
also block startup before the remote frame loads.

## Decision

Adopt option 1. Only the outer Playground shell may send a usage message
to its immediate parent. Require both a deployment-controlled, single exact
HTTPS parent origin and an explicit per-boot opt-in from that parent.
Reject missing, wildcard or opaque origins. Never derive permission from a
URL parameter, blueprint or referrer. Stay silent in a top-level window.

After obtaining any required consent, the host sends
`{"type":"moodle-playground:enable","version":1}` to the exact Playground
origin. The shell checks both the configured origin and
`event.source === window.parent`. Accept only during startup. A missed or
late opt-in loses the outcome. Never delay boot, replay or persist it.
The host can revoke before delivery with the same checks and type
`moodle-playground:disable`. Revocation ends reporting for that attempt.

Send at most one of these complete messages using the configured origin
as the explicit target of `window.parent.postMessage`:

```json
{"type":"moodle-playground:boot","version":1,"outcome":"completed"}
```

```json
{"type":"moodle-playground:boot","version":1,"outcome":"failed"}
```

- **Completed** means the first landing frame is ready and the runtime is
  ready for the same attempt, in either order. This does not certify page content.
- **Failed** means startup stopped with a terminal error before completion,
  including blocked service worker setup. Ignore recoverable errors, such as
  an uncaught exception in a worker that already started: a boot that really
  fails still ends in a 5xx landing page.
- Close the attempt on either outcome, even when silent. Ignore stale frames,
  navigation and later errors. A fresh launch requires fresh opt-in.
- Close the attempt on `beforeunload` too. Firefox and WebKit reject the
  requests in flight when a navigation starts, and that is not a failed boot.
- A problem in this hook must never stop the boot.

Set `$CFG->allowframembedding = true` in the generated `config.php` of every
deployment. Otherwise Moodle sends [`X-Frame-Options: sameorigin`][xfo], the browser
refuses the landing page under a parent on another origin, and no embedded boot
can complete. That block does not depend on the reporting field, so the setting
does not either. A deployer who wants to limit the parents sends a
`frame-ancestors` policy with the Playground's own pages.

Build messages from constants. Exclude timestamps, durations, identifiers,
URLs, typed text, error details and blueprint metadata. Defer blueprint
events until there is a specific question about provisioning. Role switches
and page types would reveal activity beyond startup.

## Consequences

### Positive

A host can maintain two counters without adding a Playground analytics endpoint.

### Negative

Abandoned tabs, crashes and late opt-ins can go unobserved. Report completed
divided by observed outcomes only. Silence is unknown.

### Neutral

Existing internal messages and diagnostics remain independent of this hook.

## Risks

The host must verify the Playground origin, iframe window, version and exact
schema before counting. A host could correlate arrival time with its own
session data. The payload alone cannot guarantee anonymity. The deployer
must document any onward transfer, destination and retention.

Without a `frame-ancestors` policy any site can frame Moodle. That permits
clickjacking, against a demo site whose data stays in the visitor's browser.

## Validation

Before release, test in Chromium, Firefox and WebKit with separate origins:

- Assert zero usage messages by default, standalone, after revocation, with
  a mismatched origin or sibling sender, and after a late opt-in.
- Check both readiness orders, duplicate signals, navigation, terminal
  failures before and after frame creation, and a fresh retry.
- Compare received objects exactly with the two examples. Put sentinel
  values in URLs, blueprint names and errors. Verify none reach the parent.
- Confirm the hook adds no network requests or persistent storage writes.
- Embed a real boot with the sample in the guide, so that Moodle's own frame
  headers are part of the test. Regular WebKit runs skip it, because WebKit
  blocks the local HTTP server inside an HTTPS page.

## Follow-up work

Measure missed opt-ins on fast cached boots and slow first loads.
Consider a handshake only if the loss warrants an additional message.

## References

- [Proposal and constraints](https://github.com/ateeducacion/moodle-playground/issues/468)
- [Shell lifecycle](https://github.com/ateeducacion/moodle-playground/blob/8827384/src/shell/main.js)
- [Moodle 5.3, where `lib/weblib.php` sends the frame header][xfo]
- [HTML standard, cross-document messaging](https://html.spec.whatwg.org/multipage/web-messaging.html#web-messaging)

[xfo]: https://github.com/moodle/moodle/blob/e1db652ad257c0343e3fbb2c16c70629f91a551c/public/lib/weblib.php#L1652-L1654
