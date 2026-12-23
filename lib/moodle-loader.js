import { BUNDLE_CACHE_NAME, DEFAULT_BOOT_OPTIONS } from "./constants.js";
import { readZipDirectory, validateZipEntry } from "./zip-validation.js";

// WebKit and Firefox surface network-level fetch failures as a bare
// "Load failed" / "NetworkError when attempting to fetch resource", which
// reaches monitoring with no stack, no URL and no boot phase. Name the asset
// and the phase so the report is actionable.
export async function fetchBootAsset(url, init, phase) {
  try {
    return await fetch(url, init);
  } catch (error) {
    const target = String(url).split("?")[0];
    throw new Error(
      `Network error while fetching ${phase} (${target}): ${error?.message || error}`,
      { cause: error },
    );
  }
}

export async function fetchWithProgress(url, onProgress = () => {}, init) {
  const response = await fetchBootAsset(url, init, "bundle");

  if (!response.ok) {
    throw new Error(`Unable to download Moodle archive: ${response.status} ${response.statusText}`);
  }

  const total = Number(response.headers.get("content-length")) || 0;
  const reader = response.body?.getReader();

  if (!reader) {
    const buffer = new Uint8Array(await response.arrayBuffer());
    onProgress({ loaded: buffer.byteLength, total, ratio: total ? 1 : 0 });
    return buffer;
  }

  const chunks = [];
  let loaded = 0;

  while (true) {
    const { done, value } = await reader.read();
    if (done) {
      break;
    }

    chunks.push(value);
    loaded += value.byteLength;
    onProgress({
      loaded,
      total,
      ratio: total ? loaded / total : 0,
    });
  }

  const buffer = new Uint8Array(loaded);
  let offset = 0;

  for (const chunk of chunks) {
    buffer.set(chunk, offset);
    offset += chunk.byteLength;
  }

  onProgress({ loaded, total, ratio: 1 });

  return buffer;
}

function decodeHex(byteArray) {
  return [...byteArray].map((value) => value.toString(16).padStart(2, "0")).join("");
}

export async function sha256(buffer) {
  const digest = await crypto.subtle.digest("SHA-256", buffer);
  return decodeHex(new Uint8Array(digest));
}

async function responseToBytes(response) {
  return new Uint8Array(await response.arrayBuffer());
}

async function fetchJsonWithCache(url, cacheName) {
  const cache = await caches.open(cacheName);
  const cached = await cache.match(url);

  if (cached) {
    return cached.json();
  }

  const response = await fetchBootAsset(
    url,
    {
      cache: "no-cache",
      headers: {
        accept: "application/json",
      },
    },
    "JSON asset",
  );

  if (!response.ok) {
    throw new Error(`Unable to load JSON asset: ${response.status} ${response.statusText}`);
  }

  try {
    await cache.put(url, response.clone());
  } catch {
    // Some browser/storage combinations reject large or synthetic entries.
  }
  return response.json();
}

// Sha-verified boot assets live at stable URLs whose bytes change on every
// deploy (assets/moodle/** is regenerated, never content-hashed), so the browser
// HTTP cache can hand back the previous build's copy while the manifest —
// fetched with no-store — already advertises the new build's checksum. Retry
// once past the HTTP cache before giving up: an artifact that is genuinely
// broken still fails loud, which loadLocalcacheSeed() relies on.
async function downloadVerified(expectedSha256, download) {
  const bytes = await download();
  try {
    await verifyBundle(bytes, expectedSha256);
    return bytes;
  } catch {
    const revalidated = await download({ cache: "reload" });
    await verifyBundle(revalidated, expectedSha256);
    return revalidated;
  }
}

export async function verifyBundle(bytes, expectedSha256) {
  if (!expectedSha256) {
    return;
  }

  const actual = await sha256(bytes);

  if (actual !== expectedSha256.toLowerCase()) {
    throw new Error(`Bundle checksum mismatch: expected ${expectedSha256}, received ${actual}`);
  }
}

function normalizeManifest(manifestUrl, manifest) {
  const resolvedManifestUrl = new URL(manifestUrl, self.location.href).toString();
  const bundle = manifest?.bundle;
  const normalized = { ...manifest };

  if (bundle?.parts?.length) {
    // Chunked bundle ("zip-parts"): resolve every part path to an absolute URL,
    // mirroring how a single bundle.path is resolved below.
    normalized.bundle = {
      ...bundle,
      parts: bundle.parts.map((part) => ({
        ...part,
        url: new URL(part.path, resolvedManifestUrl).toString(),
      })),
    };
  } else if (bundle?.path) {
    normalized.bundle = {
      ...bundle,
      url: new URL(bundle.path, resolvedManifestUrl).toString(),
    };
  }

  if (!normalized.bundle || (!normalized.bundle.url && !normalized.bundle.parts?.length)) {
    throw new Error(`Manifest ${resolvedManifestUrl} does not include bundle.path or bundle.parts`);
  }

  // Resolve the auxiliary boot assets (install snapshot + localcache seed)
  // the same way, so consumers can fetch them cache-first by absolute URL.
  if (normalized.snapshot?.path) {
    normalized.snapshot = {
      ...normalized.snapshot,
      url: new URL(normalized.snapshot.path, resolvedManifestUrl).toString(),
    };
    if (normalized.snapshot.localcache?.path) {
      normalized.snapshot.localcache = {
        ...normalized.snapshot.localcache,
        url: new URL(normalized.snapshot.localcache.path, resolvedManifestUrl).toString(),
      };
    }
    // The same site in the schema of the MySQL dialect (ADR-0056).
    if (normalized.snapshot.mysql?.path) {
      normalized.snapshot.mysql = {
        ...normalized.snapshot.mysql,
        url: new URL(normalized.snapshot.mysql.path, resolvedManifestUrl).toString(),
      };
    }
  }

  return normalized;
}

export async function fetchManifest(manifestUrl = DEFAULT_BOOT_OPTIONS.manifestUrl) {
  const response = await fetchBootAsset(
    manifestUrl,
    {
      cache: "no-store",
      headers: {
        accept: "application/json",
      },
    },
    "manifest",
  );

  if (!response.ok) {
    throw new Error(`Unable to load manifest: ${response.status} ${response.statusText}`);
  }

  return normalizeManifest(manifestUrl, await response.json());
}

async function openBundleCache() {
  return caches.open(BUNDLE_CACHE_NAME);
}

async function fetchPartInto(url, target, baseOffset, onLoaded = () => {}, init) {
  const response = await fetchBootAsset(url, init, "bundle part");

  if (!response.ok) {
    throw new Error(`Unable to download bundle part: ${response.status} ${response.statusText} (${url})`);
  }

  const reader = response.body?.getReader();

  if (!reader) {
    const buffer = new Uint8Array(await response.arrayBuffer());
    target.set(buffer, baseOffset);
    onLoaded(buffer.byteLength);
    return buffer.byteLength;
  }

  let loaded = 0;

  while (true) {
    const { done, value } = await reader.read();
    if (done) {
      break;
    }
    target.set(value, baseOffset + loaded);
    loaded += value.byteLength;
    onLoaded(loaded);
  }

  return loaded;
}

/**
 * Fetch a chunked ("zip-parts") bundle. Each part is fetched cache-first and
 * written directly into a single preallocated buffer at its computed offset, so
 * peak memory stays at ~one assembled bundle regardless of how many parts run in
 * parallel. The reassembled bytes are byte-identical to the original zip and are
 * verified against the overall sha256 (each part is also checked individually
 * when its sha256 is present).
 */
async function fetchPartsWithCache(manifest, onProgress = () => {}) {
  const cache = await openBundleCache();
  const { parts } = manifest.bundle;
  const sizes = parts.map((part) => Number(part.size) || 0);
  const offsets = [];
  let total = 0;
  for (const size of sizes) {
    offsets.push(total);
    total += size;
  }

  const full = new Uint8Array(total);
  const loadedByPart = new Array(parts.length).fill(0);
  const emit = (extra = {}) => {
    const loaded = loadedByPart.reduce((sum, value) => sum + value, 0);
    onProgress({ loaded, total, ratio: total ? loaded / total : 0, ...extra });
  };

  // Publish 0% before the first byte. Otherwise the UI stays on the preceding
  // "Loading manifest" line for the whole part download.
  emit();

  await Promise.all(
    parts.map(async (part, index) => {
      const offset = offsets[index];
      const expected = sizes[index];
      const cached = await cache.match(part.url);

      if (cached) {
        try {
          const bytes = await responseToBytes(cached);
          if (part.sha256) {
            await verifyBundle(bytes, part.sha256);
          }
          full.set(bytes, offset);
          loadedByPart[index] = bytes.byteLength;
          emit({ cached: true });
          return;
        } catch {
          await cache.delete(part.url);
        }
      }

      const slice = await downloadVerified(part.sha256, async (init) => {
        const written = await fetchPartInto(
          part.url,
          full,
          offset,
          (loaded) => {
            loadedByPart[index] = loaded;
            emit();
          },
          init,
        );

        if (expected && written !== expected) {
          throw new Error(
            `Bundle part size mismatch for ${part.url}: expected ${expected}, received ${written}`,
          );
        }

        return full.subarray(offset, offset + written);
      });
      loadedByPart[index] = slice.byteLength;
      emit();

      try {
        await cache.put(
          part.url,
          new Response(slice, {
            headers: {
              "content-length": String(slice.byteLength),
              "content-type": "application/octet-stream",
            },
          }),
        );
      } catch {
        // Caching is an optimization. Bootstrap must continue without it.
      }
    }),
  );

  await verifyBundle(full, manifest.bundle.sha256);
  emit({ ratio: 1 });

  return full;
}

export async function fetchBundleWithCache(manifest, onProgress = () => {}) {
  if (manifest.bundle?.parts?.length) {
    return fetchPartsWithCache(manifest, onProgress);
  }

  const bundleUrl = manifest.bundle.url;
  const cache = await openBundleCache();
  const cached = await cache.match(bundleUrl);

  if (cached) {
    try {
      onProgress({
        loaded: Number(cached.headers.get("content-length")) || manifest.bundle.size || 0,
        total: manifest.bundle.size || 0,
        ratio: 1,
        cached: true,
        url: bundleUrl,
      });

      const bytes = await responseToBytes(cached);
      await verifyBundle(bytes, manifest.bundle.sha256);
      return bytes;
    } catch (error) {
      await cache.delete(bundleUrl);
      onProgress({
        phase: "cache-bust",
        detail: `Cached bundle failed verification, redownloading ${bundleUrl}`,
        error: String(error?.message || error),
      });
    }
  }

  const bytes = await downloadVerified(manifest.bundle.sha256, (init) =>
    fetchWithProgress(bundleUrl, onProgress, init),
  );

  try {
    await cache.put(
      bundleUrl,
      new Response(bytes, {
        headers: {
          "content-length": String(bytes.byteLength),
          "content-type": "application/zip",
          "x-moodle-release": manifest.release || "",
        },
      }),
    );
  } catch {
    // Caching is an optimization. Bootstrap must continue without it.
  }

  return bytes;
}

/**
 * Fetch an auxiliary bootstrap asset (install snapshot, localcache seed)
 * cache-first through the same Cache API bucket as the core bundle.
 *
 * Caches ONLY when a sha256 is provided: the checksum is the staleness
 * signal (mismatch deletes the entry and refetches — the same lifecycle as
 * the bundle cache). Without one (legacy manifests) this degrades to a
 * plain network fetch with no Cache API involvement. Throws on a non-OK
 * response or a checksum mismatch of freshly downloaded bytes, so callers
 * decide whether a missing asset is fatal (localcache seed) or a graceful
 * fallback (install snapshot -> CLI install).
 */
async function fetchAssetUncoalesced(url, { sha256: expectedSha256 } = {}, onProgress = () => {}) {
  const cacheable = Boolean(expectedSha256);

  if (cacheable) {
    const cache = await openBundleCache();
    const cached = await cache.match(url);
    if (cached) {
      try {
        const bytes = await responseToBytes(cached);
        await verifyBundle(bytes, expectedSha256);
        onProgress({
          loaded: bytes.byteLength,
          total: bytes.byteLength,
          ratio: 1,
          cached: true,
          url,
        });
        return bytes;
      } catch {
        // Stale or corrupted entry: bust it and fall through to the network.
        await cache.delete(url);
      }
    }
  }

  const bytes = await downloadVerified(expectedSha256, async (init) => {
    const response = await fetchBootAsset(url, init, "asset");
    if (!response?.ok) {
      throw new Error(`Unable to download asset: ${response?.status} ${response?.statusText || ""} (${url})`);
    }
    return new Uint8Array(await response.arrayBuffer());
  });
  onProgress({
    loaded: bytes.byteLength,
    total: bytes.byteLength,
    ratio: 1,
    cached: false,
    url,
  });

  if (cacheable) {
    try {
      const cache = await openBundleCache();
      await cache.put(
        url,
        new Response(bytes, {
          headers: {
            "content-length": String(bytes.byteLength),
            "content-type": "application/octet-stream",
          },
        }),
      );
    } catch {
      // Caching is an optimization. Bootstrap must continue without it.
    }
  }

  return bytes;
}

// Single-flight: php-worker.js prefetches the snapshot/seed as soon as the
// manifest resolves and bootstrap.js requests the same URLs later; both must
// share one download (and one Cache API write) instead of transferring the
// asset twice when the first fetch has not finished yet.
const inflightAssets = new Map();

export function fetchAssetWithCache(url, info = {}, onProgress = () => {}) {
  const key = String(url);
  const pending = inflightAssets.get(key);
  if (pending) {
    // Joiners only see the completion event; byte-level progress belongs to
    // the first caller.
    return pending.then((bytes) => {
      onProgress({ loaded: bytes.byteLength, total: bytes.byteLength, ratio: 1, url });
      return bytes;
    });
  }
  const request = fetchAssetUncoalesced(url, info, onProgress).finally(() => {
    inflightAssets.delete(key);
  });
  inflightAssets.set(key, request);
  return request;
}

export async function resolveBootstrapArchive(
  {
    manifestUrl = DEFAULT_BOOT_OPTIONS.manifestUrl,
  } = {},
  onProgress = () => {},
) {
  onProgress({
    phase: "manifest",
    detail: `Loading manifest ${manifestUrl}`,
  });

  const manifest = await fetchManifest(manifestUrl);

  const bytes = await fetchBundleWithCache(manifest, onProgress);

  return {
    kind: "bundle",
    manifest,
    bytes,
    sourceUrl: manifest.bundle.url || manifest.bundle.parts?.[0]?.url || "",
  };
}

export function normalizeArchiveName(name) {
  return name.replaceAll("\\", "/").replace(/^\/+/, "");
}

/**
 * Sanitize a normalized archive entry path to prevent ZIP-slip (path
 * traversal). Splits the path on "/", drops empty and "." segments, and
 * rejects any entry that contains a ".." segment or that resolves to an
 * absolute path. Returns the cleaned relative path, or null when the entry
 * is empty after sanitization. Throws on a traversal/absolute path so callers
 * never write outside the intended directory.
 */
export function sanitizeArchivePath(name) {
  // normalizeArchiveName already converts "\\" -> "/" and strips leading "/".
  const segments = String(name)
    .split("/")
    .filter((segment) => segment !== "" && segment !== ".");

  if (segments.some((segment) => segment === "..")) {
    throw new Error(`Unsafe archive entry path (path traversal): ${name}`);
  }

  return segments.length > 0 ? segments.join("/") : null;
}

/**
 * Stream-decode a ZIP buffer into an array of { path, data } entries using
 * @php-wasm/stream-compression. Shared by blueprint steps and the plugin
 * installer to avoid duplicating the decodeZip streaming pattern.
 */
export async function readZipEntries(zipBytes, context = "ZIP archive") {
  try {
    return await readValidatedZipEntries(zipBytes);
  } catch (error) {
    throw new Error(
      `${context}: Invalid ZIP (${error?.message || "corrupt or truncated archive"}).`,
      { cause: error },
    );
  }
}

async function readValidatedZipEntries(zipBytes) {
  const directory = readZipDirectory(zipBytes);
  if (!directory.length) return [];
  const { decodeZip } = await import("@php-wasm/stream-compression");
  const stream = decodeZip(new Response(zipBytes).body);
  const reader = stream.getReader();
  const entries = [];
  let decoded = 0;
  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      const data = new Uint8Array(await value.arrayBuffer());
      validateZipEntry(value, data, directory[decoded++]);
      if (value.type === "directory") continue;
      // Normalize to relative paths and discard traversal entries before extraction.
      let path;
      try {
        path = sanitizeArchivePath(normalizeArchiveName(value.name));
      } catch {
        continue;
      }
      if (!path || path.endsWith("/")) continue;
      entries.push({ path, data });
    }
    if (decoded !== directory.length)
      throw new Error("incomplete file sequence");
    return entries;
  } finally {
    await reader.cancel().catch(() => {});
    reader.releaseLock();
  }
}
