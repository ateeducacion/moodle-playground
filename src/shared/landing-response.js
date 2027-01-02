import { escapeHtml } from "./sw-url-rewrite.js";

// ADR-0058: attach the failure to the document that actually loads, never
// broadcast it for every navigation in the scope. WebKit does not always
// expose responseStatus in the navigation timing entry.
const marker = "moodle-playground:failed-navigation";

export async function markFailedNavigation(response) {
  if (response.status < 500) return response;
  const headers = new Headers(response.headers);
  const type = headers.get("content-type")?.split(";")[0].trim().toLowerCase();
  headers.delete("content-length");
  let html = await response.text();
  if (type !== "text/html") {
    // A marker in plain text or JSON would be visible text, not a DOM comment.
    // Keep diagnostics readable without interpreting their contents as markup.
    html = `<!doctype html><meta charset="utf-8"><title>Moodle Playground Error</title><body><pre>${escapeHtml(html)}</pre></body>`;
    headers.set("content-type", "text/html; charset=utf-8");
  }
  return new Response(`<!--${marker}-->${html}`, {
    status: response.status,
    statusText: response.statusText,
    headers,
  });
}

export function landingFailed(frameWindow) {
  const first = frameWindow.document.firstChild;
  if (first?.nodeType === 8 && first.data === marker) return true;
  return (
    frameWindow.performance?.getEntriesByType?.("navigation")[0]
      ?.responseStatus >= 500
  );
}
