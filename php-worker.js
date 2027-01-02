import { loadPlaygroundConfig } from "./src/shared/config.js";
import { createPhpBridgeChannel, createShellChannel, formatErrorDetail, formatErrorHtml } from "./src/shared/protocol.js";
import { bootstrapMoodle, resetRecoveredMoodleCaches, startArchiveResolution } from "./src/runtime/bootstrap.js";
import { isFatalWasmError, isEmscriptenNetworkError, isSafeToReplay, createSnapshotManager, readRuntimeHeapBytes, requestPathname } from "./src/runtime/crash-recovery.js";
import { buildCronSlicePhp, createCronScheduler, CRON_SCRIPT_NAME, isCronEnabled, parseCronSlice } from "./src/runtime/cron-scheduler.js";
import { isOpcacheEnabled, PHP_ERROR_LOG_PATH } from "./src/runtime/config-template.js";
import { buildDatabaseFilePath, resolveDbDialect, selectInstallSnapshot } from "./src/shared/db-dialect.js";
import { isPhpExecutionFailure } from "./src/runtime/php-compat.js";
import { createPhpRuntime, createProvisioningRuntime } from "./src/runtime/php-loader.js";
import { escapePhp } from "./src/blueprint/php/helpers.js";
import { buildAdminScript, buildMooshScript } from "./src/runtime/console-scripts.js";
import { buildConsoleCommands, isMooshSupported, MOOSH_ASSET, MOOSH_ROOT, resolveConsoleCommand } from "./src/shared/console-commands.js";
import {
  getBranchMetadata,
  resolveRuntimeConfig,
  resolveRuntimeSelection,
  shouldTraceRuntimeSelection,
} from "./src/shared/version-resolver.js";

const workerUrl = new URL(self.location.href);
// __APP_ROOT__ is injected by esbuild and points to the project root.
// Falls back to self.location for unbundled contexts.
const appRootUrl = typeof __APP_ROOT__ !== "undefined" ? __APP_ROOT__ : new URL("./", self.location.href).toString();
// Runtime params are initially read from the worker URL as defaults,
// then overridden by the configure-blueprint message from remote.js.
// This is necessary because the Service Worker caches the worker bundle
// by URL path (stripping query params), so self.location.href may reflect
// stale params from a previously cached response.
let scopeId = workerUrl.searchParams.get("scope");
let instanceId = workerUrl.searchParams.get("instance");
let forceCleanBoot = workerUrl.searchParams.get("clean") === "1";
let selection = resolveRuntimeSelection({
  runtimeId: workerUrl.searchParams.get("runtime"),
  phpVersion: workerUrl.searchParams.get("phpVersion"),
  moodleBranch: workerUrl.searchParams.get("moodleBranch"),
});
let runtimeId = selection.runtimeId;
let phpVersion = selection.phpVersion;
let moodleBranch = selection.moodleBranch;
let phpCorsProxyUrlOverride = workerUrl.searchParams.get("phpCorsProxyUrl") || null;
let debug = workerUrl.searchParams.get("debug") || null;
let profile = workerUrl.searchParams.get("profile") || null;
let opcacheParam = workerUrl.searchParams.get("opcache") || null;
// `?db=mysql`: MySQL dialect on SQLite (experimental). See ADR-0056.
let dbParam = workerUrl.searchParams.get("db") || null;
let bridgeChannel = null;
let runtimeStatePromise = null;
// The ready PHP instance, exposed for the static fast path (see
// installBridgeListener). Set once boot completes, cleared on reset / boot
// error. Reading it is only ever a fast-path optimization — a stale or null
// value just routes the request through the normal serial queue.
let readyPhp = null;
let requestQueue = Promise.resolve();
let activeBlueprint = null;
let activeRuntimeConfig = null;
let activeWebRoot = "/www/moodle";
let phpInfoCapturePromise = null;
let automaticPhpInfoAttempted = false;

// --- Runtime rotation state ---
// The PHP WASM runtime can crash with "memory access out of bounds",
// "unreachable", or resource exhaustion ("No file descriptors available").
//
// Recovery strategy (reactive only, inspired by WordPress Playground):
//   1. Reactive rotation detects fatal WASM errors (isFatalWasmError) and
//      discards the corrupted runtime, then replays idempotent requests once.
//   2. Bootstrap crashes reset the runtime promise so the next request
//      triggers a clean bootstrap on a fresh WASM instance.
//   3. Anti-loop guard: if the runtime crashes before processing
//      MIN_REQUESTS_BEFORE_RESTART requests, it is likely a fundamental bug
//      — do not restart (avoids infinite boot-crash-boot loops).
//
// Preventive (scheduled) rotation is intentionally off by default because
// a full Moodle boot is expensive. WP Playground rotates after N requests
// in some hosting scenarios; here we only log at a very high watermark so
// operators can decide to reload the tab. A future opt-in may be added.
const MAX_REACTIVE_RESTARTS = 20;
const MIN_REQUESTS_BEFORE_RESTART = 10;

// Very high watermark — crossing this suggests a long-lived tab may be
// accumulating leaks. We log a diagnostic but do not auto-reboot.
const RUNTIME_HIGH_WATERMARK_REQUESTS = 1500;
let requestCount = 0;
let reactiveRestartCount = 0;

// --- DB snapshot for crash recovery state preservation ---
let snapshot = null;

function postShell(message) {
  const channel = new BroadcastChannel(createShellChannel(scopeId, instanceId));
  channel.postMessage(message);
  channel.close();
}

snapshot = createSnapshotManager({ postShell });

function traceRuntimeSelection(stage, detail) {
  if (!shouldTraceRuntimeSelection({ debug, profile })) {
    return;
  }

  postShell({
    kind: "trace",
    detail: `[runtime-selection][worker:${stage}] ${detail}`,
  });
}

function respond(payload) {
  bridgeChannel.postMessage(payload);
}

/**
 * Build the DB file path from scope and runtime IDs.
 */
function buildDbPath() {
  return buildDatabaseFilePath(scopeId, runtimeId, resolveDbDialect(dbParam));
}

/**
 * Frankenstyle plugin type → directory mapping under the webroot.
 * Used to resolve plugin file paths from Moodle's installzipcomponent param.
 */
const PLUGIN_TYPE_DIRS = {
  mod: "mod",
  block: "blocks",
  local: "local",
  theme: "theme",
  auth: "auth",
  enrol: "enrol",
  filter: "filter",
  format: "course/format",
  report: "report",
  tool: "admin/tool",
  editor: "lib/editor",
  atto: "lib/editor/atto/plugins",
  tiny: "lib/editor/tiny/plugins",
  qtype: "question/type",
  qbehaviour: "question/behaviour",
  gradeexport: "grade/export",
  gradeimport: "grade/import",
  gradereport: "grade/report",
  repository: "repository",
  plagiarism: "plagiarism",
  availability: "availability/condition",
  calendartype: "calendar/type",
  message: "message/output",
  profilefield: "user/profile/field",
  datafield: "mod/data/field",
  assignsubmission: "mod/assign/submission",
  assignfeedback: "mod/assign/feedback",
  booktool: "mod/book/tool",
  quizaccess: "mod/quiz/accessrule",
  ltisource: "mod/lti/source",
  workshopform: "mod/workshop/form",
  workshopallocation: "mod/workshop/allocation",
  workshopeval: "mod/workshop/eval",
  contenttype: "contentbank/contenttype",
  customfield: "customfield/field",
  media: "media/player",
  paygw: "payment/gateway",
  qbank: "question/bank",
  search: "search/engine",
  aiprovider: "ai/provider",
  aiplacement: "ai/placement",
};

/**
 * Detect plugin installations from HTTP responses.
 * When Moodle's native install addon UI succeeds, it redirects with
 * installzipcomponent=TYPE_NAME in the URL. We extract the plugin type
 * and name to track its directory for crash recovery.
 *
 * @param {object} serializedRequest - The original request
 * @param {Response} response - The PHP response
 * @param {string} webRoot - The Moodle webroot path (e.g. "/www/moodle")
 */
function detectPluginInstall(serializedRequest, response, webRoot) {
  const url = serializedRequest.url || "";
  if (!url.includes("/admin/tool/installaddon/")) return;

  // Strategy 1: Check GET requests to installaddon that have installzipcomponent
  // (this is the redirect target after a successful plugin upload)
  if (url.includes("installzipcomponent=")) {
    const match = url.match(/installzipcomponent=([a-z]+)_([a-z0-9_]+)/i);
    if (match) {
      const pluginType = match[1];
      const pluginName = match[2];
      const typeDir = PLUGIN_TYPE_DIRS[pluginType];
      if (typeDir) {
        snapshot.trackPluginDir(`${webRoot}/${typeDir}/${pluginName}`);
      }
    }
    return;
  }

  // Strategy 2: Check POST redirects with Location header containing installzipcomponent
  const method = String(serializedRequest.method || "").toUpperCase();
  if (method !== "POST") return;
  const status = response.status || 0;
  if (status < 300 || status >= 400) return;

  let location = "";
  try {
    if (response.headers?.get) {
      location = response.headers.get("location") || "";
    }
  } catch {
    // Headers might not be available
  }
  if (!location) return;

  const match = location.match(/installzipcomponent=([a-z]+)_([a-z0-9_]+)/i);
  if (!match) return;

  const pluginType = match[1];
  const pluginName = match[2];
  const typeDir = PLUGIN_TYPE_DIRS[pluginType];
  if (!typeDir) return;

  const pluginDir = `${webRoot}/${typeDir}/${pluginName}`;
  snapshot.trackPluginDir(pluginDir);
}

/**
 * Re-create the admin session after DB snapshot restore.
 * The restore overwrites the DB file (which contains the session table),
 * invalidating the auto-login session that bootstrap just created.
 * This creates a fresh session on top of the restored DB state.
 */
async function reLoginAfterRestore(php, webRoot) {
  const AUTO_LOGIN_PATH = `${webRoot}/__playground_autologin.php`;
  try {
    const autoLoginPhp = [
      "<?php",
      "define('NO_OUTPUT_BUFFERING', true);",
      "require(__DIR__ . '/config.php');",
      "$admin = get_admin();",
      "complete_user_login($admin);",
      "echo json_encode(['ok' => true, 'user' => $admin->username]);",
    ].join("\n");
    await php.writeFile(
      AUTO_LOGIN_PATH,
      new TextEncoder().encode(autoLoginPhp),
    );
    const loginResponse = await php.request(
      new Request("http://localhost:8080/__playground_autologin.php"),
    );
    const loginText = await loginResponse.text();
    if (loginResponse.status === 200 && loginText.includes('"ok"')) {
      postShell({
        kind: "trace",
        detail: "[snapshot] re-created admin session after DB restore",
      });
    } else {
      postShell({
        kind: "error",
        detail: `[snapshot] re-login returned unexpected response: ${loginText.slice(0, 200)}`,
      });
    }
  } catch (err) {
    postShell({
      kind: "error",
      detail: `[snapshot] re-login failed: ${err.message}`,
    });
  }
  try {
    await php.run(`<?php @unlink('${AUTO_LOGIN_PATH}');`);
  } catch {
    /* non-fatal */
  }
}

/**
 * After restoring plugin files onto a fresh runtime, Moodle's component cache
 * doesn't know about them. Reset the cache and run the upgrade so the plugins
 * are discovered and registered.
 */
async function reRegisterPluginsAfterRestore(php, webRoot, restoredPluginDirs = []) {
  try {
    // Build PHP code to refresh the component cache for each restored plugin
    const webRootPrefix = webRoot.endsWith("/") ? webRoot : `${webRoot}/`;
    const refreshCalls = restoredPluginDirs
      .map((dir) => {
        if (!dir.startsWith(webRootPrefix)) return "";
        const relPath = dir.slice(webRootPrefix.length);
        const pluginName = relPath.split("/").pop();
        const typeDir = relPath.slice(0, relPath.lastIndexOf("/"));
        const pluginType = Object.entries(PLUGIN_TYPE_DIRS).find(
          ([, d]) => d === typeDir,
        )?.[0];
        if (!pluginType || !pluginName) return "";
        const safeDir = escapePhp(dir);
        return `\\core_component::playground_refresh_installed_plugin_cache('${pluginType}_${pluginName}', '${safeDir}');`;
      })
      .filter(Boolean)
      .join("\n");

    const code = `<?php
define('CLI_SCRIPT', true);
require('${webRoot}/config.php');
require_once($CFG->libdir . '/upgradelib.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/adminlib.php');

${refreshCalls}
\\core_component::reset();
if (function_exists('purge_all_caches')) {
    purge_all_caches();
}
set_config('allversionshash', '');

try {
    if (moodle_needs_upgrading()) {
        upgrade_noncore(true);
    }
    echo json_encode(['ok' => true]);
} catch (\\Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
`;
    const result = await php.run(code);
    const text = result?.text || "";
    const errors = result?.errors || "";
    if (errors) {
      postShell({
        kind: "trace",
        detail: `[snapshot] plugin re-register PHP errors: ${errors.slice(0, 300)}`,
      });
    }
    if (text.includes('"ok":true')) {
      postShell({
        kind: "trace",
        detail: "[snapshot] re-registered plugins after restore",
      });
    } else {
      postShell({
        kind: "trace",
        detail: `[snapshot] plugin re-register result: ${text.slice(0, 200)}`,
      });
    }
  } catch (err) {
    postShell({
      kind: "error",
      detail: `[snapshot] plugin re-register failed: ${err.message}`,
    });
  }
}

async function capturePhpInfoHtml(runtimeConfig, reason = "manual") {
  if (!runtimeConfig) {
    return {
      detail: "PHP info capture skipped because the runtime configuration is not available yet.",
      html: "",
    };
  }

  if (phpInfoCapturePromise) {
    return phpInfoCapturePromise;
  }

  phpInfoCapturePromise = (async () => {
    const php = createProvisioningRuntime(runtimeConfig, {
      phpVersion,
      opcache: runtimeConfig.opcache === true,
    });

    try {
      await php.refresh();
      const response = await php.run(`<?php
ob_start();
phpinfo();
$html = ob_get_clean();
echo $html;
`);

      return {
        detail: `Captured PHP runtime diagnostics (${reason}).`,
        html: response.text || "",
        errorOutput: response.errors || "",
      };
    } catch (error) {
      return {
        detail: `Failed to capture PHP runtime diagnostics (${reason}).`,
        html: formatErrorHtml(error),
        errorOutput: "",
      };
    } finally {
      phpInfoCapturePromise = null;
    }
  })();

  return phpInfoCapturePromise;
}

async function publishPhpInfo(runtimeConfig, reason) {
  let resolvedRuntimeConfig = runtimeConfig;
  if (!resolvedRuntimeConfig) {
    const config = await loadPlaygroundConfig();
    resolvedRuntimeConfig = resolveRuntimeConfig(config, selection);
    if (!resolvedRuntimeConfig) {
      throw new Error("Unable to resolve a runtime configuration.");
    }
    activeRuntimeConfig = resolvedRuntimeConfig;
  }

  const payload = await capturePhpInfoHtml(resolvedRuntimeConfig, reason);
  postShell({
    kind: "phpinfo",
    detail: payload.errorOutput
      ? `${payload.detail}\n${payload.errorOutput}`
      : payload.detail,
    html: payload.html,
    reason,
  });
}

function serializeResponse(response) {
  return response.arrayBuffer().then((body) => ({
    status: response.status,
    statusText: response.statusText,
    headers: Object.fromEntries(response.headers.entries()),
    body,
  }));
}

function deserializeRequest(requestLike) {
  const init = {
    method: requestLike.method,
    headers: requestLike.headers,
  };

  if (!["GET", "HEAD"].includes(requestLike.method) && requestLike.body) {
    init.body = requestLike.body;
  }

  return new Request(requestLike.url, init);
}

function escapeHtml(str) {
  return String(str).replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#39;");
}

function buildLoadingResponse(message, status = 503) {
  return new Response(
    `<!doctype html><meta charset="utf-8"><title>Moodle Playground</title><body><pre>${escapeHtml(message)}</pre></body>`,
    {
      status,
      headers: {
        "content-type": "text/html; charset=utf-8",
        "cache-control": "no-store",
      },
    },
  );
}

// Returns null when the runtime was reset, or why the restart was declined.
function resetRuntime(reason, { force = false } = {}) {
  let declined = null;
  if (force) {
    // The caller knows that this runtime worked and cannot loop.
  } else if (reactiveRestartCount >= MAX_REACTIVE_RESTARTS) {
    declined = `Runtime restart limit reached (${reactiveRestartCount}/${MAX_REACTIVE_RESTARTS}).`;
  } else if (requestCount < MIN_REQUESTS_BEFORE_RESTART) {
    declined = `Runtime crashed after only ${requestCount} request(s) (minimum ${MIN_REQUESTS_BEFORE_RESTART} before an automatic restart), likely a fundamental bug.`;
  }
  if (declined) {
    postShell({
      kind: "error",
      detail: `[runtime] ${declined} Not restarting. Reason: ${reason}`,
    });
    return declined;
  }

  reactiveRestartCount += 1;
  requestCount = 0;
  runtimeStatePromise = null;
  readyPhp = null;
  // They would keep the memory of the old runtime.
  cronScriptRuntime = null;
  mooshRuntime = null;
  phpInfoCapturePromise = null;
  automaticPhpInfoAttempted = false;
  activeRuntimeConfig = null;

  postShell({
    kind: "progress",
    title: "Runtime rotation",
    detail: `[runtime] restart (${reactiveRestartCount}/${MAX_REACTIVE_RESTARTS}): ${reason}`,
    progress: 0.01,
  });

  return null;
}

async function getRuntimeState() {
  if (runtimeStatePromise) {
    return runtimeStatePromise;
  }

  const boot = (async () => {
    const bootStart = performance.now();

    const t0 = performance.now();
    const config = await loadPlaygroundConfig();
    const configMs = Math.round(performance.now() - t0);

    const runtime = resolveRuntimeConfig(config, selection);
    if (!runtime) {
      throw new Error("Unable to resolve a runtime configuration.");
    }
    activeRuntimeConfig = {
      ...runtime,
      corsProxyUrl: phpCorsProxyUrlOverride || config.phpCorsProxyUrl || null,
      opcache: isOpcacheEnabled(opcacheParam, config),
    };
    const branchMeta = moodleBranch ? getBranchMetadata(moodleBranch) : null;
    const webRoot = branchMeta?.webRoot || "/www/moodle";
    activeWebRoot = webRoot;
    traceRuntimeSelection(
      "resolved",
      `runtimeId=${runtimeId} php=${phpVersion} moodleBranch=${moodleBranch} runtimeConfig=${runtime.id}`,
    );
    const php = createPhpRuntime(activeRuntimeConfig, {
      appBaseUrl: appRootUrl,
      phpVersion,
      webRoot,
      scopeId,
      forceCleanBoot,
      opcache: activeRuntimeConfig.opcache,
    });

    // Progress reporter, hoisted above refresh so the bundle-download band
    // (0.16-0.44, emitted by startArchiveResolution running concurrently with
    // refresh below) and the refresh band (0.12-0.14) can interleave. Clamp to
    // monotonic so the bar never jumps backwards when the two interleave.
    let maxProgress = 0;
    const emitProgress = (title, detail, progress) => {
      const elapsed = Math.round(performance.now() - bootStart);
      const clamped =
        typeof progress === "number" ? Math.max(maxProgress, progress) : progress;
      if (typeof clamped === "number") {
        maxProgress = clamped;
      }
      postShell({
        kind: "progress",
        title,
        detail: `[${elapsed}ms] ${detail}`,
        progress: clamped,
      });
    };
    const publish = (detail, progress) =>
      emitProgress("Bootstrapping Moodle", detail, progress);

    emitProgress(
      "Refreshing PHP runtime",
      `[${configMs}ms config] Booting PHP ${phpVersion || "8.3"}${branchMeta ? ` + ${branchMeta.label}` : ""}.`,
      0.12,
    );

    // Kick off the manifest resolution + bundle download NOW so it overlaps the
    // WASM compile in php.refresh(). The no-op .catch prevents an
    // unhandledrejection if refresh() throws first.
    const archivePromise = startArchiveResolution({
      moodleBranch,
      appBaseUrl: appRootUrl,
      publish,
    });
    archivePromise.catch(() => {});

    // Eagerly start snapshot + localcache seed downloads as soon as the
    // manifest is known. This overlaps them with both WASM compile and the
    // big core tar.zst, reducing critical path on snapshot-origin boots.
    const snapshotAssetsPromise = archivePromise
      .then((arch) => {
        const m = arch?.manifest;
        const ps = [];
        // The snapshot of the active dialect; the seed only goes with one.
        const snapshotInfo = selectInstallSnapshot(m, resolveDbDialect(dbParam));
        if (snapshotInfo) {
          ps.push(
            import("./lib/moodle-loader.js").then(({ fetchAssetWithCache }) =>
              fetchAssetWithCache(snapshotInfo.url, snapshotInfo).catch((e) => ({ error: e })),
            ),
          );
        }
        if (snapshotInfo && m?.snapshot?.localcache?.url) {
          ps.push(
            import("./lib/moodle-loader.js").then(({ fetchAssetWithCache }) =>
              fetchAssetWithCache(
                m.snapshot.localcache.url,
                m.snapshot.localcache,
              ).catch((e) => ({ error: e })),
            ),
          );
        }
        return Promise.all(ps);
      })
      .catch(() => {});

    const t1 = performance.now();
    await php.refresh();
    const refreshMs = Math.round(performance.now() - t1);

    emitProgress(
      "Refreshing PHP runtime",
      `[${refreshMs}ms refresh] PHP runtime ready.`,
      0.14,
    );

    const t2 = performance.now();
    let bootstrapState;
    try {
      bootstrapState = await bootstrapMoodle({
        appBaseUrl: appRootUrl,
        config,
        blueprint: activeBlueprint,
        debug,
        php,
        publish,
        runtimeId,
        scopeId,
        origin: self.location.origin,
        moodleBranch,
        profile,
        webRoot,
        onPluginInstalled: (dirPath) => snapshot.trackPluginDir(dirPath),
        archivePromise,
        dbDialect: resolveDbDialect(dbParam),
      });
    } catch (error) {
      if (!automaticPhpInfoAttempted) {
        automaticPhpInfoAttempted = true;
        void publishPhpInfo(runtime, "bootstrap-error");
      }

      throw error;
    }
    // The clean boot is done. A crash-recovery boot must keep the journal and
    // the state it restores, so only a failed clean boot is retried as clean.
    forceCleanBoot = false;
    const bootstrapMs = Math.round(performance.now() - t2);

    const totalMs = Math.round(performance.now() - bootStart);
    // downloadWaitMs = bundle download time that did NOT overlap the WASM
    // compile (0 means the parallel download fully hid behind php.refresh()).
    // A large value is the signal that bundle chunking could still help
    // (plan F2.5 / ADR 0011).
    const t = bootstrapState?.timings || {};
    const downloadWaitDetail =
      typeof t.downloadWaitMs === "number"
        ? ` | Bundle wait (post-refresh): ${t.downloadWaitMs}ms`
        : "";
    postShell({
      kind: "progress",
      title: "Boot timing summary",
      detail: `Config: ${configMs}ms | PHP refresh: ${refreshMs}ms | Bootstrap: ${bootstrapMs}ms${downloadWaitDetail} | Total: ${totalMs}ms`,
      progress: 0.95,
    });

    // Restore saved DB snapshot if recovering from a crash.
    // This overwrites the fresh install snapshot with the pre-crash DB
    // that contains all courses, users, and config changes.
    if (snapshot.hasPendingRestore) {
      const restoreResult = await snapshot.restore(php);
      // restore() consumed the snapshot: a throw here would wedge this runtime
      // and discard the recovered DB, so report stale caches instead.
      if (restoreResult?.restored) {
        try {
          await resetRecoveredMoodleCaches(php);
        } catch (error) {
          postShell({ kind: "error", detail: `[snapshot] ${formatErrorDetail(error)} Purge caches before trusting cached settings.` });
        }
      }
      // If plugin files were restored, re-register them with Moodle
      // (reset component cache + run upgrade) before re-login.
      if (restoreResult?.pluginsRestored) {
        await reRegisterPluginsAfterRestore(php, webRoot, restoreResult.restoredPluginDirs);
      }
      // The restore overwrites the DB, invalidating the auto-login session
      // that bootstrap just created. Re-create it on the restored DB.
      if (restoreResult?.restored && !snapshot.hasSavedSession) {
        await reLoginAfterRestore(php, webRoot);
      }
    }
    // Also replaces the admin login that bootstrap just did.
    if (snapshot.hasSavedSession) snapshot.restoreSession(php);

    postShell({
      kind: "ready",
      detail: `Moodle bootstrapped for PHP ${phpVersion || "8.3"}${branchMeta ? ` + ${branchMeta.label}` : ""}. [${totalMs}ms total]`,
      // Without a path, the shell and the remote host stay on the current page.
      path: backgroundRestart
        ? undefined
        : bootstrapState.readyPath || activeBlueprint?.landingPage || config.landingPath || "/",
    });

    // Expose the ready instance for the static fast path (installBridgeListener).
    readyPhp = php;
    return { php };
  })();

  // Any failed step (config, PHP refresh, bootstrap, snapshot restore) must not
  // stay cached: the next caller boots a fresh runtime instead of re-throwing.
  // Restart bookkeeping lives in the bridge listener, to avoid double-counting.
  runtimeStatePromise = boot;
  boot.catch(() => {
    if (runtimeStatePromise === boot) {
      runtimeStatePromise = null;
      readyPhp = null;
    }
  });
  return boot;
}

/**
 * Execute a single HTTP request against the PHP runtime, returning the
 * Response object.  Throws on fatal errors.
 */
async function executePhpRequest(state, serializedRequest) {
  return state.php.request(deserializeRequest(serializedRequest));
}

/**
 * Discard a runtime that hit a fatal WASM error, keeping its state for the next
 * boot. Returns null when a restart will happen, or why it was declined.
 *
 * `background` is for a crash outside any page request (cron, the console): it
 * always restarts, and the user keeps their session.
 */
async function recoverFromFatalError(error, { background = false } = {}) {
  // Capture the current PHP instance reference BEFORE resetRuntime()
  // clears runtimeStatePromise, but defer the actual hydration until
  // we know a restart will happen. Hydration pulls the full DB, all
  // uploaded files, and tracked plugin dirs into the JS heap — doing
  // it when resetRuntime() declines (e.g. the
  // MIN_REQUESTS_BEFORE_RESTART guard fires on a first-boot OOM) would
  // pin that large snapshot for the tab's life on an already
  // memory-pressured worker, and leave hasPendingRestore stuck true.
  let phpToHydrate = null;
  try {
    const currentState = await runtimeStatePromise;
    phpToHydrate = currentState?.php?._php ? currentState.php : null;
  } catch {
    phpToHydrate = null;
  }

  const declined = resetRuntime(`fatal WASM error: ${error.message}`, {
    force: background,
  });
  const didReset = declined === null;

  // Only hydrate the snapshot when a restart will actually happen.
  // When resetRuntime() declines (e.g. the
  // MIN_REQUESTS_BEFORE_RESTART guard fires on a first-boot OOM), no
  // fresh runtime ever boots, so snapshot.restore() never runs and the
  // hydrated buffers would stay pinned for the tab's life on an
  // already memory-pressured worker (with hasPendingRestore stuck
  // true). In that case discard any leftover snapshot instead.
  //
  // When resetRuntime() resets, the next getRuntimeState() boot
  // will consume the snapshot — either via the immediate replay below
  // (idempotent requests) or on the next user-triggered request
  // (non-idempotent requests that aren't replayed here).
  if (didReset) {
    // MEMFS lives in JS heap so readFileAsBuffer works even with a
    // corrupted WASM linear memory.
    if (phpToHydrate) {
      try {
        postShell({
          kind: "trace",
          detail: `[runtime] hydrating snapshot before runtime reset (dbPath=${buildDbPath()})`,
        });
        await snapshot.hydrate(phpToHydrate, buildDbPath());
      } catch (hydrateErr) {
        postShell({
          kind: "error",
          detail: `[runtime] snapshot hydration failed: ${hydrateErr.message}`,
        });
      }
      // Even without a DB snapshot: a session that the restored DB does not know
      // logs the user out, but never turns them into the admin.
      if (background) snapshot.saveSession(phpToHydrate);
    } else {
      postShell({
        kind: "trace",
        detail: `[runtime] no PHP instance available for snapshot hydration`,
      });
    }
  } else {
    snapshot.clear();
  }

  return declined;
}

// --- Cron -------------------------------------------------------------------
// See docs/architecture/adr/ADR-0054-browser-cron-one-task-per-queue-slot.md

// Let a page finish loading its assets before cron takes the PHP runtime.
const CRON_QUIET_MS = 1_000;
let pendingRequests = 0;
// Only the pages, for the console. Not what a page asks for in the background:
// only a navigation asks for HTML.
let pendingPages = 0;
const isPage = (request) => /text\/html/u.test(request?.headers?.accept);
let lastRequestAt = 0;
let cronParam = null;
let cronScheduler = null;
let pageVisible = true;
let cronScriptRuntime = null;
// A restart caused by cron must not take the user off the page they are on.
let backgroundRestart = false;

function reportCron(level, message) {
  postShell({ kind: "trace", detail: `[cron] ${level === "warn" ? "warning: " : ""}${message}` });
}

// Every PHP execution counts, cron included: resetRuntime() reads a low count as
// a runtime that never worked, and would refuse to restart it.
function countRequest() {
  requestCount += 1;

  // High-watermark diagnostic (no auto action — full reboot is expensive).
  if (requestCount === RUNTIME_HIGH_WATERMARK_REQUESTS) {
    postShell({
      kind: "log",
      level: "warn",
      message:
        `[perf] Request count reached ${RUNTIME_HIGH_WATERMARK_REQUESTS}. ` +
        `Long-lived tab may benefit from a manual Reset Playground to release accumulated memory.`,
    });
  }
}

// Replace a runtime that crashed outside any page request.
async function restartInBackground(error) {
  await recoverFromFatalError(error, { background: true });
  backgroundRestart = true;
  try {
    await getRuntimeState();
  } catch (recoveryError) {
    // Also unlocks the toolbar, which the restart locked.
    postShell({ kind: "error", detail: `Runtime recovery failed: ${formatErrorDetail(recoveryError)}` });
  } finally {
    backgroundRestart = false;
  }
}

async function runCronSlice({ first }) {
  const { php } = await getRuntimeState();
  if (cronScriptRuntime !== php) {
    await php.writeFile(
      `${activeWebRoot}/${CRON_SCRIPT_NAME}`,
      new TextEncoder().encode(buildCronSlicePhp()),
    );
    cronScriptRuntime = php;
  }
  countRequest();
  const url = `http://localhost:8080/${CRON_SCRIPT_NAME}${first ? "?first=1" : ""}`;
  let text;
  try {
    text = await (await php.request(new Request(url))).text();
  } catch (cause) {
    // PHP that exits with an error leaves a usable runtime. Anything else
    // stopped PHP halfway: restart, whatever the error is, and stop cron.
    if (isPhpExecutionFailure(cause)) throw cause;
    const error = new Error(cause?.message || String(cause), { cause });
    error.cronFatal = true;
    await restartInBackground(error);
    throw error;
  }
  const result = parseCronSlice(text);
  if (!result) throw new Error(`unexpected output: ${text.slice(-300)}`);
  return result;
}

function startCron() {
  cronScheduler?.stop();
  cronScheduler = null;
  if (!isCronEnabled(cronParam, activeBlueprint)) return;
  cronScheduler = createCronScheduler({
    isIdle: () =>
      readyPhp !== null &&
      pendingRequests === 0 &&
      Date.now() - lastRequestAt >= CRON_QUIET_MS,
    // Same serial queue as page requests: never two PHP executions at once.
    runSlice: (slice) => {
      const run = requestQueue.then(() => runCronSlice(slice));
      requestQueue = run.catch(() => {});
      return run;
    },
    report: reportCron,
  });
  cronScheduler.setVisible(pageVisible);
  cronScheduler.start();
}

// --- Console ----------------------------------------------------------------
// See docs/architecture/adr/ADR-0057-moosh-console.md

// The command that waits or runs: { id, finish }.
let activeCommand = null;
// The runtime that has the files of moosh.
let mooshRuntime = null;
// The download of moosh: 0.4 MB, kept for the next runtime.
let mooshArchive = null;
// Whether PHP crashed in the middle of the list of commands.
let listCrashed = false;

// Run a line typed in the console and answer once with "command-result".
// Nothing here may log the command or its output: they can contain passwords.
async function runConsoleCommand({ id, command }) {
  const reply = (result) =>
    postShell({
      kind: "command-result",
      id,
      stdout: "",
      stderr: "",
      exitCode: null,
      blocked: false,
      changed: false,
      durationMs: 0,
      ...result,
    });

  const resolved = resolveConsoleCommand(command, {
    moodleVersion: getBranchMetadata(moodleBranch)?.version,
  });
  if (resolved.result) {
    reply(resolved.result);
    return;
  }
  if (activeCommand) {
    reply({ stderr: "Another command is still running." });
    return;
  }

  const finish = (result) => {
    // Already answered: it was cancelled.
    if (activeCommand !== job) return;
    activeCommand = null;
    reply(result);
  };
  const job = { id, finish };
  activeCommand = job;
  const { tool, name, args, access } = resolved;
  if (tool === "moosh") {
    try {
      await downloadMoosh();
    } catch (error) {
      finish({ stderr: error.message });
      return;
    }
  }
  await enqueueConsoleTask(async (php) => {
    if (tool === "moosh") await mountMoosh(php);
    // The shell gives up on a command when the runtime restarts before it.
    if (activeCommand !== job) return;
    const startedAt = performance.now();
    const result = await executeConsoleScript(
      php,
      tool === "moosh"
        ? buildMooshScript(name, args, activeWebRoot)
        : buildAdminScript(name, args),
    );
    finish({
      ...result,
      // The shell then loads the page again. That would cancel a page or a form
      // that waits for its turn.
      changed:
        access === "write" && result.exitCode === 0 && pendingPages === 0,
      durationMs: Math.round(performance.now() - startedAt),
    });
  }, finish);
}

async function listConsoleCommands() {
  const publish = (mooshList) =>
    postShell({ kind: "command-list", commands: buildConsoleCommands(mooshList) });
  // The shell asks again after every start, so a list that crashes PHP would
  // restart it for ever.
  if (
    listCrashed ||
    !isMooshSupported(getBranchMetadata(moodleBranch)?.version)
  ) {
    publish("");
    return;
  }
  try {
    await downloadMoosh();
  } catch {
    publish("");
    return;
  }
  await enqueueConsoleTask(
    async (php) => {
      await mountMoosh(php);
      const script = buildMooshScript("list", ["--raw"], activeWebRoot);
      listCrashed = true;
      const { stdout } = await executeConsoleScript(php, script);
      listCrashed = false;
      publish(stdout);
    },
    // The scripts of admin/cli still work without moosh.
    () => publish(""),
  );
}

// Take a turn in the request queue, so that no page runs at the same time. A
// failure must not break the queue, and a crash starts a new runtime.
function enqueueConsoleTask(task, onError) {
  pendingRequests += 1;
  const turn = requestQueue.then(async () => {
    try {
      const { php } = await getRuntimeState().catch((error) => {
        // The progress of the boot locks the shell until "ready" or "error".
        postShell({ kind: "error", detail: formatErrorDetail(error) });
        throw error;
      });
      await task(php);
    } catch (error) {
      onError({
        stderr: `The command could not run: ${error?.message || error}`,
      });
      if (error?.phpStopped || isFatalWasmError(error)) {
        await restartInBackground(error);
      }
    } finally {
      pendingRequests -= 1;
      lastRequestAt = Date.now();
    }
  });
  requestQueue = turn;
  return turn;
}

async function executeConsoleScript(php, script) {
  countRequest();
  let response;
  try {
    response = await php.run(script, { usesOpcache: false });
  } catch (error) {
    // php.run() also throws when the exit code is not 0. Any other error
    // stopped PHP halfway: it cannot run anything else, whatever the error is.
    if (!isPhpExecutionFailure(error)) {
      const stopped = new Error(error?.message || String(error), { cause: error });
      stopped.phpStopped = true;
      throw stopped;
    }
    if (!error.response) throw error;
    response = error.response;
  }
  // Without the colours, which the scripts of admin/cli always print.
  const plain = (text = "") => text.replaceAll(/\u001b\[[\d;]*m/gu, "");
  return {
    stdout: plain(response.text),
    stderr: plain(response.errors),
    exitCode: response.exitCode ?? 0,
  };
}

// moosh is not part of the core bundle: most visits do not use it. Outside the
// request queue, so that no page waits for the download.
function downloadMoosh() {
  mooshArchive ??= (async () => {
    const response = await fetch(new URL(MOOSH_ASSET, appRootUrl));
    if (!response.ok) {
      throw new Error(`Unable to download moosh: ${response.status}`);
    }
    return new Uint8Array(await response.arrayBuffer());
  })().catch((error) => {
    mooshArchive = null;
    throw error;
  });
  return mooshArchive;
}

async function mountMoosh(php) {
  if (mooshRuntime === php) return;
  const { createDecodedTarStream, extractTarStreamToPhp } = await import("./lib/streaming-tar-extract.js");
  // A copy: the stream may take the bytes.
  const stream = await createDecodedTarStream((await downloadMoosh()).slice(), "zstd");
  await extractTarStreamToPhp(stream, php, MOOSH_ROOT);
  mooshRuntime = php;
}

// ADR-0058: only a final navigation failure ends startup. A PHP asset can
// fail while the landing page is still loading. Signal before the browser
// receives the error page and announces frame-ready.
async function respondToRequest(data, response) {
  const serialized = await serializeResponse(response);
  if (data.navigation && serialized.status >= 500) {
    postShell({ kind: "boot-failed" });
  }
  respond({ kind: "http-response", id: data.id, response: serialized });
}

function respondError(data, message, status) {
  return respondToRequest(data, buildLoadingResponse(message, status));
}

// PHP.run() interpolates only the stderr stream. An engine fatal can exit 255
// with that stream empty while error_log still received the line.
async function detailWithPhpErrorLog(error) {
  const detail = formatErrorDetail(error);
  let text = "";
  try {
    const state = await runtimeStatePromise;
    const bytes = await state?.php?.readFile?.(PHP_ERROR_LOG_PATH);
    text =
      typeof bytes === "string"
        ? bytes.trim()
        : new TextDecoder().decode(bytes || new Uint8Array()).trim();
  } catch {
    text = "";
  }
  if (!text) return detail;
  return `${detail}\n\n=== PHP error_log ===\n${text.slice(-2000)}`;
}

// Evidence for an abort that writes nothing of its own (#405): the runtime's
// WASM heap size and how many requests it has served. Linear memory never
// shrinks between requests, so a heap near its ceiling after many requests
// points at accumulation rather than at one expensive request. Never throws —
// this runs on the error path.
async function runtimeDiagnostics() {
  let php = null;
  try {
    php = (await runtimeStatePromise)?.php ?? null;
  } catch {
    php = null;
  }
  return {
    requests: requestCount,
    heapBytes: await readRuntimeHeapBytes(php),
  };
}

function installBridgeListener() {
  bridgeChannel.addEventListener("message", (event) => {
    const data = event.data;

    if (data?.kind !== "http-request") {
      return;
    }

    // Static fast path: serve non-.php MEMFS files (CSS/JS/images/fonts)
    // WITHOUT waiting in the serial PHP request queue. readFileAsBuffer is a
    // pure-JS Emscripten MEMFS read, safe to run while a php.run() is
    // suspended (the worker is single-threaded). serveStaticSync returns null
    // for PHP scripts, .php/PATH_INFO routes, traversals and missing files, so
    // those fall through to the queue with today's exact semantics.
    // requestCount and detectPluginInstall are intentionally skipped — both
    // are PHP-execution concerns. HEAD/POST keep queueing.
    if (data.request?.method === "GET" && readyPhp) {
      let staticHit = null;
      try {
        const u = new URL(data.request.url);
        staticHit = readyPhp.serveStaticSync(u.pathname + u.search);
      } catch {
        staticHit = null;
      }
      if (staticHit) {
        respond({
          kind: "http-response",
          id: data.id,
          response: {
            status: staticHit.status,
            statusText: "OK",
            headers: staticHit.headers,
            body: staticHit.bytes,
          },
        });
        return;
      }
    }

    pendingRequests += 1;
    const pages = isPage(data.request) ? 1 : 0;
    pendingPages += pages;
    requestQueue = requestQueue.then(async () => {
      // Safety net: if this request was externally re-dispatched with
      // _retried=true, skip the auto-retry path to prevent loops.
      // In the current implementation, retry happens in-handler (below),
      // so this is always false — but it guards against future changes.
      const isRetry = Boolean(data._retried);

      try {
        countRequest();

        const state = await getRuntimeState();
        const response = await executePhpRequest(state, data.request);
        // Detect plugin installations from Moodle's native admin UI
        detectPluginInstall(data.request, response, activeWebRoot);
        await respondToRequest(data, response);
      } catch (error) {
        // Emscripten network errors (Firefox/Safari): outbound curl calls
        // in WASM cannot reach external hosts. Notify the shell with a
        // user-friendly warning instead of crashing the runtime.
        if (isEmscriptenNetworkError(error)) {
          const pagePath = requestPathname(data.request);
          postShell({
            kind: "wasm-network-error",
            detail: `Page "${pagePath}" failed — a network call could not complete in this browser's WebAssembly runtime.`,
            path: pagePath,
          });
          await respondError(data, `Network call failed in WebAssembly runtime (errno 23). This is a known limitation on Firefox and Safari.`, 502);
          return;
        }

        if (!isFatalWasmError(error)) {
          // Non-fatal error: return 500 without runtime rotation.
          // PHP.run() exiting 255 lands here, which is why the runtime
          // diagnostics are attached on this branch (#405).
          const detail = await detailWithPhpErrorLog(error);
          await respondError(data, detail, 500);
          postShell({
            kind: "error",
            detail,
            path: requestPathname(data.request),
            ...(await runtimeDiagnostics()),
          });
          return;
        }

        // --- Fatal WASM error path ---
        const declined = await recoverFromFatalError(error);
        const didReset = declined === null;
        const canReplay = isSafeToReplay(data.request);

        // If we already retried this request, or the request is not
        // idempotent, or the restart was declined — give up.
        if (isRetry || !canReplay || !didReset) {
          const detail = formatErrorDetail(error);
          const status = didReset || isRetry ? 503 : 500;
          const message = isRetry
            ? `Runtime crashed again on retry. Manual reload required.\n\n${detail}`
            : declined
              ? `${declined}\n\n${detail}`
              : `Runtime restarting after crash. Non-idempotent request was not retried.\n\n${detail}`;
          await respondError(data, message, status);
          if (didReset && !isRetry && !canReplay) {
            // Unlock the toolbar via ready without replaying the POST (ADR-0035).
            try {
              await getRuntimeState();
            } catch (recoveryError) {
              postShell({ kind: "error", detail: `Runtime recovery failed: ${formatErrorDetail(recoveryError)}` });
            }
          }
          return;
        }

        // Automatic retry: boot a fresh runtime and replay the safe request.
        postShell({
          kind: "progress",
          title: "Crash recovery",
          detail: "[runtime] replaying request on fresh runtime…",
          progress: 0.02,
        });

        try {
          const freshState = await getRuntimeState();
          const retryResponse = await executePhpRequest(freshState, data.request);
          await respondToRequest(data, retryResponse);
        } catch (retryError) {
          // The retry itself failed — report but don't loop.
          if (isFatalWasmError(retryError)) {
            resetRuntime(`fatal WASM error on retry: ${retryError.message}`);
          }
          const detail = formatErrorDetail(retryError);
          await respondError(
            data,
            `Runtime crashed again on retry. Manual reload required.\n\n${detail}`,
            503,
          );
        }
      }
    }).catch((error) => {
      // Keep the queue usable: if the error path above throws, a rejected
      // requestQueue would silently skip every later request.
      postShell({
        kind: "error",
        terminal: data.navigation,
        detail: `[worker] request handler failed: ${error?.message || error}`,
      });
    }).finally(() => {
      pendingRequests -= 1;
      pendingPages -= pages;
      lastRequestAt = Date.now();
    });
  });
}

// The shell asks for this before the OPcache-only reload (ADR-0040): the
// journal flush is debounced, and a page reload kills the worker mid
// IndexedDB transaction, losing the last writes the user expects to keep.
async function flushPersistenceForShell() {
  let detail = "Persistence journal flushed.";
  try {
    const result = await readyPhp?.flushPersistence();
    if (result && !result.ok) {
      detail = `Persistence flush failed: ${result.reason || "unknown"}`;
    }
  } catch (error) {
    detail = `Persistence flush failed: ${formatErrorDetail(error)}`;
  }
  postShell({ kind: "persistence-flushed", detail });
}

function installMessageListener() {
  self.addEventListener("message", (event) => {
    if (event.data?.kind !== "configure-blueprint") {
      if (event.data?.kind === "capture-phpinfo") {
        void publishPhpInfo(activeRuntimeConfig, "manual");
      }
      if (event.data?.kind === "flush-persistence") {
        void flushPersistenceForShell();
      }
      if (event.data?.kind === "run-command") {
        void runConsoleCommand(event.data);
      }
      if (event.data?.kind === "cancel-command" && activeCommand?.id === event.data.id) {
        activeCommand.finish({ stderr: "Cancelled." });
      }
      if (event.data?.kind === "list-commands") {
        void listConsoleCommands();
      }
      if (event.data?.kind === "page-visibility") {
        pageVisible = event.data.visible;
        cronScheduler?.setVisible(pageVisible);
      }
      return;
    }

    // Override URL-derived runtime params with authoritative values
    // from remote.js, which has the correct user-selected runtime.
    const params = event.data.runtimeParams;
    if (params) {
      if (params.scopeId !== undefined) scopeId = params.scopeId;
      if (params.instanceId !== undefined) instanceId = params.instanceId;
      if (params.forceCleanBoot !== undefined)
        forceCleanBoot = params.forceCleanBoot;
      selection = resolveRuntimeSelection({
        runtimeId: params.runtimeId,
        phpVersion: params.phpVersion,
        moodleBranch: params.moodleBranch,
      });
      runtimeId = selection.runtimeId;
      phpVersion = selection.phpVersion;
      moodleBranch = selection.moodleBranch;
      if (params.phpCorsProxyUrl !== undefined) {
        phpCorsProxyUrlOverride = params.phpCorsProxyUrl || null;
      }
      if (params.debug !== undefined) debug = params.debug;
      if (params.profile !== undefined) profile = params.profile;
      if (params.opcache !== undefined) opcacheParam = params.opcache;
      if (params.db !== undefined) dbParam = params.db;
      if (params.cron !== undefined) cronParam = params.cron;
      // Reset any cached runtime state so it boots with the new params.
      // Discard any pending crash snapshot too: it was hydrated from the
      // previous runtime/scope and must never be restored onto this freshly
      // (re)configured — potentially foreign — runtime.
      runtimeStatePromise = null;
      snapshot.clear();
    }

    // Cached worker URLs may name a different scope. Do not accept HTTP until
    // remote.js supplies the authoritative configuration under its scope lock.
    bridgeChannel?.close();
    bridgeChannel = new BroadcastChannel(createPhpBridgeChannel(scopeId));
    installBridgeListener();
    activeBlueprint = event.data.blueprint || null;
    startCron();

    self.postMessage({
      kind: "worker-ready",
      scopeId,
      runtimeId,
      // Best initial landing path known before bootstrap runs. The
      // authoritative post-bootstrap path (e.g. "/my/" after auto-login)
      // is delivered later via the "ready" shell message; this hint lets
      // remote.js point the very first navigation at the blueprint's
      // landing page instead of a stale URL path from a previous session.
      initialPath: activeBlueprint?.landingPage || null,
    });
  });
}

try {
  installMessageListener();
  // Do not signal readiness here — wait for configure-blueprint message
  // which carries authoritative runtime params from remote.js.
} catch (error) {
  self.postMessage({
    kind: "worker-startup-error",
    scopeId,
    runtimeId,
    detail: formatErrorDetail(error),
  });
  throw error;
}
