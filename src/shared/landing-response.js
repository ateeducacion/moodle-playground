// ADR-0058: attach the failure to the document that actually loads, never
// broadcast it for every navigation in the scope. WebKit does not always
// expose responseStatus in the navigation timing entry.
const marker = "moodle-playground:failed-navigation";

export async function markFailedNavigation(response) {
  if (
    response.status < 500 ||
    !response.headers.get("content-type")?.toLowerCase().startsWith("text/html")
  )
    return response;
  const headers = new Headers(response.headers);
  headers.delete("content-length");
  return new Response(`<!--${marker}-->${await response.text()}`, {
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
