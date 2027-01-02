import {
  clearBlueprint,
  encodeBlueprintParam,
  parseBlueprint,
  resolveBlueprint,
  saveBlueprint,
  validateBlueprint,
} from "../blueprint/index.js";
import { parseBlueprintSource } from "../blueprint/source.js";
import { BUILD_VERSION } from "../generated/build-version.js";
import {
  isOpcacheEnabled,
  opcacheUrlParam,
} from "../runtime/config-template.js";
import {
  fetchManifest,
  parseReleaseVersion,
  resolveManifestUrl,
} from "../runtime/manifest.js";
import { loadPlaygroundConfig } from "../shared/config.js";
import {
  captureException,
  captureMessage,
  initMonitoring,
  runtimeErrorExtra,
} from "../shared/monitoring.js";
import { blueprintSourceKey, resolveRemoteUrl } from "../shared/paths.js";
import {
  createInstanceId,
  createShellChannel,
  formatErrorDetail,
  SNAPSHOT_VERSION,
} from "../shared/protocol.js";
import {
  isServiceWorkerUnsupportedError,
  registerVersionedServiceWorker,
} from "../shared/service-worker-version.js";
import {
  clearScopeSession,
  getOrCreateScopeId,
  loadSessionState,
  saveSessionState,
} from "../shared/storage.js";
import {
  DEFAULT_PHP_VERSION,
  getCompatiblePhpVersions,
  MOODLE_BRANCHES,
  parseQueryParams,
  resolveRuntimeSelection,
  shouldTraceRuntimeSelection,
} from "../shared/version-resolver.js";
import { initBlueprintEditor } from "./blueprint-editor.js";
import { escapeHtml } from "./blueprint-editor-core.js";
import { observeBoot } from "./boot-events.js";
import { initCliConsole } from "./cli-console.js";

const els = {
  addressForm: document.querySelector("#address-form"),
  address: document.querySelector("#address-input"),
  blueprintEditorMount: document.querySelector("#blueprint-editor"),
  blueprintPanel: document.querySelector("#blueprint-panel"),
  blueprintStatus: document.querySelector("#blueprint-status"),
  blueprintTab: document.querySelector("#blueprint-tab"),
  blueprintTextarea: document.querySelector("#blueprint-textarea"),
  clearLogs: document.querySelector("#clear-logs-button"),
  copyBlueprintButton: document.querySelector("#copy-button"),
  copyLogs: document.querySelector("#copy-logs-button"),
  exportButton: document.querySelector("#export-button"),
  importInput: document.querySelector("#import-input"),
  runButton: document.querySelector("#run-button"),
  frame: document.querySelector("#site-frame"),
  logPanel: document.querySelector("#log-panel"),
  logsPanel: document.querySelector("#logs-panel"),
  logsTab: document.querySelector("#logs-tab"),
  panelToggle: document.querySelector("#panel-toggle-button"),
  phpInfoFrame: document.querySelector("#phpinfo-frame"),
  phpInfoPanel: document.querySelector("#phpinfo-panel"),
  phpInfoTab: document.querySelector("#phpinfo-tab"),
  refreshPhpInfoButton: document.querySelector("#refresh-phpinfo-button"),
  home: document.querySelector("#home-button"),
  back: document.querySelector("#back-button"),
  panelClose: document.querySelector("#panel-close-button"),
  refresh: document.querySelector("#refresh-button"),
  reset: document.querySelector("#reset-button"),
  infoMoodleVersion: document.querySelector("#info-moodle-version"),
  infoPhpVersion: document.querySelector("#info-php-version"),
  infoOpcache: document.querySelector("#info-opcache"),
  configStatus: document.querySelector("#config-status"),
  configWarning: document.querySelector("#config-warning"),
  configReloadNote: document.querySelector("#config-reload-note"),
  configApply: document.querySelector("#config-apply"),
  runtimeIdChip: document.querySelector("#runtime-id-chip"),
  runtimeIdValue: document.querySelector("#runtime-id-value"),
  moodleReleaseValue: document.querySelector("#moodle-release-value"),
  buildIdChip: document.querySelector("#build-id-chip"),
  buildIdValue: document.querySelector("#build-id-value"),
  infoPanel: document.querySelector("#info-panel"),
  infoTab: document.querySelector("#info-tab"),
  sidePanel: document.querySelector("#side-panel"),
  workspace: document.querySelector("#workspace"),
};

const scopeId = getOrCreateScopeId();
let instanceId;
const blueprintEditor = initBlueprintEditor({
  mount: els.blueprintEditorMount,
  textarea: els.blueprintTextarea,
  statusEl: els.blueprintStatus,
  runButton: els.runButton,
  copyButton: els.copyBlueprintButton,
});
const cliConsole = initCliConsole({
  postToRemote,
  reloadSite: () => postToRemote({ kind: "refresh-site" }),
});
let config;
const bootEvents = observeBoot(window);
let currentRuntimeId;
let currentPhpVersion = DEFAULT_PHP_VERSION;
let currentMoodleBranch = null;
let currentAddonProxyUrl = null;
let currentPhpCorsProxyUrl = null;
let currentDebugParam = null;
let currentProfileParam = null;
let currentOpcacheParam = null;
let currentCronParam = null;
// `?db=mysql`: MySQL dialect on SQLite (experimental). See ADR-0056.
let currentDbParam = null;
let currentPath = "/";
// Set while the user types in the address bar, cleared on submit or blur.
let addressEdited = false;
// In-shell navigation history for the toolbar Back button. The iframe's own
// session history is not usable here (navigations happen across nested frames
// and service-worker scopes), so the shell tracks visited paths itself.
const backStack = [];
let suppressBackPush = false;
let channel;
let serviceWorkerReady = null;
let activeBlueprint;
let remoteFrameBooted = false;
let uiLocked = true;
let pendingCleanBoot = false;
let pendingPersistenceFlush = null;
let latestPhpInfoHtml = "";
const CONTROL_RELOAD_KEY = `moodle-playground:${scopeId}:sw-controlled`;

function applyRuntimeSelection(selection) {
  currentPhpVersion = selection.phpVersion;
  currentMoodleBranch = selection.moodleBranch;
  currentRuntimeId = selection.runtimeId;
}

function traceRuntimeSelection(stage, detail) {
  if (
    !shouldTraceRuntimeSelection({
      debug: currentDebugParam,
      profile: currentProfileParam,
    })
  ) {
    return;
  }

  appendLog(`[runtime-selection][shell:${stage}] ${detail}`);
}

function isInternalRuntimePath(path) {
  return typeof path === "string" && /^\/__[^/]+\.php(?:[?#].*)?$/u.test(path);
}

// A denied permission or an insecure origin (no Clipboard API) makes the copy
// fail. That is the user's environment, not a bug: the control shows it, and
// no unhandled rejection reaches monitoring.
async function copyToClipboard(text) {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    return false;
  }
}

const MAX_LOG_ENTRIES = 500;

function appendLog(message, isError = false) {
  const line = `[${new Date().toISOString()}] ${message}`;
  const span = document.createElement("span");
  span.textContent = `${line}\n`;
  if (isError) {
    span.className = "error";
  }
  els.logPanel.append(span);
  // Prune oldest entries to prevent unbounded DOM growth
  while (els.logPanel.childElementCount > MAX_LOG_ENTRIES) {
    els.logPanel.firstElementChild?.remove();
  }
  els.logPanel.scrollTop = els.logPanel.scrollHeight;
}

function setUiLocked(locked) {
  uiLocked = locked;
  els.address.disabled = locked;
  els.refreshPhpInfoButton.disabled = locked;
  els.reset.disabled = locked;
  els.exportButton.disabled = locked;
  els.importInput.disabled = locked;
  els.addressForm.classList.toggle("is-disabled", locked);
  blueprintEditor.setLocked(locked);
  updateBackButton();
}

function updateBackButton() {
  if (els.back) {
    els.back.disabled = uiLocked || backStack.length === 0;
  }
}

function recordBackEntry(previousPath, nextPath) {
  const suppressed = suppressBackPush;
  suppressBackPush = false;
  if (!suppressed && previousPath && previousPath !== nextPath) {
    if (backStack[backStack.length - 1] !== previousPath) {
      backStack.push(previousPath);
    }
  }
  updateBackButton();
}

/**
 * Replace the site frame with a blocking, human-readable message. The runtime
 * cannot boot without a Service Worker, so the alternative is a blank iframe
 * with the failure buried in an uncaught TypeError.
 */
function showBlockingBootError(title, detail) {
  setActivePanel("logs");
  if (els.sidePanel?.classList.contains("is-collapsed")) {
    toggleSidePanel();
  }

  if (!els.frame) {
    return;
  }

  els.frame.removeAttribute("src");
  els.frame.srcdoc = `<!doctype html><meta charset="utf-8"><style>
      html,body{height:100%}
      body{margin:0;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box;background:#fff;color:#1f2937;font:15px/1.6 ui-sans-serif,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
      div{max-width:44rem}
      h1{margin:0 0 12px;font-size:1.15rem}
      p{margin:0}
    </style><div role="alert"><h1>${escapeHtml(title)}</h1><p>${escapeHtml(detail)}</p></div>`;
}

/**
 * Report a Service Worker failure to the user and to monitoring.
 *
 * A missing API is an environment limitation (iOS Safari private browsing,
 * insecure origin), so it is reported as a warning under its own Sentry group;
 * a rejected registration is a genuine failure and is captured as an exception.
 */
function reportServiceWorkerFailure(error) {
  const unsupported = isServiceWorkerUnsupportedError(error);
  const detail = unsupported
    ? error.message
    : `Service Worker registration failed: ${error?.message || error}`;

  appendLog(detail, true);
  showBlockingBootError(
    unsupported
      ? "Service Workers are unavailable"
      : "Service Worker registration failed",
    detail,
  );
  setUiLocked(false);

  if (unsupported) {
    captureMessage(detail, "warning", { source: "service-worker-unsupported" });
    return;
  }

  captureException(error, { source: "service-worker-registration" });
}

/**
 * Returns true when the runtime Service Worker is registered and usable.
 * A false return means the failure has already been surfaced to the user.
 */
async function ensureRuntimeServiceWorker() {
  if (!config) {
    return true;
  }

  try {
    await registerVersionedServiceWorker(
      new URL("../../sw.bundle.js", import.meta.url),
      {
        scope: "./",
      },
    );
    await navigator.serviceWorker?.ready;
  } catch (error) {
    bootEvents?.signal("error");
    reportServiceWorkerFailure(error);
    return false;
  }

  if (!navigator.serviceWorker?.controller) {
    const alreadyReloaded =
      window.sessionStorage.getItem(CONTROL_RELOAD_KEY) === "1";
    if (!alreadyReloaded) {
      window.sessionStorage.setItem(CONTROL_RELOAD_KEY, "1");
      window.location.reload();
      return new Promise(() => {});
    }
  }

  window.sessionStorage.removeItem(CONTROL_RELOAD_KEY);
  return true;
}

async function updateFrame() {
  cliConsole.setReady(false);

  if (!serviceWorkerReady) {
    serviceWorkerReady = ensureRuntimeServiceWorker();
  }

  if (!(await serviceWorkerReady)) {
    // The blocking message is already on screen; loading the remote frame
    // without a Service Worker would only render a blank iframe.
    return;
  }

  const url = resolveRemoteUrl(scopeId, currentRuntimeId, currentPath, {
    phpVersion: currentPhpVersion,
    moodleBranch: currentMoodleBranch,
    addonProxyUrl: currentAddonProxyUrl,
    phpCorsProxyUrl: currentPhpCorsProxyUrl,
    debug: currentDebugParam,
    profile: currentProfileParam,
    opcache: currentOpcacheParam,
    cron: currentCronParam,
    db: currentDbParam,
  });
  instanceId = createInstanceId();
  url.searchParams.set("instance", instanceId);
  if (channel) bootEvents?.close();
  channel?.close();
  bindShellChannel();
  if (pendingCleanBoot) {
    url.searchParams.set("clean", "1");
  }
  remoteFrameBooted = false;
  // srcdoc wins over src, so drop any blocking message left by a previous
  // failed boot before pointing the frame at the runtime again.
  els.frame.removeAttribute("srcdoc");
  els.frame.src = url.toString();
  // Only consume a source change after SW control and the clean URL are ready.
  // ensureRuntimeServiceWorker may reload the shell before reaching this point.
  window.sessionStorage.setItem(
    `blueprint-source:${scopeId}`,
    blueprintSourceKey(window.location.href),
  );
  pendingCleanBoot = false;
}

// Show a path the site frame reported, unless the user is typing an address:
// the toolbar unlocks on the worker's "ready", before the landing page has
// loaded, and that load must not replace what the user typed.
function showFramePath(path) {
  if (!addressEdited) {
    els.address.value = path;
  }
}

function postToRemote(message) {
  if (!els.frame.contentWindow) {
    return false;
  }

  els.frame.contentWindow.postMessage(message, window.location.origin);
  return true;
}

function navigateWithinRuntime(path) {
  if (uiLocked) {
    return;
  }

  const previousPath = currentPath;
  currentPath = path || "/";
  recordBackEntry(previousPath, currentPath);
  els.address.value = currentPath;
  saveState();

  if (
    remoteFrameBooted &&
    postToRemote({ kind: "navigate-site", path: currentPath })
  ) {
    appendLog(`Navigating site to ${currentPath}`);
    return;
  }

  void updateFrame();
}

function refreshWithinRuntime() {
  if (uiLocked) return;
  if (remoteFrameBooted && postToRemote({ kind: "refresh-site" })) {
    appendLog(`Refreshing ${currentPath}`);
    return;
  }

  void updateFrame();
}

window.addEventListener("storage", (event) => {
  if (
    event.storageArea !== window.sessionStorage ||
    event.key !== null ||
    !activeBlueprint
  )
    return;
  // Moodle clears shared sessionStorage on jsrev/login changes; retain shell identity, not its caches (ADR-0035).
  window.sessionStorage.setItem("moodle-playground:active", scopeId);
  window.sessionStorage.setItem(
    `blueprint-source:${scopeId}`,
    blueprintSourceKey(window.location.href),
  );
  saveBlueprint(scopeId, activeBlueprint);
  saveState();
});

function setPhpInfoContent(html = "") {
  latestPhpInfoHtml = typeof html === "string" ? html : "";
  if (!els.phpInfoFrame) {
    return;
  }

  if (!latestPhpInfoHtml) {
    els.phpInfoFrame.srcdoc = `<!doctype html><meta charset="utf-8"><style>
      html,body{height:100%}
      body{margin:0;font:14px/1.5 ui-sans-serif,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;padding:16px;color:#1f2937;background:#fff;box-sizing:border-box}
      p{margin:0}
    </style><p>No PHP diagnostics captured yet.</p>`;
    return;
  }

  const responsivePhpInfoHtml = latestPhpInfoHtml.replace(
    "</head>",
    `<style>
      html,body{height:100%}
      body{margin:0;padding:12px;box-sizing:border-box;overflow:auto;background:#fff;color:#222;font-family:sans-serif}
      .center{width:100%}
      .center table{width:100%;max-width:100%;margin:1em auto;text-align:left}
      table{border-collapse:collapse;border:0;width:100%;max-width:100%;box-shadow:0 1px 3px rgba(0,0,0,.12);table-layout:auto}
      td,th{border:1px solid #666;font-size:75%;vertical-align:baseline;padding:4px 5px}
      th{position:sticky;top:0;background:inherit}
      .e{width:28%;min-width:180px}
      .v{max-width:none;overflow-wrap:anywhere;word-break:break-word}
      hr{width:100%;max-width:100%}
      img{max-width:100%;height:auto}
      pre{white-space:pre-wrap;overflow-wrap:anywhere}
      h1,h2{scroll-margin-top:12px}
    </style></head>`,
  );

  els.phpInfoFrame.srcdoc = responsivePhpInfoHtml;
}

function requestPhpInfoCapture() {
  setActivePanel("phpinfo");
  capturePhpInfoViaWorker("manual");
}

function capturePhpInfoViaWorker(reason = "manual") {
  if (!config) {
    appendLog(
      "Cannot capture PHP info before the playground configuration is loaded.",
      true,
    );
    return;
  }

  appendLog(`Requesting PHP runtime diagnostics (${reason}).`);

  // Send capture request through the site iframe (remote.html), which forwards it to the worker.
  // The worker will respond via BroadcastChannel with a "phpinfo" message.
  if (els.frame?.contentWindow) {
    els.frame.contentWindow.postMessage(
      { kind: "capture-phpinfo" },
      window.location.origin,
    );
  } else {
    appendLog("Cannot capture PHP info: remote frame not available.", true);
  }
}

function setActivePanel(panel) {
  const panels = {
    phpinfo: [els.phpInfoPanel, els.phpInfoTab],
    blueprint: [els.blueprintPanel, els.blueprintTab],
    logs: [els.logsPanel, els.logsTab],
    info: [els.infoPanel, els.infoTab],
  };

  for (const [panelName, [panelEl, tabEl]] of Object.entries(panels)) {
    const isActive = panelName === panel;
    panelEl.classList.toggle("is-hidden", !isActive);
    tabEl.classList.toggle("is-active", isActive);
    tabEl.setAttribute("aria-selected", String(isActive));
  }
}

function toggleSidePanel() {
  // On phones the console covers the panel: closing it is enough if it is open.
  const covered = cliConsole.closeOnPhone();
  if (covered && !els.sidePanel.classList.contains("is-collapsed")) {
    return;
  }
  const collapsed = els.sidePanel.classList.toggle("is-collapsed");
  els.workspace.classList.toggle("is-panel-collapsed", collapsed);
  els.panelToggle.setAttribute("aria-expanded", String(!collapsed));
}

function saveState(extra = {}) {
  saveSessionState(scopeId, {
    scopeId,
    runtimeId: currentRuntimeId,
    path: currentPath,
    ...extra,
  });
}

function exportBlueprint() {
  const result = blueprintEditor.getValidationResult();
  if (!result.valid) {
    appendLog(`Cannot export blueprint: ${result.message}`, true);
    return;
  }

  const blob = new Blob([JSON.stringify(result.blueprint, null, 2)], {
    type: "application/json",
  });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = "moodle-playground.blueprint.json";
  link.click();
  URL.revokeObjectURL(url);
}

function updateBlueprintTextarea() {
  if (!activeBlueprint) {
    return;
  }

  blueprintEditor.setCode(JSON.stringify(activeBlueprint, null, 2));
}

async function importPayload(file) {
  // A blueprint file may be JSON, YAML (#433) or a Moodle .feature (#435);
  // snapshots are always JSON. A feature with several scenarios must tag the
  // one to use with @moodle-playground.
  const { blueprint: rawPayload, skipped } = await parseBlueprintSource(
    await file.text(),
    { hint: file.name },
  );
  if (skipped?.length) {
    appendLog(
      `Gherkin When/Then steps are not provisioned:\n${skipped.join("\n")}`,
    );
  }

  // Check if this is a snapshot payload (old format)
  if (rawPayload?.version === SNAPSHOT_VERSION) {
    applyRuntimeSelection(
      resolveRuntimeSelection({ runtimeId: rawPayload.runtimeId }),
    );
    currentPath = rawPayload.path || "/";
    els.address.value = currentPath;
    saveState({ importedAt: new Date().toISOString() });
    await updateFrame();
    return;
  }

  // Parse and validate as blueprint
  const blueprint = parseBlueprint(rawPayload);
  const validation = validateBlueprint(blueprint);
  if (!validation.valid) {
    appendLog(
      `Blueprint validation errors:\n${validation.errors.join("\n")}`,
      true,
    );
  }

  // Encode the blueprint into the URL and trigger a full page reload, the same
  // way version changes work. This ensures a clean WASM runtime with no stale
  // state from the previous session. Compress with gzip+base64url so large
  // blueprints don't produce huge fragile URLs; fall back to plain base64 when
  // CompressionStream is unavailable (the resolver auto-detects either form).
  const encoded = await encodeBlueprintParam(blueprint);
  const url = new URL(window.location.href);
  url.searchParams.set("blueprint", encoded);
  url.searchParams.delete("blueprint-url");
  window.location.href = url.toString();
}

function bindShellChannel() {
  channel = new BroadcastChannel(createShellChannel(scopeId, instanceId));
  channel.addEventListener("message", (event) => {
    const message = event.data;

    if (
      (message.kind === "frame-ready" && message.failed) ||
      (message.kind === "error" && message.terminal)
    ) {
      bootEvents?.signal("error");
    } else if (message.kind === "ready" || message.kind === "frame-ready") {
      bootEvents?.signal(message.kind);
    }
    switch (message.kind) {
      case "progress":
        setUiLocked(true);
        cliConsole.setReady(false);
        appendLog(`${message.title}: ${message.detail}`);
        break;
      case "ready":
        setUiLocked(false);
        cliConsole.setReady(true);
        {
          const previousPath = currentPath;
          currentPath = isInternalRuntimePath(message.path)
            ? currentPath
            : message.path || currentPath;
          if (remoteFrameBooted && currentPath !== previousPath) {
            postToRemote({ kind: "navigate-site", path: currentPath });
          }
        }
        showFramePath(currentPath);
        saveState({ lastReadyAt: new Date().toISOString() });
        break;
      case "frame-ready": {
        // In-site navigations announce "frame-ready" before "navigate", so
        // the back-stack transition must be recorded here — by the time the
        // "navigate" message arrives, currentPath has already moved on. The
        // very first frame load (and the first one after a restore) is the
        // landing redirect, not a user navigation, so it is not recorded.
        const wasBooted = remoteFrameBooted;
        remoteFrameBooted = true;
        if (!uiLocked) {
          const nextPath = isInternalRuntimePath(message.path)
            ? currentPath
            : message.path || currentPath;
          if (wasBooted) {
            recordBackEntry(currentPath, nextPath);
          }
          currentPath = nextPath;
          showFramePath(currentPath);
          saveState();
        }
        break;
      }
      case "navigate": {
        const nextPath = isInternalRuntimePath(message.path)
          ? currentPath
          : message.path || "/";
        recordBackEntry(currentPath, nextPath);
        currentPath = nextPath;
        showFramePath(currentPath);
        saveState();
        break;
      }
      case "error":
        remoteFrameBooted = false;
        setUiLocked(false);
        appendLog(message.detail, true);
        // The remote frame can classify its own failures (an unsupported
        // Service Worker is an environment limitation, not a runtime error),
        // so honor the level and source it sends.
        captureMessage(
          message.detail,
          message.level || "error",
          runtimeErrorExtra(message),
        );
        if (!latestPhpInfoHtml) {
          setActivePanel("phpinfo");
          capturePhpInfoViaWorker("bootstrap-error");
        }
        break;
      case "wasm-network-error":
        appendLog(
          `${message.detail} — This is a known limitation on Firefox and Safari. The page may not render fully.`,
          true,
        );
        break;
      case "phpinfo":
        setPhpInfoContent(message.html || "");
        appendLog(message.detail || "Captured PHP runtime diagnostics.");
        break;
      case "persistence-flushed":
        appendLog(message.detail || "Persistence journal flushed.");
        pendingPersistenceFlush?.();
        pendingPersistenceFlush = null;
        break;
      case "command-list":
      case "command-result":
        cliConsole.handleMessage(message);
        break;
      case "trace":
        appendLog(message.detail || "[trace]");
        break;
      default:
        break;
    }
  });
}

function bindServiceWorkerMessages() {
  navigator.serviceWorker?.addEventListener("message", (event) => {
    const message = event.data;
    if (message?.kind === "sw-debug") {
      appendLog(`[sw] ${message.detail}`);
    }
  });
}

function populateConfigSelects() {
  if (!els.infoMoodleVersion || !els.infoPhpVersion) {
    return;
  }

  // Populate Moodle version dropdown
  els.infoMoodleVersion.innerHTML = "";
  for (const branch of MOODLE_BRANCHES) {
    const option = document.createElement("option");
    option.value = branch.branch;
    option.textContent = branch.label;
    els.infoMoodleVersion.append(option);
  }
  els.infoMoodleVersion.value = currentMoodleBranch;

  // Populate PHP version dropdown based on selected Moodle branch
  updatePhpVersionDropdown(currentMoodleBranch);
  els.infoPhpVersion.value = currentPhpVersion;
  if (els.infoOpcache) {
    els.infoOpcache.checked = currentOpcacheEnabled();
  }
}

function currentOpcacheEnabled() {
  return isOpcacheEnabled(currentOpcacheParam, config);
}

function updatePhpVersionDropdown(branch) {
  if (!els.infoPhpVersion) {
    return;
  }

  const compatibleVersions = getCompatiblePhpVersions(branch);
  const previousValue = els.infoPhpVersion.value;
  els.infoPhpVersion.innerHTML = "";
  for (const version of compatibleVersions) {
    const option = document.createElement("option");
    option.value = version;
    option.textContent = `PHP ${version}`;
    els.infoPhpVersion.append(option);
  }

  // Keep current selection if still compatible, otherwise fall back
  if (compatibleVersions.includes(previousValue)) {
    els.infoPhpVersion.value = previousValue;
  } else if (compatibleVersions.includes(DEFAULT_PHP_VERSION)) {
    els.infoPhpVersion.value = DEFAULT_PHP_VERSION;
  } else {
    els.infoPhpVersion.value = compatibleVersions[0];
  }
}

// Reflect the applied runtime in the Info panel: when the selected versions
// differ from what is actually running the config is "dirty". Changing a version
// is destructive (it resets the site), so the Apply button stays inert and the
// warning stays hidden until the selection actually differs. The OPcache toggle
// alone only reloads the same runtime and keeps the data, so it shows the
// reload note instead of the warning (ADR-0040).
function refreshDirtyState() {
  if (!els.infoMoodleVersion || !els.infoPhpVersion) {
    return;
  }
  const versionDirty =
    els.infoMoodleVersion.value !== currentMoodleBranch ||
    els.infoPhpVersion.value !== currentPhpVersion;
  const opcacheDirty =
    Boolean(els.infoOpcache) &&
    els.infoOpcache.checked !== currentOpcacheEnabled();
  const dirty = versionDirty || opcacheDirty;
  const reloadOnly = opcacheDirty && !versionDirty;

  if (els.configStatus) {
    els.configStatus.className = dirty ? "dirty-note" : "status-pill";
    els.configStatus.innerHTML = dirty
      ? '<span class="dot"></span>Unsaved'
      : '<span class="dot"></span>Running';
  }
  // Changing a version is destructive; the Apply button and warning only appear
  // once the selection differs from what is running. To revert, reselect the
  // original version — the dirty state clears itself.
  els.configWarning?.classList.toggle("is-hidden", !versionDirty);
  els.configReloadNote?.classList.toggle("is-hidden", !reloadOnly);
  if (els.configApply) {
    els.configApply.classList.toggle("is-hidden", !dirty);
    els.configApply.classList.toggle("danger", !reloadOnly);
    els.configApply.textContent = reloadOnly
      ? "Apply & Reload"
      : "Apply & Reset";
  }
}

function updateConfigState() {
  if (els.runtimeIdValue) {
    els.runtimeIdValue.textContent = currentRuntimeId;
  }
  refreshDirtyState();
}

// Purely informational: shows the exact Moodle point-release (e.g. "5.1.5")
// for the active branch in the Info panel, alongside Runtime ID. Fetched
// separately from the shell rather than piped up from the worker's own
// manifest fetch, to avoid new cross-context messaging plumbing for a
// display-only value. Never blocks boot or the address bar.
async function updateMoodleReleaseInfo(moodleBranch) {
  if (!els.moodleReleaseValue) {
    return;
  }
  try {
    const appBaseUrl = new URL("../../", import.meta.url).href;
    const manifestUrl = await resolveManifestUrl(moodleBranch, appBaseUrl);
    const manifest = await fetchManifest(manifestUrl);
    const release = manifest.release;
    els.moodleReleaseValue.textContent = parseReleaseVersion(release) ?? "-";
    els.moodleReleaseValue.title = release || "";
  } catch (error) {
    console.debug("Unable to load Moodle release info:", error);
  }
}

async function applyConfigAndReset() {
  const newBranch = els.infoMoodleVersion?.value;
  const newPhp = els.infoPhpVersion?.value;
  const newOpcache = els.infoOpcache
    ? els.infoOpcache.checked
    : currentOpcacheEnabled();
  const versionChanged =
    newBranch !== currentMoodleBranch || newPhp !== currentPhpVersion;
  const opcacheChanged = newOpcache !== currentOpcacheEnabled();

  if (!versionChanged && !opcacheChanged) {
    return;
  }

  // Update URL params and reload. New versions mean a fresh runtime (and DB
  // path), so a clean install; an OPcache-only change keeps runtime and scope,
  // so the journaled data survives the reload. The worker reads ?opcache= once
  // at startup. See docs/architecture/adr/ADR-0040-opcache-panel-toggle.md.
  const url = new URL(window.location.href);
  if (versionChanged) {
    url.searchParams.set("php", newPhp);
    const branchInfo = MOODLE_BRANCHES.find((b) => b.branch === newBranch);
    url.searchParams.set("moodle", branchInfo ? branchInfo.version : newBranch);
    url.searchParams.delete("moodleBranch");
  }
  const opcacheParam = opcacheUrlParam(newOpcache, config);
  if (opcacheParam) {
    url.searchParams.set("opcache", opcacheParam);
  } else {
    url.searchParams.delete("opcache");
  }
  if (!versionChanged) {
    // The data survives this reload, so the debounced journal must land first.
    await flushRemotePersistence();
  }
  window.location.href = url.toString();
}

// Ask the worker (via the runtime host) to flush the /persist journal and wait
// for its "persistence-flushed" reply. The flush saves the whole SQLite DB if
// it changed, which takes seconds on slow machines; the cap only keeps a wedged
// runtime from blocking the panel forever.
function flushRemotePersistence(timeoutMs = 60_000) {
  if (!remoteFrameBooted) {
    return Promise.resolve();
  }
  appendLog("Flushing the persistence journal before reloading.");
  return new Promise((resolve) => {
    const timer = setTimeout(() => {
      pendingPersistenceFlush = null;
      appendLog(
        "Persistence flush did not finish in time; reloading anyway.",
        true,
      );
      resolve();
    }, timeoutMs);
    pendingPersistenceFlush = () => {
      clearTimeout(timer);
      resolve();
    };
    if (!postToRemote({ kind: "flush-persistence" })) {
      clearTimeout(timer);
      pendingPersistenceFlush = null;
      resolve();
    }
  });
}

async function main() {
  config = await loadPlaygroundConfig();
  bootEvents?.configure(config.bootEventParentOrigin);
  activeBlueprint = await resolveBlueprint({
    scopeId,
    location: window.location,
    defaultBlueprintUrl: config.defaultBlueprintUrl,
    log: appendLog,
  });
  updateBlueprintTextarea();

  // Reset the persisted env when the blueprint changed since the last boot in
  // this tab: a different blueprint must install fresh, not replay the previous
  // env (which the install gate would otherwise reuse). Reloading the same
  // blueprint keeps the data; a different tab is already clean (per-tab scopeId).
  const blueprintKey = blueprintSourceKey(window.location.href);
  const blueprintStoreKey = `blueprint-source:${scopeId}`;
  const previousBlueprintKey = window.sessionStorage.getItem(blueprintStoreKey);
  if (previousBlueprintKey !== null && previousBlueprintKey !== blueprintKey) {
    pendingCleanBoot = true;
  }

  // Resolve versions from URL params > blueprint > defaults
  const urlParams = parseQueryParams(window.location);
  const blueprintVersions = {
    php: activeBlueprint?.preferredVersions?.php || null,
    moodle: activeBlueprint?.preferredVersions?.moodle || null,
  };
  const selection = resolveRuntimeSelection({
    php: urlParams.php || blueprintVersions.php,
    phpVersion: urlParams.phpVersion,
    moodle: urlParams.moodle || blueprintVersions.moodle,
    moodleBranch: urlParams.moodleBranch,
  });
  currentDebugParam = urlParams.debug;
  currentProfileParam = urlParams.profile;
  currentOpcacheParam = urlParams.opcache;
  currentCronParam = urlParams.cron;
  currentDbParam = urlParams.db;
  currentAddonProxyUrl = urlParams.addonProxyUrl;
  currentPhpCorsProxyUrl = urlParams.phpCorsProxyUrl;
  applyRuntimeSelection(selection);
  traceRuntimeSelection(
    "resolved",
    `params=${JSON.stringify(urlParams)} -> php=${currentPhpVersion}, moodleBranch=${currentMoodleBranch}, runtimeId=${currentRuntimeId}`,
  );

  // Error monitoring (Sentry) — a no-op unless config.sentry.dsn is set.
  // The Playground Build ID is the Sentry release, so an issue names the exact
  // deployed artifact. See ADR-0028 and ADR-0029.
  initMonitoring({
    dsn: config.sentry?.dsn,
    environment: config.sentry?.environment,
    release: BUILD_VERSION,
    tags: {
      runtime: currentRuntimeId,
      moodleBranch: currentMoodleBranch,
      phpVersion: currentPhpVersion,
    },
  });

  // Build ID in the Runtime panel: the deployed Playground artifact, kept
  // distinct from the Moodle release running inside it.
  if (els.buildIdValue) {
    els.buildIdValue.textContent = BUILD_VERSION;
  }
  if (els.buildIdChip) {
    els.buildIdChip.title = `Copy Playground build ID (${BUILD_VERSION})`;
  }
  // One startup line so a copied runtime log always names the deployed build.
  appendLog(`Playground build ${BUILD_VERSION}`);

  const previous = loadSessionState(scopeId);
  const preferredPath =
    activeBlueprint?.landingPage || config.landingPath || "/";
  const shouldBypassSavedLogin =
    config.autologin && previous?.path === "/login";
  const shouldBypassInternalPath = isInternalRuntimePath(previous?.path);

  currentPath =
    shouldBypassSavedLogin || shouldBypassInternalPath
      ? preferredPath
      : previous?.path || preferredPath;
  els.address.value = currentPath;

  populateConfigSelects();
  updateConfigState();
  updateMoodleReleaseInfo(currentMoodleBranch);

  // Configuration (Info panel) event listeners
  if (els.infoMoodleVersion) {
    els.infoMoodleVersion.addEventListener("change", () => {
      updatePhpVersionDropdown(els.infoMoodleVersion.value);
      refreshDirtyState();
    });
  }
  if (els.infoPhpVersion) {
    els.infoPhpVersion.addEventListener("change", refreshDirtyState);
  }
  if (els.infoOpcache) {
    els.infoOpcache.addEventListener("change", refreshDirtyState);
  }
  if (els.configApply) {
    els.configApply.addEventListener("click", applyConfigAndReset);
  }
  if (els.runtimeIdChip) {
    els.runtimeIdChip.addEventListener("click", async () => {
      const copied = await copyToClipboard(currentRuntimeId || "");
      const label = els.runtimeIdValue;
      if (!label) {
        return;
      }
      const original = label.textContent;
      label.textContent = copied ? "✓ copied" : "✗ copy failed";
      setTimeout(() => {
        label.textContent = original;
      }, 1400);
    });
  }

  if (els.buildIdChip) {
    els.buildIdChip.addEventListener("click", async () => {
      const copied = await copyToClipboard(BUILD_VERSION);
      const label = els.buildIdValue;
      if (!label) {
        return;
      }
      label.textContent = copied ? "✓ copied" : "✗ copy failed";
      setTimeout(() => {
        label.textContent = BUILD_VERSION;
      }, 1400);
    });
  }

  bindServiceWorkerMessages();
  setPhpInfoContent("");
  setUiLocked(true);
  await updateFrame();
}

els.home.addEventListener("click", () => {
  navigateWithinRuntime("/");
});

els.back.addEventListener("click", () => {
  if (uiLocked || backStack.length === 0) {
    return;
  }
  const previousPath = backStack.pop();
  updateBackButton();
  suppressBackPush = true;
  navigateWithinRuntime(previousPath);
});

els.refresh.addEventListener("click", refreshWithinRuntime);

els.panelToggle.addEventListener("click", toggleSidePanel);
els.panelClose.addEventListener("click", () => {
  if (!els.sidePanel.classList.contains("is-collapsed")) {
    toggleSidePanel();
  }
});
els.infoTab.addEventListener("click", () => setActivePanel("info"));
els.logsTab.addEventListener("click", () => setActivePanel("logs"));
els.phpInfoTab.addEventListener("click", () => {
  setActivePanel("phpinfo");
  capturePhpInfoViaWorker("tab-click");
});
els.blueprintTab.addEventListener("click", () => setActivePanel("blueprint"));
els.clearLogs.addEventListener("click", () => {
  els.logPanel.textContent = "";
});
els.copyLogs.addEventListener("click", async () => {
  const copied = await copyToClipboard(els.logPanel.textContent || "");
  // Icon-only button: swap the SVG for a mark, then restore it.
  const original = els.copyLogs.innerHTML;
  els.copyLogs.textContent = copied ? "✓" : "✗";
  setTimeout(() => {
    els.copyLogs.innerHTML = original;
  }, 1200);
});
els.refreshPhpInfoButton.addEventListener("click", requestPhpInfoCapture);

els.address.addEventListener("input", () => {
  addressEdited = true;
});
els.address.addEventListener("blur", () => {
  addressEdited = false;
});
els.addressForm.addEventListener("submit", (event) => {
  event.preventDefault();
  if (uiLocked) {
    return;
  }
  addressEdited = false;
  navigateWithinRuntime(els.address.value || "/");
});

els.exportButton.addEventListener("click", exportBlueprint);
els.importInput.addEventListener("change", async () => {
  const file = els.importInput.files?.[0];
  if (!file) {
    return;
  }

  try {
    await importPayload(file);
  } catch (error) {
    appendLog(formatErrorDetail(error), true);
  } finally {
    els.importInput.value = "";
  }
});

els.reset.addEventListener("click", async () => {
  if (uiLocked) {
    return;
  }
  clearScopeSession(scopeId);
  // Save the requested source again before the new remote reads it.
  const params = new URL(window.location.href).searchParams;
  if (params.has("blueprint") || params.has("blueprint-url")) {
    // Reuse what this page load resolved: re-fetching could silently fall back
    // to the default blueprint on a transient network error.
    saveBlueprint(scopeId, activeBlueprint);
  } else {
    // A bare URL resolves the default, never an old imported blueprint.
    clearBlueprint(scopeId);
    activeBlueprint = await resolveBlueprint({
      scopeId,
      location: window.location,
      defaultBlueprintUrl: config.defaultBlueprintUrl,
      log: appendLog,
    });
    updateBlueprintTextarea();
  }
  currentPath = activeBlueprint?.landingPage || config.landingPath || "/";
  backStack.length = 0;
  updateBackButton();
  els.address.value = currentPath;
  pendingCleanBoot = true;
  remoteFrameBooted = false;
  serviceWorkerReady = null;
  setPhpInfoContent("");
  void updateFrame();
});

main().catch((error) => {
  bootEvents?.signal("error");
  setUiLocked(false);
  appendLog(formatErrorDetail(error), true);
  captureException(error, { source: "shell-main" });
});
