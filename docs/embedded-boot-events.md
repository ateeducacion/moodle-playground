# Count starts in an embedded Playground

A site that embeds its own deployment can count how often Moodle reaches
its first page. Reporting is off by default. This feature adds no endpoint,
cookies, storage writes or requests. It is independent of error monitoring.

## Configure the deployment

Add this field to the existing `playground.config.json` on the **Playground**
server, substituting the origin of the **parent** page.

```json
{
  "bootEventParentOrigin": "https://courses.example.org"
}
```

Use one exact HTTPS origin as serialized by `location.origin`, including a
non-default port if applicable. Paths, trailing slashes and wildcards do
not work. Remove the field to disable the feature. URL parameters and
blueprints cannot enable it.

Moodle pages can be embedded from any origin, with or without this field. To
limit which sites can embed your deployment, configure your web server to send
this header with `index.html` and `remote.html`:

```text
Content-Security-Policy: frame-ancestors 'self' https://courses.example.org
```

## Embed after consent

Run the following on the parent page after obtaining any required consent.
Change the URL to your own Playground installation. The counters stay in memory.

```html
<iframe id="play" title="Moodle Playground"></iframe>
<script>
  const frame = document.querySelector("#play");
  const url = new URL("https://play.example.org/moodle/");
  const counts = { completed: 0, failed: 0 };
  let enabled = true;

  function send(type) {
    frame.contentWindow.postMessage({ type, version: 1 }, url.origin);
  }

  window.addEventListener("message", ({ origin, source, data }) => {
    if (!enabled || origin !== url.origin || source !== frame.contentWindow) return;
    if (data?.type !== "moodle-playground:boot" || data.version !== 1 ||
        Object.keys(data).length !== 3 ||
        !["completed", "failed"].includes(data.outcome)) return;
    counts[data.outcome]++;
    enabled = false; // The shell can reload later: count only its first boot.
  });

  frame.addEventListener("load", () => {
    if (enabled) send("moodle-playground:enable");
  });
  frame.src = url.href;

  // Call this from the site's consent withdrawal handler.
  function withdrawConsent() {
    enabled = false;
    send("moodle-playground:disable");
  }
</script>
```

Only the immediate parent can opt in. Each new shell document starts
without consent. A disable message closes the current opportunity, even
if another enable follows. Resetting the playground does not open a new
reporting window, but some actions reload the shell: applying another PHP,
Moodle or OPcache setting, importing a blueprint, and the first visit, while
the Service Worker takes control. That is why the sample sends enable on every
`load` until it receives an outcome, and then stops. To count another boot, set
`enabled` to `true` and reload the iframe.

## Interpret the results

The complete set of possible messages is:

```json
{"type":"moodle-playground:boot","version":1,"outcome":"completed"}
```

```json
{"type":"moodle-playground:boot","version":1,"outcome":"failed"}
```

- **Completed** means both the runtime and the first landing frame reported
  readiness. This does not verify the page content or a successful login.
- **Failed** means the shell detected a startup failure before completion.
  No error detail, page URL, blueprint, role, timestamp or identifier is included.
- **Silence** is unknown. A fast boot or early failure can finish before the
  enable message arrives. Missing configuration, a closed tab, leaving the
  page or an interrupted load can also leave no result. There is no replay.

Count at most one result per initial boot. Compute the success rate only
among observed outcomes. The parent can associate message arrival with
a session, so review consent, retention and any forwarding destination
before collecting data. See [ADR-0058](architecture/adr/ADR-0058-embed-events.md).
