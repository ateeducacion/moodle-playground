// ADR-0058: one opt-in opportunity for the initial boot of this document.
export function observeBoot(host) {
  if (host.parent === host) return null;
  let origin;
  let consent;
  let closed = false;
  let runtime = false;
  let landing = false;

  function close() {
    closed = true;
    host.removeEventListener("message", receive);
    host.removeEventListener("beforeunload", close);
  }

  function receive({ source, origin: sender, data }) {
    if (
      source !== host.parent ||
      !sender.startsWith("https://") ||
      data?.version !== 1 ||
      Object.keys(data).length !== 2 ||
      (origin && sender !== origin)
    )
      return;
    if (data.type === "moodle-playground:disable") close();
    if (data.type === "moodle-playground:enable") consent = sender;
  }

  // The iframe load event can precede the config fetch. Store only the
  // sender origin until the deployment's allowlist is available.
  host.addEventListener("message", receive);
  // Firefox and WebKit reject the requests in flight when a navigation starts,
  // while this document still runs. Leaving the page is not a failed boot.
  host.addEventListener("beforeunload", close);
  return {
    configure(value) {
      // Not URL.canParse: older browsers lack it, and a throw here stops the boot.
      let url = null;
      try {
        url = new URL(value);
      } catch {
        // Missing or malformed: reporting stays off.
      }
      if (url?.protocol === "https:" && url.origin === value) origin = value;
      else close();
    },
    close,
    signal(kind) {
      if (closed) return;
      if (kind === "ready") runtime = true;
      if (kind === "frame-ready") landing = true;
      if (kind !== "error" && !(runtime && landing)) return;
      close();
      if (!origin || consent !== origin) return;
      host.parent.postMessage(
        {
          type: "moodle-playground:boot",
          version: 1,
          outcome: kind === "error" ? "failed" : "completed",
        },
        origin,
      );
    },
  };
}
