/**
 * Download the ICU data PHP's intl extension needs and return a URL for it.
 *
 * The file (~30 MB) is over the 25 MB limit for deployed assets, so it comes
 * from public CDNs. esbuild.worker.mjs puts this call where @php-wasm/web
 * imports the file, and @php-wasm/web fetches the URL it gets back. A blob: URL
 * means that second fetch cannot fail, and later boots reuse the download.
 *
 * Never rejects: the module that awaits this is evaluated once per worker, so a
 * rejection would also break every later boot. If all downloads fail it returns
 * the first URL, and the fetch in @php-wasm/web reports the error.
 *
 * @param {string[]} urls The same file on each CDN, in order of preference.
 * @returns {Promise<string>}
 */
export async function resolveIcuDataUrl(
  urls,
  { fetchImpl = fetch, retryDelayMs = 1000 } = {},
) {
  for (let round = 0; round < 2; round++) {
    if (round > 0) {
      await new Promise((resolve) => setTimeout(resolve, retryDelayMs));
    }
    for (const url of urls) {
      try {
        const response = await fetchImpl(url);
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        return URL.createObjectURL(await response.blob());
      } catch (error) {
        console.warn(
          `[playground] ICU data download failed: ${url} (${error.message})`,
        );
      }
    }
  }
  return urls[0];
}
