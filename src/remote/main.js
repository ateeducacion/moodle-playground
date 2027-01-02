import { loadBlueprint } from "../blueprint/index.js";
import { expandShorthand } from "../blueprint/shorthand.js";
import { parseBlueprintSource } from "../blueprint/source.js";
import { loadPlaygroundConfig } from "../shared/config.js";
import { landingFailed } from "../shared/landing-response.js";
import { buildScopedSitePath } from "../shared/paths.js";
import { createInstanceId, createShellChannel } from "../shared/protocol.js";
import { acquireScopeOwnership } from "../shared/scope-ownership.js";
import {
  isServiceWorkerUnsupportedError,
  registerVersionedServiceWorker,
} from "../shared/service-worker-version.js";
import { saveSessionState } from "../shared/storage.js";
import {
  resolveRuntimeConfig,
  resolveRuntimeSelection,
  shouldTraceRuntimeSelection,
} from "../shared/version-resolver.js";

const overlayEl = document.querySelector(".remote-boot__card");
const titleEl = document.querySelector("#remote-title");
const statusEl = document.querySelector("#remote-status");
const progressFillEl = document.querySelector("#progress-fill");
const progressPercentEl = document.querySelector("#progress-percent");
const frameEl = document.querySelector("#remote-frame");
const SW_RESET_KEY_PREFIX = "moodle-playground:sw-reset";
const CONTROL_RELOAD_KEY_PREFIX = "moodle-playground:remote-sw-controlled";
let phpWorker;
const instanceId =
  new URL(window.location.href).searchParams.get("instance") ||
  createInstanceId();
let releaseScope;
let disposed = false;
let bootstrapTask;
window.addEventListener("pagehide", () => {
  disposed = true;
  phpWorker?.terminate();
  // Drain any preparation already in flight before another tab can reset data.
  bootstrapTask.then(
    () => releaseScope?.(),
    () => releaseScope?.(),
  );
});
window.addEventListener("pageshow", (event) => {
  if (event.persisted) window.location.reload();
});
let activePath = "/";
let frameWatchTimer = 0;
let lastAnnouncedFrameHref = "";
let frameRecoveryTimer = 0;
let frameRecoveryAttempted = false;
// The page the frame is navigating away from. It stays in the frame until the
// requested one commits, so it must not be taken for the navigation's result.
let outgoingFrameDocument = null;
// The URL navigateFrame last sent the frame to, until the frame settles on a
// page. The iframe's src attribute keeps that URL after in-site clicks, so it
// can't tell which page the frame shows.
let pendingFrameHref = "";
let dotsTimer = 0;
let dotsCount = 0;

function startDotsAnimation() {
  if (dotsTimer) return;
  if (titleEl && !titleEl.querySelector(".dots")) {
    titleEl.innerHTML = `Preparing Moodle Playground<span class="dots"><span>.</span><span>.</span><span>.</span></span>`;
  }
  const dots = titleEl?.querySelectorAll(".dots span");
  if (!dots?.length) return;
  dotsTimer = setInterval(() => {
    dotsCount = (dotsCount + 1) % 4;
    dots.forEach((dot, i) => {
      dot.style.visibility = i < dotsCount ? "visible" : "hidden";
    });
  }, 400);
}

function stopDotsAnimation() {
  if (dotsTimer) {
    clearInterval(dotsTimer);
    dotsTimer = 0;
  }
}

function cleanProgressDetail(detail) {
  if (!detail) return "";
  // Strip leading timing like "[1234ms] " or "[1234ms config] "
  // and trailing timing like " [350ms]"
  return detail
    .replace(/^\[\d+ms[^\]]*\]\s*/u, "")
    .replace(/\s*\[\d+ms\]\s*$/u, "")
    .trim();
}

function normalizeScopeFragment(value) {
  return String(value || "").replace(/[^A-Za-z0-9_]/gu, "_");
}

function setOverlayVisible(isVisible) {
  overlayEl?.classList.toggle("is-hidden", !isVisible);
  if (isVisible) {
    startDotsAnimation();
  } else {
    stopDotsAnimation();
  }
}

function setRemoteProgress(detail, progress) {
  if (statusEl && detail) {
    statusEl.textContent = cleanProgressDetail(detail);
  }
  if (typeof progress === "number") {
    const pct = Math.round(Math.min(1, Math.max(0, progress)) * 100);
    if (progressFillEl) {
      progressFillEl.style.width = `${pct}%`;
    }
    if (progressPercentEl) {
      progressPercentEl.textContent = `${pct}%`;
    }
  }
}

// Mirror a shell message on the boot overlay. An error's detail may carry its
// stack for the shell logs, so the overlay shows its short summary instead.
function showOnOverlay(message) {
  if (message?.kind === "progress") {
    setRemoteProgress(message.detail, message.progress);
  }
  if (message?.kind === "error") {
    setRemoteProgress(message.summary || message.detail);
  }
}

function emit(scopeId, message) {
  showOnOverlay(message);

  const channel = new BroadcastChannel(createShellChannel(scopeId, instanceId));
  channel.postMessage(message);
  channel.close();
}

function traceRuntimeSelection(scopeId, debug, profile, stage, detail) {
  if (!shouldTraceRuntimeSelection({ debug, profile })) {
    return;
  }

  emit(scopeId, {
    kind: "trace",
    detail: `[runtime-selection][remote:${stage}] ${detail}`,
  });
}

async function registerRuntimeServiceWorker() {
  const registration = await registerVersionedServiceWorker(
    new URL("../../sw.bundle.js", import.meta.url),
    {
      scope: "./",
    },
  );
  await navigator.serviceWorker?.ready;
  return registration;
}

/**
 * Show a Service Worker failure in the boot overlay and forward it to the
 * shell, which owns the monitoring client. A missing API (iOS Safari private
 * browsing, an insecure origin) is an environment limitation, so it travels as
 * a warning under its own group instead of as a runtime error.
 */
function reportServiceWorkerFailure(scopeId, error) {
  const unsupported = isServiceWorkerUnsupportedError(error);
  const detail = unsupported
    ? error.message
    : `Service Worker registration failed: ${error?.message || error}`;

  setOverlayVisible(true);
  emit(scopeId, {
    kind: "error",
    terminal: true,
    detail,
    level: unsupported ? "warning" : "error",
    source: unsupported
      ? "service-worker-unsupported"
      : "service-worker-registration",
  });
}

async function deleteIndexedDbDatabase(name) {
  await new Promise((resolve) => {
    const request = indexedDB.deleteDatabase(name);
    request.onsuccess = () => resolve();
    request.onerror = () => resolve();
    request.onblocked = () => resolve();
  });
}

async function resetOpfsStorage() {
  try {
    const root = await navigator.storage.getDirectory();
    await root.removeEntry("moodle-persist", { recursive: true });
    return true;
  } catch {
    return false;
  }
}

async function resetRuntimeIndexedDb({
  scopeId,
  runtimeId,
  includePersistentOverlay = false,
}) {
  let cleared = false;

  // Clear OPFS persistent storage (used by @php-wasm/web mount handler)
  if (includePersistentOverlay) {
    const opfsCleared = await resetOpfsStorage();
    cleared = cleared || opfsCleared;
  }

  // Also clear any legacy IndexedDB databases
  if (!indexedDB.databases) {
    return cleared;
  }

  const scopeFragment = normalizeScopeFragment(scopeId);
  const runtimeFragment = normalizeScopeFragment(runtimeId);
  const runtimeStorageMarkers = [
    `moodle_${scopeFragment}_${runtimeFragment}`,
    `${scopeFragment}_${runtimeFragment}`,
  ];
  const dbs = await indexedDB.databases();

  for (const db of dbs) {
    const name = db?.name || "";
    if (!name) {
      continue;
    }

    const isCurrentRuntimeDb = runtimeStorageMarkers.some((fragment) =>
      name.includes(fragment),
    );
    const isPersistentOverlay =
      includePersistentOverlay && (name === "/persist" || name === "/config");

    if (!isCurrentRuntimeDb && !isPersistentOverlay) {
      continue;
    }

    await deleteIndexedDbDatabase(name);
    cleared = true;
  }

  return cleared;
}

async function resetRuntimeStorage({
  scopeId,
  runtimeId,
  includePersistentOverlay = false,
  resetNonce = "",
} = {}) {
  const resetKey = `${SW_RESET_KEY_PREFIX}:${scopeId}:${runtimeId}:${includePersistentOverlay ? "full" : "soft"}:${resetNonce}`;
  if (window.sessionStorage.getItem(resetKey) === "1") {
    return false;
  }

  let cleared = false;

  if (scopeId && runtimeId) {
    const clearedIndexedDb = await resetRuntimeIndexedDb({
      scopeId,
      runtimeId,
      includePersistentOverlay,
    });
    cleared = cleared || clearedIndexedDb;
  }

  window.sessionStorage.setItem(resetKey, "1");
  return cleared;
}

async function waitForServiceWorkerControl() {
  if (!navigator.serviceWorker?.controller) {
    await new Promise((resolve, reject) => {
      const timeoutId = window.setTimeout(() => {
        reject(new Error("Timed out waiting for service worker control."));
      }, 10000);

      navigator.serviceWorker?.addEventListener(
        "controllerchange",
        () => {
          window.clearTimeout(timeoutId);
          resolve();
        },
        { once: true },
      );
    });
  }
}

function configureRuntimeServiceWorker({ addonProxyUrl }) {
  if (!navigator.serviceWorker?.controller) {
    return;
  }

  navigator.serviceWorker.controller.postMessage({
    kind: "configure-service-worker",
    addonProxyUrl: addonProxyUrl || null,
  });
}

function ensureRemoteServiceWorkerControl(scopeId, runtimeId) {
  if (navigator.serviceWorker?.controller) {
    window.sessionStorage.removeItem(
      `${CONTROL_RELOAD_KEY_PREFIX}:${scopeId}:${runtimeId}`,
    );
    return false;
  }

  const key = `${CONTROL_RELOAD_KEY_PREFIX}:${scopeId}:${runtimeId}`;
  if (window.sessionStorage.getItem(key) === "1") {
    return false;
  }

  window.sessionStorage.setItem(key, "1");
  window.location.reload();
  return true;
}

function describeWorkerError(event) {
  return [
    event.message || "php-worker failed before signalling readiness.",
    event.filename ? `file=${event.filename}` : "",
    event.lineno ? `line=${event.lineno}` : "",
    event.colno ? `col=${event.colno}` : "",
  ]
    .filter(Boolean)
    .join(" | ");
}

// The timeout alone cannot tell a slow 4 MB bundle download from a worker
// that loaded and hung. Sent as Sentry `extra`, never in the message, which
// is the grouping key.
function workerLoadDiagnostics(workerUrl) {
  return {
    workerScript: performance.getEntriesByName(workerUrl.href).length
      ? "downloaded"
      : "not downloaded",
    visibility: document.visibilityState,
    connection: navigator.connection?.effectiveType,
    downlinkMbps: navigator.connection?.downlink,
  };
}

async function waitForPhpWorkerReady(scopeId, runtimeId, worker, workerUrl) {
  return new Promise((resolve, reject) => {
    const fail = (error) => {
      window.clearTimeout(timeoutId);
      worker.removeEventListener("message", onWorkerMessage);
      worker.removeEventListener("error", onWorkerError);
      reject(error);
    };
    const timeoutId = window.setTimeout(() => {
      const error = new Error(
        `Timed out while waiting for php-worker readiness for ${runtimeId}.`,
      );
      error.diagnostics = workerLoadDiagnostics(workerUrl);
      fail(error);
    }, 15000);

    // A script that fails to load must fail the boot now, once, instead of
    // also tripping the timeout 15 s later.
    const onWorkerError = (event) =>
      fail(new Error(describeWorkerError(event)));

    const onWorkerMessage = (event) => {
      const message = event.data;
      if (message?.kind === "worker-startup-error") {
        fail(new Error(message.detail || "php-worker failed during startup."));
        return;
      }

      if (message?.kind !== "worker-ready") {
        return;
      }

      if (message.scopeId !== scopeId) {
        return;
      }

      window.clearTimeout(timeoutId);
      worker.removeEventListener("message", onWorkerMessage);
      worker.removeEventListener("error", onWorkerError);
      // Resolve with the message so callers can read the worker's
      // best-known initial landing path (e.g. the blueprint landingPage).
      resolve(message);
    };

    worker.addEventListener("message", onWorkerMessage);
    worker.addEventListener("error", onWorkerError);
  });
}

function extractUnscopedPath(locationLike, scopeId, runtimeId) {
  const url = new URL(String(locationLike), window.location.origin);
  const match = url.pathname.match(/\/playground\/([^/]+)\/([^/]+)(\/.*)?$/u);
  if (match && match[1] === scopeId && match[2] === runtimeId) {
    return `${match[3] || "/"}${url.search}${url.hash}`;
  }

  return `${url.pathname}${url.search}${url.hash}`;
}

function emitNavigation(scopeId, runtimeId, href) {
  emit(scopeId, {
    kind: "navigate",
    path: extractUnscopedPath(href, scopeId, runtimeId),
  });
}

function buildEntryUrl(scopeId, runtimeId, path) {
  return new URL(
    buildScopedSitePath(scopeId, runtimeId, path),
    window.location.origin,
  );
}

function finalizeFrameReady(scopeId, runtimeId) {
  let path = activePath;
  let href = buildEntryUrl(scopeId, runtimeId, path).toString();
  let frameDocument = null;
  let failed = false;

  try {
    const frameWindow = frameEl.contentWindow;
    const currentHref = frameWindow?.location?.href;
    if (!currentHref || currentHref === "about:blank") {
      return false;
    }
    frameDocument = frameWindow?.document || null;
    if (
      !frameDocument?.body ||
      frameDocument === outgoingFrameDocument ||
      isFrameDocumentStalled()
    ) {
      return false;
    }
    failed = landingFailed(frameWindow);
    href = currentHref;
    path = extractUnscopedPath(href, scopeId, runtimeId);
  } catch {
    return false;
  }

  activePath = path;
  pendingFrameHref = "";
  setOverlayVisible(false);

  if (href !== lastAnnouncedFrameHref) {
    lastAnnouncedFrameHref = href;
    emit(scopeId, {
      kind: "frame-ready",
      ...(failed ? { failed: true } : {}),
      detail: `Iframe loaded for ${runtimeId}.`,
      path,
    });
    emitNavigation(scopeId, runtimeId, href);
  }

  return true;
}

function clearFrameRecoveryTimer() {
  if (!frameRecoveryTimer) {
    return;
  }

  window.clearTimeout(frameRecoveryTimer);
  frameRecoveryTimer = 0;
}

function isFrameDocumentStalled() {
  try {
    const frameWindow = frameEl.contentWindow;
    const frameDocument = frameWindow?.document;
    if (!frameWindow || !frameDocument) {
      return false;
    }

    if (
      !frameWindow.location.href ||
      frameWindow.location.href === "about:blank"
    ) {
      return false;
    }

    const bodyHtml = frameDocument.body?.innerHTML || "";
    return (
      frameDocument.readyState === "loading" &&
      bodyHtml.trim() === "" &&
      Boolean(frameDocument.title)
    );
  } catch {
    return false;
  }
}

function scheduleFrameRecovery(scopeId, runtimeId) {
  clearFrameRecoveryTimer();
  frameRecoveryTimer = window.setTimeout(() => {
    frameRecoveryTimer = 0;
    // No new document yet (a download, a 204, a slow page): stop waiting for
    // one so the watch can settle on what the frame shows.
    outgoingFrameDocument = null;

    if (frameRecoveryAttempted || !isFrameDocumentStalled()) {
      return;
    }

    setRemoteProgress("Recovering a stalled Moodle page load.");
    navigateFrame(scopeId, runtimeId, activePath || "/", { force: true });
    // navigateFrame re-arms recovery for a new navigation; this is a retry.
    frameRecoveryAttempted = true;
  }, 4000);
}

function startFrameWatch(scopeId, runtimeId) {
  if (frameWatchTimer) {
    window.clearInterval(frameWatchTimer);
  }

  scheduleFrameRecovery(scopeId, runtimeId);
  frameWatchTimer = window.setInterval(() => {
    if (finalizeFrameReady(scopeId, runtimeId)) {
      window.clearInterval(frameWatchTimer);
      frameWatchTimer = 0;
    }
  }, 150);
}

function currentFrameHref() {
  try {
    return frameEl.contentWindow?.location?.href || "";
  } catch {
    return ""; // Cross-origin: navigate rather than guess.
  }
}

function navigateFrame(scopeId, runtimeId, path, { force = false } = {}) {
  const entryUrl = buildEntryUrl(scopeId, runtimeId, path);
  const entryHref = entryUrl.toString();

  // Skip a request for the page the frame is already loading or showing (the
  // shell repeats the boot navigation on "ready"), so it isn't loaded twice.
  if (!force && (pendingFrameHref || currentFrameHref()) === entryHref) {
    return;
  }

  clearFrameRecoveryTimer();
  frameRecoveryAttempted = false;
  activePath = path;
  pendingFrameHref = entryHref;
  if (force) {
    lastAnnouncedFrameHref = "";
  }
  setOverlayVisible(true);
  startFrameWatch(scopeId, runtimeId);

  try {
    outgoingFrameDocument = frameEl.contentWindow?.document || null;
  } catch {
    outgoingFrameDocument = null; // Cross-origin: the watch can't read it.
  }
  if (frameEl.src !== entryHref) {
    frameEl.src = entryHref;
  } else if (frameEl.contentWindow) {
    frameEl.contentWindow.location.href = entryHref;
  }
}

function bindFrameNavigation(scopeId, runtimeId) {
  frameEl.addEventListener("load", () => {
    finalizeFrameReady(scopeId, runtimeId);
  });
}

function bindShellCommands(scopeId, runtimeId) {
  window.addEventListener("message", (event) => {
    if (event.origin !== window.location.origin) {
      return;
    }

    const message = event.data;
    if (message?.kind === "navigate-site") {
      navigateFrame(scopeId, runtimeId, message.path || "/");
      return;
    }

    if (message?.kind === "refresh-site") {
      // A forced GET, never location.reload(): reloading a page rendered from
      // a POST would resubmit it (ADR-0035 forbids replaying mutations).
      navigateFrame(scopeId, runtimeId, activePath || "/", { force: true });
      return;
    }

    if (message?.kind === "capture-phpinfo") {
      phpWorker?.postMessage({
        kind: "capture-phpinfo",
        scopeId,
        runtimeId,
      });
    }

    if (message?.kind === "flush-persistence") {
      phpWorker?.postMessage({ kind: "flush-persistence" });
    }

    if (message?.kind === "run-command") {
      const { id, command } = message;
      phpWorker?.postMessage({ kind: "run-command", id, command });
    }

    if (message?.kind === "cancel-command") {
      phpWorker?.postMessage({ kind: "cancel-command", id: message.id });
    }

    if (message?.kind === "list-commands") {
      phpWorker?.postMessage({ kind: "list-commands" });
    }
  });
}

async function bootstrapRemote() {
  const url = new URL(window.location.href);
  const scopeId = url.searchParams.get("scope");
  releaseScope = await acquireScopeOwnership(scopeId);
  if (disposed) {
    releaseScope();
    return;
  }
  const requestedRuntimeId = url.searchParams.get("runtime");
  const requestedPath = url.searchParams.get("path") || "/";
  const cleanBoot = url.searchParams.get("clean") === "1";
  const resetNonce = url.searchParams.get("reload") || "";
  const phpVersion = url.searchParams.get("phpVersion") || null;
  const moodleBranch = url.searchParams.get("moodleBranch") || null;
  const addonProxyUrl = url.searchParams.get("addonProxyUrl") || null;
  const phpCorsProxyUrl = url.searchParams.get("phpCorsProxyUrl") || null;
  const debug = url.searchParams.get("debug") || null;
  const profile = url.searchParams.get("profile") || null;
  const opcache = url.searchParams.get("opcache") || null;
  const cron = url.searchParams.get("cron") || null;
  const db = url.searchParams.get("db") || null;
  activePath = requestedPath;
  const config = await loadPlaygroundConfig();
  let blueprint = loadBlueprint(scopeId);
  // If sessionStorage has no blueprint (first load, or session cleared),
  // fetch the default blueprint directly instead of relying on the shell
  // having saved it first — avoids a race condition on cold start.
  if (!blueprint && config.defaultBlueprintUrl) {
    try {
      const response = await fetch(
        new URL(config.defaultBlueprintUrl, window.location.href),
        { cache: "no-store" },
      );
      if (response.ok) {
        // Same parser as the shell's resolver, so a YAML default works too.
        ({ blueprint } = await parseBlueprintSource(await response.text(), {
          hint: config.defaultBlueprintUrl,
        }));
        // Same expansion as the shell's resolver (ADR-0051), so checkpoints
        // index the same step list.
        blueprint = expandShorthand(blueprint);
        console.log("[blueprint] remote: resolved from defaultBlueprintUrl.");
      }
    } catch {
      // Fall through — worker will boot without blueprint steps
    }
  }
  const selection = resolveRuntimeSelection({
    runtimeId: requestedRuntimeId,
    phpVersion,
    moodleBranch,
  });
  const runtime = resolveRuntimeConfig(config, selection);
  if (!runtime) {
    throw new Error("Unable to resolve a runtime configuration.");
  }
  traceRuntimeSelection(
    scopeId,
    debug,
    profile,
    "resolved",
    `requestedRuntimeId=${requestedRuntimeId || "null"} requestedPhp=${phpVersion || "null"} requestedMoodleBranch=${moodleBranch || "null"} -> runtimeId=${selection.runtimeId} php=${selection.phpVersion} moodleBranch=${selection.moodleBranch} runtimeConfig=${runtime.id}`,
  );
  setOverlayVisible(true);

  if (
    await resetRuntimeStorage({
      scopeId,
      runtimeId: selection.runtimeId,
      includePersistentOverlay: cleanBoot,
      resetNonce,
    })
  ) {
    window.location.reload();
    return;
  }

  emit(scopeId, {
    kind: "progress",
    title: "Preparing runtime",
    detail: `Registering service worker for ${runtime.label}.`,
    progress: 0.08,
  });

  try {
    await registerRuntimeServiceWorker();
  } catch (error) {
    // Without a Service Worker nothing downstream can run; surface the reason
    // instead of failing later with an opaque timeout or a blank frame.
    reportServiceWorkerFailure(scopeId, error);
    return;
  }

  if (ensureRemoteServiceWorkerControl(scopeId, selection.runtimeId)) {
    return;
  }
  await waitForServiceWorkerControl();
  configureRuntimeServiceWorker({ addonProxyUrl });
  setRemoteProgress("Service Worker ready and controlling this tab.");

  if (disposed) return;
  let workerUrl;
  if (!phpWorker) {
    workerUrl = new URL("../../dist/php-worker.bundle.js", import.meta.url);
    workerUrl.searchParams.set("scope", scopeId);
    workerUrl.searchParams.set("instance", instanceId);
    workerUrl.searchParams.set("runtime", selection.runtimeId);
    if (selection.phpVersion) {
      workerUrl.searchParams.set("phpVersion", selection.phpVersion);
    }
    if (selection.moodleBranch) {
      workerUrl.searchParams.set("moodleBranch", selection.moodleBranch);
    }
    if (phpCorsProxyUrl) {
      workerUrl.searchParams.set("phpCorsProxyUrl", phpCorsProxyUrl);
    }
    if (debug) {
      workerUrl.searchParams.set("debug", debug);
    }
    if (profile) {
      workerUrl.searchParams.set("profile", profile);
    }
    if (opcache) {
      workerUrl.searchParams.set("opcache", opcache);
    }
    if (db) {
      workerUrl.searchParams.set("db", db);
    }
    traceRuntimeSelection(
      scopeId,
      debug,
      profile,
      "worker-url",
      workerUrl.toString(),
    );
    phpWorker = new Worker(workerUrl, { type: "module" });
  }
  // Listen to the shell channel so we can pick up bootstrap progress
  // messages from the worker and display them on the loading overlay.
  const shellChannel = new BroadcastChannel(
    createShellChannel(scopeId, instanceId),
  );
  shellChannel.addEventListener("message", (event) => {
    const msg = event.data;
    showOnOverlay(msg);
    if (msg?.kind === "ready") {
      setRemoteProgress(msg.detail, 1);
      // If bootstrap returns a readyPath (e.g. "/my/" after auto-login),
      // override the stale path so we don't sit on a previous session's
      // install.php or other outdated path. Only force-navigate when it
      // differs from where we already pointed the frame — when the initial
      // navigation already used the correct path, this is a no-op and the
      // frame is navigated exactly once.
      if (msg.path && msg.path !== activePath) {
        activePath = msg.path;
        navigateFrame(scopeId, selection.runtimeId, activePath, {
          force: true,
        });
      }
    }
  });

  const workerReadyPromise = waitForPhpWorkerReady(
    scopeId,
    selection.runtimeId,
    phpWorker,
    workerUrl,
  );
  phpWorker.postMessage({
    kind: "configure-blueprint",
    blueprint,
    runtimeParams: {
      scopeId,
      instanceId,
      runtimeId: selection.runtimeId,
      phpVersion: selection.phpVersion,
      moodleBranch: selection.moodleBranch,
      phpCorsProxyUrl,
      debug,
      profile,
      opcache,
      cron,
      db,
      forceCleanBoot: cleanBoot,
    },
  });
  // The worker cannot see tab visibility, and cron only runs in a visible tab.
  const postVisibility = () =>
    phpWorker?.postMessage({
      kind: "page-visibility",
      visible: document.visibilityState !== "hidden",
    });
  document.addEventListener("visibilitychange", postVisibility);
  if (document.visibilityState === "hidden") postVisibility();
  const workerReadyMessage = await workerReadyPromise;
  // Errors before readiness fail the boot inside waitForPhpWorkerReady().
  // Later ones are not terminal: an uncaught exception does not stop the worker,
  // and a boot that really fails ends in a 5xx landing page.
  phpWorker.addEventListener("error", (event) => {
    const detail = describeWorkerError(event);
    setRemoteProgress(detail);
    emit(scopeId, { kind: "error", detail });
  });

  saveSessionState(scopeId, {
    runtimeId: selection.runtimeId,
    path: requestedPath,
  });

  bindShellCommands(scopeId, selection.runtimeId);
  bindFrameNavigation(scopeId, selection.runtimeId);
  // The shell already resolves `requestedPath` to the user's intended path
  // (a restored deep-link, or the blueprint landingPage / configured
  // landingPath on a cold boot), so it is the best target for the first
  // navigation. Only fall back to the worker's pre-bootstrap landing-page
  // hint when no explicit path was requested ("/"), so we don't kick the
  // first PHP request at a default root that bootstrap will only redirect
  // away from. This first navigation also triggers bootstrap.
  const initialPath =
    requestedPath && requestedPath !== "/"
      ? requestedPath
      : workerReadyMessage?.initialPath || config.landingPath || requestedPath;
  activePath = initialPath;
  // This first navigation triggers bootstrap: the worker boots on the first
  // PHP request, so its "ready" message (handled above) always comes later.
  navigateFrame(scopeId, selection.runtimeId, activePath);
  setRemoteProgress("Loading Moodle…", 0.98);
}

bootstrapTask = bootstrapRemote();
bootstrapTask.catch((error) => {
  const url = new URL(window.location.href);
  const scopeId = url.searchParams.get("scope");
  const message = String(error?.message || error);
  setOverlayVisible(true);
  emit(scopeId, {
    kind: "error",
    terminal: true,
    summary: message,
    // Firefox stacks omit the message, including the ownership-conflict advice.
    detail: error?.stack?.includes(message)
      ? error.stack
      : `${message}\n${error?.stack || ""}`.trim(),
    diagnostics: error?.diagnostics,
  });
});
