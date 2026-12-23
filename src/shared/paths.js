import { DB_DIALECT_MYSQL, resolveDbDialect } from "./db-dialect.js";

// These derived directories are rebuilt, never hydrated from the journal.
export function isEphemeralMoodlePath(path) {
  return /^\/persist\/moodledata\/(cache|localcache|temp|muc)(\/|$)/u.test(
    path || "",
  );
}

export function getBasePath() {
  const segments = window.location.pathname.split("/").filter(Boolean);

  if (segments.length <= 1) {
    return "/";
  }

  return `/${segments.slice(0, -1).join("/")}/`;
}

export function joinBasePath(basePath, path) {
  const cleanBase = basePath.endsWith("/") ? basePath.slice(0, -1) : basePath;
  const cleanPath = path.startsWith("/") ? path.slice(1) : path;
  return `${cleanBase}/${cleanPath}`.replace(/\/{2,}/gu, "/");
}

export function resolveRemoteUrl(
  scopeId,
  runtimeId,
  path = "/",
  {
    phpVersion,
    moodleBranch,
    addonProxyUrl,
    phpCorsProxyUrl,
    debug,
    profile,
    opcache,
    cron,
    db,
  } = {},
) {
  const url = new URL("./remote.html", window.location.href);
  url.searchParams.set("scope", scopeId);
  url.searchParams.set("runtime", runtimeId);
  url.searchParams.set("path", path);
  if (phpVersion) {
    url.searchParams.set("phpVersion", phpVersion);
  }
  if (moodleBranch) {
    url.searchParams.set("moodleBranch", moodleBranch);
  }
  if (addonProxyUrl) {
    url.searchParams.set("addonProxyUrl", addonProxyUrl);
  }
  if (phpCorsProxyUrl) {
    url.searchParams.set("phpCorsProxyUrl", phpCorsProxyUrl);
  }
  if (debug) {
    url.searchParams.set("debug", debug);
  }
  if (profile) {
    url.searchParams.set("profile", profile);
  }
  if (opcache) {
    url.searchParams.set("opcache", opcache);
  }
  if (cron) {
    url.searchParams.set("cron", cron);
  }
  if (db) {
    url.searchParams.set("db", db);
  }
  return url;
}

export function buildScopedSitePath(scopeId, runtimeId, path = "/") {
  const normalized = path.startsWith("/") ? path : `/${path}`;
  return joinBasePath(
    getBasePath(),
    `playground/${scopeId}/${runtimeId}${normalized}`,
  ).replace(/\/{2,}/gu, "/");
}

function djb2(value) {
  let hash = 5381;
  for (let i = 0; i < value.length; i += 1) {
    hash = ((hash << 5) + hash + value.charCodeAt(i)) | 0;
  }
  return (hash >>> 0).toString(36);
}

// Stable identity of the blueprint a URL points at. The shell compares it across
// reloads to decide whether to reset the persisted env: a different blueprint
// source => different key => clean boot; the same source => same key => keep the
// persisted data. Keyed by the source (URL value / inline param), not the
// resolved object, so it stays stable across reloads.
export function blueprintSourceKey(href = window.location.href) {
  const params = new URL(href).searchParams;
  // The database dialect is part of the identity: the two dialects keep
  // separate database files, so switching must install fresh instead of
  // pairing a new database with the previous one's files (ADR-0056).
  const dialect =
    resolveDbDialect(params.get("db")) === DB_DIALECT_MYSQL ? "|db:mysql" : "";
  return `${blueprintIdentity(params)}${dialect}`;
}

function blueprintIdentity(params) {
  const url = params.get("blueprint-url");
  if (url) {
    // A different scenario of the same .feature is a different blueprint.
    const scenario = params.get("blueprint-scenario");
    return scenario === null ? `url:${url}` : `url:${url}#${scenario}`;
  }
  const inline = params.get("blueprint") ?? params.get("blueprint-data");
  if (inline) {
    return `inline:${djb2(inline)}`;
  }
  return "default";
}
